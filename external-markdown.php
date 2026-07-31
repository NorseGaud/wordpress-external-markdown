<?php

/**
 * Plugin Name: External Markdown
 * Author:      NorseGaud
 * Description: Include and parse markdown files from external web sources like GitHub, GitLab, etc.
 * Plugin URI:  https://github.com/NorseGaud/wordpress-external-markdown
 * Version:     0.1.0
 * Requires at least: 4.7
 * Requires PHP: 7.4
 * Text Domain: external-markdown
 * License:     MIT
 * License URI: https://opensource.org/licenses/MIT
 */

if (!defined('ABSPATH')) {
  exit;
}

define('EXTERNAL_MARKDOWN_GITHUB_API_URL', 'https://api.github.com/markdown');
define('EXTERNAL_MARKDOWN_EXAMPLE_URL', 'https://raw.githubusercontent.com/NorseGaud/wordpress-external-markdown/main/README.md');

// Bumping the cache prefix invalidates entries written by earlier plugin
// versions, which were stored without output sanitization.
define('EXTERNAL_MARKDOWN_CACHE_PREFIX', 'external_markdown_v2_');
define('EXTERNAL_MARKDOWN_DEFAULT_CACHE_TTL', 60 * 60);
define('EXTERNAL_MARKDOWN_MAX_CACHE_TTL', 365 * 24 * 60 * 60);

// Failures are cached briefly so a broken URL cannot turn every page view into
// two outbound requests.
define('EXTERNAL_MARKDOWN_ERROR_CACHE_TTL', 5 * 60);

define('EXTERNAL_MARKDOWN_REQUEST_TIMEOUT', 10);
define('EXTERNAL_MARKDOWN_MAX_REDIRECTS', 3);

// The GitHub Markdown API rejects payloads above 400 KB.
define('EXTERNAL_MARKDOWN_MAX_SOURCE_BYTES', 400000);

/**
 * Renders the [external_markdown] shortcode.
 *
 * @param array|string $atts Shortcode attributes.
 * @return string HTML markup.
 */
function external_markdown_shortcode($atts = array())
{
  $attributes = shortcode_atts(array(
    'url'   => EXTERNAL_MARKDOWN_EXAMPLE_URL,
    'class' => 'external-markdown',
    'ttl'   => EXTERNAL_MARKDOWN_DEFAULT_CACHE_TTL,
  ), is_array($atts) ? $atts : array(), 'external_markdown');

  $source_url    = trim((string) $attributes['url']);
  $css_classes   = external_markdown_sanitize_class_list($attributes['class']);
  $cache_ttl     = min(absint($attributes['ttl']), EXTERNAL_MARKDOWN_MAX_CACHE_TTL);
  $caching_is_on = $cache_ttl > 0;
  $cache_key     = EXTERNAL_MARKDOWN_CACHE_PREFIX . md5($source_url);

  if ($caching_is_on) {
    $cached = get_transient($cache_key);

    if (is_array($cached) && isset($cached['error'])) {
      return external_markdown_error_output($cached['error']);
    }

    if (is_array($cached) && isset($cached['html'])) {
      return external_markdown_wrap_html($cached['html'], $css_classes);
    }
  }

  $markdown_source = external_markdown_fetch_source($source_url);

  if (is_wp_error($markdown_source)) {
    external_markdown_cache_error($cache_key, $markdown_source, $caching_is_on);
    return external_markdown_error_output($markdown_source);
  }

  $rendered_html = external_markdown_render_markdown($markdown_source);

  if (is_wp_error($rendered_html)) {
    external_markdown_cache_error($cache_key, $rendered_html, $caching_is_on);
    return external_markdown_error_output($rendered_html);
  }

  $safe_html = external_markdown_sanitize_output($rendered_html);

  if ($caching_is_on) {
    set_transient($cache_key, array('html' => $safe_html), $cache_ttl);
  }

  return external_markdown_wrap_html($safe_html, $css_classes);
}

add_shortcode('external_markdown', 'external_markdown_shortcode');

/**
 * Strips markup that must never reach the page.
 *
 * The GitHub Markdown API already escapes scripts and event handler
 * attributes, so this is defense in depth against a renderer that changes
 * behaviour or a response that never came from GitHub.
 *
 * @param string $html Rendered HTML from the markdown renderer.
 * @return string Sanitized HTML.
 */
