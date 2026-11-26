<?php

namespace Tests\Feature\Actions\Attachments;

use App\Actions\Attachments\DeleteAttachment;
use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class DeleteAttachmentTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_uploader_deletes_the_file_and_its_stored_object(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $attachment = Attachment::factory()->for($this->taskIn($project))->for($client, 'uploader')->forAudience(AttachmentAudience::Client)->create();
        Storage::disk('attachments')->put($attachment->path, 'bytes');

        app(DeleteAttachment::class)->handle($client, $attachment);

        $this->assertModelMissing($attachment);
        Storage::disk('attachments')->assertMissing($attachment->path);
    }

    public function test_removes_the_object_only_once_the_transaction_commits(): void
    {
        Storage::fake('attachments');
        $attachment = Attachment::factory()->create();
        Storage::disk('attachments')->put($attachment->path, 'bytes');

        DB::transaction(function () use ($attachment): void {
            app(DeleteAttachment::class)->handle(User::factory()->admin()->create(), $attachment);

            Storage::disk('attachments')->assertExists($attachment->path);
        });

        Storage::disk('attachments')->assertMissing($attachment->path);
    }

    public function test_keeps_the_row_and_object_when_the_transaction_rolls_back(): void
    {
        Storage::fake('attachments');
        $attachment = Attachment::factory()->create();
        Storage::disk('attachments')->put($attachment->path, 'bytes');
        $admin = User::factory()->admin()->create();

        try {
            DB::transaction(function () use ($admin, $attachment): void {
                app(DeleteAttachment::class)->handle($admin, $attachment);

                throw new RuntimeException('Something later failed.');
            });
        } catch (RuntimeException) {
        }

        $this->assertModelExists($attachment);
        Storage::disk('attachments')->assertExists($attachment->path);
    }

    public function test_forbids_deleting_someone_elses_file(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $attachment = Attachment::factory()->for($this->taskIn($project))->forAudience(AttachmentAudience::Client)->create();
        Storage::disk('attachments')->put($attachment->path, 'bytes');

        $this->assertDeniedAsForbidden(fn () => app(DeleteAttachment::class)->handle($this->userOfType(UserType::Client, $project), $attachment));
        $this->assertModelExists($attachment);
        Storage::disk('attachments')->assertExists($attachment->path);
    }
}
