<?php

namespace Tests\Feature\Notifications;

use App\Actions\Email\ReplyAddress;
use App\Actions\Tasks\CreateTask;
use App\Enums\Side;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use App\Notifications\NewTaskRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Notifications\Concerns\InspectsTaskMail;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class NewTaskRequestNotificationTest extends TestCase
{
    use InspectsTaskMail, InteractsWithPolicies, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureReplyAddresses();
    }

    /**
     * @return array<string, array{UserType, Side}>
     */
    public static function creators(): array
    {
        return [
            'client' => [UserType::Client, Side::Client],
            'subcontractor' => [UserType::Subcontractor, Side::Subcontractor],
        ];
    }

    #[DataProvider('creators')]
    public function test_a_task_created_by_a_client_or_subcontractor_notifies_the_project_owner_on_their_side(UserType $type, Side $side): void
    {
        Notification::fake();
        $owner = User::factory()->admin()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $list = TaskList::factory()->for($project)->create();
        $creator = $this->userOfType($type, $project);

        app(CreateTask::class)->handle($creator, $list, ['title' => 'Fix the footer']);

        Notification::assertSentTo($owner, NewTaskRequestNotification::class, fn (NewTaskRequestNotification $notification): bool => $notification->side === $side
            && $notification->creator->is($creator));
        Notification::assertCount(1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function quietCases(): array
    {
        return [
            'created by an admin' => ['admin'],
            'project without an owner' => ['no-owner'],
            'deactivated owner' => ['deactivated-owner'],
        ];
    }

    #[DataProvider('quietCases')]
    public function test_nobody_is_notified_for_admin_tasks_or_without_an_active_owner(string $case): void
    {
        Notification::fake();
        $owner = User::factory()->admin()->create(['deactivated_at' => $case === 'deactivated-owner' ? now() : null]);
        $project = Project::factory()->create(['owner_id' => $case === 'no-owner' ? null : $owner->id]);
        $list = TaskList::factory()->for($project)->create();
        $creator = $case === 'admin' ? User::factory()->admin()->create() : $this->userOfType(UserType::Client, $project);

        app(CreateTask::class)->handle($creator, $list, ['title' => 'Fix the footer']);

        Notification::assertNothingSent();
    }

    public function test_the_owner_mail_is_about_the_creator_side_only(): void
    {
        $owner = User::factory()->admin()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id, 'name' => 'Website Redesign']);
        $client = $this->userOfType(UserType::Client, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create([
            'title' => 'Fix the footer',
            'creator_id' => $client->id,
            'client_description' => '<p>CLIENT-REQUEST</p>',
            'subcontractor_description' => '<p>SUB-SECRET</p>',
        ]);

        $mailMessage = (new NewTaskRequestNotification($task, Side::Client, $client))->toMail($owner);
        $mail = $this->renderedMail($mailMessage);

        $this->assertSame('[Client] [Website Redesign] Fix the footer', $mailMessage->subject);
        $this->assertSame([[app(ReplyAddress::class)->for($owner, $task, Side::Client), null]], $mailMessage->replyTo);
        $this->assertStringContainsString('CLIENT-REQUEST', $mail);
        $this->assertStringContainsString($client->name, $mail);
        $this->assertStringContainsString('hidden from subcontractors', $mail);
        $this->assertStringNotContainsString('SUB-SECRET', $mail);
    }
}
