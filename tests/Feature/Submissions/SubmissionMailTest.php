<?php

namespace Tests\Feature\Submissions;

use App\Actions\Comments\NotifiableUsers;
use App\Actions\Comments\PostComment;
use App\Actions\Email\ReplyAddress;
use App\Actions\Submissions\ConfirmSubmission;
use App\Actions\Submissions\SubmitTask;
use App\Enums\CommentSource;
use App\Enums\Side;
use App\Enums\SubmissionSource;
use App\Models\Comment;
use App\Models\Task;
use App\Models\TaskSubmission;
use App\Models\User;
use App\Notifications\TaskSubmissionConfirmationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\Feature\Email\Concerns\InteractsWithInboundEmail;
use Tests\Feature\Notifications\Concerns\InspectsTaskMail;
use Tests\Feature\Submissions\Concerns\InteractsWithSubmissions;
use Tests\TestCase;

class SubmissionMailTest extends TestCase
{
    use InspectsTaskMail, InteractsWithInboundEmail, InteractsWithSubmissions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureReplyAddresses();
        Storage::fake(TaskSubmission::FILES_DISK);
        Storage::fake('attachments');
    }

    public function test_the_confirmation_email_carries_the_link_and_only_what_was_typed(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);

        app(SubmitTask::class)->handle($project, SubmissionSource::Form, $this->submissionInput('new@examplecompany.com', 'Update <b>pricing</b>'));

        $email = $this->sentEmailTo('new@examplecompany.com');
        $html = (string) $email->getHtmlBody();
        $this->assertSame('Confirm your request to Website Redesign', $email->getSubject());
        $this->assertSame('auto-generated', $email->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
        $this->assertStringContainsString(url('/submit/confirm/'), $html);
        $this->assertStringContainsString('Update &lt;b&gt;pricing&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('2027', $html);
        $this->assertSame([], $email->getReplyTo());
    }

    public function test_a_confirmation_that_is_no_longer_pending_is_not_sent(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $submission = $this->submissionWithToken($project, 'pending-token', attributes: ['email' => 'new@examplecompany.com']);
        $notification = new TaskSubmissionConfirmationNotification($submission, 'pending-token');

        $this->assertTrue($notification->shouldSend($submission, 'mail'));

        $submission->forceFill(['confirmed_at' => now()])->save();

        $this->assertFalse($notification->shouldSend($submission, 'mail'));
    }

    public function test_a_passwordless_requester_is_acknowledged_with_a_reply_address_and_a_set_password_link(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $this->submissionWithToken($project, 'pending-token', attributes: ['email' => 'new@examplecompany.com', 'title' => 'Update the pricing page']);

        $task = app(ConfirmSubmission::class)->handle('pending-token');

        $requester = User::query()->where('email', 'new@examplecompany.com')->sole();
        $email = $this->sentEmailTo('new@examplecompany.com');
        $html = (string) $email->getHtmlBody();
        $this->assertSame('[Website Redesign] Update the pricing page', $email->getSubject());
        $this->assertSame(
            [app(ReplyAddress::class)->for($requester, $task, Side::Client)],
            array_map(fn (Address $address): string => $address->getAddress(), $email->getReplyTo()),
        );
        $this->assertStringContainsString(__('Set a password to view it online'), $html);
        $this->assertStringContainsString(route('password.request'), $html);
        $this->assertStringNotContainsString(__('View task'), $html);
    }

    public function test_a_member_with_a_password_is_acknowledged_with_a_link_to_the_task(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project);

        app(SubmitTask::class)->handle($project, SubmissionSource::Api, $this->submissionInput($member->email));

        $task = Task::query()->sole();
        $html = (string) $this->sentEmailTo($member->email)->getHtmlBody();
        $this->assertStringContainsString(__('View task'), $html);
        $this->assertStringContainsString(route('projects.tasks.show', [$project, $task]), $html);
        $this->assertStringNotContainsString(route('password.request'), $html);
    }

    public function test_an_admin_reply_reaches_the_requester_by_default_and_their_emailed_answer_becomes_a_client_comment(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $this->submissionWithToken($project, 'pending-token', attributes: ['email' => 'new@examplecompany.com']);
        $task = app(ConfirmSubmission::class)->handle('pending-token');
        $requester = User::query()->where('email', 'new@examplecompany.com')->sole();
        $admin = $project->owner;
        $this->assertInstanceOf(User::class, $admin);

        $defaults = app(NotifiableUsers::class)->defaultsFor($task, Side::Client, $admin);
        app(PostComment::class)->handle($admin, $task, Side::Client, '<p>On it, thanks!</p>', $defaults->modelKeys());

        $commentEmail = $this->sentEmails()
            ->filter(fn (Email $email): bool => $email->getTo()[0]->getAddress() === $requester->email)
            ->last();
        $this->assertInstanceOf(Email::class, $commentEmail);
        $this->assertStringContainsString('On it, thanks!', (string) $commentEmail->getHtmlBody());
        $this->assertStringContainsString(route('password.request'), (string) $commentEmail->getHtmlBody());

        $this->processInbound($this->replyPayload($requester, $task, Side::Client));

        $reply = Comment::query()->where('author_id', $requester->id)->sole();
        $this->assertSame(Side::Client, $reply->side);
        $this->assertSame(CommentSource::Email, $reply->source);
        $this->assertSame($task->id, $reply->task_id);
    }

    public function test_a_requester_who_signed_up_with_a_plus_address_can_answer_from_their_mailbox(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $this->submissionWithToken($project, 'pending-token', attributes: ['email' => 'jamie+requests@examplecompany.com']);
        $task = app(ConfirmSubmission::class)->handle('pending-token');
        $requester = User::query()->where('email', 'jamie+requests@examplecompany.com')->sole();

        $this->processInbound($this->replyPayload($requester, $task, Side::Client, from: 'jamie@examplecompany.com'));

        $reply = Comment::query()->where('author_id', $requester->id)->sole();
        $this->assertSame(CommentSource::Email, $reply->source);
        $this->assertSame($task->id, $reply->task_id);
    }
}
