<?php

use App\Actions\Attachments\DeleteAttachment;
use App\Actions\Attachments\StoreAttachment;
use App\Enums\AttachmentAudience;
use App\Models\Attachment;
use App\Models\Task;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/*
 * The task's own files (not those posted with comments) that the viewer may see, through Attachment::visibleTo.
 *
 * Admins choose who sees each upload (Client, Subcontractor, Both or Admins only) and see that audience on every
 * file. The choice starts at the audience that fits who can see the task (AttachmentAudience::suggestedFor). Clients
 * upload for the client side and subcontractors for theirs. Uploaders and admins may delete a file.
 */
new class extends Component
{
    use WithFileUploads;

    /**
     * The most files one upload may carry.
     */
    public const int MAX_FILES = 10;

    public Task $task;

    /**
     * @var array<int, TemporaryUploadedFile>
     */
    public array $uploads = [];

    /**
     * The audience of an admin's upload. It starts at the suggested one; a task both sides see has none, so there the
     * admin always picks. Empty for everyone else.
     */
    public string $audience = '';

    /**
     * The audience last suggested, to tell when a change to the task's visibility changes the suggestion.
     */
    #[Locked]
    public string $suggestedAudience = '';

    #[Locked]
    public ?int $deletingId = null;

    public function mount(Task $task): void
    {
        Gate::authorize('view', $task);

        $this->task = $task;
        $this->suggestAudience();
    }

    /**
     * Follow the task's hidden flags while the flyout is open. An audience the admin picked stays unless the suggestion
     * itself changed.
     */
    #[On('task-updated')]
    public function refreshSuggestedAudience(): void
    {
        $previous = $this->suggestedAudience;
        $picked = $this->audience;

        $this->forgetComputed();
        $this->suggestAudience();

        if ($this->suggestedAudience === $previous) {
            $this->audience = $picked;
        }
    }

    /**
     * The task as the viewer may see it right now, or null once it is hidden from them or deleted.
     */
    #[Computed]
    public function current(): ?Task
    {
        return Task::query()
            ->visibleTo($this->viewer())
            ->with(['project.company', 'taskList'])
            ->whereKey($this->task->getKey())
            ->first();
    }

    /**
     * The task's files the viewer may see, oldest first.
     *
     * @return Collection<int, Attachment>
     */
    #[Computed]
    public function files(): Collection
    {
        $task = $this->current;

        if ($task === null) {
            return new Collection;
        }

        $files = Attachment::query()
            ->visibleTo($this->viewer())
            ->where('task_id', $task->getKey())
            ->whereNull('comment_id')
            ->with('uploader')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($files as $file) {
            $file->setRelation('task', $task);
        }

        return $files;
    }

    /**
     * Which listed files the viewer may delete, keyed by attachment id.
     *
     * @return array<int, bool>
     */
    #[Computed]
    public function deletable(): array
    {
        $viewer = $this->viewer();
        $deletable = [];

        foreach ($this->files as $file) {
            $deletable[$file->id] = ($viewer->isAdmin() || $file->uploader_id === $viewer->getKey())
                && Gate::allows('delete', $file);
        }

        return $deletable;
    }

    /**
     * The audiences the viewer may upload for: every one for admins, their own side for everyone else.
     *
     * @return list<AttachmentAudience>
     */
    #[Computed]
    public function audiences(): array
    {
        $task = $this->current;

        if ($task === null) {
            return [];
        }

        return array_values(array_filter(
            AttachmentAudience::cases(),
            fn (AttachmentAudience $audience): bool => Gate::allows('create', [Attachment::class, $task, $audience]),
        ));
    }

    /**
     * The audience of the next upload: the only one the viewer may use, or the one selected by an admin.
     */
    #[Computed]
    public function uploadAudience(): ?AttachmentAudience
    {
        $audiences = $this->audiences;

        if (count($audiences) <= 1) {
            return $audiences[0] ?? null;
        }

        $audience = AttachmentAudience::tryFrom($this->audience);

        return in_array($audience, $audiences, true) ? $audience : null;
    }

    public function updatedUploads(): void
    {
        $this->validate($this->uploadRules(), $this->uploadMessages());
    }

    /**
     * Never name this removeUpload: Livewire's $wire.removeUpload() takes that call over in the browser.
     */
    public function removePendingUpload(int $index): void
    {
        $upload = $this->uploads[$index] ?? null;

        if ($upload instanceof TemporaryUploadedFile) {
            $upload->delete();
        }

        unset($this->uploads[$index]);
        $this->uploads = array_values($this->uploads);
        $this->resetValidation(['uploads', 'uploads.*']);
    }

    /**
     * Store the pending uploads on the task for the chosen audience.
     */
    public function save(): void
    {
        $task = $this->visibleTask();

        $this->validate([
            ...$this->uploadRules(),
            'uploads' => ['required', ...$this->uploadRules()['uploads']],
        ], $this->uploadMessages());

        $audience = $this->uploadAudience;

        if ($audience === null) {
            throw ValidationException::withMessages(['audience' => __('Choose who can see these files.')]);
        }

        $viewer = $this->viewer();
        $storeAttachment = app(StoreAttachment::class);

        try {
            DB::transaction(function () use ($storeAttachment, $viewer, $task, $audience): void {
                foreach ($this->uploads as $upload) {
                    $storeAttachment->handle($viewer, $task, $audience, $upload);
                }
            });
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['uploads' => $exception->validator->errors()->all()]);
        }

        $count = count($this->uploads);

        $this->reset('uploads', 'audience');
        $this->resetValidation();
        $this->forgetComputed();
        $this->suggestAudience();

        Flux::toast(variant: 'success', text: trans_choice('{1} File uploaded.|[2,*] :count files uploaded.', $count, ['count' => $count]));
    }

    public function confirmDelete(int $attachmentId): void
    {
        $task = $this->visibleTask();
        $attachment = $this->visibleFile($task, $attachmentId);

        Gate::authorize('delete', $attachment);

        $this->deletingId = $attachment->id;
        $this->modal('delete-task-file-'.$task->id)->show();
    }

    public function deleteFile(): void
    {
        $task = $this->visibleTask();

        if ($this->deletingId === null) {
            return;
        }

        $attachment = $this->visibleFile($task, $this->deletingId);

        app(DeleteAttachment::class)->handle($this->viewer(), $attachment);

        $this->deletingId = null;
        $this->forgetComputed();
        $this->modal('delete-task-file-'.$task->id)->close();

        Flux::toast(variant: 'success', text: __('File deleted.'));
    }

    /**
     * @return array<string, list<string>>
     */
    private function uploadRules(): array
    {
        return [
            'uploads' => ['array', 'max:'.self::MAX_FILES],
            'uploads.*' => ['file', 'max:'.intdiv(StoreAttachment::MAX_BYTES, 1024)],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function uploadMessages(): array
    {
        return [
            'uploads.required' => __('Choose at least one file.'),
            'uploads.max' => __('Upload at most :max files at a time.'),
            'uploads.*.file' => __('The file could not be uploaded.'),
            'uploads.*.max' => __('Each file must be 25 MB or smaller.'),
        ];
    }

    private function suggestAudience(): void
    {
        $task = $this->current;

        $suggested = $task !== null && count($this->audiences) > 1 ? AttachmentAudience::suggestedFor($task) : null;

        $this->suggestedAudience = $suggested instanceof AttachmentAudience ? $suggested->value : '';
        $this->audience = $this->suggestedAudience;
    }

    private function forgetComputed(): void
    {
        unset($this->current, $this->files, $this->deletable, $this->audiences, $this->uploadAudience);
    }

    /**
     * Re-query the task through the viewer's visibility; a hidden or deleted task is a 404.
     */
    private function visibleTask(): Task
    {
        $task = Task::query()->visibleTo($this->viewer())->with('taskList')->whereKey($this->task->getKey())->firstOrFail();

        Gate::authorize('view', $task);

        return $task;
    }

    /**
     * A file of the task itself (not of a comment) that the viewer may see; anything else is a 404.
     */
    private function visibleFile(Task $task, int $attachmentId): Attachment
    {
        $attachment = Attachment::query()
            ->visibleTo($this->viewer())
            ->where('task_id', $task->getKey())
            ->whereNull('comment_id')
            ->whereKey($attachmentId)
            ->firstOrFail();

        $attachment->setRelation('task', $task);

        Gate::authorize('view', $attachment);

        return $attachment;
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

@php
    $task = $this->current;
    $viewer = auth()->user();
@endphp

<section class="space-y-4" data-test="task-files" data-flyout-section="files">
    <flux:heading size="lg" level="3">{{ __('Files') }}</flux:heading>

    @if ($task !== null)
        @php
            $files = $this->files;
            $deletable = $this->deletable;
            $audiences = $this->audiences;
            $showsAudience = count($audiences) > 1;
        @endphp

        @if ($files->isEmpty())
            <flux:text data-test="task-files-empty">{{ __('No files yet.') }}</flux:text>
        @else
            <div class="grid gap-2 sm:grid-cols-2" data-test="task-file-list">
                @foreach ($files as $file)
                    <x-attachments.file :attachment="$file" wire:key="task-file-{{ $file->id }}">
                        <x-slot:details>
                            <span aria-hidden="true">·</span>
                            <x-user-chip :user="$file->uploader" :viewer="$viewer" size="xs" class="[&_span]:text-xs!" />

                            @if ($file->created_at)
                                <span aria-hidden="true">·</span>
                                <time datetime="{{ $file->created_at->toIso8601String() }}">{{ $file->created_at->setTimezone($viewer->timezone)->format('M j, Y') }}</time>
                            @endif
                        </x-slot:details>

                        @if ($showsAudience)
                            <x-audience-badge :audience="$file->audience" />
                        @endif

                        @if ($deletable[$file->id] ?? false)
                            <flux:button
                                variant="ghost"
                                size="xs"
                                square
                                icon="trash"
                                wire:click="confirmDelete({{ $file->id }})"
                                :aria-label="__('Delete :name', ['name' => $file->original_name])"
                            />
                        @endif
                    </x-attachments.file>
                @endforeach
            </div>
        @endif

        @if ($audiences !== [])
            <div class="space-y-3" data-test="task-file-upload">
                <flux:file-upload wire:model="uploads" multiple :label="__('Add files')">
                    <flux:file-upload.dropzone
                        :heading="__('Drop files here or click to browse')"
                        :text="__('Up to :count files, 25 MB each', ['count' => $this::MAX_FILES])"
                        with-progress
                        inline
                    />
                </flux:file-upload>

                <flux:error name="uploads" />
                <flux:error name="uploads.*" />

                @if ($uploads !== [])
                    <div class="flex flex-col gap-2">
                        @foreach ($uploads as $index => $upload)
                            <flux:file-item
                                :heading="$upload->getClientOriginalName()"
                                :image="$upload->isPreviewable() ? $upload->temporaryUrl() : null"
                                :size="$upload->getSize()"
                                wire:key="task-upload-{{ $index }}-{{ $upload->getFilename() }}"
                            >
                                <x-slot name="actions">
                                    <flux:file-item.remove wire:click="removePendingUpload({{ $index }})" :aria-label="__('Remove file: :name', ['name' => $upload->getClientOriginalName()])" />
                                </x-slot>
                            </flux:file-item>
                        @endforeach
                    </div>

                    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                        @if ($showsAudience)
                            <flux:field>
                                <flux:label>{{ __('Visible to') }}</flux:label>

                                <flux:radio.group wire:model.live="audience" variant="segmented" size="sm" data-test="task-file-audience">
                                    @foreach ($audiences as $option)
                                        <flux:radio :value="$option->value" :label="$option === AttachmentAudience::Both ? __('Both sides') : $option->label()" wire:key="task-file-audience-{{ $option->value }}" />
                                    @endforeach
                                </flux:radio.group>

                                <flux:error name="audience" />
                            </flux:field>
                        @else
                            <flux:text class="text-sm">
                                {{ $audiences[0] === AttachmentAudience::Client
                                    ? __('Visible to :company (client)', ['company' => $task->project->company->name])
                                    : __('Visible to subcontractors') }}
                            </flux:text>
                        @endif

                        <flux:button variant="primary" size="sm" icon="arrow-up-tray" wire:click="save" data-test="task-file-save">{{ __('Upload') }}</flux:button>
                    </div>
                @endif
            </div>
        @endif

        <flux:modal name="delete-task-file-{{ $task->id }}" class="md:w-96">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Delete this file?') }}</flux:heading>

                    <flux:text class="mt-2">{{ __('The file is removed for everyone who can see it.') }}</flux:text>
                </div>

                <div class="flex gap-2">
                    <flux:spacer />

                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="danger" wire:click="deleteFile" data-test="confirm-delete-task-file">{{ __('Delete file') }}</flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</section>
