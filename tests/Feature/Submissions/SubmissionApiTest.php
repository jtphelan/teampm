<?php

namespace Tests\Feature\Submissions;

use App\Actions\Submissions\GenerateSubmissionApiKey;
use App\Actions\Submissions\RevokeSubmissionApiKey;
use App\Http\Middleware\NoIndex;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Submissions\Concerns\InteractsWithSubmissions;
use Tests\TestCase;

class SubmissionApiTest extends TestCase
{
    use InteractsWithSubmissions, RefreshDatabase;

    private const string URL = '/api/v1/submissions';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake(TaskSubmission::FILES_DISK);
        Storage::fake('attachments');
    }

    private function keyFor(Project $project): string
    {
        return app(GenerateSubmissionApiKey::class)->handle($project, User::factory()->admin()->create());
    }

    public function test_a_members_task_is_created_and_the_response_is_not_indexed(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project);

        $this->withToken($this->keyFor($project))
            ->postJson(self::URL, $this->submissionInput($member->email))
            ->assertCreated()
            ->assertExactJson(['status' => 'submitted'])
            ->assertHeader('X-Robots-Tag', NoIndex::HEADER_VALUE);

        $task = Task::query()->sole();
        $this->assertTrue($member->is($task->creator));
        $this->assertSame($project->id, $task->project_id);
    }

    public function test_a_new_address_on_an_approved_domain_must_confirm_first(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);

        $this->withToken($this->keyFor($project))
            ->postJson(self::URL, $this->submissionInput('new@examplecompany.com'))
            ->assertAccepted()
            ->assertExactJson(['status' => 'confirmation_sent']);

        $this->assertSame(0, Task::query()->count());
        $this->confirmationTokenSentTo('new@examplecompany.com');
    }

    public function test_a_refused_address_and_invalid_input_are_unprocessable(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $key = $this->keyFor($project);

        $this->withToken($key)
            ->postJson(self::URL, $this->submissionInput('someone@elsewhere.test'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => __('This email address can’t send requests to this project. Use your work email address.')]);

        $this->withToken($key)
            ->postJson(self::URL, ['email' => 'new@examplecompany.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'title']);
    }

    public function test_files_can_be_sent_as_multipart(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project);

        $this->withToken($this->keyFor($project))
            ->withHeader('Accept', 'application/json')
            ->post(self::URL, [
                ...$this->submissionInput($member->email),
                'attachments' => [UploadedFile::fake()->create('brief.pdf', 10), UploadedFile::fake()->image('screen.png')],
            ])
            ->assertCreated();

        $this->assertEqualsCanonicalizing(['brief.pdf', 'screen.png'], Task::query()->sole()->attachments()->pluck('original_name')->all());
    }

    public function test_requests_without_a_valid_key_are_refused(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project);
        $input = $this->submissionInput($member->email);
        $key = $this->keyFor($project);

        $this->postJson(self::URL, $input)->assertUnauthorized();
        $this->withToken('tpm_not-a-real-key')->postJson(self::URL, $input)->assertUnauthorized();
        $this->withToken(substr($key, 4))->postJson(self::URL, $input)->assertUnauthorized();

        app(RevokeSubmissionApiKey::class)->handle($project, User::factory()->admin()->create());

        $this->withToken($key)->postJson(self::URL, $input)->assertUnauthorized();
        $this->assertSame(0, TaskSubmission::query()->count());
    }

    public function test_a_replaced_key_stops_working(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project);
        $oldKey = $this->keyFor($project);
        $newKey = $this->keyFor($project);

        $this->withToken($oldKey)->postJson(self::URL, $this->submissionInput($member->email))->assertUnauthorized();
        $this->withToken($newKey)->postJson(self::URL, $this->submissionInput($member->email))->assertCreated();
    }

    public function test_a_project_not_taking_requests_refuses_its_key(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project);
        $key = $this->keyFor($project);
        $project->forceFill(['accepts_submissions' => false])->save();

        $this->withToken($key)
            ->postJson(self::URL, $this->submissionInput($member->email))
            ->assertForbidden()
            ->assertExactJson(['message' => __('This project isn’t taking requests right now.')]);
    }

    public function test_each_key_is_limited_to_sixty_requests_a_minute(): void
    {
        $project = $this->acceptingProject();
        $key = $this->keyFor($project);

        foreach (range(1, 60) as $attempt) {
            $this->withToken($key)->postJson(self::URL, [])->assertUnprocessable();
        }

        $this->withToken($key)->postJson(self::URL, [])->assertTooManyRequests();
    }
}
