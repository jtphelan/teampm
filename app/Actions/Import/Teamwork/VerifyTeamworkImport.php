<?php

namespace App\Actions\Import\Teamwork;

use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Notebook;
use App\Models\Task;
use App\Models\TimeEntry;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Checks an import against the staged Teamwork data: that nothing is missing, that hours add up, and above all that
 * nothing landed where the other side, or anyone but admins for private things, could read it. It works from the
 * database as it is now, not from what the import said it did.
 */
class VerifyTeamworkImport
{
    public function __construct(private ImportLedger $ledger, private StagedSite $site, private Filesystems $filesystems) {}

    /**
     * What each project should hold and does, and everything that is wrong.
     *
     * @return array{rows: list<array<string, int|string>>, problems: list<string>}
     */
    public function handle(MigrationMap $map): array
    {
        $rows = [];
        $problems = [];

        foreach ($map->projects() as $target) {
            $row = ['project' => $target['name'], 'tasks' => 0, 'comments' => 0, 'minutes' => 0, 'notebooks' => 0, 'files waiting' => 0];

            foreach ($target['sources'] as $source) {
                foreach ($this->source($source['teamwork_id'], $row) as $problem) {
                    $problems[] = "{$target['name']}: {$problem}";
                }

                array_push($problems, ...array_map(fn (string $problem): string => "{$target['name']}: {$problem}", $this->sideLeaks($source['teamwork_id'], $source['audience'], $map)));
            }

            $rows[] = $row;
        }

        return ['rows' => $rows, 'problems' => [...$problems, ...$this->privateLeaks(), ...$this->brokenFiles()]];
    }

    /**
     * Compare one Teamwork project's records with what they became.
     *
     * @param  array<string, int|string>  $row  the project's totals, added to
     * @return list<string>
     */
    private function source(int $sourceId, array &$row): array
    {
        if ($this->ledger->find('project', $sourceId) === null) {
            return ["Teamwork project {$sourceId} wasn't imported"];
        }

        $problems = [];
        $tasks = $this->tasks($sourceId);
        $missingTasks = $tasks->keys()->diff(array_keys($this->ledger->all('task')))->count()
            + $this->gone(Task::class, 'task', $tasks->keys()->all());
        $comments = $this->site->where('comments', 'projectId', $sourceId)->reject(fn (array $comment): bool => $comment['deleted']);
        $inNotebooks = $comments->filter(fn (array $comment): bool => $comment['objectType'] === 'notebook' || $comment['isPrivate'])->count();
        $found = $comments->filter(fn (array $comment): bool => array_any(['comment', 'empty-comment', 'file-comment'], fn (string $type): bool => $this->ledger->find($type, $comment['id']) !== null));
        $missingComments = $comments->count() - $inNotebooks - $found->count() + $this->gone(Comment::class, 'comment', $found->pluck('id')->all());
        $timelogs = $this->site->where('timelogs', 'projectId', $sourceId)->reject(fn (array $timelog): bool => $timelog['deleted']);
        $minutes = (int) $timelogs->sum('minutes');
        $importedMinutes = $this->importedMinutes($timelogs->pluck('id')->all());
        $notebooks = $this->site->where('notebooks', 'projectId', $sourceId)->pluck('id')->filter(fn (int $id): bool => $this->ledger->find('notebook', $id) !== null)->count()
            + $this->site->where('messages', 'projectId', $sourceId)->pluck('id')->filter(fn (int $id): bool => $this->ledger->find('message', $id) !== null)->count();
        $expectedNotebooks = $this->site->where('notebooks', 'projectId', $sourceId)->count() + $this->site->where('messages', 'projectId', $sourceId)->count();

        if ($missingTasks > 0) {
            $problems[] = "{$missingTasks} of {$tasks->count()} tasks are missing";
        }

        if ($missingComments > 0) {
            $problems[] = "{$missingComments} of {$comments->count()} comments are missing";
        }

        if ($minutes !== $importedMinutes) {
            $problems[] = "{$minutes} minutes were logged, but {$importedMinutes} were imported";
        }

        if ($notebooks !== $expectedNotebooks) {
            $problems[] = ($expectedNotebooks - $notebooks)." of {$expectedNotebooks} notebooks and messages are missing";
        }

        $row['tasks'] = (int) $row['tasks'] + $tasks->count() - $missingTasks;
        $row['comments'] = (int) $row['comments'] + $found->count();
        $row['minutes'] = (int) $row['minutes'] + $importedMinutes;
        $row['notebooks'] = (int) $row['notebooks'] + $notebooks;
        $row['files waiting'] = (int) $row['files waiting'] + $this->site->where('files', 'projectId', $sourceId)->filter(fn (array $file): bool => $this->ledger->find('file', $file['id']) === null)->count();

        return $problems;
    }

