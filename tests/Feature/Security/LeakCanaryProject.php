<?php

namespace Tests\Feature\Security;

use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Notebook;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use InvalidArgumentException;

/**
 * The project the leak canary suite seeds (see InteractsWithLeakCanaries::seedLeakCanaryProject()), and the canary
 * strings planted in it.
 *
 * Every canary is a unique string that only one audience may ever read. A surface leaks when a canary reaches a viewer
 * outside that audience: in the HTML, a Livewire snapshot or effect, a download or an email. Canaries match ignoring
 * case. Every client-only canary contains CLIENTSECRET and every subcontractor-only one SUBSECRET, so a test can plant
 * its own canary with that prefix and the sweep still catches it.
 */
final class LeakCanaryProject
{
    /**
     * Content only subcontractors (and admins) may read. Clients must never see any of it.
     *
     * @var array<string, string>
     */
    public const array SUBCONTRACTOR_ONLY = [
        'any subcontractor-only canary' => 'SUBSECRET',
        'subcontractor description' => 'SUBSECRET-DESCRIPTION',
        'subcontractor comment' => 'SUBSECRET-COMMENT',
        'other subcontractor comment' => 'SUBSECRET-COLLEAGUE-COMMENT',
        'admin reply on the subcontractor side' => 'SUBSECRET-ADMIN-REPLY',
        'subcontractor comment transferred to the client side' => 'SUBSECRET-TRANSFER-SOURCE',
        'client comment transferred to the subcontractor side' => 'SUBSECRET-TRANSFER-COPY',
        'subcontractor comment file' => 'SUBSECRET-COMMENT-FILE',
        'subcontractor task file' => 'SUBSECRET-TASK-FILE',
        'subcontractor project file' => 'SUBSECRET-PROJECT-FILE',
        'subcontractor notebook' => 'SUBSECRET-NOTEBOOK',
        'subcontractor name' => 'SUBSECRET-NAME',
        'subcontractor email' => 'zed.subsecret@studio.test',
        'subcontractor work phone' => '+14155550123',
        'subcontractor mobile phone' => '(415) 555-0124',
        'subcontractor photo link' => 'SUBSECRET-PHOTO',
        'other subcontractor name' => 'SUBSECRET-COLLEAGUE-NAME',
        'other subcontractor email' => 'yara.subsecret@studio.test',
        'task hidden from clients' => 'SUBSECRET-HIDDEN-TASK',
        'list hidden from clients' => 'SUBSECRET-HIDDEN-LIST',
        'task in the list hidden from clients' => 'SUBSECRET-TASK-IN-HIDDEN-LIST',
        'tag used only on tasks hidden from clients' => 'SUBSECRET-TAG',
        'subcontractor time entry description' => 'SUBSECRET-ENTRY',
        'subcontractor time entry minutes (13:47)' => '13:47',
        'subcontractor timer description' => 'SUBSECRET-TIMER',
    ];

    /**
     * Content only clients (and admins) may read. Subcontractors must never see any of it.
     *
     * @var array<string, string>
     */
    public const array CLIENT_ONLY = [
        'any client-only canary' => 'CLIENTSECRET',
        'client description' => 'CLIENTSECRET-DESCRIPTION',
        'client comment' => 'CLIENTSECRET-COMMENT',
        'admin reply on the client side' => 'CLIENTSECRET-ADMIN-REPLY',
        'client comment transferred to the subcontractor side' => 'CLIENTSECRET-TRANSFER-SOURCE',
        'subcontractor comment transferred to the client side' => 'CLIENTSECRET-TRANSFER-COPY',
        'client comment file' => 'CLIENTSECRET-COMMENT-FILE',
        'client task file' => 'CLIENTSECRET-TASK-FILE',
        'client project file' => 'CLIENTSECRET-PROJECT-FILE',
        'client notebook' => 'CLIENTSECRET-NOTEBOOK',
        'client name' => 'CLIENTSECRET-NAME',
        'client email' => 'quinn.clientsecret@northwind.test',
        'client work phone' => '+13125550147',
        'client mobile phone' => '(312) 555-0148',
        'client photo link' => 'CLIENTSECRET-PHOTO',
        'task hidden from subcontractors' => 'CLIENTSECRET-HIDDEN-TASK',
        'list hidden from subcontractors' => 'CLIENTSECRET-HIDDEN-LIST',
        'task in the list hidden from subcontractors' => 'CLIENTSECRET-TASK-IN-HIDDEN-LIST',
        'tag used only on tasks hidden from subcontractors' => 'CLIENTSECRET-TAG',
    ];

