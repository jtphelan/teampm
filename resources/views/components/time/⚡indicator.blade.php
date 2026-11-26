<?php

use App\Models\TimeEntry;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;

/*
 * The running-timer indicator in the top bar, persisted across wire:navigate. Time does not exist for clients, so it
 * renders nothing for them. Stream F shows the running timer and its elapsed time.
 */
new class extends Component
{
    #[Computed]
    public function canTrackTime(): bool
    {
        return Gate::allows('viewAny', TimeEntry::class);
    }
};
?>

<div>
    @if ($this->canTrackTime)
        <flux:tooltip :content="__('Time')" position="bottom">
            <flux:button variant="ghost" size="sm" square icon="clock" :href="route('time.index')" wire:navigate :aria-label="__('Time')" data-test="timer-indicator" />
        </flux:tooltip>
    @endif
</div>
