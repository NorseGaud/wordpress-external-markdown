<?php

/**
 * Test bootstrap.
 *
 * The plugin is a single file that talks to WordPress through a small set of
 * functions, so the suite stubs those rather than booting WordPress. Every stub
 * is controllable from a test through the em_test_* helpers below, and no test
 * is allowed to touch the network: HTTP responses come from a queue.
 */

define('ABSPATH', __DIR__ . '/');
define('EXTERNAL_MARKDOWN_TESTING', true);

/**
 * Resets all stub state. Called from the base test case's setUp().
 *
 * @return void
 */
function em_test_reset()
{
  $GLOBALS['em_test_filters']    = array();
  $GLOBALS['em_test_transients'] = array();
  $GLOBALS['em_test_actions']    = array();
  $GLOBALS['em_test_http_queue'] = array();
  $GLOBALS['em_test_http_log']   = array();
  $GLOBALS['em_test_capability'] = false;
}

em_test_reset();

/**
 * Pins the return value of a filter for the duration of a test.
 *
 * @param string $hook  Filter name.
 * @param mixed  $value Value the filter should return.
 * @return void
 */
function em_test_set_filter($hook, $value)
{
  $GLOBALS['em_test_filters'][$hook] = $value;
}

/**
 * Adds a fake HTTP response to the queue, consumed in order.
 *
 * @param int    $status_code HTTP status to return.
 * @param string $body        Response body.
 * @param array  $headers     Lowercase response headers.
 * @return void
 */
function em_test_queue_response($status_code, $body = '', $headers = array())
{
  $GLOBALS['em_test_http_queue'][] = array(
    'code'    => $status_code,
    'body'    => $body,
    'headers' => $headers,
  );
}

/**
 * Adds a transport level failure to the queue.
 *
 * @return void
 */
function em_test_queue_failure()
{
  $GLOBALS['em_test_http_queue'][] = new WP_Error('http_request_failed', 'stubbed transport failure');
}

/**
 * Returns the URLs requested so far, in order.
 *
 * @return string[]
 */
function em_test_requested_urls()
{
  return array_column($GLOBALS['em_test_http_log'], 'url');
}

/**
 * Grants or revokes the capability that gates detailed error output.
 *
 * @param bool $can Whether the current user can edit posts.
 * @return void
 */
function em_test_set_capability($can)
{
  $GLOBALS['em_test_capability'] = (bool) $can;
}

/**
 * Fires the registered http_api_curl callbacks the way WordPress would.
 *
 * @param mixed  $curl_handle Stand-in for the cURL handle.
 * @param string $url         URL being requested.
 * @return void
 */
function em_test_fire_curl_action($curl_handle, $url)
{
  foreach ($GLOBALS['em_test_actions']['http_api_curl'] as $callback) {
    $callback($curl_handle, array(), $url);
  }
}

/**
 * Pops the next queued HTTP response.
 *
 * @param string $url    Requested URL.
 * @param string $method HTTP method.
 * @return array|WP_Error
 */
function em_test_next_http_response($url, $method)
{
  $GLOBALS['em_test_http_log'][] = array('method' => $method, 'url' => $url);

  if (empty($GLOBALS['em_test_http_queue'])) {
    throw new RuntimeException("Unexpected {$method} request to {$url}: the response queue is empty.");
  }

  return array_shift($GLOBALS['em_test_http_queue']);
}

// -----------------------------------------------------------------------------
// WordPress stubs
// -----------------------------------------------------------------------------

class WP_Error
{
  private $code;
  private $message;

  public function __construct($code = '', $message = '')
  {
    $this->code    = $code;
    $this->message = $message;
  }

  public function get_error_code()
  {
    return $this->code;
  }

  public function get_error_message()
  {
    return $this->message;
  }
}

class WP_Http
{
  public static function make_absolute_url($maybe_relative_url, $base_url)
  {
    // Core hands back anything that already carries a scheme, whatever it is.
    $parsed_relative = parse_url($maybe_relative_url);

    if (!empty($parsed_relative['scheme'])) {
      return $maybe_relative_url;
    }

    $parsed_base = parse_url($base_url);
    $authority   = $parsed_base['scheme'] . '://' . $parsed_base['host'];

    if (!empty($parsed_base['port'])) {
      $authority .= ':' . $parsed_base['port'];
    }

    return $authority . '/' . ltrim($maybe_relative_url, '/');
  }
}

