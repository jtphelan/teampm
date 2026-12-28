<?php

namespace Tests\Feature\Security\Concerns;

use App\Actions\Activity\RecordActivity;
use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Company;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Tests\Feature\Security\LeakCanaryProject;

trait InteractsWithLeakCanaries
{
    /**
     * The viewers every leak canary test runs as.
     *
     * @return array<string, array{string}>
     */
    public static function viewers(): array
    {
        return [
            'client' => ['client'],
            'subcontractor' => ['subcontractor'],
        ];
    }

    /**
     * Seed one realistic project with both sides filled in, and plant the canaries of LeakCanaryProject in it: both
     * descriptions, comments and files on each side, project files and notebooks for each audience, transfers both
     * ways, tasks and lists hidden from each side, a trashed task, a deleted comment, time and timers of two
     * subcontractors, notifications for hidden comments, a project of another company, and the activity recorded for
     * all of it (seedLeakCanaryActivity). Freezes time and fakes the attachments disk.
     */
    protected function seedLeakCanaryProject(): LeakCanaryProject
    {
        $this->travelTo(Carbon::parse('2026-11-20 15:00:00'));
        Storage::fake('attachments');

        $company = Company::factory()->create(['name' => 'Northwind Traders']);
        $admin = User::factory()->admin()->create(['name' => 'Avery Admin', 'email' => 'avery.admin@teampm.test']);
        $project = Project::factory()->for($company)->create([
            'name' => 'Website Relaunch',
            'description' => 'The new marketing site.',
            'owner_id' => $admin->id,
        ]);

        $client = User::factory()->client($company)->create([
            'name' => 'Quinn CLIENTSECRET-NAME',
            'email' => 'quinn.clientsecret@northwind.test',
            'work_phone' => '+13125550147',
            'mobile_phone' => '+13125550148',
            'avatar_path' => 'avatars/CLIENTSECRET-PHOTO.jpg',
        ]);
        $subcontractor = User::factory()->subcontractor()->create([
            'name' => 'Zed SUBSECRET-NAME',
            'email' => 'zed.subsecret@studio.test',
            'work_phone' => '+14155550123',
            'mobile_phone' => '+14155550124',
            'avatar_path' => 'avatars/SUBSECRET-PHOTO.jpg',
        ]);
        $otherSubcontractor = User::factory()->subcontractor()->create(['name' => 'Yara SUBSECRET-COLLEAGUE-NAME', 'email' => 'yara.subsecret@studio.test']);
        $project->members()->attach([$client->id, $subcontractor->id, $otherSubcontractor->id]);

        $sharedList = TaskList::factory()->for($project)->create(['name' => 'Design', 'position' => 0]);
        $listHiddenFromClients = TaskList::factory()->for($project)->hiddenFromClients()->create(['name' => 'SUBSECRET-HIDDEN-LIST', 'position' => 1]);
        $listHiddenFromSubcontractors = TaskList::factory()->for($project)->hiddenFromSubcontractors()->create(['name' => 'CLIENTSECRET-HIDDEN-LIST', 'position' => 2]);

        $sharedTask = Task::factory()->for($sharedList)->for($admin, 'creator')->create([
            'title' => 'Homepage hero',
            'client_description' => '<p>CLIENTSECRET-DESCRIPTION: the hero should feel friendly.</p>',
            'subcontractor_description' => '<p>SUBSECRET-DESCRIPTION: build it as a responsive slider.</p>',
            'due_on' => '2026-12-01',
            'estimated_minutes' => 120,
            'position' => 0,
        ]);
        $completedTask = Task::factory()->for($sharedList)->for($admin, 'creator')->completed()->create([
            'title' => 'Footer links',
            'client_description' => '<p>CLIENTSECRET-DESCRIPTION-2 for the footer.</p>',
            'subcontractor_description' => '<p>SUBSECRET-DESCRIPTION-2 for the footer.</p>',
            'position' => 1,
        ]);
        $taskHiddenFromClients = Task::factory()->for($sharedList)->for($subcontractor, 'creator')->hiddenFromClients()->completed()->create([
            'title' => 'SUBSECRET-HIDDEN-TASK',
            'client_description' => null,
            'subcontractor_description' => '<p>SUBSECRET-HIDDEN-TASK-DESCRIPTION</p>',
            'position' => 2,
        ]);
        $taskHiddenFromSubcontractors = Task::factory()->for($sharedList)->for($client, 'creator')->hiddenFromSubcontractors()->completed()->create([
            'title' => 'CLIENTSECRET-HIDDEN-TASK',
            'client_description' => '<p>CLIENTSECRET-HIDDEN-TASK-DESCRIPTION</p>',
            'subcontractor_description' => null,
            'position' => 3,
        ]);
        $trashedTask = Task::factory()->for($sharedList)->for($admin, 'creator')->create([
            'title' => 'TRASHED-TASK-SECRET',
            'client_description' => '<p>TRASHED-TASK-SECRET client description</p>',
            'subcontractor_description' => '<p>TRASHED-TASK-SECRET subcontractor description</p>',
            'position' => 4,
        ]);
        $taskInListHiddenFromClients = Task::factory()->for($listHiddenFromClients)->for($admin, 'creator')->create([
            'title' => 'SUBSECRET-TASK-IN-HIDDEN-LIST',
            'client_description' => null,
            'subcontractor_description' => '<p>SUBSECRET-TASK-IN-HIDDEN-LIST description</p>',
        ]);
        $taskInListHiddenFromSubcontractors = Task::factory()->for($listHiddenFromSubcontractors)->for($admin, 'creator')->create([
            'title' => 'CLIENTSECRET-TASK-IN-HIDDEN-LIST',
            'client_description' => '<p>CLIENTSECRET-TASK-IN-HIDDEN-LIST description</p>',
            'subcontractor_description' => null,
        ]);

        $sharedTag = Tag::factory()->create(['name' => 'Brand']);
        $subcontractorTag = Tag::factory()->create(['name' => 'SUBSECRET-TAG']);
        $clientTag = Tag::factory()->create(['name' => 'CLIENTSECRET-TAG']);
        $trashedTag = Tag::factory()->create(['name' => 'TRASHED-TASK-SECRET-TAG']);
        $sharedTask->tags()->attach($sharedTag);
        $taskHiddenFromClients->tags()->attach($subcontractorTag);
        $taskInListHiddenFromClients->tags()->attach($subcontractorTag);
        $taskHiddenFromSubcontractors->tags()->attach($clientTag);
        $trashedTask->tags()->attach($trashedTag);

        $sharedTask->assignees()->attach([$admin->id, $client->id, $subcontractor->id, $otherSubcontractor->id]);
        $completedTask->assignees()->attach($subcontractor);
        $taskHiddenFromClients->assignees()->attach($subcontractor);
        $taskHiddenFromSubcontractors->assignees()->attach($client);

        $comments = [
            'client comment' => $this->canaryComment($sharedTask, $client, Side::Client, 'CLIENTSECRET-COMMENT: can the hero be warmer?'),
            'subcontractor comment' => $this->canaryComment($sharedTask, $subcontractor, Side::Subcontractor, 'SUBSECRET-COMMENT: the slider needs a fallback.'),
            'other subcontractor comment' => $this->canaryComment($sharedTask, $otherSubcontractor, Side::Subcontractor, 'SUBSECRET-COLLEAGUE-COMMENT: I can take the fallback.'),
            'admin reply on the client side' => $this->canaryComment($sharedTask, $admin, Side::Client, 'CLIENTSECRET-ADMIN-REPLY: warmer it is.'),
            'admin reply on the subcontractor side' => $this->canaryComment($sharedTask, $admin, Side::Subcontractor, 'SUBSECRET-ADMIN-REPLY: please use the new palette.'),
        ];
        $comments['client comment transferred to the subcontractor side'] = $this->canaryComment($sharedTask, $client, Side::Client, 'CLIENTSECRET-TRANSFER-SOURCE: we love orange.');
        $comments['transfer copy on the subcontractor side'] = $this->canaryComment($sharedTask, $admin, Side::Subcontractor, 'SUBSECRET-TRANSFER-COPY: use orange accents.', $comments['client comment transferred to the subcontractor side']);
        $comments['subcontractor comment transferred to the client side'] = $this->canaryComment($sharedTask, $subcontractor, Side::Subcontractor, 'SUBSECRET-TRANSFER-SOURCE: staging is ready.');
        $comments['transfer copy on the client side'] = $this->canaryComment($sharedTask, $admin, Side::Client, 'CLIENTSECRET-TRANSFER-COPY: a preview is ready.', $comments['subcontractor comment transferred to the client side']);
        $comments['client comment on a task hidden from clients'] = $this->canaryComment($taskHiddenFromClients, $admin, Side::Client, 'HIDDENTASK-CLIENT-COMMENT-SECRET');
        $comments['subcontractor comment on a task hidden from subcontractors'] = $this->canaryComment($taskHiddenFromSubcontractors, $admin, Side::Subcontractor, 'HIDDENTASK-SUB-COMMENT-SECRET');
        $comments['comment on the trashed task'] = $this->canaryComment($trashedTask, $admin, Side::Client, 'TRASHED-TASK-SECRET comment');
        $comments['deleted comment'] = $this->canaryComment($sharedTask, $admin, Side::Client, 'DELETED-COMMENT-SECRET');
        $comments['deleted comment']->delete();

        $comments['admin reply on the client side']->recipients()->attach($client);
        $comments['client comment on a task hidden from clients']->recipients()->attach($client);
        $comments['subcontractor comment']->recipients()->attach($client);
        $comments['admin reply on the subcontractor side']->recipients()->attach($subcontractor);
        $comments['subcontractor comment on a task hidden from subcontractors']->recipients()->attach($subcontractor);
        $comments['client comment']->recipients()->attach($subcontractor);

        $foreignCompany = Company::factory()->create(['name' => 'FOREIGN-COMPANY-SECRET']);
        $foreignProject = Project::factory()->for($foreignCompany)->create(['name' => 'FOREIGN-PROJECT-SECRET', 'owner_id' => $admin->id]);
        $foreignList = TaskList::factory()->for($foreignProject)->create(['name' => 'FOREIGN-PROJECT-SECRET list']);
        $foreignTask = Task::factory()->for($foreignList)->for($admin, 'creator')->create(['title' => 'FOREIGN-TASK-SECRET']);

        $attachments = [];

        foreach ([
            ['CLIENTSECRET-TASK-FILE.pdf', $sharedTask, AttachmentAudience::Client, $client, null],
            ['SUBSECRET-TASK-FILE.pdf', $sharedTask, AttachmentAudience::Subcontractor, $subcontractor, null],
            ['SUBSECRET-TASK-FILE-2.zip', $sharedTask, AttachmentAudience::Subcontractor, $otherSubcontractor, null],
            ['Brand guidelines.pdf', $sharedTask, AttachmentAudience::Both, $admin, null],
            ['CLIENTSECRET-COMMENT-FILE.pdf', $sharedTask, AttachmentAudience::Client, $client, $comments['client comment']],
            ['SUBSECRET-COMMENT-FILE.pdf', $sharedTask, AttachmentAudience::Subcontractor, $subcontractor, $comments['subcontractor comment']],
            ['SUBSECRET-HIDDEN-TASK-FILE.pdf', $taskHiddenFromClients, AttachmentAudience::Both, $admin, null],
            ['CLIENTSECRET-HIDDEN-TASK-FILE.pdf', $taskHiddenFromSubcontractors, AttachmentAudience::Both, $admin, null],
            ['TRASHED-TASK-SECRET-FILE.pdf', $trashedTask, AttachmentAudience::Both, $admin, null],
            ['FOREIGN-FILE-SECRET.pdf', $foreignTask, AttachmentAudience::Both, $admin, null],
        ] as [$name, $task, $audience, $uploader, $comment]) {
            $attachments[$name] = $this->canaryAttachment($name, $task, $audience, $uploader, $comment);
        }

        foreach ([
            ['CLIENTSECRET-PROJECT-FILE.pdf', $project, AttachmentAudience::Client, 'Contracts'],
            ['SUBSECRET-PROJECT-FILE.pdf', $project, AttachmentAudience::Subcontractor, 'Build notes'],
            ['ADMINSONLY-PROJECT-FILE-SECRET.pdf', $project, AttachmentAudience::AdminsOnly, null],
            ['Project brief.pdf', $project, AttachmentAudience::Both, null],
            ['FOREIGN-FILE-SECRET-PROJECT-FILE.pdf', $foreignProject, AttachmentAudience::Both, null],
        ] as [$name, $fileProject, $audience, $folder]) {
            $attachments[$name] = $this->canaryProjectFile($name, $fileProject, $audience, $admin, $folder);
        }

        $notebooks = [];

        foreach ([
            ['CLIENTSECRET-NOTEBOOK: launch plan', $project, AttachmentAudience::Client, 'CLIENTSECRET-NOTEBOOK-BODY'],
            ['SUBSECRET-NOTEBOOK: server setup', $project, AttachmentAudience::Subcontractor, 'SUBSECRET-NOTEBOOK-BODY'],
            ['ADMINSONLY-NOTEBOOK-SECRET: logins', $project, AttachmentAudience::AdminsOnly, 'ADMINSONLY-NOTEBOOK-SECRET-BODY'],
            ['Kickoff notes', $project, AttachmentAudience::Both, 'Shared kickoff notes.'],
            ['TRASHED-NOTEBOOK-SECRET', $project, AttachmentAudience::Both, 'TRASHED-NOTEBOOK-SECRET-BODY'],
            ['FOREIGN-PROJECT-SECRET notebook', $foreignProject, AttachmentAudience::Both, 'FOREIGN-PROJECT-SECRET notebook body'],
        ] as [$title, $notebookProject, $audience, $text]) {
            $notebooks[$title] = Notebook::factory()->for($notebookProject)->for($admin, 'author')->forAudience($audience)->create([
                'title' => $title,
                'body' => '<p>'.e($text).'</p>',
                'body_text' => $text,
            ]);
        }

        $notebooks['TRASHED-NOTEBOOK-SECRET']->delete();

        $subcontractorEntry = TimeEntry::factory()->for($subcontractor)->for($sharedTask)->create(['minutes' => 827, 'description' => 'SUBSECRET-ENTRY: slider build']);
        $entryOnHiddenTask = TimeEntry::factory()->for($subcontractor)->for($taskHiddenFromSubcontractors)->create(['minutes' => 95, 'description' => 'SUBSECRET-ENTRY-ON-HIDDEN-TASK']);
        $otherSubcontractorEntry = TimeEntry::factory()->for($otherSubcontractor)->for($sharedTask)->create(['minutes' => 1003, 'description' => 'SUB2-ENTRY-SECRET']);
        Timer::factory()->for($subcontractor)->for($taskHiddenFromSubcontractors)->create(['description' => 'SUBSECRET-TIMER']);
        Timer::factory()->for($otherSubcontractor)->for($sharedTask)->create(['description' => 'SUB2-TIMER-SECRET']);

        $fixture = new LeakCanaryProject(
            project: $project,
            foreignProject: $foreignProject,
            admin: $admin,
            client: $client,
            subcontractor: $subcontractor,
            otherSubcontractor: $otherSubcontractor,
            sharedList: $sharedList,
            listHiddenFromClients: $listHiddenFromClients,
            listHiddenFromSubcontractors: $listHiddenFromSubcontractors,
            foreignList: $foreignList,
            sharedTask: $sharedTask,
            completedTask: $completedTask,
            taskHiddenFromClients: $taskHiddenFromClients,
            taskHiddenFromSubcontractors: $taskHiddenFromSubcontractors,
            taskInListHiddenFromClients: $taskInListHiddenFromClients,
            taskInListHiddenFromSubcontractors: $taskInListHiddenFromSubcontractors,
            trashedTask: $trashedTask,
            foreignTask: $foreignTask,
            sharedTag: $sharedTag,
            subcontractorTag: $subcontractorTag,
            clientTag: $clientTag,
            comments: $comments,
            attachments: $attachments,
            otherSubcontractorEntry: $otherSubcontractorEntry,
            notebooks: $notebooks,
        );

        $this->seedLeakCanaryActivity($fixture, [$subcontractorEntry, $entryOnHiddenTask, $otherSubcontractorEntry]);

        $trashedTask->delete();
        app(RecordActivity::class)->taskDeleted($admin, $trashedTask);

        return $fixture;
    }

