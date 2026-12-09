<?php

namespace Tests\Feature\Admin;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class PeoplePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake([InvitationNotification::class]);
    }

    public function test_each_tab_lists_only_its_user_type(): void
    {
        User::factory()->client()->create(['name' => 'Casey Client']);
        User::factory()->subcontractor()->deactivated()->create(['name' => 'Sam Sub']);
        Invitation::factory()->create(['email' => 'pending@example.com']);
        Invitation::factory()->accepted()->create(['email' => 'accepted@example.com']);

        $page = Livewire::actingAs(User::factory()->admin()->create(['name' => 'Avery Admin']))
            ->test('pages::admin.people')
            ->assertSee('Casey Client')
            ->assertDontSee('Sam Sub');

        $page->set('tab', 'subcontractor')
            ->assertSeeInOrder(['Sam Sub', __('Deactivated')])
            ->assertDontSee('Casey Client');

        $page->set('tab', 'admin')
            ->assertSee('Avery Admin')
            ->assertDontSee('Sam Sub');

        $page->set('tab', 'invitations')
            ->assertSee('pending@example.com')
            ->assertDontSee('accepted@example.com');
    }

    public function test_small_screens_pick_the_tab_from_a_select_with_every_tab_and_its_count(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->client()->create();
        Invitation::factory()->count(2)->create(['invited_by_id' => $admin->id]);

        Livewire::actingAs($admin)
            ->test('pages::admin.people')
            ->assertSeeHtml('data-test="people-tab-select"')
            ->assertSeeHtmlInOrder(['data-test="people-tab-select"', 'wire:model.live="tab"', 'data-test="people-tabs"', 'wire:model.live="tab"'])
            ->assertSeeInOrder([
                __('Admins').' (1)',
                __('Clients').' (1)',
                __('Subcontractors').' (0)',
                __('Pending invitations').' (2)',
            ]);
    }

    public function test_pending_invitations_show_their_expiry_as_a_date_in_the_admins_timezone(): void
    {
        $this->travelTo('2026-11-26 03:00:00');
        Invitation::factory()->create(['email' => 'pending@example.com', 'expires_at' => '2026-12-03 03:00:00']);
        $admin = User::factory()->admin()->create(['timezone' => 'America/Chicago']);

        Livewire::actingAs($admin)
            ->test('pages::admin.people')
            ->set('tab', 'invitations')
            ->assertSeeInOrder(['pending@example.com', 'Dec 2, 2026'])
            ->assertSeeHtml('datetime="2026-12-03T03:00:00+00:00"')
            ->assertDontSee('from now');
    }

    public function test_search_matches_names_and_emails(): void
    {
        User::factory()->client()->create(['name' => 'Casey Client', 'email' => 'casey@acme.test']);
        User::factory()->client()->create(['name' => 'Jordan Client', 'email' => 'jordan@globex.test']);

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.people')
            ->set('search', 'globex')
            ->assertSee('Jordan Client')
            ->assertDontSee('Casey Client');
    }

    public function test_admin_invites_a_client_to_their_companys_project(): void
    {
        $project = Project::factory()->create();

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.people')
            ->call('openInvitation')
            ->set('inviteEmail', 'casey@example.com')
            ->set('inviteType', UserType::Client->value)
            ->set('inviteCompanyId', (string) $project->company_id)
            ->set('inviteProjectIds', [(string) $project->id])
            ->call('invite')
            ->assertHasNoErrors()
            ->assertSet('tab', 'invitations')
            ->assertSee('casey@example.com');

        $invitation = Invitation::query()->sole();
        $this->assertSame(UserType::Client, $invitation->type);
        $this->assertSame($project->company_id, $invitation->company_id);
        $this->assertSame([$project->id], $invitation->project_ids);
        Notification::assertSentOnDemandTimes(InvitationNotification::class, 1);
    }

    public function test_inviting_a_client_without_a_company_shows_the_company_error(): void
    {
        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.people')
            ->call('openInvitation')
            ->set('inviteEmail', 'casey@example.com')
            ->set('inviteType', UserType::Client->value)
            ->call('invite')
            ->assertHasErrors('company')
            ->assertSee(__('Choose the client’s company.'));

        $this->assertDatabaseCount('invitations', 0);
    }

    public function test_switching_the_company_clears_the_chosen_projects(): void
    {
        $project = Project::factory()->create();

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.people')
            ->set('inviteType', UserType::Client->value)
            ->set('inviteCompanyId', (string) $project->company_id)
            ->set('inviteProjectIds', [(string) $project->id])
            ->set('inviteCompanyId', (string) Company::factory()->create()->id)
            ->assertSet('inviteProjectIds', []);
    }

    public function test_admin_moves_a_client_to_another_company_from_the_edit_modal(): void
    {
        $project = Project::factory()->create();
        $client = User::factory()->client($project->company)->create();
        $project->members()->attach($client);
        $newCompany = Company::factory()->create();

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.people')
            ->call('edit', $client->id)
            ->assertSet('editName', $client->name)
            ->set('editCompanyId', (string) $newCompany->id)
            ->call('saveEdit')
            ->assertHasNoErrors();

        $this->assertSame($newCompany->id, $client->fresh()?->company_id);
        $this->assertDatabaseMissing('project_user', ['project_id' => $project->id, 'user_id' => $client->id]);
    }

    public function test_admin_gives_a_subcontractor_a_company_that_the_list_shows_and_the_search_matches(): void
    {
        $firm = Company::factory()->create(['name' => 'Overseer Partners']);
        $subcontractor = User::factory()->subcontractor()->create(['name' => 'Sam Sub']);
        User::factory()->subcontractor()->create(['name' => 'Riley Sub']);

        $people = Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.people')
            ->set('tab', UserType::Subcontractor->value)
            ->call('edit', $subcontractor->id)
            ->assertSeeHtml('data-test="edit-company"')
            ->set('editCompanyId', (string) $firm->id)
            ->call('saveEdit')
            ->assertHasNoErrors();

        $this->assertSame($firm->id, $subcontractor->fresh()?->company_id);

        $people->set('search', 'overseer')
            ->assertSee(['Sam Sub', 'Overseer Partners'])
            ->assertDontSee('Riley Sub');
    }

    public function test_admin_invites_a_subcontractor_through_a_company(): void
    {
        $firm = Company::factory()->create();
        $project = Project::factory()->create();

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.people')
            ->call('openInvitation')
            ->set('inviteEmail', 'sam@example.com')
            ->set('inviteType', UserType::Subcontractor->value)
            ->set('inviteProjectIds', [(string) $project->id])
            ->set('inviteCompanyId', (string) $firm->id)
            ->assertSet('inviteProjectIds', [(string) $project->id])
            ->call('invite')
            ->assertHasNoErrors();

        $invitation = Invitation::query()->sole();
        $this->assertSame($firm->id, $invitation->company_id);
        $this->assertSame([$project->id], $invitation->project_ids);
    }

    public function test_admin_deactivates_and_reactivates_a_person_after_confirming(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();

        $page = Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.people')
            ->call('confirmStatusChange', $subcontractor->id)
            ->assertSee(__('Deactivate :name?', ['name' => $subcontractor->name]))
            ->call('changeStatus');

        $this->assertFalse($subcontractor->fresh()?->isActive());

        $page->call('confirmStatusChange', $subcontractor->id)->call('changeStatus');

        $this->assertTrue($subcontractor->fresh()?->isActive());
    }

    public function test_an_admin_cannot_start_deactivating_themselves(): void
    {
        $admin = User::factory()->admin()->create();

        Livewire::actingAs($admin)
            ->test('pages::admin.people')
            ->call('confirmStatusChange', $admin->id)
            ->assertForbidden();
    }

    public function test_admin_resends_and_revokes_a_pending_invitation(): void
    {
        $invitation = Invitation::factory()->subcontractor()->create(['email' => 'sam@example.com']);
        $originalHash = $invitation->token_hash;

        $page = Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::admin.people')
            ->set('tab', 'invitations')
            ->call('resendInvitation', $invitation->id);

        $this->assertNotSame($originalHash, $invitation->fresh()?->token_hash);
        Notification::assertSentOnDemandTimes(InvitationNotification::class, 1);

        $page->call('confirmRevocation', $invitation->id)
            ->call('revokeInvitation')
            ->assertDontSee('sam@example.com');

        $this->assertModelMissing($invitation);
    }
}
