<?php

use App\Models\Task;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/*
 * The task's files for the viewer's side(s). Stream D adds uploads, the audience picker and downloads.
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

<section class="space-y-2">
    <flux:heading size="lg" level="3">{{ __('Files') }}</flux:heading>

    <flux:text>{{ __('Files will appear here.') }}</flux:text>
</section>
