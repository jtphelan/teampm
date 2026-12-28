<?php

namespace Tests\Feature\Submissions;

use App\Actions\Submissions\AddSubmissionDomain;
use App\Actions\Submissions\GenerateSubmissionApiKey;
use App\Actions\Submissions\UpdateSubmissionSettings;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class SubmissionSettingsTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    private function settings(Project $project, ?User $admin = null): Testable
    {
        return Livewire::actingAs($admin ?? User::factory()->admin()->create())
            ->test('projects.submission-settings', ['project' => $project]);
    }

    public function test_admin_turns_on_public_requests_with_a_new_requests_list(): void
    {
        $project = Project::factory()->create(['name' => 'Website Redesign']);

        $this->settings($project)
            ->assertSet('slug', 'website-redesign')
            ->assertSet('acceptsSubmissions', false)
            ->call('createIntakeList')
            ->set('acceptsSubmissions', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee(route('submissions.create', 'website-redesign'));

        $project->refresh();
        $this->assertTrue($project->acceptsSubmissions());
        $this->assertSame('website-redesign', $project->submission_slug);
        $this->assertSame('Requests', $project->intakeList?->name);
    }

    public function test_turning_on_without_an_intake_list_is_refused(): void
    {
        $project = Project::factory()->create();

        $this->settings($project)
            ->set('acceptsSubmissions', true)
            ->call('save')
            ->assertHasErrors(['accepts_submissions']);

        $this->assertFalse($project->fresh()?->accepts_submissions);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidSlugs(): array
    {
        return [
            'uppercase is lowered, but spaces are refused' => ['Acme Site'],
            'too short' => ['ab'],
            'double hyphen' => ['acme--site'],
            'reserved' => ['confirm'],
            'taken by another project' => ['taken'],
        ];
    }

    #[DataProvider('invalidSlugs')]
    public function test_invalid_slugs_are_refused(string $slug): void
    {
        Project::factory()->create(['submission_slug' => 'taken']);
        $project = Project::factory()->create();

        $this->expectException(ValidationException::class);

        app(UpdateSubmissionSettings::class)->handle($project, ['submission_slug' => $slug], User::factory()->admin()->create());
    }

    public function test_the_intake_list_must_belong_to_the_project_and_be_visible_to_clients(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();
        $hidden = TaskList::factory()->for($project)->hiddenFromClients()->create();
        $elsewhere = TaskList::factory()->create();

        foreach ([$hidden, $elsewhere] as $list) {
            try {
                app(UpdateSubmissionSettings::class)->handle($project, ['intake_task_list_id' => $list->id], $admin);
                $this->fail('The list should have been refused.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('intake_task_list_id', $exception->errors());
            }
        }
    }

    public function test_domains_are_normalized_and_public_email_providers_are_refused(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();

        $this->settings($project, $admin)
            ->set('newDomain', ' @ExampleCompany.com ')
            ->call('addDomain')
            ->assertHasNoErrors()
            ->set('newDomain', 'examplecompany.com')
            ->call('addDomain')
            ->set('newDomain', 'gmail.com')
            ->call('addDomain')
            ->assertHasErrors(['domain'])
            ->set('newDomain', 'not a domain')
            ->call('addDomain')
            ->assertHasErrors(['domain']);

        $this->assertSame(['examplecompany.com'], $project->fresh()?->submissionDomains());

        $this->settings($project, $admin)
            ->call('removeDomain', 'examplecompany.com');

        $this->assertSame([], $project->fresh()?->submissionDomains());
    }

    public function test_the_api_key_is_shown_once_and_only_its_hash_is_stored(): void
    {
        $project = Project::factory()->create();

        $component = $this->settings($project)->call('generateApiKey');

        $key = $component->get('newApiKey');
        $this->assertIsString($key);
        $this->assertStringStartsWith(GenerateSubmissionApiKey::PREFIX, $key);

        $project->refresh();
        $this->assertSame(hash('sha256', $key), $project->submission_api_key_hash);
        $this->assertSame(substr($key, -4), $project->submission_api_key_hint);
        $this->assertArrayNotHasKey('submission_api_key_hash', $project->toArray());

        $component->call('forgetApiKey')->assertSet('newApiKey', null)->assertDontSee($key);
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function nonAdmins(): array
    {
        return [
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('nonAdmins')]
    public function test_clients_and_subcontractors_cannot_change_submission_settings(UserType $type): void
    {
        $project = Project::factory()->create();
        $member = $this->userOfType($type, $project);

        $this->expectException(AuthorizationException::class);

        app(AddSubmissionDomain::class)->handle($project, 'examplecompany.com', $member);
    }

    #[DataProvider('nonAdmins')]
    public function test_clients_and_subcontractors_never_see_the_settings_or_the_api_key(UserType $type): void
    {
        $project = Project::factory()->acceptingSubmissions()->create();
        app(GenerateSubmissionApiKey::class)->handle($project, User::factory()->admin()->create());
        $member = $this->userOfType($type, $project);

        $this->actingAs($member)->get(route('projects.settings', $project))->assertForbidden();
        $this->actingAs($member)->get(route('projects.show', $project))
            ->assertOk()
            ->assertDontSee('/submit/', false)
            ->assertDontSee(GenerateSubmissionApiKey::PREFIX, false);
    }
}
