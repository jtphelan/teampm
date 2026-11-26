<?php

use App\Models\Task;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;

/*
 * Start/stop timer and manual time logging for a task. Time does not exist for clients, so it renders nothing for them.
 * Stream F fills this in.
 */
new class extends Component
{
    public Task $task;

    public function mount(Task $task): void
    {
        $this->task = $task;
    }

    #[Computed]
    public function canTrackTime(): bool
    {
        return Gate::allows('trackTime', $this->task);
    }
};
?>

<div>
    @if ($this->canTrackTime)
        <section class="space-y-2">
            <flux:heading size="lg" level="3">{{ __('Time') }}</flux:heading>

            <flux:text>{{ __('Time tracking will appear here.') }}</flux:text>
        </section>
    @endif
</div>
