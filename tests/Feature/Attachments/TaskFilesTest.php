<?php

namespace Tests\Feature\Attachments;

use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TaskFilesTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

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
            'client' => [UserType::Client, 'CLIENT-FILE.pdf', 'SUB-SECRET-FILE.pdf'],
            'subcontractor' => [UserType::Subcontractor, 'SUB-SECRET-FILE.pdf', 'CLIENT-FILE.pdf'],
        ];
    }

    #[DataProvider('singleSideViewers')]
    public function test_lists_the_task_files_for_the_viewers_side_and_both_sides_only(UserType $type, string $ownFile, string $otherFile): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $this->file($task, AttachmentAudience::Client, 'CLIENT-FILE.pdf');
        $this->file($task, AttachmentAudience::Subcontractor, 'SUB-SECRET-FILE.pdf');
        $this->file($task, AttachmentAudience::Both, 'SHARED-FILE.pdf');
        $comment = Comment::factory()->for($task)->create(['side' => $type === UserType::Client ? Side::Client : Side::Subcontractor]);
        Attachment::factory()->forComment($comment)->create(['original_name' => 'COMMENT-FILE.pdf']);

        $files = Livewire::actingAs($this->userOfType($type, $project))->test('attachments.task-files', ['task' => $task]);

        $files->assertSee($ownFile)
            ->assertSee('SHARED-FILE.pdf')
            ->assertDontSee($otherFile)
            ->assertDontSee('COMMENT-FILE.pdf')
            ->assertDontSeeHtml('data-audience=');
        $this->assertStringNotContainsString($otherFile, (string) json_encode($files->snapshot));
    }

    public function test_admin_sees_every_task_file_with_its_audience(): void
    {
        $task = $this->taskIn(Project::factory()->create());
        $this->file($task, AttachmentAudience::Client, 'client.pdf');
        $this->file($task, AttachmentAudience::Subcontractor, 'sub.pdf');
        $this->file($task, AttachmentAudience::Both, 'shared.pdf');

        Livewire::actingAs(User::factory()->admin()->create())->test('attachments.task-files', ['task' => $task])
            ->assertSeeInOrder(['client.pdf', 'Client', 'sub.pdf', 'Subcontractor', 'shared.pdf', 'Both'])
            ->assertSeeHtml('data-audience="both"');
    }

    /**
     * @return array<string, array{UserType, AttachmentAudience}>
     */
    public static function uploaders(): array
    {
        return [
            'client' => [UserType::Client, AttachmentAudience::Client],
            'subcontractor' => [UserType::Subcontractor, AttachmentAudience::Subcontractor],
        ];
    }

    #[DataProvider('uploaders')]
    public function test_clients_and_subcontractors_upload_for_their_own_side_whatever_audience_they_send(UserType $type, AttachmentAudience $expected): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $uploader = $this->userOfType($type, $project);

        Livewire::actingAs($uploader)->test('attachments.task-files', ['task' => $task])
            ->set('audience', AttachmentAudience::Both->value)
            ->set('uploads', [UploadedFile::fake()->create('notes.txt', 3, 'text/plain')])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('uploads', [])
            ->assertSee('notes.txt');

        $attachment = Attachment::query()->sole();
        $this->assertSame($expected, $attachment->audience);
        $this->assertSame($uploader->id, $attachment->uploader_id);
        $this->assertNull($attachment->comment_id);
        Storage::disk('attachments')->assertExists($attachment->path);
    }

    public function test_an_image_upload_is_previewed_through_livewire_never_a_storage_url(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $onePixelPng = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');

        Livewire::actingAs($this->userOfType(UserType::Client, $project))->test('attachments.task-files', ['task' => $task])
            ->set('uploads', [UploadedFile::fake()->createWithContent('photo.png', $onePixelPng)])
            ->assertHasNoErrors()
            ->assertSeeHtml('/preview-file/')
            ->assertDontSeeHtml('/storage/');
    }

    public function test_admin_must_choose_who_can_see_an_upload(): void
    {
        $task = $this->taskIn(Project::factory()->create());

        $files = Livewire::actingAs(User::factory()->admin()->create())->test('attachments.task-files', ['task' => $task])
            ->set('uploads', [UploadedFile::fake()->create('plan.pdf', 10, 'application/pdf')])
            ->call('save');

        $files->assertHasErrors(['audience' => 'Choose who can see these files.']);
        $this->assertSame(0, Attachment::query()->count());

        $files->set('audience', AttachmentAudience::Both->value)->call('save')->assertHasNoErrors();

        $this->assertSame(AttachmentAudience::Both, Attachment::query()->sole()->audience);
    }

    public function test_an_oversized_file_gets_one_plain_error_naming_the_limit(): void
    {
        $task = $this->taskIn(Project::factory()->create());

        $files = Livewire::actingAs(User::factory()->admin()->create())->test('attachments.task-files', ['task' => $task])
            ->upload('uploads', [UploadedFile::fake()->create('huge.pdf', 26 * 1024, 'application/pdf')], true);

        $files->assertHasErrors('uploads.0')->assertDontSee('kilobytes');
        $this->assertSame(1, substr_count($files->html(), 'Each file must be 25 MB or smaller.'));
        $this->assertSame(0, Attachment::query()->count());
    }

    public function test_saving_without_files_is_rejected(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);

        Livewire::actingAs($this->userOfType(UserType::Client, $project))->test('attachments.task-files', ['task' => $task])
            ->call('save')
            ->assertHasErrors(['uploads' => 'Choose at least one file.']);
    }

    public function test_uploaders_delete_their_own_file(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $attachment = $this->file($task, AttachmentAudience::Client, 'mine.pdf', $client);

        Livewire::actingAs($client)->test('attachments.task-files', ['task' => $task])
            ->call('confirmDelete', $attachment->id)
            ->call('deleteFile')
            ->assertDontSee('mine.pdf');

        $this->assertModelMissing($attachment);
        Storage::disk('attachments')->assertMissing($attachment->path);
    }

    public function test_admin_deletes_anyones_file(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $attachment = $this->file($task, AttachmentAudience::Subcontractor, 'theirs.pdf', $this->userOfType(UserType::Subcontractor, $project));

        Livewire::actingAs(User::factory()->admin()->create())->test('attachments.task-files', ['task' => $task])
            ->call('confirmDelete', $attachment->id)
            ->call('deleteFile');

        $this->assertModelMissing($attachment);
    }

    public function test_deleting_someone_elses_file_on_the_same_side_is_forbidden(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $attachment = $this->file($task, AttachmentAudience::Client, 'admins.pdf');

        Livewire::actingAs($this->userOfType(UserType::Client, $project))->test('attachments.task-files', ['task' => $task])
            ->call('confirmDelete', $attachment->id)
            ->assertForbidden();

        $this->assertModelExists($attachment);
    }

    public function test_deleting_a_file_on_the_other_side_returns_404(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $attachment = $this->file($task, AttachmentAudience::Client, 'client.pdf');

        Livewire::actingAs($this->userOfType(UserType::Subcontractor, $project))->test('attachments.task-files', ['task' => $task])
            ->call('confirmDelete', $attachment->id)
            ->assertNotFound();

        $this->assertModelExists($attachment);
    }

    private function file(Task $task, AttachmentAudience $audience, string $name, ?User $uploader = null): Attachment
    {
        $path = 'tasks/'.$task->id.'/'.Str::ulid();
        Storage::disk('attachments')->put($path, 'contents');

        return Attachment::factory()->for($task)->forAudience($audience)->create([
            'original_name' => $name,
            'path' => $path,
            'uploader_id' => $uploader?->id ?? User::factory()->admin(),
        ]);
    }
}
