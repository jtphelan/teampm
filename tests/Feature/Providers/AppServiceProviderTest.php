<?php

namespace Tests\Feature\Providers;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppServiceProviderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function literalSearches(): array
    {
        return [
            'a percent sign' => ['50%', ['Save 50% Ltd']],
            'a lone percent sign' => ['%', ['Save 50% Ltd']],
            'an underscore' => ['a_b', ['Dash a_b Co']],
            'a backslash' => ['c\\d', ['Slash c\\d Inc']],
            'plain text, case-insensitively' => ['save', ['Save 50% Ltd', 'Save 500 Ltd']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('literalSearches')]
    public function test_where_contains_matches_wildcards_and_backslashes_literally(string $search, array $expected): void
    {
        foreach (['Save 50% Ltd', 'Save 500 Ltd', 'Dash a_b Co', 'Dash axb Co', 'Slash c\\d Inc', 'Slash cd Inc'] as $name) {
            Company::factory()->create(['name' => $name]);
        }

        $names = Company::query()->whereContains('name', $search)->orderBy('name')->pluck('name')->all();

        $this->assertSame($expected, $names);
    }

    public function test_or_where_contains_adds_an_alternative(): void
    {
        Company::factory()->create(['name' => 'Acme']);
        Company::factory()->create(['name' => 'Globex']);
        Company::factory()->create(['name' => 'Initech']);

        $names = Company::query()
            ->where(fn ($query) => $query->whereContains('name', 'acme')->orWhereContains('name', 'glob'))
            ->orderBy('name')
            ->pluck('name')
            ->all();

        $this->assertSame(['Acme', 'Globex'], $names);
    }
}
