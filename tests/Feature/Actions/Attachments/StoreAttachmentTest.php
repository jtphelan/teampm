<?php

namespace Tests\Feature\Actions\Attachments;

use App\Actions\Attachments\StoreAttachment;
use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class StoreAttachmentTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    private const string ONE_PIXEL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public function test_stores_an_upload_under_a_server_path_with_the_type_detected_from_its_bytes(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $bytes = (string) base64_decode(self::ONE_PIXEL_PNG);

        $attachment = app(StoreAttachment::class)->handle(
            $client,
            $task,
            AttachmentAudience::Client,
            UploadedFile::fake()->createWithContent('notes.txt', $bytes),
        );

        $attachment->refresh();
        $this->assertMatchesRegularExpression('#^tasks/'.$task->id.'/[0-9A-HJKMNP-TV-Z]{26}$#', $attachment->path);
        $this->assertSame('attachments', $attachment->disk);
        $this->assertSame('notes.txt', $attachment->original_name);
        $this->assertSame('image/png', $attachment->mime_type);
        $this->assertSame(strlen($bytes), $attachment->size);
        $this->assertSame(hash('sha256', $bytes), $attachment->checksum_sha256);
        $this->assertSame(AttachmentAudience::Client, $attachment->audience);
        $this->assertSame($client->id, $attachment->uploader_id);
        $this->assertNull($attachment->comment_id);
        $this->assertSame($bytes, Storage::disk('attachments')->get($attachment->path));
    }

    public function test_stores_named_contents(): void
    {
        Storage::fake('attachments');
        $task = Task::factory()->create();
        $contents = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";

        $attachment = app(StoreAttachment::class)->handle(
            User::factory()->admin()->create(),
            $task,
            AttachmentAudience::Both,
            ['name' => 'reply.pdf', 'contents' => $contents],
        );

        $this->assertSame('application/pdf', $attachment->mime_type);
        $this->assertSame(strlen($contents), $attachment->size);
        $this->assertSame($contents, Storage::disk('attachments')->get($attachment->path));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unsafeNames(): array
    {
        return [
            'path traversal' => ['../../etc/passwd', 'passwd'],
            'windows path' => ['C:\\Users\\pat\\report.pdf', 'report.pdf'],
            'control characters' => ["invoice\x00.pdf\x07", 'invoice.pdf'],
            'right-to-left override' => ["evil\u{202E}fdp.exe", 'evilfdp.exe'],
            'only dots' => ['..', 'file'],
            'empty' => ['', 'file'],
            'too long' => [str_repeat('a', 300).'.pdf', str_repeat('a', 251).'.pdf'],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function test_cleans_the_original_name(string $name, string $expected): void
    {
        Storage::fake('attachments');
        $task = Task::factory()->create();

        $attachment = app(StoreAttachment::class)->handle(
            User::factory()->admin()->create(),
            $task,
            AttachmentAudience::Client,
            ['name' => $name, 'contents' => 'x'],
        );

        $this->assertSame($expected, $attachment->original_name);
        $this->assertStringStartsWith('tasks/'.$task->id.'/', $attachment->path);
    }

    public function test_accepts_a_file_of_exactly_25_mb(): void
    {
        Storage::fake('attachments');

        $attachment = app(StoreAttachment::class)->handle(
            User::factory()->admin()->create(),
            Task::factory()->create(),
            AttachmentAudience::Client,
            UploadedFile::fake()->create('max.bin', 25 * 1024),
        );

        $this->assertSame(25 * 1024 * 1024, $attachment->size);
    }

    public function test_rejects_a_file_over_25_mb_and_stores_nothing(): void
    {
        Storage::fake('attachments');

        try {
            app(StoreAttachment::class)->handle(
                User::factory()->admin()->create(),
                Task::factory()->create(),
                AttachmentAudience::Client,
                UploadedFile::fake()->create('big.bin', 25 * 1024 + 1),
            );
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('files', $exception->errors());
        }

        $this->assertDatabaseCount('attachments', 0);
        $this->assertSame([], Storage::disk('attachments')->allFiles());
    }

    public function test_hides_the_other_sides_audience_from_members(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        $this->assertDeniedAsNotFound(fn () => app(StoreAttachment::class)->handle($client, $task, AttachmentAudience::Subcontractor, ['name' => 'a.txt', 'contents' => 'a']));
        $this->assertSame([], Storage::disk('attachments')->allFiles());
    }

    public function test_forbids_members_from_sharing_a_file_with_both_sides(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        $this->assertDeniedAsForbidden(fn () => app(StoreAttachment::class)->handle($subcontractor, $task, AttachmentAudience::Both, ['name' => 'a.txt', 'contents' => 'a']));
        $this->assertDatabaseCount('attachments', 0);
    }

    public function test_rejects_a_comment_on_another_task(): void
    {
        Storage::fake('attachments');
        $comment = Comment::factory()->clientSide()->create();

        $this->expectException(InvalidArgumentException::class);

        app(StoreAttachment::class)->handle(
            User::factory()->admin()->create(),
            Task::factory()->create(),
            AttachmentAudience::Client,
            ['name' => 'a.txt', 'contents' => 'a'],
            $comment,
        );
    }
}
