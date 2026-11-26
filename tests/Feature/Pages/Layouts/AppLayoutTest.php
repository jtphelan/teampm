<?php

namespace Tests\Feature\Pages\Layouts;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class AppLayoutTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_admins_see_every_navigation_item_and_the_timer(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee([
                route('projects.index'),
                route('my-work'),
                route('time.index'),
                route('reports.time'),
                route('admin.companies.index'),
                route('admin.people.index'),
                route('admin.tags.index'),
            ])
            ->assertSee('data-test="timer-indicator"', false)
            ->assertSee('data-test="notifications-bell"', false);
    }

    public function test_subcontractors_see_time_but_not_reports_or_admin_items(): void
    {
        $this->actingAs($this->userOfType(UserType::Subcontractor))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee([route('projects.index'), route('my-work'), route('time.index')])
            ->assertDontSee(route('reports.time'))
            ->assertDontSee(route('admin.companies.index'))
            ->assertDontSee(route('admin.people.index'))
            ->assertDontSee(route('admin.tags.index'))
            ->assertSee('data-test="timer-indicator"', false);
    }

    public function test_clients_see_neither_time_reports_nor_admin_items(): void
    {
        $this->actingAs($this->userOfType(UserType::Client))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee([route('projects.index'), route('my-work')])
            ->assertDontSee(route('time.index'))
            ->assertDontSee(route('reports.time'))
            ->assertDontSee(route('admin.companies.index'))
            ->assertDontSee(route('admin.people.index'))
            ->assertDontSee(route('admin.tags.index'))
            ->assertDontSee('data-test="timer-indicator"', false)
            ->assertSee('data-test="notifications-bell"', false);
    }

    public function test_the_layout_is_branded_without_starter_kit_links(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('dashboard'))
            ->assertSee('TeamPM')
            ->assertDontSee('livewire-starter-kit')
            ->assertDontSee('docs/starter-kits');
    }
}
