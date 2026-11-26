<?php

namespace Tests\Feature\Actions\Comments;

use App\Actions\Comments\UpdateComment;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class UpdateCommentTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_author_edits_their_comment_which_is_sanitized_and_marked_edited(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $comment = Comment::factory()->for($this->taskIn($project))->for($client, 'author')->clientSide()->create();

        app(UpdateComment::class)->handle($client, $comment, '<p>Fixed <a href="javascript:alert(1)">link</a></p>');

        $comment->refresh();
        $this->assertSame('<p>Fixed <a rel="noopener noreferrer nofollow" target="_blank">link</a></p>', $comment->body);
        $this->assertSame('Fixed link', $comment->body_text);
        $this->assertSame(now()->toDateTimeString(), $comment->edited_at?->toDateTimeString());
    }

    public function test_saving_the_same_body_does_not_mark_the_comment_edited(): void
    {
        $comment = Comment::factory()->create(['body' => '<p>Same</p>', 'body_text' => 'Same']);

        app(UpdateComment::class)->handle($comment->author, $comment, '<p>Same</p>');

        $this->assertNull($comment->refresh()->edited_at);
    }

    public function test_rejects_an_empty_body_on_a_comment_without_files(): void
    {
        $comment = Comment::factory()->create(['body' => '<p>Keep</p>', 'body_text' => 'Keep']);

        $this->expectException(ValidationException::class);

        try {
            app(UpdateComment::class)->handle($comment->author, $comment, '<p></p>');
        } finally {
            $this->assertSame('<p>Keep</p>', $comment->refresh()->body);
        }
    }

    public function test_allows_an_empty_body_on_a_comment_with_files(): void
    {
        $comment = Comment::factory()->create();
        Attachment::factory()->forComment($comment)->create();

        app(UpdateComment::class)->handle($comment->author, $comment, '');

        $this->assertSame('', $comment->refresh()->body);
    }

    public function test_forbids_editing_someone_elses_comment(): void
    {
        $project = Project::factory()->create();
        $comment = Comment::factory()->for($this->taskIn($project))->clientSide()->create(['body' => '<p>Theirs</p>']);

        $this->assertDeniedAsForbidden(fn () => app(UpdateComment::class)->handle($this->userOfType(UserType::Client, $project), $comment, '<p>Mine</p>'));
        $this->assertSame('<p>Theirs</p>', $comment->refresh()->body);
    }

    public function test_hides_a_comment_on_the_other_side(): void
    {
        $project = Project::factory()->create();
        $comment = Comment::factory()->for($this->taskIn($project))->subcontractorSide()->create();

        $this->assertDeniedAsNotFound(fn () => app(UpdateComment::class)->handle($this->userOfType(UserType::Client, $project), $comment, '<p>Mine</p>'));
    }
}
