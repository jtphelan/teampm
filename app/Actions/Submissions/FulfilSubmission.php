<?php

namespace App\Actions\Submissions;

use App\Actions\Attachments\StoreAttachment;
use App\Actions\Projects\AddProjectMember;
use App\Actions\Tasks\CreateTask;
use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TaskSubmission;
use App\Models\User;
use App\Notifications\TaskSubmittedNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;

class FulfilSubmission
{
    public function __construct(
        private AddProjectMember $addProjectMember,
        private CreateTask $createTask,
        private StoreAttachment $storeAttachment,
    ) {}

    /**
     * Turn a saved submission into a task in the project's intake list, created by the submitter. A new address gets
     * a passwordless, verified client account in the project's company, and anyone not yet a member joins the
     * project. The task goes through CreateTask, so it starts hidden from subcontractors and the project owner is
     * told about it. Files are stored for the client side, the submission is marked confirmed, and the submitter
     * gets an acknowledgment they can reply to.
     *
     * @param  list<UploadedFile>  $uploads  the files of a submission fulfilled straight away; held files are read
     *                                       from the submission itself
     *
     * @throws AuthorizationException when the submitter may not create the task (the caller checked they may)
     * @throws ValidationException when the task or a file is invalid
     */
    public function handle(TaskSubmission $submission, Submitter $submitter, array $uploads = []): Task
    {
        $project = $submission->project;
        $list = $project->intakeList;

        if (! $list instanceof TaskList) {
            throw new LogicException('A submission can only be fulfilled while its project has an intake list.');
        }

        $heldPaths = array_column($submission->files ?? [], 'path');

        [$task, $user] = DB::transaction(function () use ($submission, $submitter, $project, $list, $uploads): array {
            $user = $this->userFor($submission, $submitter, $project);

            if ($submitter->needsMembership) {
                $this->addProjectMember->attach($project, $user);
            }

            $task = $this->createTask->handle($user, $list, [
                'title' => $submission->title,
                'client_description' => $submission->description,
            ]);

            foreach ($uploads as $upload) {
                $this->storeAttachment->handle($user, $task, AttachmentAudience::Client, $upload);
            }

            foreach ($submission->files ?? [] as $file) {
                $contents = Storage::disk(TaskSubmission::FILES_DISK)->get($file['path']);

                if ($contents !== null) {
                    $this->storeAttachment->handle($user, $task, AttachmentAudience::Client, ['name' => $file['name'], 'contents' => $contents]);
                }
            }

            $submission->forceFill(['confirmed_at' => now(), 'task_id' => $task->getKey(), 'files' => null])->save();

            return [$task, $user];
        });

        TaskSubmission::deleteHeldPaths($heldPaths);

        $user->notify(new TaskSubmittedNotification($task));

        return $task;
    }

    /**
     * The submitter's account: the existing user, now known to own the address, or a new passwordless client.
     */
    private function userFor(TaskSubmission $submission, Submitter $submitter, Project $project): User
    {
        if ($submitter->user !== null) {
            if (! $submitter->user->hasVerifiedEmail()) {
                $submitter->user->markEmailAsVerified();
            }

            return $submitter->user;
        }

        $user = new User(['name' => $submission->name, 'email' => $submitter->email, 'password' => null]);
        $user->forceFill([
            'type' => UserType::Client,
            'company_id' => $project->company_id,
            'email_verified_at' => now(),
        ]);
        $user->save();

        return $user;
    }
}
