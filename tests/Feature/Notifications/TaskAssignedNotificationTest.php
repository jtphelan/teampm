<?php

namespace Tests\Feature\Notifications;

use App\Actions\Email\ReplyAddress;
use App\Actions\Tasks\SyncTaskAssignees;
use App\Enums\Side;
use App\Enums\TaskPriority;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use App\Notifications\TaskAssignedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Address;
use Tests\Feature\Notifications\Concerns\InspectsTaskMail;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TaskAssignedNotificationTest extends TestCase
{
    use InspectsTaskMail, InteractsWithPolicies, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureReplyAddresses();
    }

    public function test_new_assignees_are_notified_on_their_own_side_but_not_the_admin_who_assigned_themselves(): void
    {
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->secretTaskIn($project);
        $admin = User::factory()->admin()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $otherAdmin = User::factory()->admin()->create();

        app(SyncTaskAssignees::class)->handle($admin, $task, [$admin->id, $client->id, $sub->id, $otherAdmin->id]);

        Notification::assertNotSentTo($admin, TaskAssignedNotification::class);
        Notification::assertSentTo($client, TaskAssignedNotification::class, fn (TaskAssignedNotification $notification): bool => $notification->side === Side::Client);
        Notification::assertSentTo($sub, TaskAssignedNotification::class, fn (TaskAssignedNotification $notification): bool => $notification->side === Side::Subcontractor);
        Notification::assertSentTo($otherAdmin, TaskAssignedNotification::class, fn (TaskAssignedNotification $notification): bool => $notification->side === Side::Client);
        Notification::assertCount(3);
    }

    public function test_the_assignee_is_emailed_with_their_side_reply_address(): void
    {
        $project = Project::factory()->create();
        $task = $this->secretTaskIn($project);
        $admin = User::factory()->admin()->create();
        $sub = $this->userOfType(UserType::Subcontractor, $project);

        app(SyncTaskAssignees::class)->handle($admin, $task, [$sub->id]);

        $email = $this->sentEmailTo($sub->email);
        $this->assertSame(
            [app(ReplyAddress::class)->for($sub, $task, Side::Subcontractor)],
            array_map(fn (Address $address): string => $address->getAddress(), $email->getReplyTo()),
        );
        $this->assertSame(["task.{$task->id}.s@reply.teampm.test"], $email->getHeaders()->get('References')->getBody());
    }

    /**
     * @return array<string, array{UserType, Side, string, string}>
     */
    public static function assignees(): array
    {
        return [
            'client' => [UserType::Client, Side::Client, 'CLIENT-DESCRIPTION', 'SUB-SECRET'],
            'subcontractor' => [UserType::Subcontractor, Side::Subcontractor, 'SUB-DESCRIPTION', 'CLIENT-SECRET'],
            'admin' => [UserType::Admin, Side::Client, 'CLIENT-DESCRIPTION', 'SUB-SECRET'],
        ];
    }

    #[DataProvider('assignees')]
    public function test_the_mail_carries_only_the_assignee_side_description(UserType $type, Side $side, string $expected, string $canary): void
    {
        $project = Project::factory()->create(['name' => 'Website Redesign']);
        $task = $this->secretTaskIn($project);
        $assignee = $this->userOfType($type, $project);
        $actor = User::factory()->admin()->create(['name' => 'Avery Admin']);

        $mailMessage = (new TaskAssignedNotification($task, $side, $actor))->toMail($assignee);
        $mail = $this->renderedMail($mailMessage);

        $this->assertStringContainsString($expected, $mail);
        $this->assertStringNotContainsString($canary, $mail);
        $this->assertStringContainsString('Avery Admin', $mail);
        $this->assertStringContainsString('Dec 1, 2026', $mail);
        $this->assertStringContainsString('High', $mail);
        $this->assertSame($type === UserType::Admin ? '[Client] [Website Redesign] Launch page' : '[Website Redesign] Launch page', $mailMessage->subject);
    }

    public function test_is_not_sent_once_the_assignee_can_no_longer_see_the_task(): void
    {
        $project = Project::factory()->create();
        $task = $this->secretTaskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $queued = serialize(new TaskAssignedNotification($task, Side::Client, User::factory()->admin()->create()));

        $task->forceFill(['hidden_from_clients' => true])->save();
        $notification = unserialize($queued);

        $this->assertInstanceOf(TaskAssignedNotification::class, $notification);
        $this->assertFalse($notification->shouldSend($client, 'mail'));
    }

    private function secretTaskIn(Project $project): Task
    {
        return Task::factory()->for(TaskList::factory()->for($project))->priority(TaskPriority::High)->create([
            'title' => 'Launch page',
            'due_on' => '2026-12-01',
            'client_description' => '<p>CLIENT-DESCRIPTION CLIENT-SECRET</p>',
            'subcontractor_description' => '<p>SUB-DESCRIPTION SUB-SECRET</p>',
        ]);
    }
}
