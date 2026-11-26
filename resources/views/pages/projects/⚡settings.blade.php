<?php

use App\Models\Project;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;

new class extends Component
{
    public Project $project;

    public function mount(Project $project): void
    {
        Gate::authorize('update', $project);

        $this->project = $project;
    }

    public function render(): View
    {
        return $this->view()->title(__('Settings').' - '.$this->project->name);
    }
};
?>

<x-slot:breadcrumbs>
    <livewire:navigation.breadcrumbs :project="$project" />
</x-slot:breadcrumbs>

<div class="space-y-6">
    <flux:heading size="xl" level="1">{{ __('Project settings') }}</flux:heading>

    <flux:text>{{ __('Project details and members will be managed here.') }}</flux:text>
</div>
