<?php

use App\Models\Task;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/*
 * The comment feed for the viewer's side(s) of a task. Stream D adds the side tabs, unified feed, composer and transfer.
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
    <flux:heading size="lg" level="3">{{ __('Comments') }}</flux:heading>

    <flux:text>{{ __('Comments will appear here.') }}</flux:text>
</section>
