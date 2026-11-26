<?php

namespace Tests\Unit\Enums;

use App\Enums\Side;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ValueError;

class SideTest extends TestCase
{
    /**
     * @return array<string, array{string, Side}>
     */
    public static function codes(): array
    {
        return [
            'client' => ['c', Side::Client],
            'subcontractor' => ['s', Side::Subcontractor],
        ];
    }

    #[DataProvider('codes')]
    public function test_from_code_resolves_each_side(string $code, Side $side): void
    {
        $this->assertSame($side, Side::fromCode($code));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCodes(): array
    {
        return [
            'empty' => [''],
            'uppercase' => ['C'],
            'full value' => ['client'],
            'unknown letter' => ['x'],
        ];
    }

    #[DataProvider('invalidCodes')]
    public function test_from_code_rejects_unknown_codes(string $code): void
    {
        $this->expectException(ValueError::class);

        Side::fromCode($code);
    }
}
