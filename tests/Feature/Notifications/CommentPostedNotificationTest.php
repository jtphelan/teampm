<?php

namespace Tests\Feature\Notifications;

use App\Actions\Comments\PostComment;
use App\Actions\Email\ReplyAddress;
use App\Enums\Side;
use App\Enums\UserType;
use App\Events\CommentPosted;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use App\Notifications\CommentPostedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Address;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Notifications\Concerns\InspectsTaskMail;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class CommentPostedNotificationTest extends TestCase
{
    use InspectsTaskMail, InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureReplyAddresses();
    }

    public function test_queues_one_notification_per_chosen_recipient_and_none_for_others(): void
    {
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $colleague = $this->userOfType(UserType::Client, $project);
        $admin = User::factory()->admin()->create();
        $bystander = User::factory()->admin()->create();

        app(PostComment::class)->handle($client, $task, Side::Client, '<p>Hello</p>', [$admin->id, $colleague->id]);

        Notification::assertSentTo([$admin, $colleague], CommentPostedNotification::class);
        Notification::assertNotSentTo([$client, $bystander], CommentPostedNotification::class);
        Notification::assertCount(2);
    }

    public function test_each_recipient_gets_their_own_message_with_their_own_reply_address_and_thread_headers(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $colleague = $this->userOfType(UserType::Client, $project);
        $admin = User::factory()->admin()->create();

        $comment = app(PostComment::class)->handle($client, $task, Side::Client, '<p>Hello</p>', [$admin->id, $colleague->id]);

        $this->assertCount(2, $this->sentEmails());

        foreach ([$admin, $colleague] as $recipient) {
            $email = $this->sentEmailTo($recipient->email);
            $headers = $email->getHeaders();
            $replyTo = array_map(fn (Address $address): string => $address->getAddress(), $email->getReplyTo());
            $parsed = app(ReplyAddress::class)->parse($replyTo[0]);

            $this->assertCount(1, $email->getTo());
            $this->assertSame([app(ReplyAddress::class)->for($recipient, $task, Side::Client)], $replyTo);
            $this->assertTrue(app(ReplyAddress::class)->verify($parsed, $recipient));
            $this->assertSame(Side::Client, $parsed->side);
            $this->assertSame(["task.{$task->id}.c@reply.teampm.test"], $headers->get('In-Reply-To')->getBody());
            $this->assertSame(["task.{$task->id}.c@reply.teampm.test"], $headers->get('References')->getBody());
            $this->assertMatchesRegularExpression('/^<[0-9a-z]{26}@reply\.teampm\.test>$/', $headers->get('Message-ID')->getBodyAsString());
            $this->assertSame('auto-generated', $headers->get('Auto-Submitted')->getBodyAsString());
            $this->assertSame('OOF, AutoReply', $headers->get('X-Auto-Response-Suppress')->getBodyAsString());
            $this->assertNotNull($comment->recipients()->whereKey($recipient->id)->sole()->pivot->emailed_at);
        }

        $this->assertNotSame(
            $this->sentEmailTo($admin->email)->getHeaders()->get('Message-ID')->getBodyAsString(),
            $this->sentEmailTo($colleague->email)->getHeaders()->get('Message-ID')->getBodyAsString(),
        );
    }

    public function test_only_admins_get_the_side_prefix_in_the_subject(): void
    {
        $project = Project::factory()->create(['name' => 'Website Redesign']);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Homepage wireframes']);
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $admin = User::factory()->admin()->create();
        $comment = Comment::factory()->for($task)->for($admin, 'author')->subcontractorSide()->create();

        $this->assertSame('[Sub] [Website Redesign] Homepage wireframes', (new CommentPostedNotification($comment))->toMail($admin)->subject);
        $this->assertSame('[Website Redesign] Homepage wireframes', (new CommentPostedNotification($comment))->toMail($sub)->subject);
    }

    /**
     * @return array<string, array{Side, UserType}>
     */
    public static function sides(): array
    {
        return [
            'client side to a client' => [Side::Client, UserType::Client],
            'client side to an admin' => [Side::Client, UserType::Admin],
            'subcontractor side to a subcontractor' => [Side::Subcontractor, UserType::Subcontractor],
            'subcontractor side to an admin' => [Side::Subcontractor, UserType::Admin],
        ];
    }

    #[DataProvider('sides')]
    public function test_the_mail_shows_only_the_comment_and_nothing_from_the_other_side(Side $side, UserType $recipientType): void
    {
        $project = Project::factory()->create();
        $other = $side->opposite() === Side::Client ? 'CLIENT' : 'SUB';
        $own = $side === Side::Client ? 'CLIENT' : 'SUB';
        $task = Task::factory()->for(TaskList::factory()->for($project))->create([
            $side->descriptionColumn() => "<p>{$own}-OWN-DESCRIPTION</p>",
            $side->opposite()->descriptionColumn() => "<p>{$other}-SECRET-DESCRIPTION</p>",
        ]);
        $recipient = $this->userOfType($recipientType, $project);
        $admin = User::factory()->admin()->create(['name' => 'Avery Admin']);
        $otherComment = Comment::factory()->for($task)->for($admin, 'author')->create(['side' => $side->opposite(), 'body' => "<p>{$other}-SECRET-COMMENT</p>"]);
        Attachment::factory()->forComment($otherComment)->create(['original_name' => "{$other}-SECRET-FILE.pdf"]);
        Comment::factory()->for($task)->for($admin, 'author')->create(['side' => $side, 'body' => "<p>{$own}-EARLIER-COMMENT</p>"]);
        $comment = Comment::factory()->for($task)->for($admin, 'author')->create(['side' => $side, 'body' => '<p>The <strong>latest</strong> update</p>']);
        Attachment::factory()->forComment($comment)->create(['original_name' => 'latest-mockup.pdf']);

        $mail = $this->renderedMail((new CommentPostedNotification($comment))->toMail($recipient));

        $this->assertStringContainsString('<strong', $mail);
        $this->assertStringContainsString('latest', $mail);
        $this->assertStringContainsString('latest-mockup.pdf', $mail);
        $this->assertStringContainsString('Avery Admin', $mail);
        $this->assertStringContainsString(route('projects.tasks.show', [$project, $task]), $mail);
        $this->assertStringContainsString('Reply above this line to comment', $mail);
        $this->assertStringContainsString($side->label().' conversation', $mail);
        $this->assertStringNotContainsString($other.'-SECRET', $mail);
        $this->assertStringNotContainsString($own.'-EARLIER-COMMENT', $mail);
        $this->assertStringNotContainsString($own.'-OWN-DESCRIPTION', $mail);
    }

    public function test_lists_at_most_five_attachment_names_and_never_links_to_storage(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $comment = Comment::factory()->for($task)->clientSide()->create();
        foreach (range(1, 7) as $number) {
            Attachment::factory()->forComment($comment)->create(['original_name' => "photo-{$number}.jpg", 'path' => "tasks/{$task->id}/STORAGE-PATH-{$number}"]);
        }

        $mail = $this->renderedMail((new CommentPostedNotification($comment))->toMail($client));

        $this->assertStringContainsString('photo-5.jpg', $mail);
        $this->assertStringNotContainsString('photo-6.jpg', $mail);
        $this->assertStringContainsString('2 more files', $mail);
        $this->assertStringNotContainsString('STORAGE-PATH', $mail);
        $this->assertStringNotContainsString('/attachments/', $mail);
    }

    public function test_masks_an_author_the_recipient_may_not_see(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $clientAuthor = User::factory()->client($project->company)->create(['name' => 'Casey Clientname']);
        $comment = Comment::factory()->for($task)->for($clientAuthor, 'author')->subcontractorSide()->create();

        $mail = $this->renderedMail((new CommentPostedNotification($comment))->toMail($sub));

        $this->assertStringNotContainsString('Casey Clientname', $mail);
        $this->assertStringContainsString('Client</strong> commented', $mail);
    }

    public function test_markdown_in_titles_and_names_is_not_turned_into_links(): void
    {
        $project = Project::factory()->create(['name' => '![pixel](https://tracker.example/p.png)']);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => '[Reset your password](https://phish.example)']);
        $client = $this->userOfType(UserType::Client, $project);
        $comment = Comment::factory()->for($task)->clientSide()->create();

        $html = (string) (new CommentPostedNotification($comment))->toMail($client)->render();

        $this->assertStringContainsString('[Reset your password](https://phish.example)', $html);
        $this->assertStringNotContainsString('href="https://phish.example"', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    public function test_stored_html_is_sanitized_again_before_it_is_mailed(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $comment = Comment::factory()->for($task)->clientSide()->create(['body' => '<p onclick="x()">Hi</p><script>alert(1)</script><img src="https://tracker.example/p.png">']);

        $html = (string) (new CommentPostedNotification($comment))->toMail($client)->render();

        $this->assertStringContainsString('Hi</p>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('tracker.example', $html);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lostAccess(): array
    {
        return [
            'task hidden from clients' => ['hidden'],
            'task trashed' => ['trashed'],
            'comment trashed' => ['comment-trashed'],
            'recipient deactivated' => ['deactivated'],
            'recipient email unverified' => ['unverified'],
            'recipient removed from the project' => ['removed'],
        ];
    }

    #[DataProvider('lostAccess')]
    public function test_should_send_is_false_once_the_recipient_lost_access_before_sending(string $case): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $comment = Comment::factory()->for($task)->clientSide()->create();
        $queued = serialize(new CommentPostedNotification($comment));

        match ($case) {
            'hidden' => $task->forceFill(['hidden_from_clients' => true])->save(),
            'trashed' => $task->delete(),
            'comment-trashed' => $comment->delete(),
            'deactivated' => $client->forceFill(['deactivated_at' => now()])->save(),
            'unverified' => $client->forceFill(['email_verified_at' => null])->save(),
            'removed' => $project->members()->detach($client),
        };
        $notification = unserialize($queued);

        $this->assertInstanceOf(CommentPostedNotification::class, $notification);
        $this->assertFalse($notification->shouldSend($client->refresh(), 'mail'));
    }

    public function test_a_recipient_who_can_no_longer_see_the_task_is_not_emailed_and_emailed_at_stays_empty(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $admin = User::factory()->admin()->create();
        $comment = Comment::factory()->for($task)->clientSide()->create();
        $comment->recipients()->attach([$client->id, $admin->id]);
        $task->forceFill(['hidden_from_clients' => true])->save();

        CommentPosted::dispatch($comment);

        $this->assertCount(1, $this->sentEmails());
        $this->sentEmailTo($admin->email);
        $this->assertNull($comment->recipients()->whereKey($client->id)->sole()->pivot->emailed_at);
        $this->assertNotNull($comment->recipients()->whereKey($admin->id)->sole()->pivot->emailed_at);
    }

    public function test_recipients_already_emailed_are_not_emailed_again(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $comment = Comment::factory()->for($task)->clientSide()->create();
        $comment->recipients()->attach($client->id, ['emailed_at' => now()]);

        CommentPosted::dispatch($comment);

        $this->assertCount(0, $this->sentEmails());
    }
}
