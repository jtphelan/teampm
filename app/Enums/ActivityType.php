<?php

namespace App\Enums;

/**
 * What an activity records. Who may see each one is decided when it is recorded (RecordActivity) and enforced by
 * Activity::visibleTo().
 */
enum ActivityType: string
{
    case TaskCreated = 'task_created';
    case TaskRenamed = 'task_renamed';
    case TaskDescriptionUpdated = 'task_description_updated';
    case TaskStatusChanged = 'task_status_changed';
    case TaskCompleted = 'task_completed';
    case TaskReopened = 'task_reopened';
    case TaskPriorityChanged = 'task_priority_changed';
    case TaskDueDateChanged = 'task_due_date_changed';
    case TaskEstimateChanged = 'task_estimate_changed';
    case TaskMoved = 'task_moved';
    case TaskVisibilityChanged = 'task_visibility_changed';
    case TaskAssigned = 'task_assigned';
    case TaskUnassigned = 'task_unassigned';
    case TaskTagsChanged = 'task_tags_changed';
    case TaskDeleted = 'task_deleted';
    case TaskRestored = 'task_restored';
    case CommentPosted = 'comment_posted';
    case FileUploaded = 'file_uploaded';
    case TimeLogged = 'time_logged';
    case NotebookCreated = 'notebook_created';
    case NotebookUpdated = 'notebook_updated';
    case TaskListCreated = 'task_list_created';
    case TaskListRenamed = 'task_list_renamed';
    case TaskListVisibilityChanged = 'task_list_visibility_changed';

    public function label(): string
    {
        return match ($this) {
            self::TaskCreated => 'Task created',
            self::TaskRenamed => 'Task renamed',
            self::TaskDescriptionUpdated => 'Description updated',
            self::TaskStatusChanged => 'Status changed',
            self::TaskCompleted => 'Task completed',
            self::TaskReopened => 'Task reopened',
            self::TaskPriorityChanged => 'Priority changed',
            self::TaskDueDateChanged => 'Due date changed',
            self::TaskEstimateChanged => 'Estimate changed',
            self::TaskMoved => 'Task moved',
            self::TaskVisibilityChanged => 'Visibility changed',
            self::TaskAssigned => 'Assigned',
            self::TaskUnassigned => 'Unassigned',
            self::TaskTagsChanged => 'Tags changed',
            self::TaskDeleted => 'Task deleted',
            self::TaskRestored => 'Task restored',
            self::CommentPosted => 'Comment',
            self::FileUploaded => 'File uploaded',
            self::TimeLogged => 'Time logged',
            self::NotebookCreated => 'Notebook created',
            self::NotebookUpdated => 'Notebook updated',
            self::TaskListCreated => 'List created',
            self::TaskListRenamed => 'List renamed',
            self::TaskListVisibilityChanged => 'List visibility changed',
        };
    }

    /**
     * The feed filter this activity belongs to.
     */
    public function category(): ActivityCategory
    {
        return match ($this) {
            self::CommentPosted => ActivityCategory::Comments,
            self::FileUploaded => ActivityCategory::Files,
            self::TimeLogged => ActivityCategory::Time,
            self::NotebookCreated, self::NotebookUpdated => ActivityCategory::Notebooks,
            self::TaskListCreated, self::TaskListRenamed, self::TaskListVisibilityChanged => ActivityCategory::Lists,
            default => ActivityCategory::Tasks,
        };
    }

    /**
     * The Heroicon shown beside the activity.
     */
    public function icon(): string
    {
        return match ($this) {
            self::TaskCreated => 'plus-circle',
            self::TaskRenamed, self::TaskListRenamed => 'pencil',
            self::TaskDescriptionUpdated => 'document-text',
            self::TaskStatusChanged => 'arrow-path',
            self::TaskCompleted => 'check-circle',
            self::TaskReopened, self::TaskRestored => 'arrow-uturn-left',
            self::TaskPriorityChanged => 'flag',
            self::TaskDueDateChanged => 'calendar',
            self::TaskEstimateChanged => 'calculator',
            self::TaskMoved => 'arrows-right-left',
            self::TaskVisibilityChanged, self::TaskListVisibilityChanged => 'eye-slash',
            self::TaskAssigned => 'user-plus',
            self::TaskUnassigned => 'user-minus',
            self::TaskTagsChanged => 'tag',
            self::TaskDeleted => 'trash',
            self::CommentPosted => 'chat-bubble-left',
            self::FileUploaded => 'paper-clip',
            self::TimeLogged => 'clock',
            self::NotebookCreated => 'book-open',
            self::NotebookUpdated => 'pencil-square',
            self::TaskListCreated => 'queue-list',
        };
    }
}
