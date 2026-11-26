<?php

namespace Tests\Feature\Layout;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class AppShellTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_pages_leave_the_color_scheme_to_the_appearance_setting(): void
    {
        $appPage = $this->actingAs(User::factory()->admin()->create())->get(route('projects.index'));
        $this->assertHtmlElementIsNotDark((string) $appPage->assertOk()->getContent());

        auth()->logout();

        $authPage = $this->get(route('login'));
        $this->assertHtmlElementIsNotDark((string) $authPage->assertOk()->getContent());
    }

    public function test_the_appearance_page_switches_the_flux_appearance(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('appearance.edit'))
            ->assertOk()
            ->assertSee('x-model="$flux.appearance"', false)
            ->assertSeeInOrder(['value="light"', 'value="dark"', 'value="system"'], false);
    }

    public function test_the_top_bar_is_the_only_header_and_carries_the_toggle_search_timer_and_bell(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        Timer::factory()->for($subcontractor)->for(Task::factory()->for(TaskList::factory()->for($project)))->create();

        $this->actingAs($subcontractor)
            ->get(route('projects.index'))
            ->assertOk()
            ->assertDontSee('data-flux-header', false)
            ->assertSeeInOrder([
                'data-test="sidebar-menu-button"',
                'data-test="top-bar"',
                'data-test="sidebar-toggle"',
                'data-test="search-button"',
                'data-test="search-field"',
                'data-test="timer-indicator"',
                'data-test="notifications-bell"',
                'data-test="search-palette"',
            ], false);
    }

    public function test_guest_pages_have_no_search_palette(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertDontSee('data-test="search-palette"', false);
    }

    private function assertHtmlElementIsNotDark(string $html): void
    {
        $this->assertMatchesRegularExpression('/<html\b[^>]*>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<html\b[^>]*\bclass="[^"]*\bdark\b/', $html);
        $this->assertStringContainsString('window.Flux.applyAppearance', $html);
    }
}
