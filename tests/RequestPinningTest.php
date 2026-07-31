<?php

/**
 * Covers pinning a request to the addresses that were validated, which is what
 * stops DNS from answering differently on the second lookup.
 */
class RequestPinningTest extends TestCase
{
  /**
   * @dataProvider resolveEntryProvider
   */
  public function testBuildsResolveEntry($url, array $ips, $expected)
  {
    $this->assertSame($expected, external_markdown_build_resolve_entry($url, $ips));
  }

  public function resolveEntryProvider()
  {
    return array(
      'https implies 443' => array(
        'https://example.test/a.md',
        array('93.184.216.34'),
        'example.test:443:93.184.216.34',
      ),
      'http implies 80' => array(
        'http://example.test/a.md',
        array('93.184.216.34'),
        'example.test:80:93.184.216.34',
      ),
      'explicit port wins' => array(
        'http://example.test:8080/a.md',
        array('93.184.216.34'),
        'example.test:8080:93.184.216.34',
      ),
      'IPv6 gets brackets' => array(
        'https://example.test/a.md',
        array('2606:2800:220:1:248:1893:25c8:1946'),
        'example.test:443:[2606:2800:220:1:248:1893:25c8:1946]',
      ),
      'multiple addresses are comma separated' => array(
        'https://example.test/a.md',
        array('93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'),
        'example.test:443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]',
      ),
      'host case is normalized' => array(
        'https://EXAMPLE.test/a.md',
        array('93.184.216.34'),
        'example.test:443:93.184.216.34',
      ),
    );
  }

  /**
   * curl_setopt() needs a real handle on PHP 8. Nothing is ever executed on it.
   *
   * @return resource|CurlHandle
   */
  private function curlHandle()
  {
    if (!extension_loaded('curl')) {
      $this->markTestSkipped('Pinning requires the cURL extension.');
    }

    return curl_init('https://example.test/a.md');
  }

  public function testPinAppliesToItsOwnHost()
  {
    $pin = external_markdown_pin_host_to_ips('https://example.test/a.md', array('93.184.216.34'));

    em_test_fire_curl_action($this->curlHandle(), 'https://example.test/a.md');

    $this->assertTrue($pin['state']->pin_was_applied);
  }

  public function testPinIgnoresOtherHosts()
  {
    $pin = external_markdown_pin_host_to_ips('https://example.test/a.md', array('93.184.216.34'));

    em_test_fire_curl_action($this->curlHandle(), 'https://unrelated.test/other.md');

    $this->assertFalse(
      $pin['state']->pin_was_applied,
      'A request to another host must not be pinned to this host\'s addresses.'
    );
  }

  public function testPinCallbackIsUnregisteredAfterTheRequest()
  {
    em_test_queue_response(200, '# Heading');
    em_test_queue_response(200, '<h1>Heading</h1>');

    external_markdown_shortcode(array('url' => 'https://93.184.216.34/readme.md'));

    $this->assertEmpty(
      array_filter($GLOBALS['em_test_actions']['http_api_curl']),
      'The http_api_curl callback must not outlive the request it was added for.'
    );
  }

  public function testUnpinnedRequestIsRefusedWhenPinningIsRequired()
  {
    em_test_set_filter('external_markdown_require_pinned_requests', true);
    em_test_queue_response(200, '# Heading');

    // The stubs never invoke the cURL action, which is what a non-cURL
    // transport looks like from the plugin's point of view.
    $result = external_markdown_fetch_source('https://93.184.216.34/readme.md');

    $this->assertErrorCode('external_markdown_cannot_pin_request', $result);
  }

  public function testUnpinnedRequestIsAllowedByDefault()
  {
    em_test_queue_response(200, '# Heading');

    $this->assertSame('# Heading', external_markdown_fetch_source('https://93.184.216.34/readme.md'));
  }

  /**
   * @dataProvider hostProvider
   */
  public function testNormalizesHost($url, $expected)
  {
    $this->assertSame($expected, external_markdown_normalize_host($url));
  }

  public function hostProvider()
  {
    return array(
      'plain host'      => array('https://Example.test/a.md', 'example.test'),
      'trailing dot'    => array('https://example.test./a.md', 'example.test'),
      'bracketed IPv6'  => array('https://[::1]/a.md', '::1'),
      'no host'         => array('/relative/path', ''),
      'empty string'    => array('', ''),
    );
  }
}
