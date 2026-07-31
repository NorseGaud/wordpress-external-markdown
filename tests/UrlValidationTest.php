<?php

/**
 * Covers the checks that decide whether a markdown source URL may be fetched.
 *
 * Every host used here resolves the same way everywhere, or not at all, so the
 * suite never depends on a particular network. IP literals skip DNS entirely,
 * localhost always maps to the loopback interface, and RFC 2606 guarantees that
 * names under .invalid never resolve.
 */
class UrlValidationTest extends TestCase
{
  /**
   * @dataProvider blockedUrlProvider
   */
  public function testRejectsUnsafeUrl($url, $expected_code, $description)
  {
    $this->assertErrorCode(
      $expected_code,
      external_markdown_validate_source_url($url),
      $description
    );
  }

  public function blockedUrlProvider()
  {
    return array(
      'cloud metadata endpoint'   => array('http://169.254.169.254/latest/meta-data/', 'external_markdown_private_address', 'link-local'),
      'loopback literal'          => array('http://127.0.0.1/wp-admin/', 'external_markdown_private_address', 'loopback'),
      'loopback by name'          => array('http://localhost/', 'external_markdown_private_address', 'localhost'),
      'IPv6 loopback'             => array('http://[::1]/', 'external_markdown_private_address', 'IPv6 loopback'),
      'private 10/8'              => array('http://10.0.0.5/readme.md', 'external_markdown_private_address', 'private range'),
      'private 172.16/12'         => array('http://172.16.0.1/readme.md', 'external_markdown_private_address', 'private range'),
      'private 192.168/16'        => array('http://192.168.1.1/readme.md', 'external_markdown_private_address', 'private range'),
      'carrier grade NAT'         => array('http://100.64.0.1/readme.md', 'external_markdown_private_address', 'CGNAT range'),
      'unspecified address'       => array('http://0.0.0.0/readme.md', 'external_markdown_private_address', 'reserved range'),
      'unresolvable host'         => array('https://nothing-here.invalid/readme.md', 'external_markdown_unresolvable_host', 'fails closed'),
      'file scheme'               => array('file:///etc/passwd', 'external_markdown_invalid_url', 'no host'),
      'gopher scheme'             => array('gopher://example.com/', 'external_markdown_invalid_scheme', 'scheme not allowed'),
      'credentials in url'        => array('http://user:pass@93.184.216.34/', 'external_markdown_credentials_in_url', 'credentials'),
      'ssh port'                  => array('http://93.184.216.34:22/', 'external_markdown_port_not_allowed', 'port not allowed'),
      'relative path'             => array('/etc/passwd', 'external_markdown_invalid_url', 'not absolute'),
      'empty string'              => array('', 'external_markdown_invalid_url', 'empty'),
      'whitespace only'           => array('   ', 'external_markdown_invalid_url', 'empty after trim'),
    );
  }

  /**
   * @dataProvider allowedUrlProvider
   */
  public function testAcceptsPublicUrl($url, array $expected_ips)
  {
    $validated = external_markdown_validate_source_url($url);

    $this->assertIsArray($validated);
    $this->assertSame($url, $validated['url']);
    $this->assertSame($expected_ips, $validated['ips']);
  }

  public function allowedUrlProvider()
  {
    return array(
      'https public literal'      => array('https://93.184.216.34/readme.md', array('93.184.216.34')),
      'http public literal'       => array('http://93.184.216.34/readme.md', array('93.184.216.34')),
      'explicit port 8080'        => array('http://93.184.216.34:8080/readme.md', array('93.184.216.34')),
      'public IPv6 literal'       => array('https://[2606:2800:220:1:248:1893:25c8:1946]/a.md', array('2606:2800:220:1:248:1893:25c8:1946')),
    );
  }

  public function testTrimsSurroundingWhitespace()
  {
    $validated = external_markdown_validate_source_url('  https://93.184.216.34/readme.md  ');

    $this->assertSame('https://93.184.216.34/readme.md', $validated['url']);
  }

  public function testAllowedHostsFilterRejectsEverythingElse()
  {
    em_test_set_filter('external_markdown_allowed_hosts', array('raw.githubusercontent.com'));

    $this->assertErrorCode(
      'external_markdown_host_not_allowed',
      external_markdown_validate_source_url('https://93.184.216.34/readme.md')
    );
  }

  public function testAllowedHostsFilterIsCaseInsensitive()
  {
    em_test_set_filter('external_markdown_allowed_hosts', array('93.184.216.34'));

    $this->assertIsArray(external_markdown_validate_source_url('https://93.184.216.34/readme.md'));
  }

  /**
   * @dataProvider ipProvider
   */
  public function testClassifiesAddress($ip, $is_public)
  {
    $this->assertSame($is_public, external_markdown_ip_is_public($ip));
  }

  public function ipProvider()
  {
    return array(
      'public IPv4'        => array('93.184.216.34', true),
      'public IPv6'        => array('2606:2800:220:1:248:1893:25c8:1946', true),
      'loopback'           => array('127.0.0.1', false),
      'link local'         => array('169.254.169.254', false),
      'private 10/8'       => array('10.1.2.3', false),
      'private 172.16/12'  => array('172.20.0.1', false),
      'private 192.168/16' => array('192.168.0.1', false),
      'CGNAT low'          => array('100.64.0.1', false),
      'CGNAT high'         => array('100.127.255.255', false),
      'just above CGNAT'   => array('100.128.0.1', true),
      'just below CGNAT'   => array('100.63.255.255', true),
      'IPv6 loopback'      => array('::1', false),
      'IPv6 unique local'  => array('fd00::1', false),
      'IPv6 link local'    => array('fe80::1', false),
      'not an address'     => array('not-an-ip', false),
    );
  }
}
