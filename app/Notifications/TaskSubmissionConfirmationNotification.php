<?php

namespace App\Notifications;

use App\Actions\Submissions\SubmitTask;
use App\Models\TaskSubmission;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

/**
 * Asks the person who submitted a task through a public form or API to confirm their email address. Sent on demand to
 * the address, since they may not have an account yet. It carries the plain token (only its hash is stored) and only
 * what they typed themselves.
 */
class TaskSubmissionConfirmationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public readonly int $submissionId;

    public readonly string $projectName;

    public readonly string $taskTitle;

    public function __construct(TaskSubmission $submission, public readonly string $token)
    {
        $this->submissionId = $submission->id;
        $this->projectName = $submission->project->name;
        $this->taskTitle = $submission->title;

        $this->afterCommit();
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Send only while the submission still waits for this token.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return TaskSubmission::query()
            ->whereKey($this->submissionId)
            ->where('token_hash', hash('sha256', $this->token))
            ->whereNull('confirmed_at')
            ->exists();
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Confirm your request to :project', ['project' => $this->projectName]))
            ->markdown('mail.task-submission-confirmation', [
                'projectName' => $this->projectName,
                'taskTitle' => $this->taskTitle,
                'confirmUrl' => route('submissions.confirm', $this->token),
                'validForHours' => SubmitTask::CONFIRM_WITHIN_HOURS,
            ])
            ->withSymfonyMessage(function (Email $message): void {
                $message->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
            });
    }
}