    /**
     * The other subcontractor's time, which neither clients nor the first subcontractor may see.
     *
     * @var array<string, string>
     */
    public const array OTHER_SUBCONTRACTOR_TIME = [
        'other subcontractor time entry description' => 'SUB2-ENTRY-SECRET',
        'other subcontractor time entry minutes (16:43)' => '16:43',
        'everyone\'s time on the task (30:30)' => '30:30',
        'task total label' => 'Task total',
        'other subcontractor timer description' => 'SUB2-TIMER-SECRET',
    ];

    /**
     * Time tracking itself, which does not exist for clients.
     *
     * @var array<string, string>
     */
    public const array TIME_TRACKING = [
        'task timer' => 'data-test="task-timer"',
        'timer indicator' => 'data-test="timer-indicator"',
        'log time button' => 'Log time',
    ];

    /**
     * Content neither clients nor subcontractors may read: hidden-task comments, the trash, deleted comments, another
     * company's project and the admin-only transfer links.
     *
     * No surface shows a client or subcontractor a masked person today: assignees, project people and notify options
     * leave out everyone the viewer can't see, so a masked <x-user-chip> means a hidden person (such as an assignee from
     * the other side) is being counted. If a surface ever should show one (the matrix allows subcontractors to see client
     * people masked as "Client"), exempt that surface instead of dropping the canary.
     *
     * @var array<string, string>
     */
    public const array HIDDEN_FROM_BOTH = [
        'client comment on a task hidden from clients' => 'HIDDENTASK-CLIENT-COMMENT-SECRET',
        'subcontractor comment on a task hidden from subcontractors' => 'HIDDENTASK-SUB-COMMENT-SECRET',
        'trashed task' => 'TRASHED-TASK-SECRET',
        'deleted comment' => 'DELETED-COMMENT-SECRET',
        'project the viewer is not a member of' => 'FOREIGN-PROJECT-SECRET',
        'company the viewer does not belong to' => 'FOREIGN-COMPANY-SECRET',
        'task in a project the viewer is not a member of' => 'FOREIGN-TASK-SECRET',
        'file in a project the viewer is not a member of' => 'FOREIGN-FILE-SECRET',
        'project file for admins only' => 'ADMINSONLY-PROJECT-FILE-SECRET',
        'notebook for admins only' => 'ADMINSONLY-NOTEBOOK-SECRET',
        'trashed notebook' => 'TRASHED-NOTEBOOK-SECRET',
        'transfer source link' => 'Transferred from',
        'transfer target link' => 'Transferred to',
        'transfer link action' => 'showComment(',
        'masked chip of a person the viewer can\'t see' => 'data-masked',
    ];

    /**
     * @param  array<string, Attachment>  $attachments  keyed by original name
     * @param  array<string, Comment>  $comments  keyed by a description of each comment
     * @param  array<string, Notebook>  $notebooks  keyed by title
     */
    public function __construct(
        public readonly Project $project,
        public readonly Project $foreignProject,
        public readonly User $admin,
        public readonly User $client,
        public readonly User $subcontractor,
        public readonly User $otherSubcontractor,
        public readonly TaskList $sharedList,
        public readonly TaskList $listHiddenFromClients,
        public readonly TaskList $listHiddenFromSubcontractors,
        public readonly TaskList $foreignList,
        public readonly Task $sharedTask,
        public readonly Task $completedTask,
        public readonly Task $taskHiddenFromClients,
        public readonly Task $taskHiddenFromSubcontractors,
        public readonly Task $taskInListHiddenFromClients,
        public readonly Task $taskInListHiddenFromSubcontractors,
        public readonly Task $trashedTask,
        public readonly Task $foreignTask,
        public readonly Tag $sharedTag,
        public readonly Tag $subcontractorTag,
        public readonly Tag $clientTag,
        public readonly array $comments,
        public readonly array $attachments,
        public readonly TimeEntry $otherSubcontractorEntry,
        public readonly array $notebooks = [],
    ) {}

    /**
     * The viewer a data provider names: "client" or "subcontractor".
     */
    public function viewer(string $role): User
    {
        return match ($role) {
            'client' => $this->client,
            'subcontractor' => $this->subcontractor,
            default => throw new InvalidArgumentException("Unknown leak canary viewer [{$role}]."),
        };
    }

