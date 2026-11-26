<?php

use App\Models\Project;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Projects')] class extends Component
{
    public function mount(): void
    {
        Gate::authorize('viewAny', Project::class);
    }

    /**
     * The projects the viewer may see. Stream B replaces this stub with cards, stars, search and the archived toggle.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return Project::query()
            ->visibleTo(Auth::user())
            ->with('company')
            ->orderBy('name')
            ->get();
    }
};
?>

<div class="space-y-6">
    <flux:heading size="xl" level="1">{{ __('Projects') }}</flux:heading>

    @if ($this->projects->isEmpty())
        <flux:text>{{ __('You are not a member of any projects yet.') }}</flux:text>
    @else
        <ul class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
            @foreach ($this->projects as $project)
                <li wire:key="project-{{ $project->id }}" class="flex items-center justify-between gap-4 px-4 py-3">
                    <flux:link :href="route('projects.show', $project)" wire:navigate>{{ $project->name }}</flux:link>
                    <flux:text size="sm">{{ $project->company->name }}</flux:text>
                </li>
            @endforeach
        </ul>
    @endif
</div>