function external_markdown_sanitize_output($html)
{
  /**
   * Filters whether the rendered HTML is passed through wp_kses_post().
   *
   * Disabling this means trusting the remote source and the renderer
   * completely, and lets any HTML in the markdown file reach your visitors.
   *
   * @param bool $should_sanitize Defaults to true.
   */
  if (!apply_filters('external_markdown_sanitize_html', true)) {
    return $html;
  }

  return wp_kses_post($html);
}

/**
 * Wraps rendered markup in the container element.
 *
 * @param string $safe_html   Already sanitized HTML.
 * @param string $css_classes Sanitized, space separated class names.
 * @return string HTML markup.
 */
function external_markdown_wrap_html($safe_html, $css_classes)
{
  return '<div class="' . esc_attr($css_classes) . '">' . $safe_html . '</div>';
}

/**
 * Sanitizes a user supplied list of CSS class names.
 *
 * @param string $raw_class Raw class attribute value.
 * @return string Space separated, sanitized class names.
 */
function external_markdown_sanitize_class_list($raw_class)
{
  $class_names = preg_split('/\s+/', trim((string) $raw_class), -1, PREG_SPLIT_NO_EMPTY);
  $class_names = array_filter(array_map('sanitize_html_class', (array) $class_names));

  if (empty($class_names)) {
    return 'external-markdown';
  }

  return implode(' ', $class_names);
}

/**
 * Fetches the raw markdown file, validating every URL in the redirect chain.
 *
 * @param string $source_url URL of the markdown file.
 * @return string|WP_Error Markdown source on success.
 */
function external_markdown_fetch_source($source_url)
{
  $current_url = $source_url;

  for ($hop = 0; $hop <= EXTERNAL_MARKDOWN_MAX_REDIRECTS; $hop++) {
    $validated_source = external_markdown_validate_source_url($current_url);

    if (is_wp_error($validated_source)) {
      return $validated_source;
    }

    $validated_url = $validated_source['url'];
    $response      = external_markdown_get_pinned_url($validated_url, $validated_source['ips']);

    if (is_wp_error($response)) {
      // Pinning failures carry their own message; transport failures do not
      // get to describe themselves, so they cannot be used to probe the network.
      if ('external_markdown_cannot_pin_request' === $response->get_error_code()) {
        return $response;
      }

      return new WP_Error(
        'external_markdown_request_failed',
        __('Could not fetch the external markdown source.', 'external-markdown')
      );
    }

    $status_code = (int) wp_remote_retrieve_response_code($response);

    if (in_array($status_code, array(301, 302, 303, 307, 308), true)) {
      $location = wp_remote_retrieve_header($response, 'location');

      if (!is_string($location) || '' === $location) {
        return new WP_Error(
          'external_markdown_bad_redirect',
          __('The external markdown source returned a redirect without a target.', 'external-markdown')
        );
      }

      $current_url = WP_Http::make_absolute_url($location, $validated_url);
      continue;
    }

    if (200 !== $status_code) {
      return new WP_Error(
        'external_markdown_bad_status',
        sprintf(
          /* translators: %d: HTTP status code returned by the remote server. */
          __('Could not fetch the external markdown source (HTTP %d).', 'external-markdown'),
          $status_code
        )
      );
    }

    $body = (string) wp_remote_retrieve_body($response);

    if ('' === trim($body)) {
      return new WP_Error(
        'external_markdown_empty_source',
        __('The external markdown source is empty.', 'external-markdown')
      );
    }

    if (strlen($body) > EXTERNAL_MARKDOWN_MAX_SOURCE_BYTES) {
      return new WP_Error(
        'external_markdown_source_too_large',
        sprintf(
          /* translators: %s: maximum file size, already formatted. */
          __('The external markdown source is larger than %s.', 'external-markdown'),
          size_format(EXTERNAL_MARKDOWN_MAX_SOURCE_BYTES)
        )
      );
    }

    return $body;
  }

  return new WP_Error(
    'external_markdown_too_many_redirects',
    __('The external markdown source redirected too many times.', 'external-markdown')
  );
}

/**
 * Fetches a URL with the connection pinned to already validated IP addresses.
 *
 * Validating a host name and then handing the URL to an HTTP client leaves a
 * gap: the client resolves the name a second time, and DNS can answer
 * differently (DNS rebinding). Pinning closes that gap by telling cURL which
 * addresses it is allowed to connect to.
 *
 * @param string   $url        Already validated URL.
 * @param string[] $pinned_ips Public IP addresses the host resolved to.
 * @return array|WP_Error Response array on success.
 */
