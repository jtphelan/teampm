<?php

use App\Models\TimeEntry;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Time')] class extends Component
{
    public function mount(): void
    {
        Gate::authorize('viewAny', TimeEntry::class);
    }
};
?>

<div class="space-y-6">
    <flux:heading size="xl" level="1">{{ __('Time') }}</flux:heading>

    <flux:text>{{ __('Your time entries by month will appear here.') }}</flux:text>
</div>
