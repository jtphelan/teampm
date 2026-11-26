<?php

use App\Models\Project;
use App\Models\Task;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/*
 * The task flyout. Stream C adds open()/close(), the task-panel-opened/closed events and resources/js/task-panel.js.
 * A task URL renders the page with the flyout already open on that task.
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

<div>
    <flux:modal name="task-panel" flyout wire:model="isOpen" class="w-full max-w-none md:w-[88vw] 2xl:w-[1400px]">
        @if ($this->task)
            <livewire:tasks.detail :task="$this->task" :wire:key="'task-detail-'.$this->task->id" />
        @endif
    </flux:modal>
</div>
