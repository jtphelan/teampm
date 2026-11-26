<?php

namespace Tests\Feature\Attachments;

use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class AttachmentControllerTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('attachments');
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $attachment = Attachment::factory()->create();

        $this->get(route('attachments.show', $attachment))->assertRedirect(route('login'));
    }

    public function test_a_visible_file_downloads_as_an_attachment_with_nosniff(): void
    {
        $project = Project::factory()->create();
        $attachment = $this->storedFile($project, AttachmentAudience::Client, 'Brief 2026.pdf', 'application/pdf', '%PDF-1.7 brief');

        $response = $this->actingAs($this->userOfType(UserType::Client, $project))->get(route('attachments.show', $attachment));

        $response->assertOk()
            ->assertDownload('Brief 2026.pdf')
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('%PDF-1.7 brief', $response->streamedContent());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function riskyTypes(): array
    {
        return [
            'html' => ['text/html'],
            'svg' => ['image/svg+xml'],
            'xml' => ['application/xml'],
            'javascript' => ['text/javascript'],
        ];
    }

    #[DataProvider('riskyTypes')]
    public function test_files_a_browser_could_render_download_as_octet_stream(string $mimeType): void
    {
        $project = Project::factory()->create();
        $attachment = $this->storedFile($project, AttachmentAudience::Both, 'page.html', $mimeType, '<script>alert(1)</script>');

        $this->actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->get(route('attachments.show', $attachment))
            ->assertOk()
            ->assertDownload('page.html')
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @return array<string, array{UserType, AttachmentAudience, bool, array<string, bool>}>
     */
    public static function hiddenFiles(): array
    {
        return [
            'client, subcontractor file' => [UserType::Client, AttachmentAudience::Subcontractor, true, []],
            'subcontractor, client file' => [UserType::Subcontractor, AttachmentAudience::Client, true, []],
            'client outside the project' => [UserType::Client, AttachmentAudience::Client, false, []],
            'client, task hidden from clients' => [UserType::Client, AttachmentAudience::Both, true, ['hidden_from_clients' => true]],
            'subcontractor, task hidden from subcontractors' => [UserType::Subcontractor, AttachmentAudience::Both, true, ['hidden_from_subcontractors' => true]],
        ];
    }

    /**
     * @param  array<string, bool>  $taskFlags
     */
    #[DataProvider('hiddenFiles')]
    public function test_files_the_viewer_may_not_see_return_404(UserType $type, AttachmentAudience $audience, bool $isMember, array $taskFlags): void
    {
        $project = Project::factory()->create();
        $attachment = $this->storedFile($project, $audience, 'secret.pdf', 'application/pdf', 'secret', $taskFlags);
        $viewer = $this->userOfType($type, $isMember ? $project : null);

        $this->actingAs($viewer)->get(route('attachments.show', $attachment))->assertNotFound();
    }

    public function test_a_file_on_a_trashed_task_returns_404(): void
    {
        $attachment = $this->storedFile(Project::factory()->create(), AttachmentAudience::Both, 'old.pdf', 'application/pdf', 'old');
        $attachment->task->delete();

        $this->actingAs(User::factory()->admin()->create())->get(route('attachments.show', $attachment))->assertNotFound();
    }

    public function test_files_on_r2_redirect_to_a_short_lived_url_that_forces_a_download(): void
    {
        $this->freezeTime();
        config(['filesystems.disks.attachments' => [
            'driver' => 's3',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'region' => 'auto',
            'bucket' => 'teampm-test',
            'endpoint' => 'https://r2.example.test',
            'use_path_style_endpoint' => true,
            'throw' => true,
        ]]);
        Storage::forgetDisk('attachments');
        $attachment = Attachment::factory()
            ->for(Task::factory()->for(TaskList::factory()->for(Project::factory())))
            ->forAudience(AttachmentAudience::Both)
            ->create(['original_name' => 'Résumé 100%.svg', 'mime_type' => 'image/svg+xml']);

        $response = $this->actingAs(User::factory()->admin()->create())->get(route('attachments.show', $attachment));

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://r2.example.test/teampm-test/'.$attachment->path.'?', $location);
        // The AWS SDK derives X-Amz-Expires from PHP's real clock, which freezeTime() doesn't freeze.
        $this->assertEqualsWithDelta(300, (int) $query['X-Amz-Expires'], 1);
        $this->assertSame('application/octet-stream', $query['response-content-type']);
        $this->assertSame(
            'attachment; filename="Resume 100.svg"; filename*=utf-8\'\''.rawurlencode('Résumé 100%.svg'),
            $query['response-content-disposition'],
        );
    }

    /**
     * @param  array<string, bool>  $taskFlags
     */
    private function storedFile(Project $project, AttachmentAudience $audience, string $name, string $mimeType, string $contents, array $taskFlags = []): Attachment
    {
        $task = Task::factory()->for(TaskList::factory()->for($project))->create($taskFlags);
        $attachment = Attachment::factory()->for($task)->forAudience($audience)->create([
            'original_name' => $name,
            'mime_type' => $mimeType,
            'size' => strlen($contents),
        ]);

        Storage::disk('attachments')->put($attachment->path, $contents);

        return $attachment;
    }
}