function external_markdown_get_pinned_url($url, $pinned_ips)
{
  $pin = external_markdown_pin_host_to_ips($url, $pinned_ips);

  if (is_wp_error($pin)) {
    return $pin;
  }

  try {
    $response = wp_remote_get($url, array(
      'timeout'             => EXTERNAL_MARKDOWN_REQUEST_TIMEOUT,
      // Redirects are followed manually so each hop gets validated too.
      'redirection'         => 0,
      'reject_unsafe_urls'  => true,
      'limit_response_size' => EXTERNAL_MARKDOWN_MAX_SOURCE_BYTES + 1,
      'headers'             => array('Accept' => 'text/plain, text/markdown, text/*;q=0.8'),
    ));
  } finally {
    if ($pin) {
      remove_action('http_api_curl', $pin['callback']);
    }
  }

  // The callback only runs when WordPress actually chose the cURL transport, so
  // this is what proves the pin took effect rather than assuming it did.
  if ($pin && !$pin['state']->pin_was_applied && external_markdown_pinning_is_required()) {
    return new WP_Error(
      'external_markdown_cannot_pin_request',
      __('This site requires pinned requests, but the request was not made over the cURL transport.', 'external-markdown')
    );
  }

  return $response;
}

/**
 * Reads the filter that decides whether unpinned requests are allowed.
 *
 * @return bool True when a request must be pinned to a validated address.
 */
function external_markdown_pinning_is_required()
{
  /**
   * Filters whether requests must be pinned to a validated IP address.
   *
   * Pinning needs the cURL transport. Return true to refuse the request
   * outright when cURL is unavailable, instead of falling back to a request
   * that a DNS rebinding attack could redirect.
   *
   * @param bool $pinning_is_required Defaults to false.
   */
  return (bool) apply_filters('external_markdown_require_pinned_requests', false);
}

/**
 * Registers a cURL option that restricts a host to a set of IP addresses.
 *
 * @param string   $url        Already validated URL.
 * @param string[] $pinned_ips Public IP addresses the host resolved to.
 * @return array|null|WP_Error The 'callback' to unregister and its 'state', or null when pinning is unavailable.
 */
function external_markdown_pin_host_to_ips($url, $pinned_ips)
{
  if (!extension_loaded('curl') || !function_exists('curl_setopt')) {
    if (external_markdown_pinning_is_required()) {
      return new WP_Error(
        'external_markdown_cannot_pin_request',
        __('This site requires pinned requests, but the cURL transport is unavailable.', 'external-markdown')
      );
    }

    return null;
  }

  $resolve_entry = external_markdown_build_resolve_entry($url, $pinned_ips);
  $pinned_host   = external_markdown_normalize_host($url);

  // Shared with the callback so the caller can tell whether it ran.
  $pin_state = new stdClass();
  $pin_state->pin_was_applied = false;

  $pin_callback = function ($curl_handle, $request_args = array(), $request_url = '') use ($resolve_entry, $pinned_host, $pin_state) {
    // http_api_curl fires for every cURL request, so leave other hosts alone.
    if (is_string($request_url) && '' !== $request_url && external_markdown_normalize_host($request_url) !== $pinned_host) {
      return;
    }

    // Reaching into cURL is the point here: this restricts the addresses
    // WordPress's own request may connect to, which wp_remote_get cannot express.
    // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
    curl_setopt($curl_handle, CURLOPT_RESOLVE, array($resolve_entry));
    $pin_state->pin_was_applied = true;
  };

  add_action('http_api_curl', $pin_callback, 10, 3);

  return array('callback' => $pin_callback, 'state' => $pin_state);
}

/**
 * Extracts a comparable host name from a URL.
 *
 * @param string $url URL to read.
 * @return string Lowercase host name, empty when the URL has none.
 */
function external_markdown_normalize_host($url)
{
  $parsed_url = wp_parse_url($url);

  if (!is_array($parsed_url) || empty($parsed_url['host'])) {
    return '';
  }

  return strtolower(trim($parsed_url['host'], '[].'));
}

/**
 * Builds a CURLOPT_RESOLVE entry in cURL's "host:port:address[,address]" form.
 *
 * @param string   $url        Already validated URL.
 * @param string[] $pinned_ips Public IP addresses the host resolved to.
 * @return string The resolve entry.
 */
