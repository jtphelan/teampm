<?php

namespace Tests\Feature\Submissions;

use App\Actions\Submissions\SubmitTask;
use App\Enums\AttachmentAudience;
use App\Enums\SubmissionOutcome;
use App\Enums\SubmissionSource;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskSubmission;
use App\Models\User;
use App\Notifications\NewTaskRequestNotification;
use App\Notifications\TaskSubmissionConfirmationNotification;
use App\Notifications\TaskSubmittedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Submissions\Concerns\InteractsWithSubmissions;
use Tests\TestCase;

class SubmitTaskTest extends TestCase
{
    use InteractsWithSubmissions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake(TaskSubmission::FILES_DISK);
        Storage::fake('attachments');
    }

    public function test_a_verified_members_task_is_created_at_once_on_the_client_side(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project);

        $outcome = app(SubmitTask::class)->handle(
            $project,
            SubmissionSource::Form,
            $this->submissionInput($member->email),
            [UploadedFile::fake()->create('brief.pdf', 10)],
            '203.0.113.5',
        );

        $this->assertSame(SubmissionOutcome::Submitted, $outcome);

        $task = Task::query()->sole();
        $this->assertSame('Update the pricing page', $task->title);
        $this->assertTrue($member->is($task->creator));
        $this->assertSame($project->intake_task_list_id, $task->task_list_id);
        $this->assertFalse($task->hidden_from_clients);
        $this->assertTrue($task->hidden_from_subcontractors);
        $this->assertSame('<p>The prices are out of date.</p><p>Please use &lt;b&gt;2027&lt;/b&gt; rates.</p>', $task->client_description);
        $this->assertNull($task->subcontractor_description);

        $attachment = Attachment::query()->sole();
        $this->assertSame('brief.pdf', $attachment->original_name);
        $this->assertSame(AttachmentAudience::Client, $attachment->audience);
        $this->assertTrue($task->is($attachment->task));

        $submission = TaskSubmission::query()->sole();
        $this->assertNotNull($submission->confirmed_at);
        $this->assertSame($task->id, $submission->task_id);
        $this->assertSame('203.0.113.5', $submission->ip_address);
        $this->assertNull($submission->token_hash);

        Notification::assertSentTo($member, TaskSubmittedNotification::class);
        Notification::assertSentTo($project->owner, NewTaskRequestNotification::class);
        Notification::assertSentOnDemandTimes(TaskSubmissionConfirmationNotification::class, 0);
    }

    public function test_a_verified_client_of_the_company_on_an_approved_domain_joins_the_project(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $client = User::factory()->client($project->company)->create(['email' => 'pat@examplecompany.com']);

        $outcome = app(SubmitTask::class)->handle($project, SubmissionSource::Api, $this->submissionInput('pat@examplecompany.com'));

        $this->assertSame(SubmissionOutcome::Submitted, $outcome);
        $this->assertTrue($project->members()->whereKey($client->id)->exists());
        $this->assertTrue($client->is(Task::query()->sole()->creator));
    }

    public function test_a_new_address_waits_for_confirmation_with_its_files_held(): void
    {
        $this->freezeSecond();
        $project = $this->acceptingProject(['examplecompany.com']);

        $outcome = app(SubmitTask::class)->handle(
            $project,
            SubmissionSource::Form,
            $this->submissionInput('New.Person@ExampleCompany.com'),
            [UploadedFile::fake()->create('brief.pdf', 10)],
        );

        $this->assertSame(SubmissionOutcome::ConfirmationSent, $outcome);
        $this->assertSame(0, Task::query()->count());
        $this->assertFalse(User::query()->where('email', 'new.person@examplecompany.com')->exists());

        $submission = TaskSubmission::query()->sole();
        $this->assertSame('new.person@examplecompany.com', $submission->email);
        $this->assertNull($submission->confirmed_at);
        $this->assertTrue(now()->addHours(SubmitTask::CONFIRM_WITHIN_HOURS)->equalTo($submission->expires_at));
        $this->assertCount(1, $submission->files ?? []);
        $this->assertSame('brief.pdf', $submission->files[0]['name']);
        Storage::disk(TaskSubmission::FILES_DISK)->assertExists($submission->files[0]['path']);

        $token = $this->confirmationTokenSentTo('new.person@examplecompany.com');
        $this->assertSame(hash('sha256', $token), $submission->token_hash);
        Notification::assertNothingSentTo($project->owner);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedAddresses(): array
    {
        return [
            'unknown address on another domain' => ['stranger'],
            'subcontractor member' => ['subcontractor'],
        ];
    }

    #[DataProvider('refusedAddresses')]
    public function test_a_refused_address_gets_one_generic_message_and_nothing_is_kept(string $sender): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $email = $sender === 'stranger'
            ? 'someone@elsewhere.test'
            : tap(User::factory()->subcontractor()->create(), fn (User $sub) => $project->members()->attach($sub))->email;

        try {
            app(SubmitTask::class)->handle($project, SubmissionSource::Form, $this->submissionInput($email), [UploadedFile::fake()->create('brief.pdf', 10)]);
            $this->fail('The address should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                [__('This email address can’t send requests to this project. Use your work email address.')],
                $exception->errors()['email'],
            );
        }

        $this->assertSame(0, TaskSubmission::query()->count());
        $this->assertSame([], Storage::disk(TaskSubmission::FILES_DISK)->allFiles());
        Notification::assertNothingSent();
    }

    /**
     * @return array<string, array{callable(Project): void}>
     */
    public static function projectsNotTakingSubmissions(): array
    {
        return [
            'switched off' => [fn (Project $project) => $project->forceFill(['accepts_submissions' => false])->save()],
            'archived' => [fn (Project $project) => $project->forceFill(['archived_at' => now()])->save()],
            'intake list hidden from clients' => [fn (Project $project) => $project->intakeList?->forceFill(['hidden_from_clients' => true])->save()],
            'intake list deleted' => [fn (Project $project) => $project->intakeList?->delete()],
        ];
    }

    /**
     * @param  callable(Project): void  $change
     */
    #[DataProvider('projectsNotTakingSubmissions')]
    public function test_a_project_not_taking_submissions_is_not_found(callable $change): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project);
        $change($project);

        $this->expectException(NotFoundHttpException::class);

        app(SubmitTask::class)->handle($project->fresh() ?? $project, SubmissionSource::Form, $this->submissionInput($member->email));
    }

    public function test_input_is_validated(): void
    {
        $project = $this->acceptingProject();
        $files = array_map(fn (int $index) => UploadedFile::fake()->create("file-{$index}.txt", 1), range(1, SubmitTask::MAX_FILES + 1));

        try {
            app(SubmitTask::class)->handle($project, SubmissionSource::Form, ['email' => 'not-an-email', 'name' => '', 'title' => ''], $files);
            $this->fail('The input should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertEqualsCanonicalizing(['email', 'name', 'title', 'attachments'], array_keys($exception->errors()));
        }

        $this->assertSame(0, TaskSubmission::query()->count());
    }

    public function test_one_address_can_send_ten_requests_an_hour(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project);

        foreach (range(1, 10) as $attempt) {
            app(SubmitTask::class)->handle($project, SubmissionSource::Api, $this->submissionInput($member->email, "Request {$attempt}"));
        }

        try {
            app(SubmitTask::class)->handle($project, SubmissionSource::Api, $this->submissionInput($member->email, 'One too many'));
            $this->fail('The eleventh request should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $this->assertSame(10, Task::query()->count());
    }

    public function test_a_new_address_is_sent_at_most_three_confirmation_links_an_hour(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);

        foreach (range(1, 3) as $attempt) {
            app(SubmitTask::class)->handle($project, SubmissionSource::Form, $this->submissionInput('new@examplecompany.com', "Request {$attempt}"));
        }

        try {
            app(SubmitTask::class)->handle($project, SubmissionSource::Form, $this->submissionInput('new@examplecompany.com', 'One too many'));
            $this->fail('The fourth confirmation should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                [__('We’ve already emailed this address several confirmation links. Check your inbox, or try again in an hour.')],
                $exception->errors()['email'],
            );
        }

        Notification::assertSentOnDemandTimes(TaskSubmissionConfirmationNotification::class, 3);
        $this->assertSame(3, TaskSubmission::query()->count());
    }

    public function test_the_form_limits_requests_per_ip_address_but_the_api_does_not(): void
    {
        $project = $this->acceptingProject();
        $members = User::factory()->client($project->company)->count(3)->create();
        $project->members()->attach($members);

        foreach (range(1, 20) as $attempt) {
            app(SubmitTask::class)->handle($project, SubmissionSource::Form, $this->submissionInput($members[$attempt % 2]->email, "Form {$attempt}"), [], '203.0.113.5');
        }

        try {
            app(SubmitTask::class)->handle($project, SubmissionSource::Form, $this->submissionInput($members[2]->email), [], '203.0.113.5');
            $this->fail('The form should have refused the address after 20 requests from one IP address.');
        } catch (ValidationException) {
        }

        $outcome = app(SubmitTask::class)->handle($project, SubmissionSource::Api, $this->submissionInput($members[2]->email), [], '203.0.113.5');

        $this->assertSame(SubmissionOutcome::Submitted, $outcome);
    }
}
