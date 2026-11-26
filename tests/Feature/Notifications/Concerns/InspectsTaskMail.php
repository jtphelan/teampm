<?php

namespace Tests\Feature\Notifications\Concerns;

use Illuminate\Mail\Markdown;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Collection;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

trait InspectsTaskMail
{
    protected function configureReplyAddresses(): void
    {
        config([
            'services.postmark.reply.domain' => 'reply.teampm.test',
            'services.postmark.reply.current_key_version' => 1,
            'services.postmark.reply.keys' => [1 => 'notification-test-key'],
        ]);
    }

    /**
     * The messages the array mailer has sent, as Symfony emails.
     *
     * @return Collection<int, Email>
     */
    protected function sentEmails(): Collection
    {
        $transport = app('mail.manager')->mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport->messages()
            ->map(fn (SentMessage $message) => $message->getOriginalMessage())
            ->filter(fn ($message): bool => $message instanceof Email)
            ->values();
    }

    /**
     * The one sent email addressed to the given address.
     */
    protected function sentEmailTo(string $address): Email
    {
        $emails = $this->sentEmails()->filter(
            fn (Email $email): bool => in_array($address, array_map(fn (Address $to): string => $to->getAddress(), $email->getTo()), true),
        );

        $this->assertCount(1, $emails, "Expected exactly one email to {$address}.");

        return $emails->sole();
    }

    /**
     * Everything a recipient could read in the message: subject, HTML part and plain-text part.
     */
    protected function renderedMail(MailMessage $mail): string
    {
        $html = (string) $mail->render();
        $text = (string) app(Markdown::class)->renderText((string) $mail->markdown, $mail->data());

        return $mail->subject."\n".$html."\n".$text;
    }
}