function external_markdown_build_resolve_entry($url, $pinned_ips)
{
  $parsed_url = wp_parse_url($url);
  $host       = external_markdown_normalize_host($url);
  $scheme     = strtolower($parsed_url['scheme']);
  $port       = !empty($parsed_url['port']) ? (int) $parsed_url['port'] : ('https' === $scheme ? 443 : 80);

  $pinned_addresses = array();

  foreach ($pinned_ips as $pinned_ip) {
    // cURL expects IPv6 literals in brackets inside a resolve entry.
    $pinned_addresses[] = filter_var($pinned_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
      ? '[' . $pinned_ip . ']'
      : $pinned_ip;
  }

  return $host . ':' . $port . ':' . implode(',', $pinned_addresses);
}

/**
 * Converts markdown to HTML using the GitHub Markdown API.
 *
 * @param string $markdown_source Raw markdown.
 * @return string|WP_Error Rendered HTML on success.
 */
function external_markdown_render_markdown($markdown_source)
{
  $payload = wp_json_encode(array(
    'text' => $markdown_source,
    'mode' => 'markdown',
  ));

  if (false === $payload) {
    return new WP_Error(
      'external_markdown_encode_failed',
      __('The external markdown source could not be encoded for the renderer.', 'external-markdown')
    );
  }

  $headers = array(
    'Content-Type'         => 'application/json',
    'Accept'               => 'application/vnd.github+json',
    'X-GitHub-Api-Version' => '2022-11-28',
  );

  // An optional token raises the GitHub API rate limit from 60 to 5000
  // requests per hour. Define it in wp-config.php, never in the shortcode.
  if (defined('EXTERNAL_MARKDOWN_GITHUB_TOKEN') && is_string(EXTERNAL_MARKDOWN_GITHUB_TOKEN) && '' !== EXTERNAL_MARKDOWN_GITHUB_TOKEN) {
    $headers['Authorization'] = 'Bearer ' . EXTERNAL_MARKDOWN_GITHUB_TOKEN;
  }

  $response = wp_remote_post(EXTERNAL_MARKDOWN_GITHUB_API_URL, array(
    'timeout'            => EXTERNAL_MARKDOWN_REQUEST_TIMEOUT,
    'redirection'        => 0,
    'reject_unsafe_urls' => true,
    'headers'            => $headers,
    'body'               => $payload,
  ));

  if (is_wp_error($response)) {
    return new WP_Error(
      'external_markdown_render_failed',
      __('Could not reach the markdown renderer.', 'external-markdown')
    );
  }

  $status_code = (int) wp_remote_retrieve_response_code($response);

  if (200 !== $status_code) {
    return new WP_Error(
      'external_markdown_render_bad_status',
      sprintf(
        /* translators: %d: HTTP status code returned by the GitHub API. */
        __('Could not convert the markdown file (HTTP %d). The GitHub API rate limit may be exhausted.', 'external-markdown'),
        $status_code
      )
    );
  }

  return (string) wp_remote_retrieve_body($response);
}

/**
 * Rejects URLs that are malformed or point at non-public network addresses.
 *
 * @param string $url URL to check.
 * @return array|WP_Error On success, the URL under 'url' and its resolved public IPs under 'ips'.
 */
function external_markdown_validate_source_url($url)
{
  $url        = trim((string) $url);
  $parsed_url = $url ? wp_parse_url($url) : false;

  if (!is_array($parsed_url) || empty($parsed_url['scheme']) || empty($parsed_url['host'])) {
    return new WP_Error(
      'external_markdown_invalid_url',
      __('The markdown source URL is not a valid absolute URL.', 'external-markdown')
    );
  }

  if (!in_array(strtolower($parsed_url['scheme']), array('http', 'https'), true)) {
    return new WP_Error(
      'external_markdown_invalid_scheme',
      __('The markdown source URL must use http or https.', 'external-markdown')
    );
  }

  // Credentials in the URL are a common way to confuse host parsing.
  if (isset($parsed_url['user']) || isset($parsed_url['pass'])) {
    return new WP_Error(
      'external_markdown_credentials_in_url',
      __('The markdown source URL must not contain credentials.', 'external-markdown')
    );
  }

  // Core applies the same limit, but checking here keeps the rule visible and
  // stops the URL from reaching a service listening on some other port.
  if (!empty($parsed_url['port']) && !in_array((int) $parsed_url['port'], array(80, 443, 8080), true)) {
    return new WP_Error(
      'external_markdown_port_not_allowed',
      __('The markdown source URL must use port 80, 443 or 8080.', 'external-markdown')
    );
  }

  $host = external_markdown_normalize_host($url);

  /**
   * Filters the hosts the plugin is allowed to fetch from.
   *
   * Returning a non-empty array turns this into a strict allow list, which is
   * the recommended configuration on multi-author sites.
   *
   * @param string[] $allowed_hosts Lowercase host names. Empty means any public host.
   */
  $allowed_hosts = (array) apply_filters('external_markdown_allowed_hosts', array());

  if (!empty($allowed_hosts) && !in_array($host, array_map('strtolower', $allowed_hosts), true)) {
    return new WP_Error(
      'external_markdown_host_not_allowed',
      __('This site does not allow fetching markdown from that host.', 'external-markdown')
    );
  }

  // Blocks credentials, odd ports and part of the private IPv4 space.
  if (!wp_http_validate_url($url)) {
    return new WP_Error(
      'external_markdown_unsafe_url',
      __('The markdown source URL was rejected as unsafe.', 'external-markdown')
    );
  }

  $host_ips = external_markdown_resolve_host($host);

  if (empty($host_ips)) {
    return new WP_Error(
      'external_markdown_unresolvable_host',
      __('The markdown source host could not be resolved.', 'external-markdown')
    );
  }

  foreach ($host_ips as $host_ip) {
    if (!external_markdown_ip_is_public($host_ip)) {
      return new WP_Error(
        'external_markdown_private_address',
        __('The markdown source host resolves to a non-public network address.', 'external-markdown')
      );
    }
  }

  return array('url' => $url, 'ips' => array_values($host_ips));
}

/**
 * Resolves a host name to every IP address it points at.
 *
 * @param string $host Host name or IP literal.
 * @return string[] Resolved IP addresses, empty when resolution failed.
 */
function external_markdown_resolve_host($host)
{
  if (filter_var($host, FILTER_VALIDATE_IP)) {
    return array($host);
  }

  $host_ips = array();

  if (function_exists('gethostbynamel')) {
    $ipv4_addresses = gethostbynamel($host);

    if (is_array($ipv4_addresses)) {
      $host_ips = $ipv4_addresses;
    }
  }

  if (function_exists('dns_get_record')) {
    // A host with no AAAA record emits a warning here. That is an ordinary
    // outcome, not a failure, and the empty result is handled below.
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
    $ipv6_records = @dns_get_record($host, DNS_AAAA);

    if (is_array($ipv6_records)) {
      foreach ($ipv6_records as $ipv6_record) {
        if (!empty($ipv6_record['ipv6'])) {
          $host_ips[] = $ipv6_record['ipv6'];
        }
      }
    }
  }

  return array_unique($host_ips);
}

/**
 * Checks whether an IP address is publicly routable.
 *
 * @param string $ip IP address.
 * @return bool True when the address is public.
 */
function external_markdown_ip_is_public($ip)
{
  // Covers loopback, private, link-local (including cloud metadata at
  // 169.254.169.254) and other reserved ranges for IPv4 and IPv6.
  if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
    return false;
  }

  // Carrier grade NAT (100.64.0.0/10) is not covered by the filter flags.
  if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
    $octets = array_map('intval', explode('.', $ip));

    if (100 === $octets[0] && $octets[1] >= 64 && $octets[1] <= 127) {
      return false;
    }
  }

  return true;
}

/**
 * Caches a failure so a broken source does not trigger requests on every view.
 *
 * @param string   $cache_key     Transient key.
 * @param WP_Error $error         The failure to cache.
 * @param bool     $caching_is_on Whether caching is enabled for this shortcode.
 * @return void
 */
function external_markdown_cache_error($cache_key, $error, $caching_is_on)
{
  if (!$caching_is_on) {
    return;
  }

  set_transient($cache_key, array('error' => $error), EXTERNAL_MARKDOWN_ERROR_CACHE_TTL);
}

/**
 * Builds the visitor facing output for a failure.
 *
 * Details are only shown to users who can edit content, so misconfigured or
 * probing shortcodes do not leak information to anonymous visitors.
 *
 * @param WP_Error $error The failure to report.
 * @return string HTML markup.
 */
function external_markdown_error_output($error)
{
  if (!is_wp_error($error) || !current_user_can('edit_posts')) {
    return '<!-- external-markdown: content unavailable -->';
  }

  return '<p class="external-markdown-error"><strong>'
    . esc_html__('External Markdown error:', 'external-markdown')
    . '</strong> ' . esc_html($error->get_error_message()) . '</p>';
}
