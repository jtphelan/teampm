<?php

namespace Tests\Feature\Admin;

use App\Models\Company;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CompaniesPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_companies_with_their_client_and_project_counts(): void
    {
        $company = Company::factory()->create(['name' => 'Acme Corp']);
        User::factory()->client($company)->count(3)->create();
        Project::factory()->for($company)->count(2)->create();
        Company::factory()->archived()->create(['name' => 'Old Client Ltd']);

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.companies')
            ->assertSeeInOrder(['Acme Corp', '3', '2', __('Active'), 'Old Client Ltd', '0', '0', __('Archived')]);
    }

    public function test_search_narrows_the_list_by_name(): void
    {
        Company::factory()->create(['name' => 'Acme Corp']);
        Company::factory()->create(['name' => 'Globex']);

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.companies')
            ->set('search', 'glob')
            ->assertSee('Globex')
            ->assertDontSee('Acme Corp');
    }

    public function test_search_treats_like_wildcards_as_text(): void
    {
        Company::factory()->create(['name' => 'Acme Corp']);
        Company::factory()->create(['name' => '100% Design']);

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.companies')
            ->set('search', '%')
            ->assertSee('100% Design')
            ->assertDontSee('Acme Corp');
    }

    public function test_admin_creates_a_company_from_the_modal(): void
    {
        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.companies')
            ->call('create')
            ->set('name', 'Initech')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('companies', ['name' => 'Initech']);
    }

    public function test_a_blank_name_shows_a_validation_error(): void
    {
        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.companies')
            ->call('create')
            ->call('save')
            ->assertHasErrors(['name' => 'required']);

        $this->assertDatabaseCount('companies', 0);
    }

    public function test_admin_renames_a_company_from_the_modal(): void
    {
        $company = Company::factory()->create(['name' => 'Acme Corp']);

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.companies')
            ->call('edit', $company->id)
            ->assertSet('name', 'Acme Corp')
            ->set('name', 'Acme Inc')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Acme Inc', $company->fresh()?->name);
    }

    public function test_admin_archives_and_restores_a_company(): void
    {
        $company = Company::factory()->create();

        $page = Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.companies')
            ->call('archive', $company->id);

        $this->assertTrue($company->fresh()?->isArchived());

        $page->call('unarchive', $company->id);

        $this->assertFalse($company->fresh()?->isArchived());
    }
}
