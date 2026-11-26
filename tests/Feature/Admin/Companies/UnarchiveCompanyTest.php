<?php

namespace Tests\Feature\Admin\Companies;

use App\Actions\Admin\Companies\UnarchiveCompany;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnarchiveCompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_restores_an_archived_company(): void
    {
        $company = Company::factory()->archived()->create();

        app(UnarchiveCompany::class)->handle(User::factory()->admin()->create(), $company);

        $this->assertDatabaseHas('companies', ['id' => $company->id, 'archived_at' => null]);
    }
}
