<?php

use App\Models\Tag;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Everyone may list tags (TagPolicy::viewAny), but only admins manage them, so the page authorizes `create`.
 */
new #[Title('Tags')] class extends Component
{
    public function mount(): void
    {
        Gate::authorize('create', Tag::class);
    }
};
?>

<div class="space-y-6">
    <flux:heading size="xl" level="1">{{ __('Tags') }}</flux:heading>

    <flux:text>{{ __('The global tag list will be managed here.') }}</flux:text>
</div>
