<?php

namespace Tests\Feature\Actions\Comments;

use App\Actions\Comments\PostComment;
use App\Enums\AttachmentAudience;
use App\Enums\CommentSource;
use App\Enums\Side;
use App\Enums\UserType;
use App\Events\CommentPosted;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\InboundEmail;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Database\Factories\AttachmentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class PostCommentTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_client_posts_a_sanitized_comment_and_notifies_the_chosen_users_but_never_themselves(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $admin = User::factory()->admin()->create();
        Event::fake([CommentPosted::class]);

        $comment = app(PostComment::class)->handle(
            $client,
            $task,
            Side::Client,
            '<p onclick="steal()">Hello <strong>team</strong><script>alert(1)</script></p>',
            [$admin->id, $client->id],
        );

        $comment->refresh();
        $this->assertSame($task->id, $comment->task_id);
        $this->assertSame($client->id, $comment->author_id);
        $this->assertSame(Side::Client, $comment->side);
        $this->assertSame(CommentSource::Web, $comment->source);
        $this->assertSame('<p>Hello <strong>team</strong></p>', $comment->body);
        $this->assertSame('Hello team', $comment->body_text);
        $this->assertNull($comment->transferred_from_id);
        $this->assertSame([$admin->id], $comment->recipients()->pluck('users.id')->all());
        Event::assertDispatched(CommentPosted::class, fn (CommentPosted $event): bool => $event->comment->is($comment));
    }

    /**
     * @return array<string, array{UserType, Side}>
     */
    public static function otherSides(): array
    {
        return [
            'client on the subcontractor side' => [UserType::Client, Side::Subcontractor],
            'subcontractor on the client side' => [UserType::Subcontractor, Side::Client],
        ];
    }

    #[DataProvider('otherSides')]
    public function test_hides_the_other_side_from_members(UserType $type, Side $side): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);

        $this->assertDeniedAsNotFound(fn () => app(PostComment::class)->handle($this->userOfType($type, $project), $task, $side, '<p>Hi</p>'));
        $this->assertDatabaseCount('comments', 0);
    }

    public function test_rejects_a_subcontractor_notifying_a_client_and_posts_nothing(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $client = $this->userOfType(UserType::Client, $project);
        Event::fake([CommentPosted::class]);

        try {
            app(PostComment::class)->handle($subcontractor, $task, Side::Subcontractor, '<p>Done</p>', [$client->id]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('notify', $exception->errors());
        }

        $this->assertDatabaseCount('comments', 0);
        $this->assertDatabaseCount('comment_recipients', 0);
        Event::assertNotDispatched(CommentPosted::class);
    }

    public function test_mentioning_someone_who_can_see_the_side_notifies_them_without_choosing_them(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $colleague = User::factory()->client($project->company)->create(['name' => 'Casey Client']);
        $project->members()->attach($colleague);
        Event::fake([CommentPosted::class]);

        $comment = app(PostComment::class)->handle($client, $task, Side::Client, '<p>Over to you, <mark>@Casey Client</mark></p>', []);

        $this->assertSame([$colleague->id], $comment->recipients()->pluck('users.id')->all());
    }

    public function test_a_subcontractor_naming_a_client_notifies_nobody(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $client = User::factory()->client($project->company)->create(['name' => 'Casey Client']);
        $project->members()->attach($client);
        Event::fake([CommentPosted::class]);

        $comment = app(PostComment::class)->handle($subcontractor, $task, Side::Subcontractor, '<p>Ask <mark>@Casey Client</mark></p>', []);

        $this->assertSame([], $comment->recipients()->pluck('users.id')->all());
    }

    public function test_rejects_an_empty_comment_without_files(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);

        $this->expectException(ValidationException::class);

        try {
            app(PostComment::class)->handle($this->userOfType(UserType::Client, $project), $task, Side::Client, '<p> </p><script>x</script>');
        } finally {
            $this->assertDatabaseCount('comments', 0);
        }
    }

    public function test_rejects_web_comments_past_the_per_author_limit_until_the_window_passes(): void
    {
        Event::fake([CommentPosted::class]);
        $this->freezeTime();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $otherClient = $this->userOfType(UserType::Client, $project);

        foreach (range(1, PostComment::WEB_COMMENTS_PER_WINDOW) as $number) {
            app(PostComment::class)->handle($client, $task, Side::Client, "<p>Comment {$number}</p>");
        }

        try {
            app(PostComment::class)->handle($client, $task, Side::Client, '<p>One too many</p>');
            $this->fail('Expected the comment to be rate limited.');
        } catch (ValidationException $exception) {
            $this->assertSame(['body'], array_keys($exception->errors()));
        }

        app(PostComment::class)->handle($otherClient, $task, Side::Client, '<p>Someone else</p>');
        $this->travel(PostComment::WEB_RATE_LIMIT_SECONDS + 1)->seconds();
        app(PostComment::class)->handle($client, $task, Side::Client, '<p>Later</p>');

        $this->assertSame(PostComment::WEB_COMMENTS_PER_WINDOW + 1, $task->comments()->where('author_id', $client->id)->count());
        $this->assertDatabaseMissing('comments', ['body_text' => 'One too many']);
    }

    public function test_emailed_replies_are_not_held_to_the_web_comment_limit(): void
    {
        Event::fake([CommentPosted::class]);
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        foreach (range(1, PostComment::WEB_COMMENTS_PER_WINDOW) as $number) {
            app(PostComment::class)->handle($client, $task, Side::Client, "<p>Comment {$number}</p>");
        }

        $reply = app(PostComment::class)->handle(
            $client,
            $task,
            Side::Client,
            '<p>Emailed reply</p>',
            source: CommentSource::Email,
            inboundEmail: InboundEmail::factory()->create(),
        );

        $this->assertTrue($reply->exists);
    }

    public function test_stores_uploaded_files_for_the_comments_side(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        $comment = app(PostComment::class)->handle($subcontractor, $task, Side::Subcontractor, '', files: [
            UploadedFile::fake()->createWithContent('notes.txt', 'Notes'),
            ['name' => 'log.txt', 'contents' => 'Log'],
        ]);

        $attachments = $comment->attachments()->orderBy('id')->get();
        $this->assertSame(['notes.txt', 'log.txt'], $attachments->pluck('original_name')->all());
        $this->assertSame([AttachmentAudience::Subcontractor, AttachmentAudience::Subcontractor], $attachments->pluck('audience')->all());
        $this->assertSame([$subcontractor->id, $subcontractor->id], $attachments->pluck('uploader_id')->all());
        Storage::disk('attachments')->assertExists($attachments->pluck('path')->all());
    }

    public function test_a_rejected_file_rolls_back_the_comment_and_the_files_already_stored(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        Event::fake([CommentPosted::class]);

        try {
            app(PostComment::class)->handle($this->userOfType(UserType::Client, $project), $task, Side::Client, '<p>Files</p>', files: [
                ['name' => 'small.txt', 'contents' => 'Small'],
                UploadedFile::fake()->create('huge.bin', 25 * 1024 + 1),
            ]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('files', $exception->errors());
        }

        $this->assertDatabaseCount('comments', 0);
        $this->assertDatabaseCount('attachments', 0);
        $this->assertSame([], Storage::disk('attachments')->allFiles());
        Event::assertNotDispatched(CommentPosted::class);
    }

    public function test_email_reply_is_linked_to_its_inbound_email_and_stays_escaped(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $inboundEmail = InboundEmail::factory()->create();

        $comment = app(PostComment::class)->handle(
            $client,
            $task,
            Side::Client,
            '<p>'.e('Thanks <img src=x onerror=alert(1)>').'</p>',
            source: CommentSource::Email,
            inboundEmail: $inboundEmail,
        );

        $comment->refresh();
        $this->assertSame(CommentSource::Email, $comment->source);
        $this->assertSame($inboundEmail->id, $comment->inbound_email_id);
        $this->assertSame('<p>Thanks &lt;img src&#61;x onerror&#61;alert(1)&gt;</p>', $comment->body);
        $this->assertSame('Thanks <img src=x onerror=alert(1)>', $comment->body_text);
    }

    public function test_admin_transfer_posts_on_the_other_side_and_copies_only_the_chosen_files(): void
    {
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $admin = User::factory()->admin()->create();
        $source = Comment::factory()->for($task)->for($client, 'author')->clientSide()->create();
        $chosen = $this->storedAttachment(Attachment::factory()->forComment($source), 'chosen.pdf', 'chosen bytes');
        $notChosen = $this->storedAttachment(Attachment::factory()->forComment($source), 'private.pdf', 'private bytes');
        $otherComment = Comment::factory()->for($task)->clientSide()->create();
        $foreign = $this->storedAttachment(Attachment::factory()->forComment($otherComment), 'foreign.pdf', 'foreign bytes');

        $comment = app(PostComment::class)->handle(
            $admin,
            $task,
            Side::Subcontractor,
            '<p>Edited for the subs</p>',
            transferredFrom: $source,
            copyAttachmentIds: [$chosen->id, $foreign->id],
        );

        $comment->refresh();
        $this->assertSame(Side::Subcontractor, $comment->side);
        $this->assertSame($admin->id, $comment->author_id);
        $this->assertSame($source->id, $comment->transferred_from_id);

        $copies = $comment->attachments()->get();
        $this->assertCount(1, $copies);
        $copy = $copies->sole();
        $this->assertSame('chosen.pdf', $copy->original_name);
        $this->assertSame(AttachmentAudience::Subcontractor, $copy->audience);
        $this->assertSame($admin->id, $copy->uploader_id);
        $this->assertNotSame($chosen->path, $copy->path);
        $this->assertStringStartsWith('tasks/'.$task->id.'/', $copy->path);
        $this->assertSame('chosen bytes', Storage::disk('attachments')->get($copy->path));

        $this->assertSame(AttachmentAudience::Client, $chosen->refresh()->audience);
        $this->assertSame($source->id, $chosen->comment_id);
        $this->assertSame($source->id, $notChosen->refresh()->comment_id);
        $this->assertSame($otherComment->id, $foreign->refresh()->comment_id);
        $this->assertDatabaseCount('attachments', 4);
    }

    /**
     * @return array<string, array{Side}>
     */
    public static function subcontractorTransferTargets(): array
    {
        return [
            'to the client side' => [Side::Client],
            'onto their own side' => [Side::Subcontractor],
        ];
    }

    #[DataProvider('subcontractorTransferTargets')]
    public function test_transfer_by_a_non_admin_is_denied_as_not_found(Side $side): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $source = Comment::factory()->for($task)->for($subcontractor, 'author')->subcontractorSide()->create();

        $this->assertDeniedAsNotFound(fn () => app(PostComment::class)->handle($subcontractor, $task, $side, '<p>Copy</p>', transferredFrom: $source));
        $this->assertDatabaseCount('comments', 1);
    }

    public function test_rejects_a_transfer_onto_the_same_side(): void
    {
        $task = Task::factory()->create();
        $source = Comment::factory()->for($task)->clientSide()->create();

        $this->expectException(ValidationException::class);

        app(PostComment::class)->handle(User::factory()->admin()->create(), $task, Side::Client, '<p>Copy</p>', transferredFrom: $source);
    }

    public function test_rejects_a_transfer_from_another_task(): void
    {
        $task = Task::factory()->create();
        $source = Comment::factory()->clientSide()->create();

        $this->expectException(ValidationException::class);

        app(PostComment::class)->handle(User::factory()->admin()->create(), $task, Side::Subcontractor, '<p>Copy</p>', transferredFrom: $source);
    }

    public function test_rejects_copying_files_without_a_transfer(): void
    {
        $task = Task::factory()->create();
        $attachment = Attachment::factory()->for($task)->create();

        $this->expectException(ValidationException::class);

        app(PostComment::class)->handle(User::factory()->admin()->create(), $task, Side::Subcontractor, '<p>Hi</p>', copyAttachmentIds: [$attachment->id]);
    }

    private function storedAttachment(AttachmentFactory $factory, string $name, string $contents): Attachment
    {
        $attachment = $factory->create(['original_name' => $name]);
        Storage::disk('attachments')->put($attachment->path, $contents);

        return $attachment;
    }
}