    /**
     * Record activity for everything in the fixture, by the people on each side: every list, task, comment, file,
     * notebook and time entry; both descriptions and hidden flags; status and priority changes by the client and the
     * subcontractors; assignees of every type; tags added and removed (including tags only on hidden tasks); and tasks
     * moved into the lists hidden from each side and back.
     *
     * @param  list<TimeEntry>  $timeEntries
     */
    private function seedLeakCanaryActivity(LeakCanaryProject $fixture, array $timeEntries): void
    {
        $record = app(RecordActivity::class);
        $admin = $fixture->admin;
        $lists = [$fixture->sharedList, $fixture->listHiddenFromClients, $fixture->listHiddenFromSubcontractors, $fixture->foreignList];

        foreach ($lists as $list) {
            $record->taskListCreated($admin, $list);
        }

        $record->taskListChanged($admin, $fixture->listHiddenFromClients, ['name' => ['from' => 'Prep', 'to' => 'SUBSECRET-HIDDEN-LIST'], 'hidden_from_clients' => ['from' => false, 'to' => true]]);
        $record->taskListChanged($admin, $fixture->listHiddenFromSubcontractors, ['name' => ['from' => 'Legal', 'to' => 'CLIENTSECRET-HIDDEN-LIST'], 'hidden_from_subcontractors' => ['from' => false, 'to' => true]]);

        $tasks = [
            [$fixture->sharedTask, $admin],
            [$fixture->completedTask, $admin],
            [$fixture->taskHiddenFromClients, $fixture->subcontractor],
            [$fixture->taskHiddenFromSubcontractors, $fixture->client],
            [$fixture->trashedTask, $admin],
            [$fixture->taskInListHiddenFromClients, $admin],
            [$fixture->taskInListHiddenFromSubcontractors, $admin],
            [$fixture->foreignTask, $admin],
        ];

        foreach ($tasks as [$task, $creator]) {
            $record->taskCreated($creator, $task);
            $record->taskChanged($admin, $task, [
                'title' => ['from' => 'Draft', 'to' => $task->title],
                'client_description' => ['from' => null, 'to' => $task->client_description],
                'subcontractor_description' => ['from' => null, 'to' => $task->subcontractor_description],
                'due_on' => ['from' => null, 'to' => Carbon::parse('2026-12-01')],
                'estimated_minutes' => ['from' => null, 'to' => 120],
                'hidden_from_clients' => ['from' => false, 'to' => $task->hidden_from_clients],
                'hidden_from_subcontractors' => ['from' => false, 'to' => $task->hidden_from_subcontractors],
            ]);
            $record->taskChanged($admin, $task, ['status' => ['from' => TaskStatus::QualityAssurance, 'to' => TaskStatus::Completed]]);
            $record->taskAssigned($admin, $task, $admin);
        }

        $record->taskChanged($fixture->subcontractor, $fixture->sharedTask, ['status' => ['from' => TaskStatus::Completed, 'to' => TaskStatus::InProgress]]);
        $record->taskChanged($fixture->otherSubcontractor, $fixture->sharedTask, ['status' => ['from' => TaskStatus::InProgress, 'to' => TaskStatus::QualityAssurance]]);
        $record->taskChanged($fixture->client, $fixture->sharedTask, ['priority' => ['from' => TaskPriority::Low, 'to' => TaskPriority::High]]);

        foreach ([$fixture->client, $fixture->subcontractor, $fixture->otherSubcontractor] as $assignee) {
            $record->taskAssigned($admin, $fixture->sharedTask, $assignee);
            $record->taskUnassigned($admin, $fixture->sharedTask, $assignee);
            $record->taskAssigned($admin, $fixture->sharedTask, $assignee);
        }

        $record->taskAssigned($admin, $fixture->completedTask, $fixture->subcontractor);
        $record->taskAssigned($admin, $fixture->taskHiddenFromClients, $fixture->subcontractor);
        $record->taskAssigned($admin, $fixture->taskHiddenFromSubcontractors, $fixture->client);

        $record->taskTagsChanged($admin, $fixture->sharedTask, [$fixture->sharedTag->id], [$fixture->subcontractorTag->id, $fixture->clientTag->id]);
        $record->taskTagsChanged($admin, $fixture->taskHiddenFromClients, [$fixture->subcontractorTag->id], []);
        $record->taskTagsChanged($admin, $fixture->taskHiddenFromSubcontractors, [$fixture->clientTag->id], []);

        foreach ([[$fixture->sharedTask, $fixture->listHiddenFromClients], [$fixture->completedTask, $fixture->listHiddenFromSubcontractors]] as [$task, $hiddenList]) {
            $record->taskChanged($admin, $task, ['task_list_id' => ['from' => $fixture->sharedList->id, 'to' => $hiddenList->id]]);
            $record->taskChanged($admin, $task, ['task_list_id' => ['from' => $hiddenList->id, 'to' => $fixture->sharedList->id]]);
        }

        foreach ($fixture->comments as $comment) {
            $record->commentPosted($comment, Task::withTrashed()->findOrFail($comment->task_id));
        }

        foreach ($fixture->attachments as $attachment) {
            $record->fileUploaded($attachment);
        }

        foreach ($fixture->notebooks as $notebook) {
            $record->notebookCreated($admin, $notebook);
            $record->notebookUpdated($admin, $notebook);
        }

        foreach ($timeEntries as $entry) {
            $record->timeLogged($entry, User::query()->findOrFail($entry->user_id));
        }

        $adminEntry = TimeEntry::factory()->for($admin)->for($fixture->completedTask)->create(['minutes' => 61]);
        $record->timeLogged($adminEntry, $admin);
    }

