<?php

namespace App\Actions\Import\Teamwork;

use App\Actions\SanitizeHtml;
use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds one TeamPM project from its Teamwork sources: members, lists, tasks, comments and time.
 *
 * It writes the records itself instead of going through the app's actions, which stamp the current time, refuse
 * deactivated authors, limit how fast comments are posted and send email. Each source is for one side or for both: its
 * lists and tasks are hidden from a side it isn't for, and its descriptions and admins' comments go where it is for.
 */
class ImportTeamworkProject
{
    private const int MAX_DESCRIPTION_BYTES = 65_535;

    /**
     * @var array<int, int> next position by task list
     */
    private array $nextPosition = [];

    public function __construct(
        private ImportLedger $ledger,
        private ImportReport $report,
        private StagedSite $site,
        private ConvertTeamworkContent $convert,
        private SanitizeHtml $sanitizeHtml,
        private ImportTeamworkPeople $importPeople,
        #[Config('services.teamwork.site')] private ?string $host,
    ) {}

    /**
     * @param  array{name: string, company: string, archived: bool, sources: list<array{teamwork_id: int, audience: AttachmentAudience}>}  $target
     * @param  array<int, int>  $tagIds  TeamPM tag ids by Teamwork tag id
     */
    public function handle(array $target, MigrationMap $map, ImportedPeople $people, array $tagIds): Project
    {
        $project = $this->project($target, $people);
        $this->nextPosition = [];
        $pairs = $map->taskPairs();
        $rules = $map->statusRules();
        $inPairs = array_flip([...array_keys($pairs), ...array_values($pairs)]);

        $this->pairs($project, $target, $pairs, $people, $rules, $tagIds);

        foreach ($this->lists($target['sources']) as [$row, $audience]) {
            $list = $this->taskList($project, $row, $audience);

            foreach ($this->inTreeOrder($this->site->where('tasks', 'tasklistId', $row['id'])) as $task) {
                if (! isset($inPairs[$task['id']])) {
                    $this->task($project, $list, [[$task, $audience]], $people, $rules, $tagIds);
                }
            }
        }

        foreach ($target['sources'] as $source) {
            $this->time($project, $source['teamwork_id'], $people);
        }

        return $project;
    }

    /**
     * @param  array{name: string, company: string, archived: bool, sources: list<array{teamwork_id: int, audience: AttachmentAudience}>}  $target
     */
    private function project(array $target, ImportedPeople $people): Project
    {
        $sources = collect($target['sources'])->map(fn (array $source): array => $this->site->all('projects')[$source['teamwork_id']]);
        $importedId = $sources->map(fn (array $source): ?int => $this->ledger->find('project', $source['id']))->filter()->first();

        if ($importedId !== null) {
            $project = Project::query()->findOrFail($importedId);
        } else {
            $updatedAt = Carbon::parse($sources->max('updatedAt'));
            $project = $this->ledger->create('project', $sources->firstOrFail()['id'], new Project, [
                'company_id' => $this->importPeople->company($target['company'])->id,
                'owner_id' => $people->owner->id,
                'name' => Str::limit($target['name'], 250),
                'description' => $sources->pluck('description')->filter()->map(fn (string $text): string => trim(html_entity_decode(strip_tags($text))))->unique()->implode("\n\n") ?: null,
                'archived_at' => $target['archived'] ? $updatedAt : null,
                'created_at' => Carbon::parse($sources->min('createdAt')),
                'updated_at' => $updatedAt,
            ]);
            $this->report->added($target['name'], 'project');
        }

        foreach ($sources as $source) {
            if ($this->ledger->find('project', $source['id']) === null) {
                $this->ledger->remember('project', $source['id'], $project);
            }
        }

        $members = $sources->flatMap(fn (array $source): array => $this->site->memberIds($source['id']))
            ->map(fn (int $personId) => $people->user($personId))
            ->filter(fn ($user): bool => ! $user->isAdmin() && $user->isActive())->pluck('id')->unique();
        $project->members()->syncWithoutDetaching($members->all());

        return $project;
    }

