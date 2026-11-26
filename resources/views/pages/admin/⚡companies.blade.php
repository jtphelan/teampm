<?php

use App\Models\Company;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Companies')] class extends Component
{
    public function mount(): void
    {
        Gate::authorize('viewAny', Company::class);
    }
};
?>

<div class="space-y-6">
    <flux:heading size="xl" level="1">{{ __('Companies') }}</flux:heading>

    <flux:text>{{ __('Client companies will be managed here.') }}</flux:text>
</div>
