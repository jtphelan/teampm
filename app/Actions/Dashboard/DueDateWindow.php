<?php

namespace App\Actions\Dashboard;

use App\Actions\Time\UserTime;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Today and the rest of this week (Monday to Sunday) on the viewer's own calendar, from UserTime, so a task due
 * "today" is today where the viewer is rather than in UTC.
 *
 * The date strings bound the half-open ranges the queries use (due_on >= from and due_on < until), which compare
 * correctly whether the database stores due_on as a date or as a midnight datetime.
 */
class DueDateWindow
{
    public function __construct(public readonly CarbonImmutable $today) {}

    public static function for(User $viewer): self
    {
        return new self(UserTime::now($viewer)->startOfDay());
    }

    /**
     * Today's date (Y-m-d).
     */
    public function todayDate(): string
    {
        return $this->today->toDateString();
    }

    /**
     * Tomorrow's date (Y-m-d), the end of today's half-open range.
     */
    public function tomorrowDate(): string
    {
        return $this->today->addDay()->toDateString();
    }

    /**
     * The Monday this week started on.
     */
    public function weekStart(): CarbonImmutable
    {
        return $this->today->startOfWeek(CarbonInterface::MONDAY);
    }

    /**
     * The Sunday this week ends on.
     */
    public function weekEnd(): CarbonImmutable
    {
        return $this->today->endOfWeek(CarbonInterface::SUNDAY)->startOfDay();
    }

    /**
     * The Monday after this week (Y-m-d), the end of this week's half-open range.
     */
    public function nextWeekDate(): string
    {
        return $this->weekEnd()->addDay()->toDateString();
    }

    /**
     * An incomplete task due before today.
     */
    public function isOverdue(Task $task): bool
    {
        return $task->status !== TaskStatus::Completed
            && $task->due_on !== null
            && $task->due_on->toDateString() < $this->todayDate();
    }

    public function bucketFor(Task $task): DueBucket
    {
        if ($task->due_on === null) {
            return DueBucket::NoDueDate;
        }

        $dueDate = $task->due_on->toDateString();

        return match (true) {
            $dueDate < $this->todayDate() => $task->status === TaskStatus::Completed ? DueBucket::Earlier : DueBucket::Overdue,
            $dueDate === $this->todayDate() => DueBucket::Today,
            $dueDate < $this->nextWeekDate() => DueBucket::ThisWeek,
            default => DueBucket::Later,
        };
    }

    /**
     * The tasks grouped by bucket, in bucket order, leaving out empty buckets. Tasks keep their order within a bucket.
     *
     * @param  Collection<int, Task>  $tasks
     * @return list<array{bucket: DueBucket, tasks: Collection<int, Task>}>
     */
    public function group(Collection $tasks): array
    {
        $groups = [];

        foreach (DueBucket::cases() as $bucket) {
            $bucketTasks = $tasks->filter(fn (Task $task): bool => $this->bucketFor($task) === $bucket)->values();

            if ($bucketTasks->isNotEmpty()) {
                $groups[] = ['bucket' => $bucket, 'tasks' => $bucketTasks];
            }
        }

        return $groups;
    }
}
