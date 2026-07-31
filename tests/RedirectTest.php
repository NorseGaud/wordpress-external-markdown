<?php

/**
 * Covers the manual redirect loop. Automatic following is switched off so that
 * every hop goes through the same validation as the URL the author typed.
 */
class RedirectTest extends TestCase
{
  public function testFollowsRedirectToAnotherPublicHost()
  {
    em_test_queue_response(302, '', array('location' => 'https://93.184.216.35/moved.md'));
    em_test_queue_response(200, '# Moved');

    $this->assertSame('# Moved', external_markdown_fetch_source('https://93.184.216.34/readme.md'));
    $this->assertSame(
      array('https://93.184.216.34/readme.md', 'https://93.184.216.35/moved.md'),
      em_test_requested_urls()
    );
  }

  public function testResolvesRelativeRedirectTarget()
  {
    em_test_queue_response(301, '', array('location' => '/elsewhere.md'));
    em_test_queue_response(200, '# Elsewhere');

    external_markdown_fetch_source('https://93.184.216.34/readme.md');

    $this->assertSame(
      array('https://93.184.216.34/readme.md', 'https://93.184.216.34/elsewhere.md'),
      em_test_requested_urls()
    );
  }

  /**
   * @dataProvider privateRedirectTargetProvider
   */
  public function testRefusesRedirectIntoPrivateNetwork($location)
  {
    em_test_queue_response(302, '', array('location' => $location));

    $result = external_markdown_fetch_source('https://93.184.216.34/readme.md');

    $this->assertErrorCode('external_markdown_private_address', $result);
    $this->assertCount(1, em_test_requested_urls(), 'The redirect target must never be requested.');
  }

  public function privateRedirectTargetProvider()
  {
    return array(
      'cloud metadata' => array('http://169.254.169.254/latest/meta-data/'),
      'loopback'       => array('http://127.0.0.1/wp-admin/'),
      'private range'  => array('http://10.0.0.5/secrets'),
    );
  }

  public function testRefusesRedirectToNonHttpScheme()
  {
    em_test_queue_response(302, '', array('location' => 'gopher://93.184.216.34/'));

    $this->assertErrorCode(
      'external_markdown_invalid_scheme',
      external_markdown_fetch_source('https://93.184.216.34/readme.md')
    );
  }

  public function testRefusesRedirectWithoutTarget()
  {
    em_test_queue_response(302);

    $this->assertErrorCode(
      'external_markdown_bad_redirect',
      external_markdown_fetch_source('https://93.184.216.34/readme.md')
    );
  }

  public function testStopsAfterTooManyRedirects()
  {
    for ($hop = 0; $hop <= EXTERNAL_MARKDOWN_MAX_REDIRECTS; $hop++) {
      em_test_queue_response(302, '', array('location' => 'https://93.184.216.34/loop.md'));
    }

    $result = external_markdown_fetch_source('https://93.184.216.34/readme.md');

    $this->assertErrorCode('external_markdown_too_many_redirects', $result);
    $this->assertCount(
      EXTERNAL_MARKDOWN_MAX_REDIRECTS + 1,
      em_test_requested_urls(),
      'The loop must stop at the configured hop limit.'
    );
  }

  public function testReportsUnexpectedStatusCode()
  {
    em_test_queue_response(503);

    $result = external_markdown_fetch_source('https://93.184.216.34/readme.md');

    $this->assertErrorCode('external_markdown_bad_status', $result);
    $this->assertStringContainsString('503', $result->get_error_message());
  }
}
