<?php

namespace App\Notifications;

use App\Enums\Side;
use App\Models\Task;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The recipient was assigned to a task. The mail carries the description for the recipient's side only.
 */
class TaskAssignedNotification extends TaskMailNotification
{
    public function __construct(
        Task $task,
        Side $side,
        public User $actor,
    ) {
        parent::__construct($task, $side);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $recipient = $this->recipient($notifiable);

        return $this->taskMail($recipient)->markdown(match ($this->side) {
            Side::Client => 'mail.task-assigned.client',
            Side::Subcontractor => 'mail.task-assigned.subcontractor',
        }, [
            ...$this->taskData($recipient),
            'actorName' => $this->displayName($this->actor, $recipient),
            'descriptionHtml' => $this->mailHtml($this->task->descriptionFor($this->side)),
            'dueOn' => $this->task->due_on?->format('M j, Y'),
            'priority' => $this->task->priority->label(),
            'status' => $this->task->status->label(),
        ]);
    }
}
