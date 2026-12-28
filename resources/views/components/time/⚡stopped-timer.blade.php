<?php

use App\Actions\Time\Duration;
use App\Actions\Time\UpdateTimeEntry;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * The "Timer stopped" modal, nested in the top-bar timer indicator so it is on every page where a timer can be stopped.
 * Both Stop buttons (the flyout's and the top bar's) dispatch timer-stopped {entryId}; this opens with the entry the
 * timer recorded and its description, which the viewer may add to, change or clear (the description is optional).
 * Skipping keeps the entry as recorded.
 *
 * It only ever opens the viewer's own entry, admins included, and saves through UpdateTimeEntry, keeping the entry's
 * date, minutes and billable flag. Saving dispatches time-logged {taskId}.
 */
new class extends Component
{
    #[Locked]
    public ?int $entryId = null;

    public string $description = '';

    #[On('timer-stopped')]
    public function open(int $entryId): void
    {
        $entry = $this->ownEntry($entryId);

        if ($entry === null || Gate::denies('update', $entry)) {
            return;
        }

        $this->resetErrorBag();
        $this->entryId = $entry->id;
        $this->description = $entry->description ?? '';

        $this->modal('stopped-timer')->show();
    }

    /**
     * The entry the stopped timer recorded, while it is still the viewer's.
     */
    #[Computed]
    public function entry(): ?TimeEntry
    {
        return $this->entryId === null ? null : $this->ownEntry($this->entryId);
    }

    /**
     * The title of the entry's task, when the viewer can still see it.
     */
    #[Computed]
    public function taskTitle(): ?string
    {
        if ($this->entry === null) {
            return null;
        }

        $title = Task::query()->visibleTo($this->viewer())->whereKey($this->entry->task_id)->value('title');

        return is_string($title) ? $title : null;
    }

    public function save(UpdateTimeEntry $updateTimeEntry): void
    {
        $entry = $this->entry ?? abort(404);

        try {
            $updateTimeEntry->handle($this->viewer(), $entry, $entry->spent_on, $entry->minutes, $this->description, $entry->billable);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['description' => $exception->validator->errors()->all()]);
        }

        $this->modal('stopped-timer')->close();
        $this->dispatch('time-logged', taskId: $entry->task_id);

        Flux::toast(variant: 'success', text: __('Time entry updated.'));
    }

    private function ownEntry(int $entryId): ?TimeEntry
    {
        return TimeEntry::query()->visibleTo($this->viewer())->whereBelongsTo($this->viewer())->find($entryId);
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

<div>
    <flux:modal name="stopped-timer" class="w-full md:w-md" data-test="stopped-timer">
        @php
            $entry = $this->entry;
        @endphp

        @if ($entry !== null)
            <form wire:submit="save" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Timer stopped') }}</flux:heading>

                    <flux:text class="mt-2" data-test="stopped-timer-summary">
                        @if ($this->taskTitle !== null)
                            {{ __('Logged :duration on “:task”.', ['duration' => Duration::clock($entry->minutes), 'task' => $this->taskTitle]) }}
                        @else
                            {{ __('Logged :duration.', ['duration' => Duration::clock($entry->minutes)]) }}
                        @endif
                    </flux:text>
                </div>

                <flux:textarea
                    wire:model="description"
                    :label="__('Description')"
                    :badge="__('Optional')"
                    :placeholder="__('What did you work on?')"
                    rows="3"
                    maxlength="2000"
                    autofocus
                    x-on:focus="$el.setSelectionRange($el.value.length, $el.value.length)"
                    data-test="stopped-timer-description"
                />

                <div class="flex gap-2">
                    <flux:spacer />

                    <flux:modal.close>
                        <flux:button variant="ghost" data-test="skip-stopped-timer">{{ __('Skip') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" data-test="save-stopped-timer">{{ __('Save') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
