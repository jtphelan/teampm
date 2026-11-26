<?php

use App\Models\TimeEntry;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Time report')] class extends Component
{
    public function mount(): void
    {
        Gate::authorize('viewReports', TimeEntry::class);
    }
};
?>

<div class="space-y-6">
    <flux:heading size="xl" level="1">{{ __('Time report') }}</flux:heading>

    <flux:text>{{ __('Monthly time reports will appear here.') }}</flux:text>
</div>