    public function sideOf(User $viewer): Side
    {
        return $viewer->isClient() ? Side::Client : Side::Subcontractor;
    }

    /**
     * Every canary the viewer must never see, keyed by what it is.
     *
     * @return array<string, string>
     */
    public function canariesHiddenFrom(User $viewer): array
    {
        $this->assertNonAdmin($viewer);

        $otherSide = $viewer->isClient()
            ? [...self::SUBCONTRACTOR_ONLY, ...self::TIME_TRACKING]
            : self::CLIENT_ONLY;

        return [...$otherSide, ...self::OTHER_SUBCONTRACTOR_TIME, ...self::HIDDEN_FROM_BOTH, ...$this->recordCanariesHiddenFrom($viewer)];
    }

    /**
     * Markup that only exists when a record hidden from the viewer is rendered, even with its text masked: rows, links
     * and anchors carrying the id of a hidden task, list, comment or file.
     *
     * @return array<string, string>
     */
    public function recordCanariesHiddenFrom(User $viewer): array
    {
        $side = $this->sideOf($viewer);
        $hiddenTasks = [...$this->hiddenTasks($viewer), 'foreign task' => $this->foreignTask];
        $hiddenTaskIds = array_map(fn (Task $task): int => $task->id, $hiddenTasks);
        $canaries = [];

        foreach ($hiddenTasks as $label => $task) {
            $canaries["row of the {$label}"] = 'data-task-row="'.$task->id.'"';
            $canaries["link to the {$label}"] = 'data-task-link="'.$task->id.'"';
            $canaries["URL of the {$label}"] = '/tasks/'.$task->id.'"';
        }

        foreach (['list hidden from the viewer' => $this->hiddenList($viewer), 'foreign list' => $this->foreignList] as $label => $list) {
            $canaries["section of the {$label}"] = 'data-task-list="'.$list->id.'"';
            $canaries["URL of the {$label}"] = '/lists/'.$list->id.'"';
        }

        $canaries['URL of the foreign project'] = '/projects/'.$this->foreignProject->id.'"';

        foreach ($this->comments as $label => $comment) {
            if ($comment->side === $side && ! $comment->trashed() && ! in_array($comment->task_id, $hiddenTaskIds, true)) {
                continue;
            }

            $canaries["anchor of the {$label}"] = 'id="comment-'.$comment->id.'"';
            $canaries["element of the {$label}"] = 'data-comment="'.$comment->id.'"';
        }

        foreach ($this->attachmentsHiddenFrom($viewer) as $name => $attachment) {
            $canaries["element of {$name}"] = 'data-attachment="'.$attachment->id.'"';
            $canaries["download URL of {$name}"] = '/attachments/'.$attachment->id.'"';
        }

        foreach ($this->notebooksHiddenFrom($viewer) as $title => $notebook) {
            $canaries["row of the notebook {$title}"] = 'data-notebook="'.$notebook->id.'"';
            $canaries["URL of the notebook {$title}"] = '/notebooks/'.$notebook->id.'"';
        }

        return $canaries;
    }

    /**
     * The tasks the viewer may open, in list order.
     *
     * @return list<Task>
     */
    public function visibleTasks(User $viewer): array
    {
        $this->assertNonAdmin($viewer);

        return $viewer->isClient()
            ? [$this->sharedTask, $this->completedTask, $this->taskHiddenFromSubcontractors, $this->taskInListHiddenFromSubcontractors]
            : [$this->sharedTask, $this->completedTask, $this->taskHiddenFromClients, $this->taskInListHiddenFromClients];
    }

    /**
     * The tasks that do not exist for the viewer: hidden from them, trashed, or in another project.
     *
     * @return array<string, Task>
     */
    public function hiddenTasks(User $viewer): array
    {
        $this->assertNonAdmin($viewer);

        $hiddenFromSide = $viewer->isClient()
            ? ['task hidden from clients' => $this->taskHiddenFromClients, 'task in the list hidden from clients' => $this->taskInListHiddenFromClients]
            : ['task hidden from subcontractors' => $this->taskHiddenFromSubcontractors, 'task in the list hidden from subcontractors' => $this->taskInListHiddenFromSubcontractors];

        return [...$hiddenFromSide, 'trashed task' => $this->trashedTask];
    }

