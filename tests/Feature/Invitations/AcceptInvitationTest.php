<?php

namespace Tests\Feature\Invitations;

use App\Actions\Admin\Invitations\AcceptInvitation;
use App\Enums\UserType;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Invitations\Concerns\InteractsWithInvitations;
use Tests\TestCase;

class AcceptInvitationTest extends TestCase
{
    use InteractsWithInvitations, RefreshDatabase;

    public function test_accepting_creates_a_verified_client_in_the_invited_company_and_projects(): void
    {
        $this->freezeSecond();
        $project = Project::factory()->create();
        $invitation = $this->invitationWithToken('valid-token', attributes: [
            'email' => 'casey@example.com',
            'company_id' => $project->company_id,
            'project_ids' => [$project->id],
        ]);

        $user = app(AcceptInvitation::class)->handle('valid-token', $this->validInput());

        $this->assertSame('casey@example.com', $user->email);
        $this->assertSame('Casey Client', $user->name);
        $this->assertSame(UserType::Client, $user->type);
        $this->assertSame($project->company_id, $user->company_id);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue(Hash::check('a-secret-password', $user->password));
        $this->assertDatabaseHas('project_user', ['project_id' => $project->id, 'user_id' => $user->id]);
        $this->assertDatabaseHas('invitations', ['id' => $invitation->id, 'accepted_at' => now()]);
    }

    public function test_accepting_creates_a_subcontractor_without_a_company(): void
    {
        $project = Project::factory()->create();
        $this->invitationWithToken('valid-token', Invitation::factory()->subcontractor(), ['project_ids' => [$project->id]]);

        $user = app(AcceptInvitation::class)->handle('valid-token', $this->validInput());

        $this->assertSame(UserType::Subcontractor, $user->type);
        $this->assertNull($user->company_id);
        $this->assertDatabaseHas('project_user', ['project_id' => $project->id, 'user_id' => $user->id]);
    }

    public function test_skips_projects_that_moved_to_another_company_since_the_invite(): void
    {
        $invitation = $this->invitationWithToken('valid-token');
        $movedProject = Project::factory()->create();
        $invitation->forceFill(['project_ids' => [$movedProject->id]])->save();

        $user = app(AcceptInvitation::class)->handle('valid-token', $this->validInput());

        $this->assertDatabaseMissing('project_user', ['project_id' => $movedProject->id, 'user_id' => $user->id]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableInvitations(): array
    {
        return [
            'unknown token' => ['unknown'],
            'expired' => ['expired'],
            'already accepted' => ['accepted'],
            'inviter deactivated' => ['inviter deactivated'],
            'email taken since' => ['email taken'],
        ];
    }

    #[DataProvider('unusableInvitations')]
    public function test_rejects_an_invitation_that_cant_be_used(string $state): void
    {
        $factory = match ($state) {
            'expired' => Invitation::factory()->expired(),
            'accepted' => Invitation::factory()->accepted(),
            'inviter deactivated' => Invitation::factory()->for(User::factory()->admin()->deactivated(), 'invitedBy'),
            default => Invitation::factory(),
        };
        $invitation = $this->invitationWithToken('the-token', $factory, ['email' => 'casey@example.com']);

        if ($state === 'email taken') {
            User::factory()->create(['email' => 'casey@example.com']);
        }

        $usersBefore = User::query()->count();

        try {
            app(AcceptInvitation::class)->handle($state === 'unknown' ? 'another-token' : 'the-token', $this->validInput());
            $this->fail('Expected the invitation to be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invitation', $exception->errors());
        }

        $this->assertSame($usersBefore, User::query()->count());
        $this->assertSame($state === 'accepted', $invitation->fresh()?->isAccepted());
    }

    public function test_rejects_a_password_confirmation_that_does_not_match(): void
    {
        $invitation = $this->invitationWithToken('valid-token');

        try {
            app(AcceptInvitation::class)->handle('valid-token', [...$this->validInput(), 'password_confirmation' => 'something-else']);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('password', $exception->errors());
        }

        $this->assertFalse($invitation->fresh()?->isAccepted());
    }

    /**
     * @return array{name: string, password: string, password_confirmation: string}
     */
    private function validInput(): array
    {
        return [
            'name' => 'Casey Client',
            'password' => 'a-secret-password',
            'password_confirmation' => 'a-secret-password',
        ];
    }
}
