<?php

namespace Tests\Feature\Submissions;

use App\Actions\Submissions\ConfirmSubmission;
use App\Actions\Submissions\RemoveSubmissionDomain;
use App\Actions\Submissions\SubmitTask;
use App\Enums\AttachmentAudience;
use App\Enums\SubmissionSource;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Task;
use App\Models\TaskSubmission;
use App\Models\User;
use App\Notifications\NewTaskRequestNotification;
use App\Notifications\TaskSubmittedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Submissions\Concerns\InteractsWithSubmissions;
use Tests\TestCase;

class ConfirmSubmissionTest extends TestCase
{
    use InteractsWithSubmissions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake(TaskSubmission::FILES_DISK);
        Storage::fake('attachments');
    }

    public function test_confirming_creates_a_passwordless_verified_client_who_joins_the_project(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        app(SubmitTask::class)->handle(
            $project,
            SubmissionSource::Form,
            $this->submissionInput('new.person@examplecompany.com'),
            [UploadedFile::fake()->create('brief.pdf', 10)],
        );
        $heldPath = TaskSubmission::query()->sole()->files[0]['path'] ?? '';

        $task = app(ConfirmSubmission::class)->handle($this->confirmationTokenSentTo('new.person@examplecompany.com'));

        $user = User::query()->where('email', 'new.person@examplecompany.com')->sole();
        $this->assertSame(UserType::Client, $user->type);
        $this->assertSame($project->company_id, $user->company_id);
        $this->assertSame('Jamie Requester', $user->name);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertFalse($user->hasPassword());
        $this->assertTrue($project->members()->whereKey($user->id)->exists());

        $this->assertTrue($user->is($task->creator));
        $this->assertSame($project->intake_task_list_id, $task->task_list_id);
        $this->assertTrue($task->hidden_from_subcontractors);

        $attachment = Attachment::query()->sole();
        $this->assertSame('brief.pdf', $attachment->original_name);
        $this->assertSame(AttachmentAudience::Client, $attachment->audience);
        Storage::disk(TaskSubmission::FILES_DISK)->assertMissing($heldPath);
        Storage::disk(TaskSubmission::FILES_DISK)->assertMissing(dirname($heldPath));

        $submission = TaskSubmission::query()->sole();
        $this->assertNotNull($submission->confirmed_at);
        $this->assertSame($task->id, $submission->task_id);
        $this->assertNull($submission->files);

        Notification::assertSentTo($user, TaskSubmittedNotification::class);
        Notification::assertSentTo($project->owner, NewTaskRequestNotification::class);
    }

    public function test_confirming_verifies_an_unverified_member_without_creating_another_account(): void
    {
        $project = $this->acceptingProject();
        $member = User::factory()->client($project->company)->unverified()->create();
        $project->members()->attach($member);
        app(SubmitTask::class)->handle($project, SubmissionSource::Form, $this->submissionInput($member->email));

        $task = app(ConfirmSubmission::class)->handle($this->confirmationTokenSentTo($member->email));

        $this->assertTrue($member->is($task->creator));
        $this->assertTrue($member->fresh()?->hasVerifiedEmail());
        $this->assertSame(1, User::query()->where('email', $member->email)->count());
    }

    public function test_a_link_can_only_be_confirmed_once(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        app(SubmitTask::class)->handle($project, SubmissionSource::Form, $this->submissionInput('new@examplecompany.com'));
        $token = $this->confirmationTokenSentTo('new@examplecompany.com');
        app(ConfirmSubmission::class)->handle($token);

        try {
            app(ConfirmSubmission::class)->handle($token);
            $this->fail('A confirmed link should be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame([__('This request has already been confirmed.')], $exception->errors()['submission']);
        }

        $this->assertSame(1, Task::query()->count());
    }

    public function test_unknown_and_expired_links_are_refused(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $this->submissionWithToken($project, 'expired-token', TaskSubmission::factory()->expired(), ['email' => 'new@examplecompany.com']);
        $confirm = app(ConfirmSubmission::class);

        $this->assertSame(__('This confirmation link isn’t valid. Check that you opened the whole link from the email.'), $confirm->refusal($confirm->find('unknown-token')));
        $this->assertSame(__('This confirmation link has expired. Please send your request again.'), $confirm->refusal($confirm->find('expired-token')));

        $this->expectException(ValidationException::class);

        try {
            $confirm->handle('expired-token');
        } finally {
            $this->assertSame(0, Task::query()->count());
            $this->assertFalse(User::query()->where('email', 'new@examplecompany.com')->exists());
        }
    }

    public function test_a_domain_removed_before_confirming_refuses_the_link(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        app(SubmitTask::class)->handle($project, SubmissionSource::Form, $this->submissionInput('new@examplecompany.com'));
        $token = $this->confirmationTokenSentTo('new@examplecompany.com');
        app(RemoveSubmissionDomain::class)->handle($project, 'examplecompany.com', User::factory()->admin()->create());

        try {
            app(ConfirmSubmission::class)->handle($token);
            $this->fail('The link should be refused once the domain is no longer approved.');
        } catch (ValidationException $exception) {
            $this->assertSame([__('This email address can no longer send requests to this project.')], $exception->errors()['submission']);
        }

        $this->assertFalse(User::query()->where('email', 'new@examplecompany.com')->exists());
        $this->assertSame(0, Task::query()->count());
    }

    public function test_a_project_that_stopped_taking_requests_refuses_the_link(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $this->submissionWithToken($project, 'pending-token', attributes: ['email' => 'new@examplecompany.com']);
        $project->forceFill(['accepts_submissions' => false])->save();

        $confirm = app(ConfirmSubmission::class);

        $this->assertSame(__('This project isn’t taking requests right now.'), $confirm->refusal($confirm->find('pending-token')));
    }
}