    /**
     * Records of a source that a side it isn't for could open: its tasks must be hidden from them and hold nothing on
     * their side but what they wrote themselves. On any side, one side's words must never be shown as the other's.
     *
     * @return list<string>
     */
    private function sideLeaks(int $sourceId, AttachmentAudience $audience, MigrationMap $map): array
    {
        $paired = [...array_keys($map->taskPairs()), ...array_values($map->taskPairs())];
        $ids = $this->tasks($sourceId)->keys()->diff($paired)->map(fn (int $id): ?int => $this->ledger->find('task', $id))->filter();
        $problems = [];

        foreach (Side::cases() as $side) {
            $isForThem = $audience->includes($side);

            foreach ($ids->chunk(500) as $chunk) {
                $open = $isForThem ? 0 : Task::query()->whereKey($chunk->all())->where($side->hiddenFlagColumn(), false)->count();
                $described = $isForThem ? 0 : Task::query()->whereKey($chunk->all())->whereNotNull($side->descriptionColumn())->count();
                $misplaced = Comment::query()->whereIn('task_id', $chunk->all())->where('side', $side)
                    ->whereHas('author', fn ($author) => $isForThem ? $author->where('type', $side->opposite()->value) : $author->where('type', '!=', $side->value))->count();

                if ($open + $described + $misplaced > 0) {
                    $problems[] = "{$open} tasks aren't hidden from the {$side->value} side, {$described} have a description there and {$misplaced} comments there are by someone else";
                }
            }
        }

        return $problems;
    }

    /**
     * Anything private in Teamwork that someone other than an admin could read.
     *
     * @return list<string>
     */
    private function privateLeaks(): array
    {
        $problems = [];
        $comments = $this->site->all('comments')->where('isPrivate', true)->pluck('id')->filter(fn (int $id): bool => $this->ledger->find('comment', $id) !== null)->count();

        if ($comments > 0) {
            $problems[] = "{$comments} private comments were posted on a task";
        }

        foreach ([
            'files' => [Attachment::class, 'file', $this->site->all('files')->where('isPrivate', true)->keys()],
            'notebooks' => [Notebook::class, 'notebook', $this->site->all('notebooks')->filter(fn (array $row): bool => $row['isPrivate'] || $row['secureContent'])->keys()],
            'notebooks of private comments' => [Notebook::class, 'private-comment', collect(array_keys($this->ledger->all('private-comment')))],
        ] as $what => [$model, $type, $sourceIds]) {
            $ids = $sourceIds->map(fn (int $id): ?int => $this->ledger->find($type, $id))->filter()->unique();
            $open = $model::query()->whereKey($ids->all())->where('audience', '!=', AttachmentAudience::AdminsOnly)->count();

            if ($open > 0) {
                $problems[] = "{$open} private {$what} aren't Admins only";
            }
        }

        return $problems;
    }

    /**
     * Imported files whose stored contents are missing or the wrong size.
     *
     * @return list<string>
     */
    private function brokenFiles(): array
    {
        $broken = 0;

        foreach (Attachment::query()->whereKey(array_values($this->ledger->all('file')))->lazyById() as $attachment) {
            $disk = $this->filesystems->disk($attachment->disk);

            if (! $disk->exists($attachment->path) || $disk->size($attachment->path) !== $attachment->size) {
                $broken++;
            }
        }

        return $broken === 0 ? [] : ["{$broken} stored files are missing or damaged"];
    }

    /**
     * A Teamwork project's tasks by id.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function tasks(int $sourceId): Collection
    {
        return $this->site->where('tasklists', 'projectId', $sourceId)
            ->flatMap(fn (array $list): Collection => $this->site->where('tasks', 'tasklistId', $list['id']))->keyBy('id');
    }

    /**
     * How many imported records are no longer in the database.
     *
     * @param  class-string<Task|Comment>  $model
     * @param  array<int, int>  $sourceIds
     */
    private function gone(string $model, string $type, array $sourceIds): int
    {
        $ids = collect($sourceIds)->map(fn (int $id): ?int => $this->ledger->find($type, $id))->filter()->unique();

        return $ids->count() - (int) $ids->chunk(500)->sum(fn (Collection $chunk): int => $model::query()->withTrashed()->whereKey($chunk->all())->count());
    }

    /**
     * @param  array<int, int>  $sourceIds
     */
    private function importedMinutes(array $sourceIds): int
    {
        return (int) collect($sourceIds)->chunk(500)->sum(fn (Collection $chunk): int => (int) TimeEntry::query()
            ->whereIn('id', DB::table('teamwork_imports')->select('importable_id')->where('source_type', 'timelog')->whereIn('source_id', $chunk->all()))
            ->sum('minutes'));
    }
}
