<?php

namespace Tests\Feature\Admin\Companies;

use App\Actions\Admin\Companies\CreateCompany;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreateCompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_an_active_company(): void
    {
        $company = app(CreateCompany::class)->handle(User::factory()->admin()->create(), ['name' => 'Acme Corp']);

        $this->assertDatabaseHas('companies', ['id' => $company->id, 'name' => 'Acme Corp', 'archived_at' => null]);
    }

    public function test_rejects_a_blank_name(): void
    {
        try {
            app(CreateCompany::class)->handle(User::factory()->admin()->create(), ['name' => '']);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
        }

        $this->assertDatabaseCount('companies', 0);
    }
}
