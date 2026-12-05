<?php

namespace App\Actions\Submissions;

use App\Actions\Attachments\StoreAttachment;
use App\Actions\Email\ExtractReplyText;
use App\Enums\SubmissionOutcome;
use App\Enums\SubmissionSource;
use App\Models\Project;
use App\Models\TaskSubmission;
use App\Notifications\TaskSubmissionConfirmationNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class SubmitTask
{
    /**
     * The most files one submission may carry.
     */
    public const int MAX_FILES = 10;

    /**
     * How long a confirmation link stays valid.
     */
    public const int CONFIRM_WITHIN_HOURS = 48;

    /**
     * The longest description accepted, in characters.
     */
    public const int MAX_DESCRIPTION_LENGTH = 10_000;

    private const int FORM_SUBMISSIONS_PER_IP_PER_HOUR = 20;

    private const int SUBMISSIONS_PER_EMAIL_PER_HOUR = 10;

    private const int CONFIRMATIONS_PER_EMAIL_PER_HOUR = 3;

    public function __construct(
        private ResolveSubmitter $resolveSubmitter,
        private FulfilSubmission $fulfilSubmission,
        private ExtractReplyText $extractReplyText,
    ) {}

    /**
     * Take a task sent in through the public form or API. A verified user's task is created at once; anyone else is
     * emailed a link to confirm the address first, and the submission (with its files) waits until they do. Every
     * refused address gets the same message, so the form can't be used to learn who has an account.
     *
     * @param  array<string, mixed>  $input  email, name, title and description (plain text, escaped when stored)
     * @param  list<UploadedFile>  $attachments
     *
     * @throws NotFoundHttpException when the project isn't taking submissions
     * @throws ValidationException when the input is invalid, the address may not submit, or there were too many
     *                             submissions recently
     */
    public function handle(
        Project $project,
        SubmissionSource $source,
        array $input,
        array $attachments = [],
        ?string $ipAddress = null,
    ): SubmissionOutcome {
        abort_unless($project->acceptsSubmissions(), 404);

        $validated = Validator::make([...Arr::only($input, ['email', 'name', 'title', 'description']), 'attachments' => $attachments], [
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:'.self::MAX_DESCRIPTION_LENGTH],
            'attachments' => ['array', 'max:'.self::MAX_FILES],
            'attachments.*' => ['file', 'max:'.intdiv(StoreAttachment::MAX_BYTES, 1024)],
        ], [
            'attachments.max' => __('Attach at most :max files.'),
            'attachments.*.max' => __('Each file must be 25 MB or smaller.'),
        ])->validate();

        $email = ResolveSubmitter::normalizeEmail((string) $validated['email']);

        if ($source === SubmissionSource::Form && $ipAddress !== null) {
            $this->throttle('task-submissions:ip:'.$ipAddress, self::FORM_SUBMISSIONS_PER_IP_PER_HOUR);
        }

        $this->throttle('task-submissions:email:'.$email, self::SUBMISSIONS_PER_EMAIL_PER_HOUR);

        $submitter = $this->resolveSubmitter->handle($project, $email);

        if ($submitter === null) {
            throw ValidationException::withMessages([
                'email' => __('This email address can’t send requests to this project. Use your work email address.'),
            ]);
        }

        $description = trim((string) ($validated['description'] ?? ''));

        $submission = new TaskSubmission([
            'source' => $source,
            'email' => $email,
            'name' => trim((string) $validated['name']),
            'title' => trim((string) $validated['title']),
            'description' => $description === '' ? null : $this->extractReplyText->toHtml($description),
            'ip_address' => $ipAddress,
        ]);
        $submission->project()->associate($project);

        if ($submitter->isVerified()) {
            DB::transaction(function () use ($submission, $submitter, $attachments): void {
                $submission->save();

                $this->fulfilSubmission->handle($submission, $submitter, $attachments);
            });

            return SubmissionOutcome::Submitted;
        }

        $this->holdForConfirmation($submission, $attachments);

        return SubmissionOutcome::ConfirmationSent;
    }

    /**
     * Save the submission with its files held on the local disk, and email the address a link to confirm it.
     *
     * @param  list<UploadedFile>  $attachments
     *
     * @throws ValidationException when the address has been sent too many confirmation links recently
     */
    private function holdForConfirmation(TaskSubmission $submission, array $attachments): void
    {
        $confirmationsKey = 'task-submission-confirmations:'.$submission->email;

        if (RateLimiter::tooManyAttempts($confirmationsKey, self::CONFIRMATIONS_PER_EMAIL_PER_HOUR)) {
            throw ValidationException::withMessages([
                'email' => __('We’ve already emailed this address several confirmation links. Check your inbox, or try again in an hour.'),
            ]);
        }

        $plainToken = Str::random(64);
        $files = $this->holdFiles($attachments);

        $submission->forceFill([
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addHours(self::CONFIRM_WITHIN_HOURS),
            'files' => $files === [] ? null : $files,
        ]);

        try {
            $submission->save();
        } catch (Throwable $exception) {
            Storage::disk(TaskSubmission::FILES_DISK)->delete(array_column($files, 'path'));

            throw $exception;
        }

        RateLimiter::hit($confirmationsKey, 3600);

        Notification::route('mail', $submission->email)
            ->notify(new TaskSubmissionConfirmationNotification($submission, $plainToken));
    }

    /**
     * Store the files of a submission waiting for confirmation under one server-generated folder.
     *
     * @param  list<UploadedFile>  $attachments
     * @return list<array{path: string, name: string, size: int}>
     */
    private function holdFiles(array $attachments): array
    {
        $disk = Storage::disk(TaskSubmission::FILES_DISK);
        $directory = TaskSubmission::FILES_DIRECTORY.'/'.Str::ulid();
        $files = [];

        foreach ($attachments as $attachment) {
            $name = (string) Str::ulid();
            $disk->putFileAs($directory, $attachment, $name);

            $files[] = [
                'path' => $directory.'/'.$name,
                'name' => $attachment->getClientOriginalName(),
                'size' => (int) $attachment->getSize(),
            ];
        }

        return $files;
    }

    /**
     * Count an attempt against the key, refusing once it has reached the hourly limit.
     *
     * @throws ValidationException when the limit has been reached
     */
    private function throttle(string $key, int $maxPerHour): void
    {
        if (RateLimiter::tooManyAttempts($key, $maxPerHour)) {
            throw ValidationException::withMessages([
                'email' => __('Too many requests have been sent recently. Try again in an hour.'),
            ]);
        }

        RateLimiter::hit($key, 3600);
    }
}
