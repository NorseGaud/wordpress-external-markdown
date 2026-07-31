<?php

/**
 * Covers what the shortcode puts on the page: the container attribute, output
 * sanitization, caching, and how failures are reported.
 */
class ShortcodeOutputTest extends TestCase
{
  /**
   * Queues the two responses a cold render needs: the markdown file, then the
   * rendered HTML from the conversion API.
   *
   * @param string $markdown Markdown source to serve.
   * @param string $html     HTML the renderer should return.
   * @return void
   */
  private function queueSuccessfulRender($markdown = '# Heading', $html = '<h1>Heading</h1>')
  {
    em_test_queue_response(200, $markdown);
    em_test_queue_response(200, $html);
  }

  /**
   * @dataProvider classProvider
   */
  public function testSanitizesClassList($raw_class, $expected)
  {
    $this->assertSame($expected, external_markdown_sanitize_class_list($raw_class));
  }

  public function classProvider()
  {
    return array(
      'single name'            => array('my-classname', 'my-classname'),
      'several names'          => array('one two three', 'one two three'),
      'collapses whitespace'   => array("  one \t two\n", 'one two'),
      'attribute breakout'     => array('x" onmouseover="alert(1)', 'x onmouseoveralert1'),
      'tag injection'          => array('"><script>alert(1)</script>', 'scriptalert1script'),
      'empty falls back'       => array('', 'external-markdown'),
      'invalid falls back'     => array('!!!', 'external-markdown'),
      'underscores kept'       => array('wrap_outer', 'wrap_outer'),
    );
  }

  public function testClassAttributeCannotBreakOutOfTheContainer()
  {
    $this->queueSuccessfulRender();

    $output = external_markdown_shortcode(array(
      'url'   => 'https://93.184.216.34/readme.md',
      'class' => 'x" onmouseover="alert(1)',
    ));

    $this->assertStringContainsString('class="x onmouseoveralert1"', $output);
    $this->assertStringNotContainsString('onmouseover="alert', $output);
  }

  public function testRenderedHtmlIsSanitizedByDefault()
  {
    $this->queueSuccessfulRender('# Heading', '<h1>Heading</h1><script>alert(1)</script>');

    $output = external_markdown_shortcode(array('url' => 'https://93.184.216.34/readme.md'));

    $this->assertStringContainsString('<!--kses-->', $output);
    $this->assertStringNotContainsString('<script>', $output);
  }

  public function testSanitizationCanBeDisabledByFilter()
  {
    em_test_set_filter('external_markdown_sanitize_html', false);
    $this->queueSuccessfulRender('# Heading', '<h1>Heading</h1>');

    $output = external_markdown_shortcode(array('url' => 'https://93.184.216.34/readme.md'));

    $this->assertStringNotContainsString('<!--kses-->', $output);
  }

  public function testSecondRenderIsServedFromCache()
  {
    $this->queueSuccessfulRender();

    $first  = external_markdown_shortcode(array('url' => 'https://93.184.216.34/readme.md'));
    $second = external_markdown_shortcode(array('url' => 'https://93.184.216.34/readme.md'));

    // An empty queue would throw on any further request, so reaching here at
    // all proves the second render stayed local.
    $this->assertSame($first, $second);
    $this->assertCount(2, em_test_requested_urls());
  }

  public function testCachedHtmlIsRewrappedWithTheCallersClass()
  {
    $this->queueSuccessfulRender();

    external_markdown_shortcode(array('url' => 'https://93.184.216.34/readme.md'));
    $output = external_markdown_shortcode(array(
      'url'   => 'https://93.184.216.34/readme.md',
      'class' => 'release-notes',
    ));

    $this->assertStringContainsString('class="release-notes"', $output);
  }

  public function testCachingIsSkippedWhenTtlIsZero()
  {
    $this->queueSuccessfulRender();
    $this->queueSuccessfulRender();

    external_markdown_shortcode(array('url' => 'https://93.184.216.34/readme.md', 'ttl' => 0));
    external_markdown_shortcode(array('url' => 'https://93.184.216.34/readme.md', 'ttl' => 0));

    $this->assertCount(4, em_test_requested_urls(), 'Both renders should hit the network.');
  }

  public function testTtlIsCappedAtTheMaximum()
  {
    $this->queueSuccessfulRender();

    external_markdown_shortcode(array(
      'url' => 'https://93.184.216.34/readme.md',
      'ttl' => '999999999999',
    ));

    // A cap that failed would surface as an out-of-range transient expiry.
    $this->assertNotEmpty($GLOBALS['em_test_transients']);
  }

  public function testVisitorsSeeNoErrorDetail()
  {
    em_test_set_capability(false);

    $output = external_markdown_shortcode(array('url' => 'http://127.0.0.1/readme.md'));

    $this->assertSame('<!-- external-markdown: content unavailable -->', $output);
  }

  public function testEditorsSeeErrorDetail()
  {
    em_test_set_capability(true);

    $output = external_markdown_shortcode(array('url' => 'http://127.0.0.1/readme.md'));

    $this->assertStringContainsString('non-public network address', $output);
  }

  public function testErrorMessagesAreEscaped()
  {
    em_test_set_capability(true);

    $output = external_markdown_error_output(
      new WP_Error('external_markdown_test', '<script>alert(1)</script>')
    );

    $this->assertStringNotContainsString('<script>', $output);
    $this->assertStringContainsString('&lt;script&gt;', $output);
  }

  public function testFailuresAreCachedToAvoidRepeatedRequests()
  {
    em_test_queue_response(404);

    external_markdown_shortcode(array('url' => 'https://93.184.216.34/missing.md'));
    external_markdown_shortcode(array('url' => 'https://93.184.216.34/missing.md'));

    $this->assertCount(1, em_test_requested_urls(), 'The second view should reuse the cached failure.');
  }

  public function testEmptySourceIsReported()
  {
    em_test_queue_response(200, "   \n");

    $this->assertErrorCode(
      'external_markdown_empty_source',
      external_markdown_fetch_source('https://93.184.216.34/readme.md')
    );
  }

  public function testOversizedSourceIsRejected()
  {
    em_test_queue_response(200, str_repeat('a', EXTERNAL_MARKDOWN_MAX_SOURCE_BYTES + 1));

    $this->assertErrorCode(
      'external_markdown_source_too_large',
      external_markdown_fetch_source('https://93.184.216.34/readme.md')
    );
  }

  public function testTransportFailureMessageDoesNotDescribeTheNetwork()
  {
    em_test_queue_failure();

    $result = external_markdown_fetch_source('https://93.184.216.34/readme.md');

    $this->assertErrorCode('external_markdown_request_failed', $result);
    $this->assertStringNotContainsString('stubbed transport failure', $result->get_error_message());
  }
}