    /**
     * The sources' lists in the order their project shows them: source by source, but with every list that was finished
     * in Teamwork after the ones still in use.
     *
     * @param  list<array{teamwork_id: int, audience: AttachmentAudience}>  $sources
     * @return list<array{array<string, mixed>, AttachmentAudience}>
     */
    private function lists(array $sources): array
    {
        $lists = [];

        foreach ($sources as $source) {
            foreach ($this->site->where('tasklists', 'projectId', $source['teamwork_id'])->sortBy([['displayOrder', 'asc'], ['id', 'asc']]) as $row) {
                $lists[] = [$row, $source['audience']];
            }
        }

        return array_values(collect($lists)->sortBy(fn (array $list): int => ($list[0]['status'] ?? null) === 'completed' ? 1 : 0)->all());
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function taskList(Project $project, array $row, AttachmentAudience $audience): TaskList
    {
        $importedId = $this->ledger->find('tasklist', $row['id']);

        if ($importedId !== null) {
            return TaskList::query()->findOrFail($importedId);
        }

        $this->report->added($project->name, 'lists');

        return $this->ledger->create('tasklist', $row['id'], new TaskList, [
            'project_id' => $project->id,
            'name' => Str::limit($row['name'], 250),
            'description' => trim(strip_tags((string) $row['description'])) ?: null,
            'position' => $this->nextListPosition($project),
            ...$this->hiddenFlags($row['isPrivate'] ? [] : [$audience]),
            'created_at' => Carbon::parse($row['createdAt'] ?? 'now'),
            'updated_at' => Carbon::parse($row['updatedAt'] ?? 'now'),
        ]);
    }

    private function nextListPosition(Project $project): int
    {
        $last = TaskList::query()->where('project_id', $project->id)->max('position');

        return $last === null ? 0 : (int) $last + 1;
    }

    /**
     * Create a task from one Teamwork task, or from a client and a subcontractor task that are the same work. Then add
     * whatever is missing from it: comments may have been posted since an earlier import.
     *
     * @param  non-empty-list<array{array<string, mixed>, AttachmentAudience}>  $halves  each Teamwork task and its side, the client's first
     * @param  array<string, TaskStatus>  $rules
     * @param  array<int, int>  $tagIds
     */
    private function task(Project $project, TaskList $list, array $halves, ImportedPeople $people, array $rules, array $tagIds): void
    {
        $main = $halves[0][0];
        $importedId = $this->ledger->find('task', $main['id']);

        if ($importedId !== null) {
            $task = Task::query()->withTrashed()->findOrFail($importedId);
        } else {
            $status = $this->status($halves, $rules);
            $task = (new Task)->setRelation('taskList', $list);
            $title = Str::squish($main['name']);
            $attributes = [
                'task_list_id' => $list->id,
                'project_id' => $project->id,
                'title' => Str::limit($title, 252, '…') ?: 'Untitled',
                'status' => $status,
                'priority' => match ($main['priority'] ?? 'none') {
                    'high' => TaskPriority::High,
                    'low' => TaskPriority::Low,
                    default => TaskPriority::Medium,
                },
                'due_on' => $main['dueDate'] === null ? null : Str::substr($main['dueDate'], 0, 10),
                'estimated_minutes' => collect($halves)->pluck('0.estimateMinutes')->filter()->last(),
                'position' => $this->nextTaskPosition($list),
                'creator_id' => $people->user($main['createdByUserId'])->id,
                'completed_at' => $status === TaskStatus::Completed ? Carbon::parse($main['completedAt'] ?? $main['updatedAt']) : null,
                'created_at' => Carbon::parse($main['createdAt']),
                'updated_at' => Carbon::parse($main['updatedAt'] ?? $main['createdAt']),
            ];

            foreach ($halves as [$half, $audience]) {
                $description = $this->description($half, Str::length($title) > 252 ? $title : null);

                foreach (Side::cases() as $side) {
                    if ($audience->includes($side)) {
                        $attributes[$side->descriptionColumn()] = $description;
                    }
                }
            }

            $this->ledger->create('task', $main['id'], $task, [...$attributes, ...$this->hiddenFlags(array_column($halves, 1))]);
            $this->report->added($project->name, 'tasks');
            $this->assign($project, $task, $halves, $people);
            $this->tag($task, $halves, $tagIds);
        }

        foreach ($halves as [$half, $audience]) {
            if ($this->ledger->find('task', $half['id']) === null) {
                $this->ledger->remember('task', $half['id'], $task);
            }

            $this->comments($project, $task, $half, $audience, $people);
        }
    }

    /**
     * The hidden flags of something meant for those audiences: set for each side none of them includes.
     *
     * @param  array<int, AttachmentAudience>  $audiences
     * @return array<string, bool>
     */
    private function hiddenFlags(array $audiences): array
    {
        $flags = [];

        foreach (Side::cases() as $side) {
            $flags[$side->hiddenFlagColumn()] = ! array_any($audiences, fn (AttachmentAudience $audience): bool => $audience->includes($side));
        }

        return $flags;
    }

    /**
     * Combine the client and subcontractor tasks the user paired, in a list both sides see. It is made first, so it
     * comes first.
     *
     * @param  array{name: string, company: string, archived: bool, sources: list<array{teamwork_id: int, audience: AttachmentAudience}>}  $target
     * @param  array<int, int>  $pairs  client task ids by subcontractor task id
     * @param  array<string, TaskStatus>  $rules
     * @param  array<int, int>  $tagIds
     */
    private function pairs(Project $project, array $target, array $pairs, ImportedPeople $people, array $rules, array $tagIds): void
    {
        $sourceIds = array_column($target['sources'], 'teamwork_id');
        $list = null;

        foreach ($pairs as $subcontractorTaskId => $clientTaskId) {
            $client = $this->site->all('tasks')[$clientTaskId];

            if (! in_array($this->site->all('tasklists')[$client['tasklistId']]['projectId'], $sourceIds, true)) {
                continue;
            }

            $list ??= $project->taskLists()->firstOrCreate(['name' => 'Shared tasks'], ['position' => $this->nextListPosition($project)]);
            $this->task($project, $list, [[$client, AttachmentAudience::Client], [$this->site->all('tasks')[$subcontractorTaskId], AttachmentAudience::Subcontractor]], $people, $rules, $tagIds);
        }
    }

    /**
     * The most advanced status: completed when Teamwork says so, otherwise what the tags say.
     *
     * @param  non-empty-list<array{array<string, mixed>, AttachmentAudience}>  $halves
     * @param  array<string, TaskStatus>  $rules
     */
    private function status(array $halves, array $rules): TaskStatus
    {
        if ($halves[0][0]['status'] === 'completed') {
            return TaskStatus::Completed;
        }

        $fromTags = collect($halves)->flatMap(fn (array $half): array => $half[0]['tagIds'] ?? [])
            ->map(fn (int $tagId): ?TaskStatus => $rules[Str::lower($this->site->all('tags')[$tagId]['name'] ?? '')] ?? null);

        return match (true) {
            $fromTags->contains(TaskStatus::QualityAssurance) => TaskStatus::QualityAssurance,
            $fromTags->contains(TaskStatus::InProgress) => TaskStatus::InProgress,
            default => TaskStatus::NotStarted,
        };
    }

    /**
     * A task's description, led by its full title when that was too long, and by its parent when it was a subtask.
     *
     * @param  array<string, mixed>  $row
     */
    private function description(array $row, ?string $fullTitle): ?string
    {
        $html = $row['descriptionContentType'] === 'HTML' ? $this->convert->html($row['description']) : $this->convert->markdown($row['description']);
        $parent = $this->site->all('tasks')[$row['parentTaskId'] ?? 0] ?? null;

        if ($parent !== null) {
            $html = $this->convert->html('<p>Subtask of <a href="'.$this->teamworkTaskUrl($parent['id']).'">'.e($parent['name']).'</a></p>').$html;
        }

        if ($fullTitle !== null) {
            $html = '<p><strong>'.e($fullTitle).'</strong></p>'.$html;
        }

        if (strlen($html) > self::MAX_DESCRIPTION_BYTES) {
            $this->report->note('Descriptions cut to fit', $row['name']);
            $html = $this->sanitizeHtml->handle(mb_strcut($html, 0, self::MAX_DESCRIPTION_BYTES - 1_000, 'UTF-8').'…');
        }

        return $html === '' ? null : $html;
    }

    /**
     * Assign the people who can still open the task.
     *
     * @param  non-empty-list<array{array<string, mixed>, AttachmentAudience}>  $halves
     */
    private function assign(Project $project, Task $task, array $halves, ImportedPeople $people): void
    {
        $memberIds = $project->members()->pluck('users.id');
        $userIds = [];

        foreach ($halves as [$half, $audience]) {
            foreach ($half['assigneeUserIds'] ?? [] as $personId) {
                $user = $people->user($personId);

                if ($user->isActive() && array_any($user->visibleSides(), $audience->includes(...)) && ($user->isAdmin() || $memberIds->contains($user->id))) {
                    $userIds[$user->id] = true;
                } elseif ($task->status !== TaskStatus::Completed) {
                    $this->report->note('Open tasks that lost an assignee who no longer has access', "{$project->name}: {$task->title} (".$people->nameFor($personId, AttachmentAudience::AdminsOnly).')');
                }
            }
        }

        DB::table('task_user')->insert(array_map(fn (int $userId): array => [
            'task_id' => $task->id, 'user_id' => $userId, 'created_at' => $task->created_at, 'updated_at' => $task->created_at,
        ], array_keys($userIds)));
    }

    /**
     * @param  non-empty-list<array{array<string, mixed>, AttachmentAudience}>  $halves
     * @param  array<int, int>  $tagIds
     */
    private function tag(Task $task, array $halves, array $tagIds): void
    {
        $ids = collect($halves)->flatMap(fn (array $half): array => $half[0]['tagIds'] ?? [])->map(fn (int $tagId): ?int => $tagIds[$tagId] ?? null)->filter()->unique();

        DB::table('tag_task')->insert(array_values($ids->map(fn (int $tagId): array => ['task_id' => $task->id, 'tag_id' => $tagId])->all()));
    }

    /**
     * Add the comments on a Teamwork task, and on the files attached to it, each on its author's side. An admin's go
     * where the source is for; when that is both, with the last person who isn't an admin, or the first to follow. When
     * nobody else took part they stay with subcontractors: showing a client too much is the costlier mistake.
     *
     * Private comments are left to ImportTeamworkNotebooks, which keeps them for admins.
     *
     * @param  array<string, mixed>  $row
     */
    private function comments(Project $project, Task $task, array $row, AttachmentAudience $audience, ImportedPeople $people): void
    {
        $comments = collect($this->site->commentsOn('task', $row['id']));
        $fileIds = $comments->flatMap(fn (array $comment): array => $comment['fileIds'] ?? [])->concat(array_column($row['attachments'] ?? [], 'id'))->unique();
        $onFiles = $fileIds->flatMap(fn (int $fileId): array => $this->site->commentsOn('file', $fileId));

        $comments = $comments->concat($onFiles)->sortBy([['postedDateTime', 'asc'], ['id', 'asc']])->reject(fn (array $comment): bool => $comment['isPrivate']);
        $firstOther = $comments->first(fn (array $comment): bool => ! $people->user($comment['postedByUserId'])->isAdmin());
        $adminSide = match ($audience) {
            AttachmentAudience::Client => Side::Client,
            AttachmentAudience::Both => $firstOther === null ? Side::Subcontractor : $people->sideOf($firstOther['postedByUserId'], Side::Subcontractor),
            default => Side::Subcontractor,
        };

        foreach ($comments as $comment) {
            $side = $people->sideOf($comment['postedByUserId'], $adminSide);

            if ($audience === AttachmentAudience::Both) {
                $adminSide = $side;
            }

            if ($this->ledger->find('comment', $comment['id']) !== null) {
                continue;
            }

            $body = $this->convert->html($comment['htmlBody'] ?: $comment['body']);

            if ($body === '' && ($comment['fileIds'] ?? []) === []) {
                $this->report->note('Empty comments left out', "{$project->name}: {$task->title}");
                $this->ledger->remember('empty-comment', $comment['id'], $task);

                continue;
            }

            $former = $people->formerName($comment['postedByUserId']);
            $body = ($former === null ? '' : '<p><em>Originally posted by '.e($former).'</em></p>')
                .($comment['objectType'] === 'file' ? '<p><em>On the file '.e($this->site->all('files')[$comment['objectId']]['displayName'] ?? '').'</em></p>' : '')
                .$body;
            $postedAt = Carbon::parse($comment['postedDateTime']);
            $editedAt = $comment['dateLastEdited'] === null ? $postedAt : Carbon::parse($comment['dateLastEdited']);

            $this->ledger->create('comment', $comment['id'], new Comment, [
                'task_id' => $task->id,
                'author_id' => $people->user($comment['postedByUserId'])->id,
                'side' => $side,
                'body' => $body,
                'body_text' => $this->sanitizeHtml->toPlainText($body),
                'edited_at' => $editedAt->greaterThan($postedAt) ? $editedAt : null,
                'created_at' => $postedAt,
                'updated_at' => $editedAt,
            ]);
            $this->report->added($project->name, 'comments');
        }
    }

    /**
     * Add a source's time. Entries without a task, or on one deleted from Teamwork, go on a task of their own.
     */
    private function time(Project $project, int $sourceId, ImportedPeople $people): void
    {
        foreach ($this->site->where('timelogs', 'projectId', $sourceId)->sortBy('timeLogged') as $row) {
            if ($row['deleted'] || $this->ledger->find('timelog', $row['id']) !== null) {
                continue;
            }

            $user = $people->user($row['userId']);

            if ($user->isClient() || $row['minutes'] <= 0) {
                $this->report->note($user->isClient() ? 'Time logged by clients left out' : 'Time entries of zero minutes left out', "{$project->name}: {$row['timeLogged']}");

                continue;
            }

            if ($row['minutes'] > 1_440) {
                $this->report->note('Time entries longer than a day, kept as they are', "{$project->name}: {$row['timeLogged']}, {$row['minutes']} minutes");
            }

            $startedAt = Carbon::parse($row['timeLogged']);
            $former = $people->formerName($row['userId']);
            $description = trim(html_entity_decode(strip_tags((string) $row['description'])));

            $this->ledger->create('timelog', $row['id'], new TimeEntry, [
                'user_id' => $user->id,
                'task_id' => $this->ledger->find('task', (int) $row['taskId']) ?? $this->generalTask($project, $sourceId, $people)->id,
                'project_id' => $project->id,
                'spent_on' => $startedAt->copy()->setTimezone($people->timezone($row['userId']))->toDateString(),
                'minutes' => $row['minutes'],
                'started_at' => $row['hasStartTime'] ? $startedAt : null,
                'ended_at' => $row['hasStartTime'] ? $startedAt->copy()->addMinutes($row['minutes']) : null,
                'description' => ($former === null ? $description : trim("{$former}: {$description}", ': ')) ?: null,
                'billable' => (bool) $row['isBillable'],
                'created_at' => Carbon::parse($row['createdAt'] ?? $row['timeLogged']),
                'updated_at' => Carbon::parse($row['updatedAt'] ?? $row['createdAt'] ?? $row['timeLogged']),
            ]);
            $this->report->added($project->name, 'time entries');
        }
    }

    /**
     * The task that holds a source's time without a task: completed, so it stays out of the way, and hidden from clients.
     */
    private function generalTask(Project $project, int $sourceId, ImportedPeople $people): Task
    {
        $importedId = $this->ledger->find('general-task', $sourceId);

        if ($importedId !== null) {
            return Task::query()->findOrFail($importedId);
        }

        $list = $project->taskLists()->firstOrCreate(
            ['name' => 'Teamwork time'],
            ['position' => $this->nextListPosition($project), 'hidden_from_clients' => true],
        );

        return $this->ledger->create('general-task', $sourceId, (new Task)->setRelation('taskList', $list), [
            'task_list_id' => $list->id,
            'project_id' => $project->id,
            'title' => 'General time (Teamwork: '.Str::limit($this->site->all('projects')[$sourceId]['name'], 200).')',
            'status' => TaskStatus::Completed,
            'priority' => TaskPriority::Low,
            'hidden_from_clients' => true,
            'position' => $this->nextTaskPosition($list),
            'creator_id' => $people->owner->id,
            'completed_at' => $project->updated_at,
            'created_at' => $project->created_at,
            'updated_at' => $project->updated_at,
        ]);
    }

    /**
     * A list's tasks as Teamwork shows them, each followed by its subtasks.
     *
     * @param  Collection<int, array<string, mixed>>  $tasks
     * @return list<array<string, mixed>>
     */
    private function inTreeOrder(Collection $tasks): array
    {
        $ids = $tasks->pluck('id')->flip();
        $children = $tasks->sortBy([['displayOrder', 'asc'], ['id', 'asc']])
            ->groupBy(fn (array $task): int => $ids->has($task['parentTaskId'] ?? 0) ? $task['parentTaskId'] : 0);
        $ordered = [];
        $visit = function (int $parentId) use (&$visit, $children, &$ordered): void {
            foreach ($children->get($parentId, new Collection) as $task) {
                $ordered[] = $task;
                $visit($task['id']);
            }
        };
        $visit(0);

        return $ordered;
    }

    private function nextTaskPosition(TaskList $list): int
    {
        $this->nextPosition[$list->id] ??= ((int) Task::query()->withTrashed()->where('task_list_id', $list->id)->max('position')) + ($list->tasks()->withTrashed()->exists() ? 1 : 0);

        return $this->nextPosition[$list->id]++;
    }

    private function teamworkTaskUrl(int $taskId): string
    {
        return "https://{$this->host}/app/tasks/{$taskId}";
    }
}
