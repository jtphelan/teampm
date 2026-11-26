<?php

use App\Models\Task;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/*
 * The body of the task flyout. Stream C adds the fields, side description tabs, assignees, tags and hide flags.
 */
new class extends Component
{
    public Task $task;

    public function mount(Task $task): void
    {
        Gate::authorize('view', $task);

        $this->task = $task;
    }
};
?>

<div class="space-y-8">
    <flux:heading size="xl" level="2" class="pe-10">{{ $task->title }}</flux:heading>

    <livewire:comments.thread :task="$task" />

    <livewire:attachments.task-files :task="$task" />

    <livewire:time.task-timer :task="$task" />
</div>
