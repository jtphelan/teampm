<?php

use App\Models\Project;
use App\Models\Task;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/*
 * The task flyout. resources/js/task-panel.js (x-data="taskPanel") owns the dialog and the URL: it opens the dialog
 * and calls open() when a [data-task-link] is clicked or the history moves to a task URL, and calls close() once the
 * dialog has closed. A task URL renders the page with the detail already loaded, and the script opens the dialog.
 *
 * Dispatches task-panel-opened {taskId} and task-panel-closed (the breadcrumbs listen to both).
 */
new class extends Component
{
    public Project $project;

    #[Locked]
    public ?int $taskId = null;

    public bool $isOpen = false;

    public function mount(Project $project, ?int $taskId = null): void
    {
        $this->project = $project;
        $this->taskId = $taskId;
        $this->isOpen = $taskId !== null;
    }

    /**
     * Show one of this project's tasks. A task the viewer can't see, or one from another project, is a 404 and leaves
     * the panel as it was.
     */
    public function open(int $taskId): void
    {
        $task = Task::query()
            ->visibleTo(Auth::user())
            ->whereBelongsTo($this->project)
            ->findOrFail($taskId);

        Gate::authorize('view', $task);

        $this->taskId = $task->id;
        $this->isOpen = true;
        unset($this->task);

        $this->dispatch('task-panel-opened', taskId: $task->id);
    }

    /**
     * Forget the open task once the dialog has closed.
     */
    public function close(): void
    {
        $this->taskId = null;
        $this->isOpen = false;
        unset($this->task);

        $this->dispatch('task-panel-closed');
    }

    /**
     * The open task, re-queried through the project and the viewer's visibility on every render.
     */
    #[Computed]
    public function task(): ?Task
    {
        if ($this->taskId === null) {
            return null;
        }

        $task = $this->project->tasks()->visibleTo(Auth::user())->whereKey($this->taskId)->first();

        return $task !== null && Gate::allows('view', $task) ? $task : null;
    }
};
?>

<div x-data="taskPanel(@js(['projectPath' => route('projects.show', $project, false)]))" data-test="task-panel">
    <flux:modal
        name="task-panel"
        flyout
        :closable="false"
        class="w-full max-w-none p-6! md:w-[88vw] md:p-8! 2xl:w-[1400px]"
    >
        <div wire:loading.remove wire:target="open">
            @if ($this->task)
                <livewire:tasks.detail :task="$this->task" :wire:key="'task-detail-'.$this->task->id" />
            @else
                <x-tasks.skeleton />
            @endif
        </div>

        <div wire:loading wire:target="open">
            <x-tasks.skeleton />
        </div>
    </flux:modal>
</div>
