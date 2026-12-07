<?php

namespace Tests\Feature\Actions\Attachments;

use App\Actions\Attachments\CopyAttachment;
use App\Actions\Attachments\StoreAttachment;
use App\Actions\Attachments\StoreProjectFile;
use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class StoreProjectFileTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('attachments');
    }

    public function test_an_admin_stores_a_project_file_in_a_folder_for_admins_only(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();

        $attachment = app(StoreProjectFile::class)->handle(
            $admin,
            $project,
            AttachmentAudience::AdminsOnly,
            UploadedFile::fake()->createWithContent('../Server logins.txt', 'host: example'),
            "  Credentials\u{200B} ",
        );

        $attachment->refresh();
        $this->assertSame($project->id, $attachment->project_id);
        $this->assertNull($attachment->task_id);
        $this->assertNull($attachment->comment_id);
        $this->assertSame('Credentials', $attachment->folder);
        $this->assertSame(AttachmentAudience::AdminsOnly, $attachment->audience);
        $this->assertSame('Server logins.txt', $attachment->original_name);
        $this->assertSame('text/plain', $attachment->mime_type);
        $this->assertSame(hash('sha256', 'host: example'), $attachment->checksum_sha256);
        $this->assertSame($admin->id, $attachment->uploader_id);
        $this->assertTrue(Str::startsWith($attachment->path, 'projects/'.$project->id.'/'));
        Storage::disk('attachments')->assertExists($attachment->path);
    }

    public function test_a_blank_folder_means_no_folder(): void
    {
        $attachment = app(StoreProjectFile::class)->handle(
            User::factory()->admin()->create(),
            Project::factory()->create(),
            AttachmentAudience::Both,
            ['name' => 'brief.txt', 'contents' => 'brief'],
            '   ',
        );

        $this->assertNull($attachment->folder);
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
    public function test_members_who_are_not_admins_may_not_add_project_files(UserType $type): void
    {
        $project = Project::factory()->create();
        $member = $this->userOfType($type, $project);

        $this->assertDeniedAsForbidden(fn () => app(StoreProjectFile::class)->handle(
            $member,
            $project,
            AttachmentAudience::Both,
            ['name' => 'brief.txt', 'contents' => 'brief'],
        ));

        $this->assertSame(0, Attachment::query()->count());
        $this->assertSame([], Storage::disk('attachments')->allFiles());
    }

    public function test_files_over_25_mb_are_rejected(): void
    {
        $this->expectException(ValidationException::class);

        try {
            app(StoreProjectFile::class)->handle(
                User::factory()->admin()->create(),
                Project::factory()->create(),
                AttachmentAudience::Both,
                UploadedFile::fake()->create('video.mp4', intdiv(StoreAttachment::MAX_BYTES, 1024) + 1),
            );
        } finally {
            $this->assertSame([], Storage::disk('attachments')->allFiles());
        }
    }

    public function test_folder_names_longer_than_100_characters_are_rejected(): void
    {
        try {
            app(StoreProjectFile::class)->handle(
                User::factory()->admin()->create(),
                Project::factory()->create(),
                AttachmentAudience::Both,
                ['name' => 'brief.txt', 'contents' => 'brief'],
                str_repeat('a', StoreProjectFile::MAX_FOLDER_LENGTH + 1),
            );
            $this->fail('Expected the folder name to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('folder', $exception->errors());
        }

        $this->assertSame(0, Attachment::query()->count());
    }

    public function test_a_task_file_takes_its_tasks_project_and_must_not_contradict_it(): void
    {
        $task = $this->taskIn(Project::factory()->create());

        $attachment = Attachment::factory()->for($task)->create();

        $this->assertSame($task->project_id, $attachment->project_id);

        $this->expectException(LogicException::class);
        Attachment::factory()->for($task)->create(['project_id' => Project::factory()->create()->id]);
    }

    public function test_a_project_file_must_name_its_project(): void
    {
        $this->expectException(LogicException::class);

        Attachment::factory()->create(['task_id' => null, 'project_id' => null]);
    }

    public function test_project_files_cannot_be_copied_to_a_side(): void
    {
        $file = Attachment::factory()->projectFile(Project::factory()->create())->forAudience(AttachmentAudience::Client)->create();

        $this->expectException(InvalidArgumentException::class);

        app(CopyAttachment::class)->handle(User::factory()->admin()->create(), $file, AttachmentAudience::Subcontractor);
    }
}
