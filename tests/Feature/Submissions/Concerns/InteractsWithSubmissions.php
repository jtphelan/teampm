<?php

namespace Tests\Feature\Submissions\Concerns;

use App\Models\Project;
use App\Models\TaskSubmission;
use App\Models\User;
use App\Notifications\TaskSubmissionConfirmationNotification;
use Database\Factories\TaskSubmissionFactory;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

trait InteractsWithSubmissions
{
    /**
     * A project taking public submissions from addresses on the given domains, with an admin owner.
     *
     * @param  list<string>  $domains
     */
    protected function acceptingProject(array $domains = ['examplecompany.com']): Project
    {
        return Project::factory()
            ->acceptingSubmissions($domains)
            ->create(['owner_id' => User::factory()->admin()->create()->id, 'name' => 'Website Redesign']);
    }

    /**
     * A verified client member of the project.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function clientMember(Project $project, array $attributes = []): User
    {
        $client = User::factory()->client($project->company)->create($attributes);
        $project->members()->attach($client);

        return $client;
    }

    /**
     * Create a submission whose confirmation link carries the given plain token.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function submissionWithToken(Project $project, string $plainToken, ?TaskSubmissionFactory $factory = null, array $attributes = []): TaskSubmission
    {
        return ($factory ?? TaskSubmission::factory())
            ->for($project)
            ->create([...$attributes, 'token_hash' => hash('sha256', $plainToken)]);
    }

    /**
     * The plain token in the last confirmation email sent to the address (Notification::fake() must be active).
     */
    protected function confirmationTokenSentTo(string $email): string
    {
        $token = null;

        Notification::assertSentOnDemand(
            TaskSubmissionConfirmationNotification::class,
            function (TaskSubmissionConfirmationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($email, &$token): bool {
                if (($notifiable->routes['mail'] ?? null) !== $email) {
                    return false;
                }

                $token = $notification->token;

                return true;
            },
        );

        $this->assertIsString($token);

        return $token;
    }

    /**
     * The input of a valid submission from the address.
     *
     * @return array{email: string, name: string, title: string, description: string}
     */
    protected function submissionInput(string $email, string $title = 'Update the pricing page'): array
    {
        return [
            'email' => $email,
            'name' => 'Jamie Requester',
            'title' => $title,
            'description' => "The prices are out of date.\n\nPlease use <b>2027</b> rates.",
        ];
    }
}
