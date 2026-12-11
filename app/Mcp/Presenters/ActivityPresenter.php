<?php

namespace App\Mcp\Presenters;

use App\Actions\Time\Duration;
use App\Enums\ActivityType;
use App\Models\Activity;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One activity (from ActivityFeed, already filtered by Activity::visibleTo) as a plain sentence, using the same wording
 * as resources/views/components/activity/item.blade.php. Names come from the live records the feed eager-loaded, and
 * people go through PersonPresenter, so anyone the viewer can't see stays masked.
 */
class ActivityPresenter
{
    public function __construct(private PersonPresenter $people) {}

    /**
     * @param  Collection<int, Tag>  $tags  the feed's tags, keyed by id
     * @return array<string, mixed>
     */
    public function present(Activity $activity, User $viewer, Collection $tags): array
    {
        $actor = $this->people->name($activity->actor, $viewer);

        return [
            'id' => $activity->id,
            'at' => $this->people->moment($activity->created_at, $viewer),
            'type' => $activity->type->value,
            'summary' => trim($actor.' '.$this->describe($activity, $viewer, $tags)),
            'task' => $activity->task === null ? null : [
                'id' => $activity->task->id,
                'title' => $activity->task->title,
                'deleted' => $activity->task->trashed(),
            ],
            'comment_excerpt' => $activity->type === ActivityType::CommentPosted && $activity->comment !== null
                ? Str::limit($activity->comment->body_text, 160)
                : null,
        ];
    }

    /**
     * What the actor did.
     *
     * @param  Collection<int, Tag>  $tags
     */
    private function describe(Activity $activity, User $viewer, Collection $tags): string
    {
        return match ($activity->type) {
            ActivityType::TaskCreated => __('created the task'),
            ActivityType::TaskRenamed => __('renamed the task'),
            ActivityType::TaskDescriptionUpdated => __('updated the description'),
            ActivityType::TaskStatusChanged => $this->change(__('changed the status'), $activity->statusChange()['from']?->label(), $activity->statusChange()['to']?->label()),
            ActivityType::TaskCompleted => __('completed the task'),
            ActivityType::TaskReopened => trim(__('reopened the task').' '.($activity->statusChange()['to'] === null ? '' : __('as').' '.$activity->statusChange()['to']->label())),
            ActivityType::TaskPriorityChanged => $this->change(__('changed the priority'), $activity->priorityChange()['from']?->label(), $activity->priorityChange()['to']?->label()),
            ActivityType::TaskDueDateChanged => $activity->dueDateChange()['to'] === null
                ? __('removed the due date')
                : __('set the due date to').' '.$activity->dueDateChange()['to']->toDateString(),
            ActivityType::TaskEstimateChanged => $activity->estimateChange()['to'] === null
                ? __('removed the estimate')
                : __('set the estimate to').' '.$this->duration((int) $activity->estimateChange()['to']),
            ActivityType::TaskMoved => trim(__('moved the task to').' '.($activity->taskList->name ?? '')),
            ActivityType::TaskVisibilityChanged, ActivityType::TaskListVisibilityChanged => trim(collect($activity->hiddenChanges())
                ->map(fn (bool $isHidden, string $flag): string => match ([$flag, $isHidden]) {
                    ['hidden_from_clients', true] => __('hid it from clients'),
                    ['hidden_from_clients', false] => __('showed it to clients'),
                    ['hidden_from_subcontractors', true] => __('hid it from subcontractors'),
                    default => __('showed it to subcontractors'),
                })
                ->join(__(' and ')).($activity->type === ActivityType::TaskListVisibilityChanged ? ' '.($activity->taskList->name ?? '') : '')),
            ActivityType::TaskAssigned => trim(__('assigned').' '.$this->people->name($activity->assignee, $viewer)),
            ActivityType::TaskUnassigned => trim(__('unassigned').' '.$this->people->name($activity->assignee, $viewer)),
            ActivityType::TaskTagsChanged => $this->tagChange($activity, $tags),
            ActivityType::TaskDeleted => __('deleted the task'),
            ActivityType::TaskRestored => __('restored the task'),
            ActivityType::CommentPosted => $activity->comment === null ? __('commented') : __('commented on the :side side', ['side' => $activity->comment->side->value]),
            ActivityType::FileUploaded => trim(__('uploaded').' '.($activity->attachment->original_name ?? '')),
            ActivityType::TimeLogged => trim(__('logged').' '.($activity->timeEntry === null ? '' : $this->duration($activity->timeEntry->minutes))),
            ActivityType::NotebookCreated => trim(__('created the notebook').' '.($activity->notebook->title ?? '')),
            ActivityType::NotebookUpdated => trim(__('updated the notebook').' '.($activity->notebook->title ?? '')),
            ActivityType::TaskListCreated => trim(__('created the list').' '.($activity->taskList->name ?? '')),
            ActivityType::TaskListRenamed => trim(__('renamed the list to').' '.($activity->taskList->name ?? '')),
        };
    }

    private function change(string $verb, ?string $from, ?string $to): string
    {
        return trim($verb
            .($from === null ? '' : ' '.__('from').' '.$from)
            .($to === null ? '' : ' '.__('to').' '.$to));
    }

    /**
     * @param  Collection<int, Tag>  $tags
     */
    private function tagChange(Activity $activity, Collection $tags): string
    {
        $names = fn (array $ids): string => collect($ids)
            ->map(fn (int $id): ?string => $tags->get($id)?->name)
            ->filter()
            ->join(', ');

        $added = $names($activity->tagIds('added'));
        $removed = $names($activity->tagIds('removed'));

        return match (true) {
            $added === '' && $removed === '' => __('changed the tags'),
            $removed === '' => __('added').' '.$added,
            $added === '' => __('removed').' '.$removed,
            default => __('added').' '.$added.' '.__('and removed').' '.$removed,
        };
    }

    private function duration(int $minutes): string
    {
        $parts = Duration::split($minutes);

        return trim(($parts['hours'] > 0 ? $parts['hours'].'h ' : '').($parts['minutes'] > 0 || $parts['hours'] === 0 ? $parts['minutes'].'m' : ''));
    }
}
