<?php

use App\Actions\Submissions\ConfirmSubmission;
use App\Models\TaskSubmission;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Guest page: confirms a public submission from the emailed link. Opening the link only shows the request; the task is
 * created when the person presses Confirm, so mail scanners that follow links can't confirm on their own. The
 * submission is looked up by the SHA-256 hash of the token in the link.
 */
new #[Layout('layouts::auth'), Title('Confirm your request')] class extends Component
{
    #[Locked]
    public string $token;

    #[Locked]
    public bool $confirmed = false;

    #[Locked]
    public bool $canSignIn = false;

    #[Locked]
    public ?string $taskUrl = null;

    public function mount(string $token): void
    {
        $this->token = $token;
    }

    #[Computed]
    public function submission(): ?TaskSubmission
    {
        return app(ConfirmSubmission::class)->find($this->token);
    }

    #[Computed]
    public function refusal(): ?string
    {
        return app(ConfirmSubmission::class)->refusal($this->submission);
    }

    public function confirm(ConfirmSubmission $confirmSubmission): void
    {
        $task = $confirmSubmission->handle($this->token);
        $task->loadMissing('creator');

        $this->confirmed = true;
        $this->canSignIn = $task->creator->hasPassword();
        $this->taskUrl = route('projects.tasks.show', ['project' => $task->project_id, 'task' => $task->getKey()]);

        unset($this->submission, $this->refusal);
    }
};
?>

<div class="flex flex-col gap-6">
    @if ($confirmed)
        <x-auth-header :title="__('Request sent')" :description="__('Thanks, we’ve got it.')" />

        <flux:callout variant="success" icon="check-circle" data-test="submission-confirmed">
            <flux:callout.text>{{ __('We’ve emailed you a copy. We’ll reply there, and you can answer by replying to the email. Next time, your requests from this address are sent straight away.') }}</flux:callout.text>
        </flux:callout>

        <div class="text-center text-sm text-zinc-600 dark:text-zinc-400">
            @if ($canSignIn && $taskUrl !== null)
                <flux:link :href="$taskUrl">{{ __('View it online') }}</flux:link>
            @else
                {{ __('Want to see your requests online?') }}
                <flux:link :href="route('password.request')">{{ __('Set a password') }}</flux:link>
            @endif
        </div>
    @elseif ($this->refusal !== null)
        <x-auth-header :title="__('Confirm your request')" :description="__('This link can’t be used.')" />

        <flux:callout variant="warning" icon="exclamation-triangle" data-test="submission-refusal">
            <flux:callout.text>{{ $this->refusal }}</flux:callout.text>
        </flux:callout>
    @else
        <x-auth-header :title="__('Confirm your request')" :description="$this->submission->project->name" />

        <flux:error name="submission" />

        <div class="flex min-w-0 flex-col gap-3 rounded-lg border border-zinc-200 p-4 text-sm wrap-anywhere dark:border-zinc-700" data-test="submission-summary">
            <div>
                <flux:text class="text-xs">{{ __('Request') }}</flux:text>
                <flux:heading>{{ $this->submission->title }}</flux:heading>
            </div>

            <div>
                <flux:text class="text-xs">{{ __('From') }}</flux:text>
                <flux:text variant="strong">{{ $this->submission->email }}</flux:text>
            </div>

            @if (($this->submission->files ?? []) !== [])
                <div>
                    <flux:text class="text-xs">{{ __('Files') }}</flux:text>
                    <ul class="list-disc space-y-1 ps-4 marker:text-zinc-400">
                        @foreach ($this->submission->files as $file)
                            <li wire:key="held-file-{{ $loop->index }}"><flux:text>{{ $file['name'] }}</flux:text></li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>

        <flux:button wire:click="confirm" variant="primary" class="w-full" data-test="confirm-submission">
            {{ __('Confirm request') }}
        </flux:button>
    @endif
</div>
