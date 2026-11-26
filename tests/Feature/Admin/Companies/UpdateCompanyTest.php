<?php

namespace Tests\Feature\Admin\Companies;

use App\Actions\Admin\Companies\UpdateCompany;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class UpdateCompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_renames_a_company(): void
    {
        $company = Company::factory()->create(['name' => 'Old name']);

        app(UpdateCompany::class)->handle(User::factory()->admin()->create(), $company, ['name' => 'New name']);

        $this->assertSame('New name', $company->fresh()?->name);
    }

    public function test_rejects_a_name_longer_than_255_characters(): void
    {
        $company = Company::factory()->create(['name' => 'Old name']);

        try {
            app(UpdateCompany::class)->handle(User::factory()->admin()->create(), $company, ['name' => str_repeat('a', 256)]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
        }

        $this->assertSame('Old name', $company->fresh()?->name);
    }
}
