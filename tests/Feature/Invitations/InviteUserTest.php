<?php

namespace Tests\Feature\Invitations;

use App\Actions\Admin\Invitations\InviteUser;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Invitations\Concerns\InteractsWithInvitations;
use Tests\TestCase;

class InviteUserTest extends TestCase
{
    use InteractsWithInvitations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake([InvitationNotification::class]);
    }

    public function test_invites_a_client_to_their_companys_projects_with_a_hashed_seven_day_token(): void
    {
        $this->freezeSecond();
        $admin = User::factory()->admin()->create();
        $project = Project::factory()->create();

        $invitation = app(InviteUser::class)->handle($admin, ' Casey@Example.com ', UserType::Client, $project->company, [(string) $project->id]);

        $token = $this->invitationTokenSentTo('casey@example.com');
        $this->assertGreaterThanOrEqual(40, strlen($token));
        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'email' => 'casey@example.com',
            'type' => UserType::Client->value,
            'company_id' => $project->company_id,
            'token_hash' => hash('sha256', $token),
            'invited_by_id' => $admin->id,
            'expires_at' => now()->addDays(7),
            'accepted_at' => null,
        ]);
        $this->assertSame([$project->id], $invitation->fresh()?->project_ids);
    }

    public function test_a_client_invite_requires_a_company(): void
    {
        $errors = $this->validationErrors('casey@example.com', UserType::Client, null, []);

        $this->assertSame([__('Choose the client’s company.')], $errors['company'] ?? null);
        $this->assertNothingInvited();
    }

    public function test_rejects_a_project_of_another_company_for_a_client(): void
    {
        $company = Company::factory()->create();
        $otherCompanysProject = Project::factory()->create();

        $errors = $this->validationErrors('casey@example.com', UserType::Client, $company, [$otherCompanysProject->id]);

        $this->assertSame([__('A client can only join projects of their own company.')], $errors['projects'] ?? null);
        $this->assertNothingInvited();
    }

    public function test_rejects_an_archived_company(): void
    {
        $errors = $this->validationErrors('casey@example.com', UserType::Client, Company::factory()->archived()->create(), []);

        $this->assertArrayHasKey('company', $errors);
        $this->assertNothingInvited();
    }

    public function test_rejects_an_archived_project(): void
    {
        $errors = $this->validationErrors('sam@example.com', UserType::Subcontractor, null, [Project::factory()->archived()->create()->id]);

        $this->assertSame([__('Choose active projects.')], $errors['projects'] ?? null);
    }

    public function test_rejects_a_project_that_does_not_exist(): void
    {
        $errors = $this->validationErrors('sam@example.com', UserType::Subcontractor, null, [999]);

        $this->assertSame([__('Choose existing projects.')], $errors['projects'] ?? null);
    }

    public function test_rejects_an_email_that_already_has_an_account_whatever_its_case(): void
    {
        User::factory()->subcontractor()->create(['email' => 'sam@example.com']);

        $errors = $this->validationErrors('SAM@example.com', UserType::Subcontractor, null, []);

        $this->assertSame([__('Someone with this email address already has an account.')], $errors['email'] ?? null);
        $this->assertNothingInvited();
    }

    public function test_a_subcontractor_invite_carries_its_optional_company_and_projects_of_any_company(): void
    {
        $firm = Company::factory()->create();
        $project = Project::factory()->create();

        $invitation = app(InviteUser::class)->handle(User::factory()->admin()->create(), 'sam@example.com', UserType::Subcontractor, $firm, [$project->id]);

        $this->assertSame($firm->id, $invitation->company_id);
        $this->assertSame([$project->id], $invitation->project_ids);
    }

    public function test_a_subcontractor_invite_needs_no_company(): void
    {
        $invitation = app(InviteUser::class)->handle(User::factory()->admin()->create(), 'sam@example.com', UserType::Subcontractor, null, []);

        $this->assertNull($invitation->company_id);
    }

    public function test_rejects_an_archived_company_for_a_subcontractor(): void
    {
        $errors = $this->validationErrors('sam@example.com', UserType::Subcontractor, Company::factory()->archived()->create(), []);

        $this->assertSame(['An archived company can’t take on new subcontractors.'], $errors['company'] ?? null);
        $this->assertNothingInvited();
    }

    public function test_an_admin_invite_carries_no_company_or_projects(): void
    {
        $project = Project::factory()->create();

        $invitation = app(InviteUser::class)->handle(User::factory()->admin()->create(), 'avery@example.com', UserType::Admin, $project->company, [$project->id]);

        $this->assertNull($invitation->company_id);
        $this->assertSame([], $invitation->project_ids);
    }

    public function test_inviting_an_address_again_replaces_its_pending_invitation(): void
    {
        $admin = User::factory()->admin()->create();
        $first = app(InviteUser::class)->handle($admin, 'sam@example.com', UserType::Subcontractor, null, []);

        $second = app(InviteUser::class)->handle($admin, 'sam@example.com', UserType::Subcontractor, null, []);

        $this->assertModelMissing($first);
        $this->assertModelExists($second);
    }

    /**
     * @param  array<int, int|string>  $projectIds
     * @return array<string, array<int, string>>
     */
    private function validationErrors(string $email, UserType $type, ?Company $company, array $projectIds): array
    {
        try {
            app(InviteUser::class)->handle(User::factory()->admin()->create(), $email, $type, $company, $projectIds);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        $this->fail('Expected a validation error.');
    }

    private function assertNothingInvited(): void
    {
        $this->assertSame(0, Invitation::query()->count());
        Notification::assertNothingSent();
    }
}
