<?php

namespace Tests\Feature\Actions\Comments;

use App\Actions\Comments\DeleteComment;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class DeleteCommentTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_author_trashes_their_comment_and_its_files_are_deleted_for_good(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $comment = Comment::factory()->for($this->taskIn($project))->for($subcontractor, 'author')->subcontractorSide()->create();
        $attachment = Attachment::factory()->forComment($comment)->for($subcontractor, 'uploader')->create();
        Storage::disk('attachments')->put($attachment->path, 'bytes');

        app(DeleteComment::class)->handle($subcontractor, $comment);

        $this->assertSoftDeleted($comment);
        $this->assertModelMissing($attachment);
        Storage::disk('attachments')->assertMissing($attachment->path);
    }

    public function test_admin_deletes_someone_elses_comment(): void
    {
        $comment = Comment::factory()->clientSide()->create();

        app(DeleteComment::class)->handle(User::factory()->admin()->create(), $comment);

        $this->assertSoftDeleted($comment);
    }

    public function test_forbids_deleting_someone_elses_comment(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $comment = Comment::factory()->for($this->taskIn($project))->clientSide()->create();
        $attachment = Attachment::factory()->forComment($comment)->create();
        Storage::disk('attachments')->put($attachment->path, 'bytes');

        $this->assertDeniedAsForbidden(fn () => app(DeleteComment::class)->handle($this->userOfType(UserType::Client, $project), $comment));
        $this->assertNotSoftDeleted($comment);
        $this->assertModelExists($attachment);
        Storage::disk('attachments')->assertExists($attachment->path);
    }
}
