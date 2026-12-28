<?php

namespace Database\Seeders;

use App\Actions\Activity\RecordActivity;
use App\Enums\Side;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Activity;
use App\Models\Comment;
use App\Models\Company;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the local demo data. Users are upserted by email; the demo projects are only created once.
     *
     * @throws RuntimeException in production: the demo accounts all use the password "password"
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The demo seeder creates accounts with the password "password" and never runs in production. Use `php artisan users:create-admin` instead.');
        }

        $company = Company::query()->firstOrCreate(['name' => 'Corwin and Sons']);

        $admin = $this->user('admin@teampm.test', 'Avery Admin', UserType::Admin, phones: ['+13125550100', '+13125550101']);
        $client = $this->user('client@teampm.test', 'Casey Client', UserType::Client, $company, ['+16125550142', '+16125550143']);
        $client2 = $this->user('client2@teampm.test', 'Jordan Client', UserType::Client, $company, ['+16125550150', null]);
        $sub = $this->user('sub@teampm.test', 'Sam Sub', UserType::Subcontractor, phones: [null, '+14155550177']);
        $sub2 = $this->user('sub2@teampm.test', 'Riley Sub', UserType::Subcontractor);

        if ($company->projects()->exists()) {
            return;
        }

        $tags = [
            'design' => Tag::query()->firstOrCreate(['name' => 'Design'], ['color' => 'violet']),
            'copy' => Tag::query()->firstOrCreate(['name' => 'Copy'], ['color' => 'blue']),
            'urgent' => Tag::query()->firstOrCreate(['name' => 'Urgent'], ['color' => 'red']),
        ];

        $website = $this->project($company, $admin, 'Website Redesign', 'A refreshed marketing site with a new homepage and blog.');
        $website->members()->attach([
            $client->id => ['starred_at' => now()],
            $client2->id => ['starred_at' => null],
            $sub->id => ['starred_at' => now()],
            $sub2->id => ['starred_at' => null],
        ]);

        $campaign = $this->project($company, $admin, 'Spring Campaign', 'Paid social and email campaign for the spring launch.');
        $campaign->members()->attach([$client->id, $sub->id]);

        $websiteLists = $this->lists($website);
        $campaignLists = $this->lists($campaign);

        $kickoff = $this->task($websiteLists['general'], $admin, [
            'title' => 'Kickoff call notes',
            'status' => TaskStatus::Completed,
            'priority' => TaskPriority::Low,
            'due_on' => now()->subWeek(),
            'completed_at' => now()->subWeek(),
            'position' => 1,
        ]);
        $kickoff->tags()->attach($tags['design']);

        $wireframes = $this->task($websiteLists['general'], $admin, [
            'title' => 'Homepage wireframes',
            'client_description' => '<p>Two layout options for the new homepage, ready for your feedback.</p>',
            'subcontractor_description' => '<p>Build both options in Figma using the existing component kit.</p>',
            'status' => TaskStatus::InProgress,
            'priority' => TaskPriority::High,
            'due_on' => now()->addDays(5),
            'estimated_minutes' => 480,
            'position' => 2,
        ]);
        $wireframes->tags()->attach([$tags['design']->id, $tags['urgent']->id]);
        $wireframes->assignees()->attach([$admin->id, $client->id, $sub->id]);

        $brandAssets = $this->task($websiteLists['general'], $client, [
            'title' => 'Collect brand assets',
            'client_description' => '<p>Logos, fonts and photography we already own.</p>',
            'subcontractor_description' => null,
            'status' => TaskStatus::NotStarted,
            'priority' => TaskPriority::Medium,
            'due_on' => now()->addDays(10),
            'hidden_from_subcontractors' => true,
            'position' => 3,
        ]);
        $brandAssets->assignees()->attach($client->id);

        $launchCopy = $this->task($websiteLists['marketing'], $admin, [
            'title' => 'Launch announcement copy',
            'status' => TaskStatus::QualityAssurance,
            'priority' => TaskPriority::Medium,
            'due_on' => now()->addDays(3),
            'estimated_minutes' => 120,
            'position' => 1,
        ]);
        $launchCopy->tags()->attach($tags['copy']);
        $launchCopy->assignees()->attach([$client2->id, $sub2->id]);

        $analytics = $this->task($websiteLists['marketing'], $sub, [
            'title' => 'Analytics setup',
            'client_description' => null,
            'subcontractor_description' => '<p>Install the tag manager container and verify page events.</p>',
            'status' => TaskStatus::NotStarted,
            'priority' => TaskPriority::Low,
            'hidden_from_clients' => true,
            'position' => 2,
        ]);

        $staging = $this->task($websiteLists['subcontractor_prep'], $admin, [
            'title' => 'Staging environment',
            'client_description' => null,
            'subcontractor_description' => '<p>Provision staging and share the deploy key with the team.</p>',
            'status' => TaskStatus::InProgress,
            'priority' => TaskPriority::High,
            'due_on' => now()->addDays(2),
            'position' => 1,
        ]);
        $staging->assignees()->attach($sub->id);

        $brief = $this->task($campaignLists['general'], $admin, [
            'title' => 'Campaign brief',
            'status' => TaskStatus::InProgress,
            'priority' => TaskPriority::Medium,
            'due_on' => now()->addDays(14),
            'position' => 1,
        ]);
        $brief->assignees()->attach([$client->id, $sub->id]);

        $socialCalendar = $this->task($campaignLists['marketing'], $admin, [
            'title' => 'Social media calendar',
            'status' => TaskStatus::NotStarted,
            'priority' => TaskPriority::High,
            'due_on' => now()->addDays(7),
            'position' => 1,
        ]);
        $socialCalendar->tags()->attach([$tags['copy']->id, $tags['urgent']->id]);

        $this->task($campaignLists['subcontractor_prep'], $admin, [
            'title' => 'Ad creative specs',
            'client_description' => null,
            'status' => TaskStatus::QualityAssurance,
            'priority' => TaskPriority::Low,
            'position' => 1,
        ]);

        $clientQuestion = $this->comment($wireframes, $client, Side::Client, 'Could we see a version with the testimonials higher up the page?', now()->subDays(2));
        $adminReply = $this->comment($wireframes, $admin, Side::Client, 'Good idea. We will add it to option B.', now()->subDays(2)->addHour());
        $adminReply->recipients()->attach($client->id, ['emailed_at' => now()->subDays(2)->addHour()]);
        $this->comment($wireframes, $sub, Side::Subcontractor, 'Option A is in Figma. Starting option B today.', now()->subDay());
        $transfer = Comment::factory()->transferredFrom($clientQuestion)->for($admin, 'author')->create([
            'body' => '<p>The client would like the testimonials moved higher on option B.</p>',
            'body_text' => 'The client would like the testimonials moved higher on option B.',
            'created_at' => now()->subDay()->addHour(),
            'updated_at' => now()->subDay()->addHour(),
        ]);
        $transfer->recipients()->attach($sub->id, ['emailed_at' => now()->subDay()->addHour()]);

        $this->comment($launchCopy, $client2, Side::Client, 'Legal has approved the second paragraph.', now()->subDays(3));
        $this->comment($launchCopy, $sub2, Side::Subcontractor, 'Draft is in the shared doc for review.', now()->subDays(4));
        $this->comment($staging, $sub, Side::Subcontractor, 'Staging is up; waiting on DNS.', now()->subHours(5));
        $this->comment($brandAssets, $client, Side::Client, 'Uploading the photography this week.', now()->subHours(3));
        $this->comment($analytics, $sub, Side::Subcontractor, 'Container is ready to publish once the site launches.', now()->subHours(2));

        Timer::factory()->for($sub)->for($wireframes)->create([
            'started_at' => now()->subMinutes(25),
            'description' => 'Option B layout',
        ]);

        $this->timeEntries($sub, [$wireframes, $staging, $brief]);
        $this->timeEntries($sub2, [$launchCopy]);

        $this->activity([$website, $campaign], $admin);

        $record = app(RecordActivity::class);
        $this->dated($record->taskChanged(...), now()->subDays(6), $admin, $kickoff, ['status' => ['from' => TaskStatus::QualityAssurance, 'to' => TaskStatus::Completed]]);
        $this->dated($record->taskChanged(...), now()->subDays(3), $sub, $wireframes, ['status' => ['from' => TaskStatus::NotStarted, 'to' => TaskStatus::InProgress]]);
        $this->dated($record->taskChanged(...), now()->subDays(2)->addHours(2), $client, $wireframes, ['priority' => ['from' => TaskPriority::Medium, 'to' => TaskPriority::High]]);
        $this->dated($record->taskChanged(...), now()->subHours(6), $sub, $staging, ['status' => ['from' => TaskStatus::NotStarted, 'to' => TaskStatus::InProgress]]);
        $this->dated($record->taskChanged(...), now()->subHours(4), $admin, $launchCopy, ['status' => ['from' => TaskStatus::InProgress, 'to' => TaskStatus::QualityAssurance]]);
    }

    /**
     * Record the demo data's history through RecordActivity (which decides who may see each activity): the lists and
     * tasks two weeks ago, with their assignees, then every comment and time entry when it happened.
     *
     * @param  list<Project>  $projects
     */
    private function activity(array $projects, User $admin): void
    {
        $record = app(RecordActivity::class);
        $start = now()->subDays(14);

        foreach ($projects as $project) {
            foreach ($project->taskLists()->orderBy('position')->get() as $list) {
                $this->dated($record->taskListCreated(...), $start, $admin, $list);
            }

            foreach ($project->tasks()->with(['creator', 'assignees', 'comments.author', 'timeEntries.user'])->orderBy('id')->get() as $index => $task) {
                $createdAt = $start->addHours($index + 1);
                $this->dated($record->taskCreated(...), $createdAt, $task->creator, $task);

                foreach ($task->assignees as $assignee) {
                    $this->dated($record->taskAssigned(...), $createdAt->addMinutes(5), $admin, $task, $assignee);
                }

                foreach ($task->comments as $comment) {
                    $this->dated($record->commentPosted(...), $comment->created_at, $comment, $task);
                }

                foreach ($task->timeEntries as $entry) {
                    $this->dated($record->timeLogged(...), $entry->spent_on->setTime(17, 0)->min(now()), $entry, $entry->user);
                }
            }
        }
    }

    /**
     * Record an activity and date it.
     *
     * @param  callable  $recorder  a RecordActivity method
     */
    private function dated(callable $recorder, CarbonInterface $at, mixed ...$arguments): void
    {
        $before = Activity::query()->max('id') ?? 0;

        $recorder(...$arguments);

        Activity::query()->where('id', '>', $before)->update(['created_at' => $at]);
    }

    /**
     * @param  array{0: string|null, 1: string|null}  $phones  the work and mobile numbers
     */
    private function user(string $email, string $name, UserType $type, ?Company $company = null, array $phones = [null, null]): User
    {
        $user = User::query()->firstOrNew(['email' => $email]);

        $user->forceFill([
            'name' => $name,
            'password' => Hash::make('password'),
            'type' => $type,
            'company_id' => $company?->id,
            'work_phone' => $phones[0],
            'mobile_phone' => $phones[1],
            'email_verified_at' => $user->email_verified_at ?? now(),
            'deactivated_at' => null,
        ])->save();

        return $user;
    }

    private function project(Company $company, User $owner, string $name, string $description): Project
    {
        return Project::factory()->for($company)->for($owner, 'owner')->create([
            'name' => $name,
            'description' => $description,
        ]);
    }

    /**
     * @return array{general: TaskList, marketing: TaskList, subcontractor_prep: TaskList}
     */
    private function lists(Project $project): array
    {
        return [
            'general' => TaskList::factory()->for($project)->create(['name' => 'General', 'position' => 1]),
            'marketing' => TaskList::factory()->for($project)->create(['name' => 'Marketing', 'position' => 2]),
            'subcontractor_prep' => TaskList::factory()->for($project)->hiddenFromClients()->create([
                'name' => 'Subcontractor prep',
                'position' => 3,
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function task(TaskList $list, User $creator, array $attributes): Task
    {
        return Task::factory()->for($list)->for($creator, 'creator')->create($attributes);
    }

    private function comment(Task $task, User $author, Side $side, string $text, CarbonInterface $postedAt): Comment
    {
        return Comment::factory()->for($task)->for($author, 'author')->create([
            'side' => $side,
            'body' => '<p>'.e($text).'</p>',
            'body_text' => $text,
            'created_at' => $postedAt,
            'updated_at' => $postedAt,
        ]);
    }

    /**
     * Log a few entries per task across this month and last month.
     *
     * @param  list<Task>  $tasks
     */
    private function timeEntries(User $user, array $tasks): void
    {
        $lastMonth = now()->subMonthNoOverflow()->startOfMonth();

        $days = [
            $lastMonth->copy()->addDays(2),
            $lastMonth->copy()->addDays(9),
            $lastMonth->copy()->addDays(16),
            now()->startOfMonth(),
            now(),
        ];

        foreach ($tasks as $task) {
            foreach ($days as $index => $day) {
                TimeEntry::factory()->for($user)->for($task)->create([
                    'spent_on' => $day->toDateString(),
                    'minutes' => 30 * ($index + 1),
                    'billable' => $index !== 2,
                ]);
            }
        }
    }
}