    /**
     * Assert that none of the canaries appear in the haystack (ignoring case), naming each one that does.
     *
     * @param  array<string, string>  $canaries
     */
    protected function assertNoCanaries(string $haystack, array $canaries, string $surface): void
    {
        $leaked = array_keys(array_filter(
            $canaries,
            fn (string $canary): bool => Str::contains($haystack, $canary, ignoreCase: true),
        ));

        $this->assertSame([], $leaked, "Canaries leaked into {$surface}.");
    }

    /**
     * Assert that none of the canaries appear anywhere a Livewire component sends to the browser: its HTML (with the
     * serialized snapshot left in), its snapshot and its effects.
     *
     * @param  array<string, string>  $canaries
     */
    protected function assertComponentHasNoCanaries(Testable $component, array $canaries, string $surface): void
    {
        $this->assertNoCanaries($component->html(), $canaries, "{$surface} (HTML and embedded snapshot)");
        $this->assertNoCanaries((string) json_encode($component->snapshot), $canaries, "{$surface} (snapshot)");
        $this->assertNoCanaries((string) json_encode($component->effects), $canaries, "{$surface} (effects)");
    }

    private function canaryComment(Task $task, User $author, Side $side, string $text, ?Comment $transferredFrom = null): Comment
    {
        $factory = Comment::factory()->for($task)->for($author, 'author');

        if ($transferredFrom !== null) {
            $factory = $factory->transferredFrom($transferredFrom);
        }

        return $factory->create([
            'side' => $side,
            'body' => '<p>'.e($text).'</p>',
            'body_text' => $text,
        ]);
    }

    private function canaryProjectFile(string $name, Project $project, AttachmentAudience $audience, User $uploader, ?string $folder): Attachment
    {
        $path = 'projects/'.$project->id.'/'.Str::ulid();
        Storage::disk('attachments')->put($path, 'contents of '.$name);

        return Attachment::factory()->projectFile($project, $folder)->forAudience($audience)->for($uploader, 'uploader')->create([
            'original_name' => $name,
            'path' => $path,
            'mime_type' => 'application/pdf',
        ]);
    }

    private function canaryAttachment(string $name, Task $task, AttachmentAudience $audience, User $uploader, ?Comment $comment): Attachment
    {
        $path = 'tasks/'.$task->id.'/'.Str::ulid();
        Storage::disk('attachments')->put($path, 'contents of '.$name);

        $factory = $comment === null
            ? Attachment::factory()->for($task)->forAudience($audience)
            : Attachment::factory()->forComment($comment);

        return $factory->for($uploader, 'uploader')->create([
            'original_name' => $name,
            'path' => $path,
            'mime_type' => str_ends_with($name, '.zip') ? 'application/zip' : 'application/pdf',
        ]);
    }
}
