<?php

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('People')] class extends Component
{
    public function mount(): void
    {
        Gate::authorize('viewAny', User::class);
    }
};
?>

<div class="space-y-6">
    <flux:heading size="xl" level="1">{{ __('People') }}</flux:heading>

    <flux:text>{{ __('People and invitations will be managed here.') }}</flux:text>
</div>
