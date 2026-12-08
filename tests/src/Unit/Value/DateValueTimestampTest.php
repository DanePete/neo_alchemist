<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_alchemist\Unit\Value;

use Drupal\Tests\UnitTestCase;
use Drupal\neo_alchemist\Plugin\ComponentValue\DateValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * How the date modifier turns field values into timestamps.
 *
 * Datetime and daterange fields store a time as "Y-m-d\TH:i:s" in UTC with
 * no offset. Read in the request's timezone, a 6 PM Chicago class stored as
 * 00:00 UTC came out as midnight. The tests run under a non-UTC default
 * timezone, as a Drupal request does, so that shift would show.
 */
#[Group('neo_alchemist')]
final class DateValueTimestampTest extends UnitTestCase {

  /**
   * The timezone the test process ran in.
   */
  private string $timezone;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->timezone = date_default_timezone_get();
    date_default_timezone_set('America/Chicago');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    date_default_timezone_set($this->timezone);
    parent::tearDown();
  }

  /**
   * Values and the timestamps they must give.
   *
   * @return array<string, array{mixed, int|null}>
   *   The cases.
   */
  public static function values(): array {
    return [
      // Stored datetime: UTC, whatever the request timezone.
      'datetime storage is UTC' => [
        '2027-03-14T00:00:00',
        gmmktime(0, 0, 0, 3, 14, 2027),
      ],
      // An explicit offset is honoured as written.
      'offset is honoured' => [
        '2027-03-14T00:00:00-05:00',
        gmmktime(5, 0, 0, 3, 14, 2027),
      ],
      // Date-only keeps the local midnight, so the day does not move.
      // Providers run before setUp(), so the timezone is named here.
      'date only is local' => [
        '2027-03-14',
        (new \DateTime(
          '2027-03-14 00:00:00',
          new \DateTimeZone('America/Chicago'),
        ))->getTimestamp(),
      ],
      'timestamp int' => [1800000000, 1800000000],
      'timestamp string' => ['1800000000', 1800000000],
      'bool is not a date' => [TRUE, NULL],
      'text is not a date' => ['not a date', NULL],
      'array is not a date' => [['2027-03-14'], NULL],
    ];
  }

  /**
   * Converts each kind of value.
   */
  #[DataProvider('values')]
  public function testToTimestamp(mixed $value, ?int $expected): void {
    $method = new \ReflectionMethod(DateValue::class, 'toTimestamp');
    $this->assertSame($expected, $method->invoke(NULL, $value));
  }

}