function is_wp_error($thing)
{
  return $thing instanceof WP_Error;
}

function apply_filters($hook, $value)
{
  if (array_key_exists($hook, $GLOBALS['em_test_filters'])) {
    return $GLOBALS['em_test_filters'][$hook];
  }

  return $value;
}

function add_action($hook, $callback, $priority = 10, $accepted_args = 1)
{
  $GLOBALS['em_test_actions'][$hook][] = $callback;

  return true;
}

function remove_action($hook, $callback, $priority = 10)
{
  if (empty($GLOBALS['em_test_actions'][$hook])) {
    return false;
  }

  foreach ($GLOBALS['em_test_actions'][$hook] as $index => $registered) {
    if ($registered === $callback) {
      unset($GLOBALS['em_test_actions'][$hook][$index]);

      return true;
    }
  }

  return false;
}

function add_shortcode($tag, $callback)
{
  return true;
}

function shortcode_atts($defaults, $atts, $shortcode = '')
{
  return array_merge($defaults, is_array($atts) ? $atts : array());
}

function get_transient($key)
{
  return array_key_exists($key, $GLOBALS['em_test_transients'])
    ? $GLOBALS['em_test_transients'][$key]
    : false;
}

function set_transient($key, $value, $expiration = 0)
{
  $GLOBALS['em_test_transients'][$key] = $value;

  return true;
}

function current_user_can($capability)
{
  return $GLOBALS['em_test_capability'];
}

function wp_parse_url($url, $component = -1)
{
  return parse_url($url);
}

function wp_json_encode($data)
{
  return json_encode($data);
}

function absint($value)
{
  return abs((int) $value);
}

function size_format($bytes, $decimals = 0)
{
  return number_format($bytes / 1024, $decimals) . ' KB';
}

function esc_attr($text)
{
  return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_html($text)
{
  return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_html__($text, $domain = 'default')
{
  return esc_html($text);
}

function __($text, $domain = 'default')
{
  return $text;
}

/**
 * Mirrors core: strips everything that is not valid in a class name.
 *
 * @param string $class Raw class name.
 * @return string
 */
function sanitize_html_class($class, $fallback = '')
{
  $sanitized = preg_replace('/%[a-fA-F0-9][a-fA-F0-9]/', '', $class);
  $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', $sanitized);

  return ('' === $sanitized && '' !== $fallback) ? $fallback : $sanitized;
}

/**
 * Stand-in for core's kses. Tags the output so tests can assert it ran, and
 * drops script elements so the "sanitizing happened" claim is not vacuous.
 *
 * @param string $html Untrusted HTML.
 * @return string
 */
function wp_kses_post($html)
{
  $stripped = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html);

  return '<!--kses-->' . $stripped;
}

/**
 * Pass-through stand-in for core's URL validator.
 *
 * The plugin does its own scheme, credential, port and address checks, so the
 * tests exercise those rather than a reimplementation of core behaviour.
 *
 * @param string $url URL to validate.
 * @return string
 */
function wp_http_validate_url($url)
{
  return $url;
}

function wp_remote_get($url, $args = array())
{
  return em_test_next_http_response($url, 'GET');
}

function wp_remote_post($url, $args = array())
{
  return em_test_next_http_response($url, 'POST');
}

function wp_remote_retrieve_body($response)
{
  return is_array($response) ? $response['body'] : '';
}

function wp_remote_retrieve_response_code($response)
{
  return is_array($response) ? $response['code'] : 0;
}

function wp_remote_retrieve_header($response, $header)
{
  if (!is_array($response)) {
    return '';
  }

  $header = strtolower($header);

  return array_key_exists($header, $response['headers']) ? $response['headers'][$header] : '';
}

require dirname(__DIR__) . '/external-markdown.php';
require __DIR__ . '/TestCase.php';
