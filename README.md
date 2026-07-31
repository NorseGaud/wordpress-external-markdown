# External Markdown for WordPress

[![CI](https://github.com/NorseGaud/wordpress-external-markdown/actions/workflows/ci.yml/badge.svg)](https://github.com/NorseGaud/wordpress-external-markdown/actions/workflows/ci.yml)

A shortcode that fetches a Markdown file over HTTP, converts it to HTML, and places it in your content. Point it at a README in a Git repository and the WordPress page follows that file, so the document has one home instead of a copy that goes stale.

```
[external_markdown url="https://raw.githubusercontent.com/NorseGaud/wordpress-external-markdown/main/README.md"]
```

## Install

1. Copy this repository to `wp-content/plugins/external-markdown/`, so that the plugin file lands at `wp-content/plugins/external-markdown/external-markdown.php`.
2. Activate External Markdown on the Plugins screen.
3. Drop the shortcode into a post or page. The block editor needs a Shortcode block first; the classic editor accepts it directly.

## Shortcode attributes

| Attribute | Default | Purpose |
| --- | --- | --- |
| `url` | this plugin's README | Markdown file to fetch. Use a raw file URL, not a web page URL. |
| `ttl` | `3600` | How many seconds to reuse the rendered result. `0` turns caching off and refetches on every page view. |
| `class` | `external-markdown` | Class names for the wrapping `<div>`, space separated. Anything that isn't a valid class name is dropped. |

Cached for a day, with your own container class:

```
[external_markdown ttl=86400 class="release-notes" url="https://raw.githubusercontent.com/NorseGaud/wordpress-external-markdown/main/README.md"]
```

### Raw URLs matter

A URL like `https://github.com/NorseGaud/wordpress-external-markdown/blob/main/README.md` serves an HTML page, not a Markdown file. Feed that to the plugin and you get GitHub's page markup rendered as if it were a document. Use the raw address instead:

```
https://raw.githubusercontent.com/NorseGaud/wordpress-external-markdown/main/README.md
```

GitHub puts it behind the Raw button. On GitLab, swap `/-/blob/` for `/-/raw/` in the path.

## How a page view is handled

Rendered HTML is cached in a WordPress transient keyed on the source URL, so most page views never leave your server. On a cache miss the plugin validates the URL, fetches the file, sends it to GitHub's Markdown API for conversion, sanitizes the result, stores it, and wraps it in your container. Failures are cached for five minutes so a dead URL doesn't cost two outbound requests on every single view.

## GitHub API rate limits

Conversion runs through GitHub's public Markdown API, which permits 60 requests per hour per IP address without authentication. Caching keeps ordinary use far below that. A page holding a dozen shortcodes with `ttl=0` will not. Raising the ceiling to 5,000 per hour takes a token in `wp-config.php`:

```php
define('EXTERNAL_MARKDOWN_GITHUB_TOKEN', 'ghp_your_token_here');
```

The endpoint only formats text, so a token with no scopes at all is enough.

## Security

Anyone who can save a shortcode can make your server issue an HTTP request, which is the interesting attack surface here. Where that request may go is constrained:

* Only `http` and `https`, no credentials in the URL, ports limited to 80, 443 and 8080.
* The host is resolved up front, and every address it answers with has to be publicly routable. Loopback, private, link-local, reserved and carrier-grade-NAT ranges are all refused, which covers cloud metadata endpoints such as `169.254.169.254`. A host that won't resolve is refused too.
* The connection is then pinned to those verified addresses, so a host that answers DNS differently on the second lookup cannot swing the request onto your internal network. Pinning rides on cURL, which is how WordPress makes requests on virtually every host.
* Up to three redirects are followed by hand, and each hop goes through the same validation and pinning as the original URL.
* Responses are capped at 400 KB and time out after 10 seconds.
* Converted HTML passes through `wp_kses_post()` before it reaches a visitor.
* Error text is visible only to signed-in users who can edit posts. Everyone else gets an inert HTML comment.

If authors on your site aren't fully trusted, narrow the plugin to hosts you control and refuse any request that can't be pinned:

```php
add_filter('external_markdown_allowed_hosts', function () {
  return ['raw.githubusercontent.com'];
});

add_filter('external_markdown_require_pinned_requests', '__return_true');
```

## Hooks

### `external_markdown_allowed_hosts`

Return an array of host names to turn URL handling into a strict allow list. Empty by default, which permits any public host.

### `external_markdown_require_pinned_requests`

Return `true` to refuse a request outright when cURL is missing and the connection therefore cannot be pinned. Defaults to `false`, which lets the fetch proceed unpinned so the plugin still works on unusual hosts.

### `external_markdown_sanitize_html`

Return `false` to skip `wp_kses_post()`. Only worth doing if you trust the source completely, because any HTML in the file then reaches your visitors verbatim.

## Package for WordPress

Build an installable zip (plugin file + LICENSE only; no tests or tooling):

```bash
./package.sh
```

Upload the file it prints, e.g. `dist/external-markdown-0.1.0.zip`, under Plugins → Add New → Upload Plugin.

## Development

Only Composer and PHP 7.4 or newer are needed. There is no WordPress install involved: the test suite stubs the handful of WordPress functions the plugin calls, so it runs in well under a second and never touches the network.

```bash
composer install
git config core.hooksPath .githooks
```

| Command | What it runs |
| --- | --- |
| `composer lint` | PHPCS against `phpcs.xml.dist` |
| `composer lint:fix` | PHPCBF for whatever PHPCS can correct on its own |
| `composer test` | PHPUnit against `phpunit.xml.dist` |
| `composer syntax` | `php -l` on the plugin file |

Point `core.hooksPath` at `.githooks` once per clone and `.githooks/pre-commit` will run the syntax check, PHPCS and the tests before every commit, which is the same set CI runs.

### Tests

Tests live in `tests/`, with the WordPress stubs and their control helpers in `tests/bootstrap.php`. Two rules keep the suite trustworthy. HTTP responses come from a queue that throws on any unexpected request, so a test that accidentally reaches the network fails loudly rather than passing slowly. Hosts are chosen to resolve identically everywhere: IP literals skip DNS, `localhost` is always the loopback interface, and RFC 2606 reserves `.invalid` so those names never resolve.

CI runs PHPCS on PHP 8.1 and the full suite on 7.4 through 8.4, which is what backs the `Requires PHP` floor in the plugin header.

## License

Distributed under the [MIT License](LICENSE).
