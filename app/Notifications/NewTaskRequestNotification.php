<?php

namespace App\Notifications;

use App\Enums\Side;
use App\Models\Task;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * A client or subcontractor created a task in a project the recipient (its owner) looks after. The mail is about the
 * creator's side and carries only that side's description.
 */
class NewTaskRequestNotification extends TaskMailNotification
{
    public function __construct(
        Task $task,
        Side $side,
        public User $creator,
    ) {
        parent::__construct($task, $side);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $recipient = $this->recipient($notifiable);
        $otherSide = $this->side->opposite();

        return $this->taskMail($recipient)->markdown(match ($this->side) {
            Side::Client => 'mail.new-task-request.client',
            Side::Subcontractor => 'mail.new-task-request.subcontractor',
        }, [
            ...$this->taskData($recipient),
            'creatorName' => $this->displayName($this->creator, $recipient),
            'descriptionHtml' => $this->mailHtml($this->task->descriptionFor($this->side)),
            'isHiddenFromOtherSide' => (bool) $this->task->getAttribute($otherSide->hiddenFlagColumn()),
        ]);
    }
}
