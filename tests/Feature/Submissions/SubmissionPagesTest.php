<?php

namespace Tests\Feature\Submissions;

use App\Enums\SubmissionOutcome;
use App\Http\Middleware\NoIndex;
use App\Models\Task;
use App\Models\TaskSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Submissions\Concerns\InteractsWithSubmissions;
use Tests\TestCase;

class SubmissionPagesTest extends TestCase
{
    use InteractsWithSubmissions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake(TaskSubmission::FILES_DISK);
        Storage::fake('attachments');
    }

    public function test_a_guest_sees_the_form_and_search_engines_are_told_not_to_index_it(): void
    {
        $project = $this->acceptingProject();

        $this->get(route('submissions.create', $project->submission_slug))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', NoIndex::HEADER_VALUE)
            ->assertSee('<meta name="robots" content="noindex, nofollow" />', false)
            ->assertSee('Website Redesign')
            ->assertSee(__('Send request'));
    }

    public function test_other_pages_are_not_marked_noindex(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertHeaderMissing('X-Robots-Tag')
            ->assertDontSee('name="robots"', false);
    }

    public function test_a_switched_off_form_looks_the_same_as_an_unknown_one(): void
    {
        $project = $this->acceptingProject();
        $project->forceFill(['accepts_submissions' => false])->save();

        $switchedOff = $this->get(route('submissions.create', $project->submission_slug));
        $unknown = $this->get(route('submissions.create', 'no-such-project'));

        $switchedOff->assertNotFound()->assertHeader('X-Robots-Tag', NoIndex::HEADER_VALUE);
        $unknown->assertNotFound()->assertHeader('X-Robots-Tag', NoIndex::HEADER_VALUE);
        $this->assertSame($unknown->getContent(), $switchedOff->getContent());
    }

    public function test_a_member_submits_through_the_form_and_their_task_is_created(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project);

        $component = Livewire::test('pages::submissions.create', ['slug' => $project->submission_slug]);
        $this->travel(5)->seconds();

        $component
            ->set('email', $member->email)
            ->set('name', 'Jamie Requester')
            ->set('title', 'Update the pricing page')
            ->set('description', 'Use the new rates.')
            ->set('attachments', [UploadedFile::fake()->create('brief.pdf', 10)])
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('outcome', SubmissionOutcome::Submitted->value)
            ->assertSet('title', '')
            ->assertSee(__('Thanks, we’ve got your request.'));

        $task = Task::query()->sole();
        $this->assertTrue($member->is($task->creator));
        $this->assertSame(1, $task->attachments()->count());
    }

    public function test_a_new_address_is_asked_to_check_their_inbox(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);

        $component = Livewire::test('pages::submissions.create', ['slug' => $project->submission_slug]);
        $this->travel(5)->seconds();

        $component
            ->set($this->submissionInput('new@examplecompany.com'))
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('outcome', SubmissionOutcome::ConfirmationSent->value)
            ->assertSee(__('Check your inbox'));

        $this->confirmationTokenSentTo('new@examplecompany.com');
    }

    public function test_a_refused_address_sees_an_error_on_the_email_field(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);

        $component = Livewire::test('pages::submissions.create', ['slug' => $project->submission_slug]);
        $this->travel(5)->seconds();

        $component
            ->set($this->submissionInput('someone@elsewhere.test'))
            ->call('submit')
            ->assertHasErrors(['email'])
            ->assertSet('outcome', null);
    }

    public function test_bots_that_fill_the_hidden_field_or_submit_instantly_are_silently_dropped(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $member = $this->clientMember($project);

        Livewire::test('pages::submissions.create', ['slug' => $project->submission_slug])
            ->set($this->submissionInput($member->email))
            ->call('submit')
            ->assertSet('outcome', SubmissionOutcome::ConfirmationSent->value);

        $component = Livewire::test('pages::submissions.create', ['slug' => $project->submission_slug]);
        $this->travel(5)->seconds();
        $component
            ->set($this->submissionInput($member->email))
            ->set('website', 'https://spam.test')
            ->call('submit')
            ->assertSet('outcome', SubmissionOutcome::ConfirmationSent->value);

        $this->assertSame(0, TaskSubmission::query()->count());
        Notification::assertNothingSent();
    }

    public function test_a_signed_in_person_has_their_email_and_name_filled_in(): void
    {
        $project = $this->acceptingProject();
        $member = $this->clientMember($project, ['name' => 'Casey Client']);

        Livewire::actingAs($member)
            ->test('pages::submissions.create', ['slug' => $project->submission_slug])
            ->assertSet('email', $member->email)
            ->assertSet('name', 'Casey Client');
    }

    public function test_opening_the_confirmation_link_shows_the_request_without_confirming_it(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $this->submissionWithToken($project, 'pending-token', attributes: [
            'email' => 'new@examplecompany.com',
            'title' => 'Update the pricing page',
            'files' => [['path' => 'task-submissions/a/1', 'name' => 'brief.pdf', 'size' => 3]],
        ]);

        $this->get(route('submissions.confirm', 'pending-token'))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', NoIndex::HEADER_VALUE)
            ->assertSee('<meta name="robots" content="noindex, nofollow" />', false)
            ->assertSee('Update the pricing page')
            ->assertSee('brief.pdf')
            ->assertSee(__('Confirm request'));

        $this->assertSame(0, Task::query()->count());
        $this->assertNull(TaskSubmission::query()->sole()->confirmed_at);
    }

    public function test_confirming_creates_the_task_and_offers_to_set_a_password(): void
    {
        $project = $this->acceptingProject(['examplecompany.com']);
        $this->submissionWithToken($project, 'pending-token', attributes: ['email' => 'new@examplecompany.com']);

        Livewire::test('pages::submissions.confirm', ['token' => 'pending-token'])
            ->call('confirm')
            ->assertHasNoErrors()
            ->assertSet('confirmed', true)
            ->assertSet('canSignIn', false)
            ->assertSee(__('Request sent'))
            ->assertSee(route('password.request'));

        $this->assertTrue(User::query()->where('email', 'new@examplecompany.com')->sole()->is(Task::query()->sole()->creator));
    }

    public function test_an_expired_link_explains_itself_instead_of_offering_to_confirm(): void
    {
        $project = $this->acceptingProject();
        $this->submissionWithToken($project, 'expired-token', TaskSubmission::factory()->expired());

        $this->get(route('submissions.confirm', 'expired-token'))
            ->assertOk()
            ->assertSee(__('This confirmation link has expired. Please send your request again.'))
            ->assertDontSee(__('Confirm request'));
    }

    public function test_no_public_page_links_to_a_form(): void
    {
        $project = $this->acceptingProject();
        $url = $project->submissionUrl();
        $this->assertIsString($url);

        foreach ([route('home'), route('login'), route('password.request')] as $page) {
            $this->get($page)->assertDontSee($url, false)->assertDontSee('/submit/', false);
        }
    }
}
