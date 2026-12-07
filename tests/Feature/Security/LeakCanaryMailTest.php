<?php

namespace Tests\Feature\Security;

use App\Actions\Comments\PostComment;
use App\Actions\Email\ReplyAddress;
use App\Actions\Tasks\CreateTask;
use App\Actions\Tasks\SyncTaskAssignees;
use App\Enums\CommentSource;
use App\Enums\Side;
use App\Models\Comment;
use App\Models\User;
use App\Notifications\CommentPostedNotification;
use App\Notifications\NewTaskRequestNotification;
use App\Notifications\TaskAssignedNotification;
use App\Notifications\TaskSubmittedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\Feature\Email\Concerns\InteractsWithInboundEmail;
use Tests\Feature\Notifications\Concerns\InspectsTaskMail;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * Release gate: task mail sent to a client or subcontractor carries only their own side, in the subject, both bodies
 * and every header, and replies to it can only ever land on that side.
 */
class LeakCanaryMailTest extends TestCase
{
    use InspectsTaskMail, InteractsWithInboundEmail, InteractsWithLeakCanaries, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureReplyAddresses();
    }

    #[DataProvider('viewers')]
    public function test_comment_mail_carries_only_the_recipients_side(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $side = $fixture->sideOf($viewer);

        app(PostComment::class)->handle($fixture->admin, $fixture->sharedTask, $side, '<p>Mailed update for your side</p>', [$viewer->id], [
            ['name' => 'mailed-mockup.pdf', 'contents' => 'mockup'],
        ]);

        $email = $this->sentEmailTo($viewer->email);
        $this->assertNoCanaries($this->everythingIn($email), $fixture->canariesHiddenFrom($viewer), "{$role}: comment mail");
        $this->assertStringContainsString('Mailed update for your side', (string) $email->getHtmlBody());
        $this->assertStringContainsString('mailed-mockup.pdf', (string) $email->getHtmlBody());
        $this->assertRepliesGoToTheRecipientsSide($email, $viewer, $side);
    }

    public function test_comment_mail_from_a_fellow_subcontractor_names_them_and_nothing_of_the_client_side(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        app(PostComment::class)->handle($fixture->otherSubcontractor, $fixture->sharedTask, Side::Subcontractor, '<p>Fallback is done</p>', [$fixture->subcontractor->id]);

        $email = $this->sentEmailTo($fixture->subcontractor->email);
        $this->assertNoCanaries($this->everythingIn($email), $fixture->canariesHiddenFrom($fixture->subcontractor), 'subcontractor: comment mail from a fellow subcontractor');
        $this->assertStringContainsString('Yara SUBSECRET-COLLEAGUE-NAME', (string) $email->getHtmlBody());
    }

    #[DataProvider('viewers')]
    public function test_assignment_mail_carries_only_the_recipients_side(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $fixture->sharedTask->assignees()->detach($viewer);
        $assigneeIds = [...$fixture->sharedTask->assignees()->pluck('users.id')->all(), $viewer->id];

        app(SyncTaskAssignees::class)->handle($fixture->admin, $fixture->sharedTask, $assigneeIds);

        $email = $this->sentEmailTo($viewer->email);
        $this->assertNoCanaries($this->everythingIn($email), $fixture->canariesHiddenFrom($viewer), "{$role}: assignment mail");
        $this->assertStringContainsString($fixture->ownDescriptionCanary($viewer), (string) $email->getHtmlBody());
        $this->assertRepliesGoToTheRecipientsSide($email, $viewer, $fixture->sideOf($viewer));
    }

    #[DataProvider('viewers')]
    public function test_new_task_request_mail_carries_only_the_creators_side(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        $mail = (new NewTaskRequestNotification($fixture->sharedTask, $fixture->sideOf($viewer), $viewer))->toMail($viewer);

        $this->assertNoCanaries($this->renderedMail($mail), $fixture->canariesHiddenFrom($viewer), "{$role}: new task request mail");
        $this->assertStringContainsString($fixture->ownDescriptionCanary($viewer), $this->renderedMail($mail));
        $this->assertSame([[app(ReplyAddress::class)->for($viewer, $fixture->sharedTask, $fixture->sideOf($viewer)), null]], $mail->replyTo);
    }

    #[DataProvider('viewers')]
    public function test_a_task_the_viewer_creates_emails_only_the_owner_about_the_viewers_side(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        app(CreateTask::class)->handle($viewer, $fixture->sharedList, ['title' => 'Requested by the viewer']);

        $this->assertSame([$fixture->admin->email], $this->sentEmails()->map(fn (Email $email): string => $email->getTo()[0]->getAddress())->all());
        $this->assertNoCanaries($this->everythingIn($this->sentEmailTo($fixture->admin->email)), $fixture->canariesHiddenFrom($viewer), "{$role}: new task request mail to the owner");
    }

    #[DataProvider('viewers')]
    public function test_no_task_mail_is_sent_to_the_viewer_about_the_other_side_or_a_hidden_task(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $otherSide = $fixture->sideOf($viewer)->opposite();
        $hiddenTaskComment = $fixture->comments[$viewer->isClient() ? 'client comment on a task hidden from clients' : 'subcontractor comment on a task hidden from subcontractors'];
        $hiddenTask = $viewer->isClient() ? $fixture->taskHiddenFromClients : $fixture->taskHiddenFromSubcontractors;

        $this->assertFalse((new CommentPostedNotification($fixture->otherSideComment($viewer)))->shouldSend($viewer, 'mail'));
        $this->assertFalse((new CommentPostedNotification($hiddenTaskComment))->shouldSend($viewer, 'mail'));
        $this->assertFalse((new TaskAssignedNotification($fixture->sharedTask, $otherSide, $fixture->admin))->shouldSend($viewer, 'mail'));
        $this->assertFalse((new TaskAssignedNotification($hiddenTask, $fixture->sideOf($viewer), $fixture->admin))->shouldSend($viewer, 'mail'));
        $this->assertFalse((new NewTaskRequestNotification($fixture->sharedTask, $otherSide, $fixture->admin))->shouldSend($viewer, 'mail'));
    }

    public function test_the_submission_acknowledgment_carries_only_the_client_side_and_never_goes_to_subcontractors(): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $client = $fixture->viewer('client');
        $subcontractor = $fixture->viewer('subcontractor');

        $mail = (new TaskSubmittedNotification($fixture->sharedTask))->toMail($client);

        $this->assertNoCanaries($this->renderedMail($mail), $fixture->canariesHiddenFrom($client), 'client: submission acknowledgment');
        $this->assertStringContainsString($fixture->ownDescriptionCanary($client), $this->renderedMail($mail));
        $this->assertSame([[app(ReplyAddress::class)->for($client, $fixture->sharedTask, Side::Client), null]], $mail->replyTo);
        $this->assertFalse((new TaskSubmittedNotification($fixture->sharedTask))->shouldSend($subcontractor, 'mail'));
    }

    public function test_a_clients_email_reply_lands_on_the_client_side_and_never_reaches_subcontractors(): void
    {
        $fixture = $this->seedLeakCanaryProject();
        Storage::fake('local');
        $reply = 'CLIENTSECRET-EMAIL-REPLY: please call me about the hero.';
        $payload = $this->replyPayload($fixture->client, $fixture->sharedTask, Side::Client, overrides: [
            'StrippedTextReply' => $reply,
            'TextBody' => $reply,
        ]);

        $this->processInbound($payload);

        $comment = Comment::query()->where('source', CommentSource::Email)->sole();
        $this->assertSame(Side::Client, $comment->side);
        $this->assertTrue($comment->author->is($fixture->client));
        $this->assertSame($reply, $comment->body_text);

        $thread = Livewire::actingAs($fixture->subcontractor)->test('comments.thread', ['task' => $fixture->sharedTask]);
        $this->assertComponentHasNoCanaries($thread, $fixture->canariesHiddenFrom($fixture->subcontractor), 'subcontractor: comment thread after a client email reply');
        $this->assertNoCanaries(
            (string) $this->actingAs($fixture->subcontractor)->get(route('projects.tasks.show', [$fixture->project, $fixture->sharedTask]))->getContent(),
            $fixture->canariesHiddenFrom($fixture->subcontractor),
            'subcontractor: task page after a client email reply',
        );
        $this->assertNotContains($fixture->subcontractor->email, $this->sentEmails()->map(fn (Email $email): string => $email->getTo()[0]->getAddress())->all());
    }

    /**
     * The subject, both bodies and every header of a sent email.
     */
    private function everythingIn(Email $email): string
    {
        return implode("\n", [
            (string) $email->getSubject(),
            $email->getHeaders()->toString(),
            (string) $email->getHtmlBody(),
            (string) $email->getTextBody(),
        ]);
    }

    private function assertRepliesGoToTheRecipientsSide(Email $email, User $recipient, Side $side): void
    {
        $replyTo = array_map(fn (Address $address): string => $address->getAddress(), $email->getReplyTo());
        $parsed = app(ReplyAddress::class)->parse($replyTo[0] ?? '');

        $this->assertCount(1, $replyTo);
        $this->assertNotNull($parsed);
        $this->assertSame($side, $parsed->side);
        $this->assertSame($recipient->id, $parsed->userId);
        $this->assertStringContainsString('_'.$side->code().'_'.$recipient->id.'_', $replyTo[0]);
        $this->assertSame(["task.{$parsed->taskId}.{$side->code()}@reply.teampm.test"], $email->getHeaders()->get('In-Reply-To')?->getBody());
    }
}
