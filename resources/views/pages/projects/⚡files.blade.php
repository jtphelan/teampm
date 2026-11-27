<?php

use App\Actions\Attachments\DeleteAttachment;
use App\Actions\Attachments\StoreAttachment;
use App\Actions\Attachments\StoreProjectFile;
use App\Enums\AttachmentAudience;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/*
 * A project's files: project files (which belong to the project, not a task), grouped by folder, then the files on
 * the project's tasks. Everything is listed through Attachment::visibleTo, so a viewer only sees files whose
 * audience includes their side (Admins only: admins alone) on tasks they may see.
 *
 * Only admins add and delete project files, choosing each upload's audience; task files are managed on their task.
 */
new class extends Component
{
    use WithFileUploads;

    /**
     * The most files one upload may carry.
     */
    public const int MAX_FILES = 10;

    /**
     * The most task files listed.
     */
    public const int TASK_FILE_LIMIT = 200;

    public Project $project;

    /**
     * @var array<int, TemporaryUploadedFile>
     */
    public array $uploads = [];

    /**
     * The audience the admin picked for the upload. There is no default, so admins always pick one.
     */
    public string $audience = '';

    public string $folder = '';

    #[Locked]
    public ?int $deletingId = null;

    public function mount(Project $project): void
    {
        Gate::authorize('view', $project);

        $this->project = $project;
    }

    /**
     * The project files the viewer may see, by folder (unfiled first) and name.
     *
     * @return Collection<int, Attachment>
     */
    #[Computed]
    public function projectFiles(): Collection
    {
        return Attachment::query()
            ->visibleTo($this->viewer())
            ->where('project_id', $this->project->getKey())
            ->whereNull('task_id')
            ->with('uploader')
            ->orderByRaw('case when folder is null then 0 else 1 end')
            ->orderBy('folder')
            ->orderBy('original_name')
            ->orderBy('id')
            ->get();
    }

    /**
     * The project files grouped by folder name ('' for unfiled).
     *
     * @return array<string, list<Attachment>>
     */
    #[Computed]
    public function folders(): array
    {
        $folders = [];

        foreach ($this->projectFiles as $file) {
            $folders[$file->folder ?? ''][] = $file;
        }

        return $folders;
    }

    /**
     * Files on the project's tasks (and their comments) that the viewer may see, newest first.
     *
     * @return Collection<int, Attachment>
     */
    #[Computed]
    public function taskFiles(): Collection
    {
        return Attachment::query()
            ->visibleTo($this->viewer())
            ->where('project_id', $this->project->getKey())
            ->whereNotNull('task_id')
            ->with(['task', 'uploader'])
            ->latest()
            ->orderByDesc('id')
            ->limit(self::TASK_FILE_LIMIT)
            ->get();
    }

    /**
     * Whether the viewer manages project files: admins only.
     */
    #[Computed]
    public function canManage(): bool
    {
        return Gate::allows('createForProject', [Attachment::class, $this->project, AttachmentAudience::AdminsOnly]);
    }

    public function render(): View
    {
        return $this->view()->title(__('Files').' - '.$this->project->name);
    }

    public function updatedUploads(): void
    {
        $this->validate($this->uploadRules(), $this->uploadMessages());
    }

    public function removeUpload(int $index): void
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
     * Store the pending uploads as project files for the chosen audience and folder.
     */
    public function save(): void
    {
        $project = $this->visibleProject();

        $this->validate([
            ...$this->uploadRules(),
            'uploads' => ['required', ...$this->uploadRules()['uploads']],
        ], $this->uploadMessages());

        $audience = AttachmentAudience::tryFrom($this->audience);

        if ($audience === null) {
            throw ValidationException::withMessages(['audience' => __('Choose who can see these files.')]);
        }

        $viewer = $this->viewer();
        $storeProjectFile = app(StoreProjectFile::class);

        try {
            DB::transaction(function () use ($storeProjectFile, $viewer, $project, $audience): void {
                foreach ($this->uploads as $upload) {
                    $storeProjectFile->handle($viewer, $project, $audience, $upload, $this->folder);
                }
            });
        } catch (ValidationException $exception) {
            $errors = $exception->validator->errors();

            throw ValidationException::withMessages($errors->has('folder')
                ? ['folder' => $errors->get('folder')]
                : ['uploads' => $errors->all()]);
        }

        $count = count($this->uploads);

        $this->reset('uploads', 'audience', 'folder');
        $this->resetValidation();
        $this->forgetComputed();

        Flux::toast(variant: 'success', text: trans_choice('{1} File uploaded.|[2,*] :count files uploaded.', $count, ['count' => $count]));
    }

    public function confirmDelete(int $attachmentId): void
    {
        $attachment = $this->visibleProjectFile($attachmentId);

        Gate::authorize('delete', $attachment);

        $this->deletingId = $attachment->id;
        $this->modal('delete-project-file')->show();
    }

    public function deleteFile(): void
    {
        if ($this->deletingId === null) {
            return;
        }

        $attachment = $this->visibleProjectFile($this->deletingId);

        app(DeleteAttachment::class)->handle($this->viewer(), $attachment);

        $this->deletingId = null;
        $this->forgetComputed();
        $this->modal('delete-project-file')->close();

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

    private function forgetComputed(): void
    {
        unset($this->projectFiles, $this->folders, $this->taskFiles, $this->canManage);
    }

    /**
     * Re-query the project through the viewer's visibility; one they can no longer see is a 404.
     */
    private function visibleProject(): Project
    {
        $project = Project::query()->visibleTo($this->viewer())->whereKey($this->project->getKey())->firstOrFail();

        Gate::authorize('view', $project);

        return $project;
    }

    /**
     * A project file of this project that the viewer may see; anything else (task files included) is a 404.
     */
    private function visibleProjectFile(int $attachmentId): Attachment
    {
        $project = $this->visibleProject();

        $attachment = Attachment::query()
            ->visibleTo($this->viewer())
            ->where('project_id', $project->getKey())
            ->whereNull('task_id')
            ->whereKey($attachmentId)
            ->firstOrFail();

        $attachment->setRelation('project', $project);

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

<x-slot:breadcrumbs>
    <livewire:navigation.breadcrumbs :project="$project" section="files" />
</x-slot:breadcrumbs>

<div class="mx-auto max-w-5xl space-y-8">
    @php
        $viewer = auth()->user();
        $canManage = $this->canManage;
        $folders = $this->folders;
        $taskFiles = $this->taskFiles;
        $audienceColor = fn (AttachmentAudience $audience): string => match ($audience) {
            AttachmentAudience::Client => 'blue',
            AttachmentAudience::Subcontractor => 'amber',
            AttachmentAudience::Both => 'zinc',
            AttachmentAudience::AdminsOnly => 'red',
        };
    @endphp

    <div class="flex flex-wrap items-center justify-between gap-4">
        <div class="min-w-0">
            <flux:heading size="xl" level="1">{{ __('Files') }}</flux:heading>
            <flux:subheading>{{ $project->name }}</flux:subheading>
        </div>

        <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('projects.show', $project)" wire:navigate>{{ __('Back to project') }}</flux:button>
    </div>

    @if ($canManage)
        <flux:card class="space-y-4" data-test="project-file-upload">
            <flux:heading size="lg" level="2">{{ __('Add project files') }}</flux:heading>

            <flux:file-upload wire:model="uploads" multiple :label="__('Files')">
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
                            wire:key="project-upload-{{ $index }}-{{ $upload->getFilename() }}"
                        >
                            <x-slot name="actions">
                                <flux:file-item.remove wire:click="removeUpload({{ $index }})" :aria-label="__('Remove file: :name', ['name' => $upload->getClientOriginalName()])" />
                            </x-slot>
                        </flux:file-item>
                    @endforeach
                </div>

                <div class="grid gap-4 sm:grid-cols-2 sm:items-end">
                    <flux:field>
                        <flux:label>{{ __('Folder') }}</flux:label>

                        <flux:autocomplete wire:model="folder" :placeholder="__('No folder')" :aria-label="__('Folder')" data-test="project-file-folder">
                            @foreach (array_keys($folders) as $folderName)
                                @if ($folderName !== '')
                                    <flux:autocomplete.item wire:key="folder-option-{{ md5($folderName) }}">{{ $folderName }}</flux:autocomplete.item>
                                @endif
                            @endforeach
                        </flux:autocomplete>

                        <flux:error name="folder" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Visible to') }}</flux:label>

                        <flux:radio.group wire:model.live="audience" variant="segmented" size="sm" data-test="project-file-audience">
                            @foreach (AttachmentAudience::cases() as $option)
                                <flux:radio :value="$option->value" :label="$option->label()" wire:key="project-file-audience-{{ $option->value }}" />
                            @endforeach
                        </flux:radio.group>

                        <flux:error name="audience" />
                    </flux:field>
                </div>

                <div class="flex justify-end">
                    <flux:button variant="primary" size="sm" icon="arrow-up-tray" wire:click="save" data-test="project-file-save">{{ __('Upload') }}</flux:button>
                </div>
            @endif
        </flux:card>
    @endif

    <section class="space-y-4" data-test="project-files">
        <flux:heading size="lg" level="2">{{ __('Project files') }}</flux:heading>

        @if ($folders === [])
            <flux:text data-test="project-files-empty">{{ __('No project files yet.') }}</flux:text>
        @else
            @foreach ($folders as $folderName => $files)
                <div class="space-y-2" wire:key="folder-{{ md5($folderName) }}" data-folder="{{ $folderName }}">
                    @if ($folderName !== '')
                        <flux:heading size="sm" level="3" class="flex items-center gap-1.5">
                            <flux:icon.folder variant="mini" class="text-zinc-400" />
                            {{ $folderName }}
                        </flux:heading>
                    @endif

                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach ($files as $file)
                            <x-attachments.file :attachment="$file" wire:key="project-file-{{ $file->id }}">
                                <x-slot:details>
                                    <span aria-hidden="true">·</span>
                                    <x-user-chip :user="$file->uploader" :viewer="$viewer" size="xs" class="[&_span]:text-xs!" />

                                    @if ($file->created_at)
                                        <span aria-hidden="true">·</span>
                                        <time datetime="{{ $file->created_at->toIso8601String() }}">{{ $file->created_at->setTimezone($viewer->timezone)->format('M j, Y') }}</time>
                                    @endif
                                </x-slot:details>

                                @if ($canManage)
                                    <flux:badge size="sm" :color="$audienceColor($file->audience)" data-audience="{{ $file->audience->value }}">{{ $file->audience === AttachmentAudience::Both ? __('Both') : $file->audience->label() }}</flux:badge>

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
                </div>
            @endforeach
        @endif
    </section>

    <section class="space-y-4" data-test="project-task-files">
        <div>
            <flux:heading size="lg" level="2">{{ __('From tasks') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Files attached to tasks and comments. Manage them on their task.') }}</flux:text>
        </div>

        @if ($taskFiles->isEmpty())
            <flux:text data-test="project-task-files-empty">{{ __('No task files yet.') }}</flux:text>
        @else
            <div class="grid gap-2 sm:grid-cols-2">
                @foreach ($taskFiles as $file)
                    <x-attachments.file :attachment="$file" wire:key="task-file-{{ $file->id }}">
                        <x-slot:details>
                            <span aria-hidden="true">·</span>
                            <flux:link :href="route('projects.tasks.show', [$project, $file->task])" wire:navigate variant="subtle" class="max-w-48 truncate text-xs" data-test="task-file-task">{{ $file->task->title }}</flux:link>
                        </x-slot:details>

                        @if ($canManage)
                            <flux:badge size="sm" :color="$audienceColor($file->audience)" data-audience="{{ $file->audience->value }}">{{ $file->audience === AttachmentAudience::Both ? __('Both') : $file->audience->label() }}</flux:badge>
                        @endif
                    </x-attachments.file>
                @endforeach
            </div>

            @if ($taskFiles->count() === $this::TASK_FILE_LIMIT)
                <flux:text class="text-sm">{{ __('Showing the :count most recent task files.', ['count' => $this::TASK_FILE_LIMIT]) }}</flux:text>
            @endif
        @endif
    </section>

    @if ($canManage)
        <flux:modal name="delete-project-file" class="md:w-96">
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

                    <flux:button variant="danger" wire:click="deleteFile" data-test="confirm-delete-project-file">{{ __('Delete file') }}</flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
