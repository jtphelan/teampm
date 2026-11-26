<?php

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;

/*
 * Serves projects.show, projects.task-lists.show and projects.tasks.show. Scoped bindings already 404 a list or task
 * from another project; mount() re-checks that and authorizes all three, so hidden lists and tasks 404 too.
 */
new class extends Component
{
    public Project $project;

    public ?TaskList $taskList = null;

    public ?Task $task = null;

    public function mount(Project $project, ?TaskList $taskList = null, ?Task $task = null): void
    {
        Gate::authorize('view', $project);

        if ($taskList !== null) {
            abort_unless($taskList->project_id === $project->id, 404);

            Gate::authorize('view', $taskList);
        }

        if ($task !== null) {
            abort_unless($task->project_id === $project->id, 404);

            Gate::authorize('view', $task);
        }

        $this->project = $project;
        $this->taskList = $taskList;
        $this->task = $task;
    }

    public function render(): View
    {
        return $this->view()->title($this->project->name);
    }
};
?>

<x-slot:breadcrumbs>
    <livewire:navigation.breadcrumbs :project="$project" :task-list="$taskList" :task="$task" />
</x-slot:breadcrumbs>

<div class="space-y-6">
    <div>
        <flux:heading size="xl" level="1">{{ $project->name }}</flux:heading>

        @if ($taskList)
            <flux:subheading>{{ $taskList->name }}</flux:subheading>
        @endif
    </div>

    <flux:text>{{ __('Task lists and tasks will appear here.') }}</flux:text>

    <livewire:tasks.panel :project="$project" :task-id="$task?->id" />
</div>
