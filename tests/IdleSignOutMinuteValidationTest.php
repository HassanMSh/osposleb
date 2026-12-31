<?php

namespace Tests;

use App\Models\Employee;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Covers validation of the idle sign-out minute setting without a database.
 *
 * @internal
 */
final class IdleSignOutMinuteValidationTest extends CIUnitTestCase
{
    /**
     * @return array<string, array{mixed, ?int}>
     */
    public static function minuteValueProvider(): array
    {
        return [
            'minimum'       => [1, 1],
            'maximum'       => ['480', 480],
            'normal'        => ['10', 10],
            'below minimum' => [0, null],
            'above maximum' => [481, null],
            'decimal'       => ['1.5', null],
            'non numeric'   => ['ten', null],
            'array'         => [[10], null],
        ];
    }

    #[DataProvider('minuteValueProvider')]
    public function testOnlyWholeMinutesFromOneTo480AreAccepted(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, Employee::validated_idle_sign_out_minutes($value));
    }
}
