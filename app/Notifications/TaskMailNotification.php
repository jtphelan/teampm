<?php

namespace App\Notifications;

use App\Actions\Email\ExtractReplyText;
use App\Actions\Email\ReplyAddress;
use App\Actions\SanitizeHtml;
use App\Enums\Side;
use App\Models\Task;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\Mime\Email;

/**
 * A queued email about one side of a task, to one recipient. Replies go to the recipient's signed reply address for
 * that side and become comments there.
 *
 * Each notification picks a side-specific template (mail/{notification}/{side}.blade.php) that receives only that
 * side's content.
 */
#[Tries(3)]
#[Backoff(30, 120)]
#[DeleteWhenMissingModels]
abstract class TaskMailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Task $task,
        public Side $side,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Re-check at send time that the recipient is still active, has verified the address the mail goes to, and can
     * still see this side of the task.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $notifiable instanceof User
            && $notifiable->isActive()
            && $notifiable->hasVerifiedEmail()
            && Gate::forUser($notifiable)->allows('viewSide', [$this->task, $this->side]);
    }

    /**
     * The message every task mail starts from: subject, Reply-To and thread headers.
     */
    protected function taskMail(User $recipient): MailMessage
    {
        $domain = Str::lower((string) config('services.postmark.reply.domain'));
        $threadId = sprintf('task.%d.%s@%s', $this->task->getKey(), $this->side->code(), $domain);

        return (new MailMessage)
            ->subject($this->subjectFor($recipient))
            ->replyTo(app(ReplyAddress::class)->for($recipient, $this->task, $this->side))
            ->withSymfonyMessage(function (Email $message) use ($domain, $threadId): void {
                $headers = $message->getHeaders();
                $headers->addIdHeader('Message-ID', Str::lower((string) Str::ulid()).'@'.$domain);
                $headers->addIdHeader('In-Reply-To', $threadId);
                $headers->addIdHeader('References', $threadId);
                $headers->addTextHeader('Auto-Submitted', 'auto-generated');
                $headers->addTextHeader('X-Auto-Response-Suppress', 'OOF, AutoReply');
            });
    }

    /**
     * "[Project] Task title", prefixed with "[Client] " or "[Sub] " for admins, who receive both sides.
     */
    protected function subjectFor(User $recipient): string
    {
        $subject = sprintf('[%s] %s', Str::squish($this->task->project->name), Str::squish($this->task->title));

        if (! $recipient->isAdmin()) {
            return $subject;
        }

        return match ($this->side) {
            Side::Client => '[Client] ',
            Side::Subcontractor => '[Sub] ',
        }.$subject;
    }

    /**
     * The data every task template receives.
     *
     * A recipient without a password (an account created from a public submission) can't open the task, so their
     * templates offer a link to set one instead of "View task".
     *
     * @return array{marker: string, projectName: string, taskTitle: string, taskUrl: string, showSideLabels: bool, canSignIn: bool, setPasswordUrl: string}
     */
    protected function taskData(User $recipient): array
    {
        return [
            'marker' => ExtractReplyText::MARKER_LINE,
            'projectName' => $this->task->project->name,
            'taskTitle' => $this->task->title,
            'taskUrl' => route('projects.tasks.show', ['project' => $this->task->project_id, 'task' => $this->task->getKey()]),
            'showSideLabels' => $recipient->isAdmin(),
            'canSignIn' => $recipient->hasPassword(),
            'setPasswordUrl' => route('password.request'),
        ];
    }

    /**
     * A person's name as the recipient may see it, masked like <x-user-chip>: "Client" or "Team".
     */
    protected function displayName(User $person, User $viewer): string
    {
        if ($viewer->canSee($person)) {
            return $person->name;
        }

        return $person->isClient() ? __('Client') : __('Team');
    }

    /**
     * Stored HTML, sanitized again, laid out for a Markdown mail: one block per line and no blank lines, so the
     * Markdown parser keeps it as a single raw HTML block and the plain-text part (which strips tags) keeps line breaks.
     */
    protected function mailHtml(?string $html): HtmlString
    {
        $html = app(SanitizeHtml::class)->handle((string) $html);
        $html = str_replace(["\r\n", "\r"], "\n", trim($html));
        $html = (string) preg_replace('#(<br\s*/?>|</(?:p|li|h1|h2|h3|blockquote|pre|ul|ol)>)\n?#i', "$1\n", $html);
        $html = (string) preg_replace("/\n\s*\n+/", "\n", $html);

        return new HtmlString($html === '' ? '' : "<div>\n".trim($html)."\n</div>");
    }

    /**
     * @throws LogicException when the notifiable is not a user
     */
    protected function recipient(object $notifiable): User
    {
        if (! $notifiable instanceof User) {
            throw new LogicException('Task mail can only be sent to users.');
        }

        return $notifiable;
    }
}
