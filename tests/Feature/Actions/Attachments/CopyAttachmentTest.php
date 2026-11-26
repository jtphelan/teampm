<?php

namespace Tests\Feature\Actions\Attachments;

use App\Actions\Attachments\CopyAttachment;
use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class CopyAttachmentTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_copies_the_object_to_a_new_path_for_another_audience(): void
    {
        Storage::fake('attachments');
        $source = Attachment::factory()->forAudience(AttachmentAudience::Client)->create(['original_name' => 'brief.pdf']);
        Storage::disk('attachments')->put($source->path, 'brief bytes');
        $admin = User::factory()->admin()->create();

        $copy = app(CopyAttachment::class)->handle($admin, $source, AttachmentAudience::Subcontractor);

        $copy->refresh();
        $this->assertNotSame($source->id, $copy->id);
        $this->assertNotSame($source->path, $copy->path);
        $this->assertStringStartsWith('tasks/'.$source->task_id.'/', $copy->path);
        $this->assertSame($source->task_id, $copy->task_id);
        $this->assertSame(AttachmentAudience::Subcontractor, $copy->audience);
        $this->assertSame('brief.pdf', $copy->original_name);
        $this->assertSame($source->checksum_sha256, $copy->checksum_sha256);
        $this->assertSame($admin->id, $copy->uploader_id);
        $this->assertSame('brief bytes', Storage::disk('attachments')->get($copy->path));
        $this->assertSame('brief bytes', Storage::disk('attachments')->get($source->path));
        $this->assertSame(AttachmentAudience::Client, $source->refresh()->audience);
    }

    public function test_non_admin_is_denied_as_not_found(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $source = Attachment::factory()->for($this->taskIn($project))->forAudience(AttachmentAudience::Subcontractor)->create();
        Storage::disk('attachments')->put($source->path, 'bytes');

        $this->assertDeniedAsNotFound(fn () => app(CopyAttachment::class)->handle($subcontractor, $source, AttachmentAudience::Subcontractor));
        $this->assertDatabaseCount('attachments', 1);
        $this->assertSame([$source->path], Storage::disk('attachments')->allFiles());
    }
}
