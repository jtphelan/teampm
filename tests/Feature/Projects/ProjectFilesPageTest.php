<?php

namespace Tests\Feature\Projects;

use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectFilesPageTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('attachments');
    }

    /**
     * @return array<string, array{UserType, string, string}>
     */
    public static function singleSideViewers(): array
    {
        return [
            'client' => [UserType::Client, 'CLIENT-CONTRACT.pdf', 'SUB-BUILD-NOTES.pdf'],
            'subcontractor' => [UserType::Subcontractor, 'SUB-BUILD-NOTES.pdf', 'CLIENT-CONTRACT.pdf'],
        ];
    }

    #[DataProvider('singleSideViewers')]
    public function test_lists_project_files_for_the_viewers_side_and_both_sides_only(UserType $type, string $ownFile, string $otherFile): void
    {
        $project = Project::factory()->create();
        $this->projectFile($project, AttachmentAudience::Client, 'CLIENT-CONTRACT.pdf', 'Contracts');
        $this->projectFile($project, AttachmentAudience::Subcontractor, 'SUB-BUILD-NOTES.pdf', 'Build');
        $this->projectFile($project, AttachmentAudience::Both, 'Project brief.pdf');
        $this->projectFile($project, AttachmentAudience::AdminsOnly, 'ADMIN-LOGINS.pdf');

        $page = Livewire::actingAs($this->userOfType($type, $project))->test('pages::projects.files', ['project' => $project]);

        $page->assertOk()
            ->assertSee([$ownFile, 'Project brief.pdf'])
            ->assertDontSee([$otherFile, 'ADMIN-LOGINS.pdf'])
            ->assertDontSeeHtml('data-audience=')
            ->assertDontSeeHtml('data-test="project-file-upload"');
        $this->assertStringNotContainsString($otherFile, (string) json_encode($page->snapshot));
        $this->assertStringNotContainsString('ADMIN-LOGINS.pdf', (string) json_encode($page->snapshot));
    }

    public function test_admin_sees_every_project_file_grouped_by_folder_with_its_audience(): void
    {
        $project = Project::factory()->create();
        $this->projectFile($project, AttachmentAudience::Both, 'Unfiled brief.pdf');
        $this->projectFile($project, AttachmentAudience::Client, 'Signed contract.pdf', 'Contracts');
        $this->projectFile($project, AttachmentAudience::AdminsOnly, 'Server logins.pdf', 'Access');

        Livewire::actingAs(User::factory()->admin()->create())->test('pages::projects.files', ['project' => $project])
            ->assertSeeInOrder(['Unfiled brief.pdf', 'Access', 'Server logins.pdf', 'Admins only', 'Contracts', 'Signed contract.pdf', 'Client'])
            ->assertSeeHtml('data-audience="admins"')
            ->assertSeeHtml('data-test="project-file-upload"');
    }

    #[DataProvider('singleSideViewers')]
    public function test_lists_the_visible_files_of_the_projects_tasks_with_a_link_to_the_task(UserType $type, string $ownFile, string $otherFile): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Homepage hero']);
        $hiddenTask = Task::factory()->for(TaskList::factory()->for($project))->create([
            'title' => 'HIDDEN-TASK-TITLE',
            $type === UserType::Client ? 'hidden_from_clients' : 'hidden_from_subcontractors' => true,
        ]);
        Attachment::factory()->for($task)->forAudience(AttachmentAudience::Client)->create(['original_name' => 'CLIENT-CONTRACT.pdf']);
        Attachment::factory()->for($task)->forAudience(AttachmentAudience::Subcontractor)->create(['original_name' => 'SUB-BUILD-NOTES.pdf']);
        Attachment::factory()->for($hiddenTask)->forAudience(AttachmentAudience::Both)->create(['original_name' => 'HIDDEN-TASK-FILE.pdf']);

        Livewire::actingAs($this->userOfType($type, $project))->test('pages::projects.files', ['project' => $project])
            ->assertSee([$ownFile, 'Homepage hero'])
            ->assertSeeHtml(route('projects.tasks.show', [$project, $task]))
            ->assertDontSee([$otherFile, 'HIDDEN-TASK-FILE.pdf', 'HIDDEN-TASK-TITLE']);
    }

    public function test_the_page_is_not_found_outside_the_viewers_projects(): void
    {
        $project = Project::factory()->create();

        $this->actingAs($this->userOfType(UserType::Client))->get(route('projects.files', $project))->assertNotFound();
        $this->actingAs($this->userOfType(UserType::Client, $project))->get(route('projects.files', $project))->assertOk()->assertSee('No project files yet.');
    }

    public function test_an_admin_uploads_project_files_with_an_audience_and_folder(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();

        Livewire::actingAs($admin)->test('pages::projects.files', ['project' => $project])
            ->set('uploads', [
                UploadedFile::fake()->createWithContent('logins.txt', 'secret'),
                UploadedFile::fake()->createWithContent('notes.txt', 'notes'),
            ])
            ->set('folder', 'Access')
            ->set('audience', AttachmentAudience::AdminsOnly->value)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('uploads', [])
            ->assertSet('folder', '')
            ->assertSee(['Access', 'logins.txt', 'notes.txt']);

        $files = Attachment::query()->orderBy('id')->get();
        $this->assertCount(2, $files);

        foreach ($files as $file) {
            $this->assertSame($project->id, $file->project_id);
            $this->assertNull($file->task_id);
            $this->assertSame('Access', $file->folder);
            $this->assertSame(AttachmentAudience::AdminsOnly, $file->audience);
            Storage::disk('attachments')->assertExists($file->path);
        }
    }

    public function test_an_upload_needs_an_audience(): void
    {
        Livewire::actingAs(User::factory()->admin()->create())->test('pages::projects.files', ['project' => Project::factory()->create()])
            ->set('uploads', [UploadedFile::fake()->createWithContent('notes.txt', 'notes')])
            ->call('save')
            ->assertHasErrors('audience');

        $this->assertSame(0, Attachment::query()->count());
    }

    public function test_a_pending_upload_can_be_removed_with_a_call_livewires_javascript_does_not_take_over(): void
    {
        Livewire::actingAs(User::factory()->admin()->create())->test('pages::projects.files', ['project' => Project::factory()->create()])
            ->set('uploads', [UploadedFile::fake()->createWithContent('oops.txt', 'oops')])
            ->assertDontSeeHtml('wire:click="removeUpload(')
            ->assertSeeHtml('wire:click="removePendingUpload(0)"')
            ->call('removePendingUpload', 0)
            ->assertSet('uploads', []);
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
    public function test_members_who_are_not_admins_can_not_upload_or_delete(UserType $type): void
    {
        $project = Project::factory()->create();
        $file = $this->projectFile($project, AttachmentAudience::Both, 'Project brief.pdf');

        Livewire::actingAs($this->userOfType($type, $project))->test('pages::projects.files', ['project' => $project])
            ->set('uploads', [UploadedFile::fake()->createWithContent('notes.txt', 'notes')])
            ->set('audience', AttachmentAudience::Both->value)
            ->call('save')
            ->assertForbidden();

        Livewire::actingAs($this->userOfType($type, $project))->test('pages::projects.files', ['project' => $project])
            ->call('confirmDelete', $file->id)
            ->assertForbidden();

        $this->assertSame(1, Attachment::query()->count());
    }

    public function test_an_admin_deletes_a_project_file(): void
    {
        $project = Project::factory()->create();
        $file = $this->projectFile($project, AttachmentAudience::Both, 'Old brief.pdf');

        Livewire::actingAs(User::factory()->admin()->create())->test('pages::projects.files', ['project' => $project])
            ->call('confirmDelete', $file->id)
            ->assertSet('deletingId', $file->id)
            ->call('deleteFile')
            ->assertDontSee('Old brief.pdf');

        $this->assertModelMissing($file);
        Storage::disk('attachments')->assertMissing($file->path);
    }

    public function test_task_files_and_other_projects_files_can_not_be_deleted_here(): void
    {
        $project = Project::factory()->create();
        $taskFile = Attachment::factory()->for(Task::factory()->for(TaskList::factory()->for($project)))->create();
        $otherProjectFile = $this->projectFile(Project::factory()->create(), AttachmentAudience::Both, 'Elsewhere.pdf');

        foreach ([$taskFile, $otherProjectFile] as $file) {
            Livewire::actingAs(User::factory()->admin()->create())->test('pages::projects.files', ['project' => $project])
                ->call('confirmDelete', $file->id)
                ->assertNotFound();
        }
    }

    public function test_the_project_page_links_to_its_files_and_the_breadcrumb_names_the_section(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);

        $this->actingAs($client)->get(route('projects.show', $project))
            ->assertOk()
            ->assertSeeHtml('data-test="project-files-link"');

        $this->actingAs($client)->get(route('projects.files', $project))
            ->assertOk()
            ->assertSeeHtml('data-segment="section"');
    }

    private function projectFile(Project $project, AttachmentAudience $audience, string $name, ?string $folder = null): Attachment
    {
        $file = Attachment::factory()->projectFile($project, $folder)->forAudience($audience)->create(['original_name' => $name]);
        Storage::disk('attachments')->put($file->path, 'contents of '.$name);

        return $file;
    }
}
