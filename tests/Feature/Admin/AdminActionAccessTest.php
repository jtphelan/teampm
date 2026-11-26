<?php

namespace Tests\Feature\Admin;

use App\Actions\Admin\Companies\ArchiveCompany;
use App\Actions\Admin\Companies\CreateCompany;
use App\Actions\Admin\Companies\UnarchiveCompany;
use App\Actions\Admin\Companies\UpdateCompany;
use App\Actions\Admin\Invitations\InviteUser;
use App\Actions\Admin\Invitations\ResendInvitation;
use App\Actions\Admin\Invitations\RevokeInvitation;
use App\Actions\Admin\People\DeactivateUser;
use App\Actions\Admin\People\ReactivateUser;
use App\Actions\Admin\People\UpdateUser;
use App\Actions\Admin\Tags\CreateTag;
use App\Actions\Admin\Tags\DeleteTag;
use App\Actions\Admin\Tags\UpdateTag;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Invitation;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\TestCase;

/**
 * Every admin action refuses clients, subcontractors and deactivated admins as if the record did not exist.
 */
class AdminActionAccessTest extends TestCase
{
    use InteractsWithActions, RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function actionsAndActors(): array
    {
        $actions = [
            'create company', 'update company', 'archive company', 'unarchive company',
            'create tag', 'update tag', 'delete tag',
            'update user', 'deactivate user', 'reactivate user',
            'invite user', 'resend invitation', 'revoke invitation',
        ];

        $cases = [];

        foreach ($actions as $action) {
            foreach (['client', 'subcontractor', 'deactivated admin'] as $actor) {
                $cases["{$action}, {$actor}"] = [$action, $actor];
            }
        }

        return $cases;
    }

    #[DataProvider('actionsAndActors')]
    public function test_refuses_non_admins_as_not_found(string $action, string $actor): void
    {
        Notification::fake();
        $user = match ($actor) {
            'client' => User::factory()->client()->create(),
            'subcontractor' => User::factory()->subcontractor()->create(),
            'deactivated admin' => User::factory()->admin()->deactivated()->create(),
        };

        $this->assertDeniedAsNotFound(fn () => $this->perform($action, $user));
        Notification::assertNothingSent();
    }

    private function perform(string $action, User $actor): void
    {
        match ($action) {
            'create company' => app(CreateCompany::class)->handle($actor, ['name' => 'Acme']),
            'update company' => app(UpdateCompany::class)->handle($actor, Company::factory()->create(), ['name' => 'Acme']),
            'archive company' => app(ArchiveCompany::class)->handle($actor, Company::factory()->create()),
            'unarchive company' => app(UnarchiveCompany::class)->handle($actor, Company::factory()->archived()->create()),
            'create tag' => app(CreateTag::class)->handle($actor, ['name' => 'Urgent', 'color' => 'red']),
            'update tag' => app(UpdateTag::class)->handle($actor, Tag::factory()->create(), ['name' => 'Urgent', 'color' => 'red']),
            'delete tag' => app(DeleteTag::class)->handle($actor, Tag::factory()->create()),
            'update user' => app(UpdateUser::class)->handle($actor, User::factory()->subcontractor()->create(), ['name' => 'Sam', 'timezone' => 'UTC']),
            'deactivate user' => app(DeactivateUser::class)->handle($actor, User::factory()->subcontractor()->create()),
            'reactivate user' => app(ReactivateUser::class)->handle($actor, User::factory()->subcontractor()->deactivated()->create()),
            'invite user' => app(InviteUser::class)->handle($actor, 'new@example.com', UserType::Subcontractor, null, []),
            'resend invitation' => app(ResendInvitation::class)->handle($actor, Invitation::factory()->subcontractor()->create()),
            'revoke invitation' => app(RevokeInvitation::class)->handle($actor, Invitation::factory()->subcontractor()->create()),
        };
    }
}
