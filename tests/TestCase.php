<?php

use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Base class that resets the WordPress stubs between tests.
 */
abstract class TestCase extends PHPUnitTestCase
{
  protected function setUp(): void
  {
    parent::setUp();
    em_test_reset();
  }

  /**
   * Asserts that a value is a WP_Error carrying a specific code.
   *
   * @param string $expected_code Error code the call should return.
   * @param mixed  $actual        Value returned by the call under test.
   * @return void
   */
  protected function assertErrorCode($expected_code, $actual)
  {
    $this->assertInstanceOf(WP_Error::class, $actual, 'Expected a WP_Error.');
    $this->assertSame($expected_code, $actual->get_error_code());
  }
}