    /**
     * @return list<TaskList>
     */
    public function visibleLists(User $viewer): array
    {
        $this->assertNonAdmin($viewer);

        return $viewer->isClient()
            ? [$this->sharedList, $this->listHiddenFromSubcontractors]
            : [$this->sharedList, $this->listHiddenFromClients];
    }

    public function hiddenList(User $viewer): TaskList
    {
        $this->assertNonAdmin($viewer);

        return $viewer->isClient() ? $this->listHiddenFromClients : $this->listHiddenFromSubcontractors;
    }

    /**
     * The other side's files (project files included), files on tasks hidden from the viewer, admin-only project files
     * and files in another project.
     *
     * @return array<string, Attachment>
     */
    public function attachmentsHiddenFrom(User $viewer): array
    {
        $this->assertNonAdmin($viewer);

        $hiddenNames = $viewer->isClient()
            ? ['SUBSECRET-TASK-FILE.pdf', 'SUBSECRET-TASK-FILE-2.zip', 'SUBSECRET-COMMENT-FILE.pdf', 'SUBSECRET-HIDDEN-TASK-FILE.pdf', 'SUBSECRET-PROJECT-FILE.pdf']
            : ['CLIENTSECRET-TASK-FILE.pdf', 'CLIENTSECRET-COMMENT-FILE.pdf', 'CLIENTSECRET-HIDDEN-TASK-FILE.pdf', 'CLIENTSECRET-PROJECT-FILE.pdf'];

        return array_intersect_key($this->attachments, array_flip([
            ...$hiddenNames,
            'TRASHED-TASK-SECRET-FILE.pdf',
            'FOREIGN-FILE-SECRET.pdf',
            'FOREIGN-FILE-SECRET-PROJECT-FILE.pdf',
            'ADMINSONLY-PROJECT-FILE-SECRET.pdf',
        ]));
    }

    /**
     * The files the viewer may download.
     *
     * @return array<string, Attachment>
     */
    public function attachmentsVisibleTo(User $viewer): array
    {
        return array_diff_key($this->attachments, $this->attachmentsHiddenFrom($viewer));
    }

    /**
     * The other side's notebooks, admin-only and trashed notebooks, and notebooks of another project.
     *
     * @return array<string, Notebook>
     */
    public function notebooksHiddenFrom(User $viewer): array
    {
        $this->assertNonAdmin($viewer);

        return array_filter(
            $this->notebooks,
            fn (Notebook $notebook): bool => $notebook->trashed()
                || $notebook->project_id !== $this->project->id
                || ! in_array($notebook->audience, AttachmentAudience::visibleTo($viewer), true),
        );
    }

    /**
     * The notebooks the viewer may read.
     *
     * @return array<string, Notebook>
     */
    public function notebooksVisibleTo(User $viewer): array
    {
        return array_diff_key($this->notebooks, $this->notebooksHiddenFrom($viewer));
    }

    /**
     * The comment on the viewer's own side whose notification they should see in the bell.
     */
    public function ownNotifiedComment(User $viewer): Comment
    {
        $this->assertNonAdmin($viewer);

        return $viewer->isClient() ? $this->comments['admin reply on the client side'] : $this->comments['admin reply on the subcontractor side'];
    }

    /**
     * A comment on the other side of the shared task.
     */
    public function otherSideComment(User $viewer): Comment
    {
        $this->assertNonAdmin($viewer);

        return $viewer->isClient() ? $this->comments['subcontractor comment'] : $this->comments['client comment'];
    }

    /**
     * A comment on the viewer's own side of the shared task.
     */
    public function ownSideComment(User $viewer): Comment
    {
        $this->assertNonAdmin($viewer);

        return $viewer->isClient() ? $this->comments['client comment'] : $this->comments['subcontractor comment'];
    }

    /**
     * A canary of the viewer's own side, which the shared task's page must show (so a clean page is not just empty).
     */
    public function ownDescriptionCanary(User $viewer): string
    {
        return $viewer->isClient() ? self::CLIENT_ONLY['client description'] : self::SUBCONTRACTOR_ONLY['subcontractor description'];
    }

    public function ownCommentCanary(User $viewer): string
    {
        return $viewer->isClient() ? self::CLIENT_ONLY['client comment'] : self::SUBCONTRACTOR_ONLY['subcontractor comment'];
    }

    private function assertNonAdmin(User $viewer): void
    {
        if ($viewer->isAdmin()) {
            throw new InvalidArgumentException('Admins see both sides; the leak canaries are for clients and subcontractors.');
        }
    }
}
