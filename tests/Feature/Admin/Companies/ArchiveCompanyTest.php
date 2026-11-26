<?php

namespace Tests\Feature\Admin\Companies;

use App\Actions\Admin\Companies\ArchiveCompany;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArchiveCompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_archives_a_company(): void
    {
        $this->freezeTime();
        $company = Company::factory()->create();

        app(ArchiveCompany::class)->handle(User::factory()->admin()->create(), $company);

        $this->assertDatabaseHas('companies', ['id' => $company->id, 'archived_at' => now()]);
    }

    public function test_archiving_an_archived_company_keeps_its_original_archive_date(): void
    {
        $this->freezeSecond();
        $archivedAt = now()->subMonth();
        $company = Company::factory()->create(['archived_at' => $archivedAt]);

        app(ArchiveCompany::class)->handle(User::factory()->admin()->create(), $company);

        $this->assertDatabaseHas('companies', ['id' => $company->id, 'archived_at' => $archivedAt]);
    }
}
