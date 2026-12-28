<?php

namespace App\Actions\Submissions;

use App\Models\Task;
use App\Models\TaskSubmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConfirmSubmission
{
    public function __construct(
        private ResolveSubmitter $resolveSubmitter,
        private FulfilSubmission $fulfilSubmission,
    ) {}

    /**
     * The submission whose confirmation link carries the given token, looked up by the token's SHA-256 hash.
     */
    public function find(string $plainToken): ?TaskSubmission
    {
        return TaskSubmission::query()
            ->with('project.intakeList')
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();
    }

    /**
     * Why the submission can't be confirmed, or null when it can. The address is checked again because the project's
     * approved domains or the person's account may have changed since they submitted.
     */
    public function refusal(?TaskSubmission $submission): ?string
    {
        if ($submission === null) {
            return __('This confirmation link isn’t valid. Check that you opened the whole link from the email.');
        }

        if ($submission->isConfirmed()) {
            return __('This request has already been confirmed.');
        }

        if ($submission->isExpired()) {
            return __('This confirmation link has expired. Please send your request again.');
        }

        if (! $submission->project->acceptsSubmissions()) {
            return __('This project isn’t taking requests right now.');
        }

        if ($this->resolveSubmitter->handle($submission->project, $submission->email) === null) {
            return __('This email address can no longer send requests to this project.');
        }

        return null;
    }

    /**
     * Confirm the submission and create its task. The row is locked, so a link opened twice at once creates one task.
     *
     * @throws ValidationException when the link can't be used
     */
    public function handle(string $plainToken): Task
    {
        return DB::transaction(function () use ($plainToken): Task {
            $submission = TaskSubmission::query()
                ->where('token_hash', hash('sha256', $plainToken))
                ->lockForUpdate()
                ->first();

            $refusal = $this->refusal($submission);
            $submitter = $submission === null ? null : $this->resolveSubmitter->handle($submission->project, $submission->email);

            if ($refusal !== null || $submission === null || $submitter === null) {
                throw ValidationException::withMessages(['submission' => $refusal ?? __('This request can’t be confirmed.')]);
            }

            return $this->fulfilSubmission->handle($submission, $submitter);
        });
    }
}
