<?php

namespace App\Notifications;

use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Models\Task;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The acknowledgment for a task sent in through a project's public form or API, to the person who sent it. It doubles
 * as a warning when someone else used their address, and replying to it posts in the Client conversation.
 */
class TaskSubmittedNotification extends TaskMailNotification
{
    public function __construct(Task $task)
    {
        parent::__construct($task, Side::Client);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $recipient = $this->recipient($notifiable);

        return $this->taskMail($recipient)->markdown('mail.task-submitted.client', [
            ...$this->taskData($recipient),
            'descriptionHtml' => $this->mailHtml($this->task->client_description),
            'attachmentNames' => $this->task->attachments()
                ->whereNull('comment_id')
                ->where('audience', AttachmentAudience::Client->value)
                ->orderBy('id')
                ->pluck('original_name')
                ->all(),
        ]);
    }
}
