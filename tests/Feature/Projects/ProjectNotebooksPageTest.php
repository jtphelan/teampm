<?php

namespace Tests\Feature\Projects;

use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectNotebooksPageTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{UserType, string, string}>
     */
    public static function singleSideViewers(): array
    {
        return [
            'client' => [UserType::Client, 'CLIENT-LAUNCH-PLAN', 'SUB-SERVER-NOTES'],
            'subcontractor' => [UserType::Subcontractor, 'SUB-SERVER-NOTES', 'CLIENT-LAUNCH-PLAN'],
        ];
    }

    #[DataProvider('singleSideViewers')]
    public function test_lists_the_notebooks_for_the_viewers_side_and_both_sides_only(UserType $type, string $own, string $other): void
    {
        $project = Project::factory()->create();
        $this->notebook($project, AttachmentAudience::Client, 'CLIENT-LAUNCH-PLAN');
        $this->notebook($project, AttachmentAudience::Subcontractor, 'SUB-SERVER-NOTES');
        $this->notebook($project, AttachmentAudience::Both, 'Kickoff notes');
        $this->notebook($project, AttachmentAudience::AdminsOnly, 'ADMIN-LOGINS');
        $this->notebook($project, AttachmentAudience::Both, 'TRASHED-NOTEBOOK')->delete();

        $page = Livewire::actingAs($this->userOfType($type, $project))->test('pages::projects.notebooks.index', ['project' => $project]);

        $page->assertOk()
            ->assertSee([$own, 'Kickoff notes'])
            ->assertDontSee([$other, 'ADMIN-LOGINS', 'TRASHED-NOTEBOOK'])
            ->assertDontSeeHtml('data-audience=')
            ->assertDontSeeHtml('data-test="new-notebook"');
        $this->assertStringNotContainsString($other, (string) json_encode($page->snapshot));
    }

    public function test_admin_sees_every_notebook_with_its_audience(): void
    {
        $project = Project::factory()->create();
        $this->notebook($project, AttachmentAudience::AdminsOnly, 'Access');
        $this->notebook($project, AttachmentAudience::Client, 'Brief');

        Livewire::actingAs(User::factory()->admin()->create())->test('pages::projects.notebooks.index', ['project' => $project])
            ->assertSeeInOrder(['Access', 'Admins only', 'Brief', 'Client'])
            ->assertSeeHtml('data-test="new-notebook"');
    }

    public function test_an_admin_creates_a_notebook_and_lands_in_its_editor(): void
    {
        $project = Project::factory()->create();

        $page = Livewire::actingAs(User::factory()->admin()->create())->test('pages::projects.notebooks.index', ['project' => $project])
            ->set('newTitle', 'Launch checklist')
            ->set('newAudience', AttachmentAudience::Both->value)
            ->call('createNotebook')
            ->assertHasNoErrors();

        $notebook = Notebook::query()->sole();
        $this->assertSame('Launch checklist', $notebook->title);
        $this->assertSame(AttachmentAudience::Both, $notebook->audience);
        $page->assertRedirect(route('projects.notebooks.show', [$project, $notebook, 'edit' => 1]));
    }

    public function test_creating_needs_an_audience(): void
    {
        Livewire::actingAs(User::factory()->admin()->create())->test('pages::projects.notebooks.index', ['project' => Project::factory()->create()])
            ->set('newTitle', 'Launch checklist')
            ->call('createNotebook')
            ->assertHasErrors('audience');

        $this->assertSame(0, Notebook::query()->count());
    }

    #[DataProvider('singleSideViewers')]
    public function test_a_readable_notebook_shows_its_body_but_no_editing(UserType $type, string $own, string $other): void
    {
        $project = Project::factory()->create();
        $notebook = $this->notebook($project, $type === UserType::Client ? AttachmentAudience::Client : AttachmentAudience::Subcontractor, $own);
        $this->notebook($project, $type === UserType::Client ? AttachmentAudience::Subcontractor : AttachmentAudience::Client, $other);
        $viewer = $this->userOfType($type, $project);

        $this->actingAs($viewer)->get(route('projects.notebooks.show', [$project, $notebook, 'edit' => 1]))
            ->assertOk()
            ->assertSee(["{$own} body", $own])
            ->assertDontSee($other)
            ->assertDontSeeHtml('data-test="notebook-editor"')
            ->assertDontSeeHtml('data-test="edit-notebook"')
            ->assertSeeHtml('data-segment="notebook"');

        Livewire::actingAs($viewer)->test('pages::projects.notebooks.show', ['project' => $project, 'notebook' => $notebook])
            ->call('startEditing')
            ->assertForbidden();
    }

    #[DataProvider('singleSideViewers')]
    public function test_notebooks_the_viewer_may_not_read_are_not_found(UserType $type, string $own, string $other): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType($type, $project);
        $otherSide = $this->notebook($project, $type === UserType::Client ? AttachmentAudience::Subcontractor : AttachmentAudience::Client, $other);
        $adminsOnly = $this->notebook($project, AttachmentAudience::AdminsOnly, 'ADMIN-LOGINS');
        $trashed = $this->notebook($project, AttachmentAudience::Both, 'TRASHED');
        $trashed->delete();
        $elsewhere = $this->notebook(Project::factory()->create(), AttachmentAudience::Both, 'ELSEWHERE');

        foreach ([$otherSide, $adminsOnly, $trashed] as $notebook) {
            $this->actingAs($viewer)->get(route('projects.notebooks.show', [$project, $notebook->id]))->assertNotFound();
        }

        $this->actingAs($viewer)->get(route('projects.notebooks.show', [$project, $elsewhere->id]))->assertNotFound();
    }

    public function test_an_admin_edits_a_notebook_in_place(): void
    {
        $project = Project::factory()->create();
        $notebook = $this->notebook($project, AttachmentAudience::Client, 'Brief');
        $admin = User::factory()->admin()->create();

        Livewire::actingAs($admin)->test('pages::projects.notebooks.show', ['project' => $project, 'notebook' => $notebook])
            ->call('startEditing')
            ->assertSet('editing', true)
            ->assertSet('title', 'Brief')
            ->set('title', 'Project brief')
            ->set('body', '<p>Updated <script>x</script>scope</p>')
            ->set('audience', AttachmentAudience::Both->value)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('editing', false)
            ->assertSet('body', '')
            ->assertSee('Updated scope');

        $notebook->refresh();
        $this->assertSame('Project brief', $notebook->title);
        $this->assertSame('<p>Updated scope</p>', $notebook->body);
        $this->assertSame(AttachmentAudience::Both, $notebook->audience);
        $this->assertSame($admin->id, $notebook->updated_by_id);
    }

    public function test_an_admin_deletes_a_notebook(): void
    {
        $project = Project::factory()->create();
        $notebook = $this->notebook($project, AttachmentAudience::Both, 'Old notes');

        Livewire::actingAs(User::factory()->admin()->create())->test('pages::projects.notebooks.show', ['project' => $project, 'notebook' => $notebook])
            ->call('delete')
            ->assertRedirect(route('projects.notebooks.index', $project));

        $this->assertSoftDeleted($notebook);
    }

    public function test_the_project_page_links_to_its_notebooks(): void
    {
        $project = Project::factory()->create();

        $this->actingAs($this->userOfType(UserType::Subcontractor, $project))->get(route('projects.show', $project))
            ->assertOk()
            ->assertSeeHtml('data-test="project-notebooks-link"');
    }

    private function notebook(Project $project, AttachmentAudience $audience, string $title): Notebook
    {
        return Notebook::factory()->for($project)->forAudience($audience)->create([
            'title' => $title,
            'body' => '<p>'.e($title).' body</p>',
            'body_text' => $title.' body',
        ]);
    }
}
