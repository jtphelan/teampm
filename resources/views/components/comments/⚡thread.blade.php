<?php

use App\Actions\Attachments\StoreAttachment;
use App\Actions\Comments\DeleteComment;
use App\Actions\Comments\MentionableUsers;
use App\Actions\Comments\NotifiableUsers;
use App\Actions\Comments\PostComment;
use App\Actions\Comments\StripMentions;
use App\Actions\Comments\UpdateComment;
use App\Enums\Side;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Task;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/*
 * The comment feed of a task, newest first unless the viewer picks oldest first (remembered for their session), with the
 * composer at the bottom.
 *
 * Clients and subcontractors get one feed for their own side and never learn another side exists. Admins get
 * Client, Subcontractor and All tabs, each with its comment count; in All both sides are merged chronologically and the composer needs an explicit
 * side. Every query goes through Comment::visibleTo; the tab only narrows it.
 *
 * Admins can transfer a comment to the other side: its body, without any @mentions (StripMentions), is loaded into the
 * other side's composer for editing,
 * its files are offered as unticked checkboxes, and posting goes through PostComment with the source comment.
 *
 * Typing "@" in the composer or while editing a comment offers the people the viewer may mention on that comment's
 * side (MentionableUsers); a mention adds the person to the Notify picker, and PostComment and UpdateComment notify
 * everyone mentioned.
 *
 * Opening the thread marks the viewer's notifications for comments they can see on this task as read and dispatches
 * notifications-read. Posting dispatches comment-posted {taskId}.
 */
new class extends Component
{
    use WithFileUploads;

    /**
     * The admin tab that merges both sides.
     */
    public const string ALL = 'all';

    public const string NEWEST_FIRST = 'newest';

    public const string OLDEST_FIRST = 'oldest';

    /**
     * The most files one comment may carry.
     */
    public const int MAX_FILES = 10;

    public Task $task;

    /**
     * The selected tab for viewers who see both sides: a side value or "all". Empty for everyone else.
     */
    public string $mode = '';

    /**
     * NEWEST_FIRST or OLDEST_FIRST. Anything else counts as newest first.
     */
    #[Session(key: 'comment-sort')]
    public string $sort = self::NEWEST_FIRST;

    public string $body = '';

    /**
     * The side chosen for the composer in the All tab. There is no default, so admins always pick one.
     */
    public string $composerSide = '';

    /**
     * The ids of the users to notify, from the composer side's notifiable users.
     *
     * @var list<string>
     */
    public array $notify = [];

    /**
     * @var array<int, TemporaryUploadedFile>
     */
    public array $files = [];

    /**
     * The comment being transferred into the composer (admins only).
     */
    #[Locked]
    public ?int $transferFromId = null;

    /**
     * The ticked files of the transferred comment.
     *
     * @var list<string>
     */
    public array $copyAttachmentIds = [];

    #[Locked]
    public ?int $editingId = null;

    public string $editBody = '';

    #[Locked]
    public ?int $deletingId = null;

    public function mount(Task $task): void
    {
        Gate::authorize('view', $task);

        $this->task = $task;
        $this->mode = count($this->viewableSides) > 1 ? Side::Client->value : '';
        $this->resetNotify();
        $this->markNotificationsRead($task);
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
     * The sides of the task the viewer may see: both for admins, their own side for everyone else.
     *
     * @return list<Side>
     */
    #[Computed]
    public function viewableSides(): array
    {
        return array_values(array_filter(
            Side::cases(),
            fn (Side $side): bool => Gate::allows('viewSide', [$this->task, $side]),
        ));
    }

    /**
     * Whether the viewer sees the merged feed of both sides.
     */
    #[Computed]
    public function isUnified(): bool
    {
        return count($this->viewableSides) > 1 && $this->mode === self::ALL;
    }

    /**
     * The comments in the selected feed, in the chosen order. Always scoped by Comment::visibleTo.
     *
     * @return Collection<int, Comment>
     */
    #[Computed]
    public function comments(): Collection
    {
        $task = $this->current;

        if ($task === null) {
            return new Collection;
        }

        $viewer = $this->viewer();
        $direction = $this->sort === self::OLDEST_FIRST ? 'asc' : 'desc';
        $feedSide = count($this->viewableSides) > 1 ? Side::tryFrom($this->mode) : null;

        $comments = Comment::query()
            ->visibleTo($viewer)
            ->where('task_id', $task->getKey())
            ->when($feedSide, fn (Builder $query, Side $side) => $query->where('side', $side))
            ->with([
                'author.company',
                'attachments' => fn (HasMany $query) => $query->visibleTo($viewer)->orderBy('id'),
            ])
            ->when(count($this->viewableSides) > 1, fn (Builder $query) => $query->with([
                'transferredFrom' => fn ($query) => $query->visibleTo($viewer),
                'transfers' => fn ($query) => $query->visibleTo($viewer)->orderBy('id'),
            ]))
            ->orderBy('created_at', $direction)
            ->orderBy('id', $direction)
            ->get();

        foreach ($comments as $comment) {
            $comment->setRelation('task', $task);
        }

        return $comments;
    }

    /**
     * How many comments each tab lists, keyed by tab. Empty for viewers without tabs.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function tabCounts(): array
    {
        $task = $this->current;

        if ($task === null || count($this->viewableSides) <= 1) {
            return [];
        }

        $bySide = Comment::query()
            ->visibleTo($this->viewer())
            ->where('task_id', $task->getKey())
            ->toBase()
            ->selectRaw('side, count(*) as aggregate')
            ->groupBy('side')
            ->pluck('aggregate', 'side');

        $counts = [];

        foreach ($this->viewableSides as $side) {
            $counts[$side->value] = (int) ($bySide[$side->value] ?? 0);
        }

        return [...$counts, self::ALL => array_sum($counts)];
    }

    /**
     * What the viewer may do with each listed comment, keyed by comment id. The policies decide; the cheap checks in
     * front of them only skip policy calls that could never pass.
     *
     * @return array<int, array{edit: bool, delete: bool, transfer: bool}>
     */
    #[Computed]
    public function permissions(): array
    {
        $viewer = $this->viewer();
        $permissions = [];

        foreach ($this->comments as $comment) {
            $isAuthor = $comment->author_id === $viewer->getKey();

            $permissions[$comment->id] = [
                'edit' => $isAuthor && Gate::allows('update', $comment),
                'delete' => ($isAuthor || $viewer->isAdmin()) && Gate::allows('delete', $comment),
                'transfer' => $viewer->isAdmin() && Gate::allows('transfer', $comment),
            ];
        }

        return $permissions;
    }

    /**
     * The side a new comment goes to: the viewer's only side, the admin's tab, or the side picked in the All tab.
     */
    #[Computed]
    public function composerSideValue(): ?Side
    {
        $sides = $this->viewableSides;

        if (count($sides) <= 1) {
            return $sides[0] ?? null;
        }

        $side = Side::tryFrom($this->mode === self::ALL ? $this->composerSide : $this->mode);

        return in_array($side, $sides, true) ? $side : null;
    }

    /**
     * The people who may be notified about a comment on the composer side.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function notifyOptions(): Collection
    {
        $side = $this->composerSideValue;
        $task = $this->current;

        return $side === null || $task === null ? new Collection : app(NotifiableUsers::class)->for($task, $side);
    }

    /**
     * The people the viewer may @mention, keyed by side value: on the composer's side and on the side of the comment
     * being edited. Only ids and names reach the page.
     *
     * @return array<string, list<array{id: int, name: string}>>
     */
    #[Computed]
    public function mentionOptions(): array
    {
        $task = $this->current;

        if ($task === null) {
            return [];
        }

        $sides = array_filter([
            $this->composerSideValue,
            $this->editingId === null ? null : $this->comments->firstWhere('id', $this->editingId)?->side,
        ]);

        $options = [];

        foreach ($sides as $side) {
            $options[$side->value] ??= app(MentionableUsers::class)->for($task, $side, $this->viewer())
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])
                ->values()
                ->all();
        }

        return $options;
    }

    /**
     * The comment being transferred, with its files, while the admin may still transfer it.
     */
    #[Computed]
    public function transferSource(): ?Comment
    {
        $task = $this->current;

        if ($this->transferFromId === null || $task === null) {
            return null;
        }

        $viewer = $this->viewer();

        $comment = Comment::query()
            ->visibleTo($viewer)
            ->where('task_id', $task->getKey())
            ->with(['attachments' => fn (HasMany $query) => $query->visibleTo($viewer)->orderBy('id')])
            ->find($this->transferFromId);

        $comment?->setRelation('task', $task);

        return $comment !== null && Gate::allows('transfer', $comment) ? $comment : null;
    }

    /**
     * Keep the tab to the viewer's sides, and move the composer and notify picker along with it.
     */
    public function updatedMode(): void
    {
        $sides = $this->viewableSides;
        $modes = count($sides) > 1 ? [...array_map(fn (Side $side): string => $side->value, $sides), self::ALL] : [''];

        if (! in_array($this->mode, $modes, true)) {
            $this->mode = $modes[0];
        }

        $this->composerSide = '';
        $this->cancelEdit();
        $this->forgetComputed();

        $target = $this->transferSource?->side->opposite();

        if ($target !== null && $this->mode === self::ALL) {
            $this->composerSide = $target->value;
        } elseif ($target !== null && $this->mode !== $target->value) {
            $this->cancelTransfer();

            return;
        }

        $this->resetNotify();
    }

    public function updatedComposerSide(): void
    {
        if (! $this->isUnified || Side::tryFrom($this->composerSide) === null) {
            $this->composerSide = '';
        }

        $target = $this->transferSource?->side->opposite();

        if ($target !== null && $this->composerSide !== $target->value) {
            $this->cancelTransfer();

            return;
        }

        $this->resetNotify();
    }

    public function updatedFiles(): void
    {
        $this->validate($this->fileRules(), $this->fileMessages());
    }

    public function removeFile(int $index): void
    {
        $file = $this->files[$index] ?? null;

        if ($file instanceof TemporaryUploadedFile) {
            $file->delete();
        }

        unset($this->files[$index]);
        $this->files = array_values($this->files);
        $this->resetValidation(['files', 'files.*']);
    }

    /**
     * Post the composer as a comment on the composer side, transferring the source comment when one is loaded.
     */
    public function post(): void
    {
        $task = $this->visibleTask();
        $side = $this->composerSideValue;

        if ($side === null) {
            throw ValidationException::withMessages(['composerSide' => __('Choose who can see this comment.')]);
        }

        $this->validate([
            ...$this->fileRules(),
            'notify' => ['array'],
            'notify.*' => ['integer'],
            'copyAttachmentIds' => ['array'],
            'copyAttachmentIds.*' => ['integer'],
        ], $this->fileMessages());

        $source = null;

        if ($this->transferFromId !== null) {
            $source = $this->visibleComment($task, $this->transferFromId);

            Gate::authorize('transfer', $source);
        }

        $this->withErrorsOn(
            ['side' => 'composerSide', 'attachments' => 'copyAttachmentIds'],
            fn (): Comment => app(PostComment::class)->handle(
                $this->viewer(),
                $task,
                $side,
                $this->body,
                $this->notify,
                $this->files,
                transferredFrom: $source,
                copyAttachmentIds: $source === null ? [] : $this->copyAttachmentIds,
            ),
        );

        $this->reset('body', 'files', 'transferFromId', 'copyAttachmentIds', 'composerSide');
        $this->resetValidation();
        $this->resetNotify();
        $this->forgetComputed();

        Flux::toast(variant: 'success', text: __('Comment posted.'));

        $this->dispatch('comment-posted', taskId: $task->id);
    }

    /**
     * Load a comment into the other side's composer for editing before it is posted there (admins only). The source
     * author's name and any @mentions are never carried over, and none of its files are ticked.
     */
    public function startTransfer(int $commentId): void
    {
        $task = $this->visibleTask();
        $source = $this->visibleComment($task, $commentId);

        Gate::authorize('transfer', $source);

        $target = $source->side->opposite();

        Gate::authorize('create', [Comment::class, $task, $target]);

        $this->cancelEdit();
        $this->resetValidation();

        $this->transferFromId = $source->id;
        $this->copyAttachmentIds = [];
        $this->body = app(StripMentions::class)->handle($source->body);

        if ($this->mode === self::ALL) {
            $this->composerSide = $target->value;
        } else {
            $this->mode = $target->value;
            $this->composerSide = '';
        }

        $this->resetNotify();
        $this->forgetComputed();

        $this->js("setTimeout(() => document.getElementById('comment-composer-{$task->id}')?.scrollIntoView({ behavior: 'smooth', block: 'center' }), 50)");
    }

    public function cancelTransfer(): void
    {
        $this->reset('transferFromId', 'copyAttachmentIds', 'body');
        $this->resetValidation();
        $this->resetNotify();
        unset($this->transferSource);
    }

    /**
     * Bring a comment into view, switching an admin to the tab that lists it when the current one doesn't: its side's
     * tab, or All while a transfer is loaded so the composer keeps it.
     */
    public function showComment(int $commentId): void
    {
        $task = $this->visibleTask();
        $comment = $this->visibleComment($task, $commentId);

        if (count($this->viewableSides) > 1 && $this->mode !== self::ALL && $this->mode !== $comment->side->value) {
            $this->mode = $this->transferFromId === null ? $comment->side->value : self::ALL;
            $this->updatedMode();
        }

        // Runs once the response is morphed in, so a comment from a newly selected tab exists.
        $this->js(<<<JS
            setTimeout(() => {
                const comment = document.getElementById('comment-{$comment->id}');
                comment?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                comment?.classList.add('ring-2', 'ring-zinc-400');
                setTimeout(() => comment?.classList.remove('ring-2', 'ring-zinc-400'), 2000);
            }, 50);
            JS);
    }

    public function edit(int $commentId): void
    {
        $comment = $this->visibleComment($this->visibleTask(), $commentId);

        Gate::authorize('update', $comment);

        $this->resetValidation('editBody');
        $this->editingId = $comment->id;
        $this->editBody = $comment->body;
    }

    public function saveEdit(): void
    {
        if ($this->editingId === null) {
            return;
        }

        $comment = $this->visibleComment($this->visibleTask(), $this->editingId);

        $this->withErrorsOn(['body' => 'editBody'], fn (): Comment => app(UpdateComment::class)->handle($this->viewer(), $comment, $this->editBody));

        $this->cancelEdit();
        $this->forgetComputed();

        Flux::toast(variant: 'success', text: __('Comment updated.'));
    }

    public function cancelEdit(): void
    {
        $this->resetValidation('editBody');
        $this->reset('editingId', 'editBody');
    }

    public function confirmDelete(int $commentId): void
    {
        $task = $this->visibleTask();
        $comment = $this->visibleComment($task, $commentId);

        Gate::authorize('delete', $comment);

        $this->deletingId = $comment->id;
        $this->modal('delete-comment-'.$task->id)->show();
    }

    public function deleteComment(): void
    {
        $task = $this->visibleTask();

        if ($this->deletingId === null) {
            return;
        }

        $comment = $this->visibleComment($task, $this->deletingId);

        app(DeleteComment::class)->handle($this->viewer(), $comment);

        if ($this->editingId === $comment->id) {
            $this->cancelEdit();
        }

        if ($this->transferFromId === $comment->id) {
            $this->cancelTransfer();
        }

        $this->deletingId = null;
        $this->forgetComputed();
        $this->modal('delete-comment-'.$task->id)->close();

        Flux::toast(variant: 'success', text: __('Comment deleted.'));
    }

    /**
     * Select the default people to notify for the composer side: its assignees and the project owner.
     */
    private function resetNotify(): void
    {
        unset($this->composerSideValue, $this->notifyOptions);

        $side = $this->composerSideValue;
        $task = $this->current;

        $this->notify = $side === null || $task === null
            ? []
            : app(NotifiableUsers::class)->defaultsFor($task, $side, $this->viewer())
                ->map(fn (User $user): string => (string) $user->id)
                ->values()
                ->all();

        $this->resetValidation('notify');
    }

    /**
     * Mark the viewer's notifications for comments on this task they can see as read.
     */
    private function markNotificationsRead(Task $task): void
    {
        $viewer = $this->viewer();

        $marked = DB::table('comment_recipients')
            ->where('user_id', $viewer->getKey())
            ->whereNull('read_at')
            ->whereIn('comment_id', Comment::query()->visibleTo($viewer)->where('task_id', $task->getKey())->select('comments.id'))
            ->update(['read_at' => now(), 'updated_at' => now()]);

        if ($marked > 0) {
            $this->dispatch('notifications-read');
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function fileRules(): array
    {
        return [
            'files' => ['array', 'max:'.self::MAX_FILES],
            'files.*' => ['file', 'max:'.intdiv(StoreAttachment::MAX_BYTES, 1024)],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function fileMessages(): array
    {
        return [
            'files.max' => __('Attach at most :max files.'),
            'files.*.file' => __('The file could not be uploaded.'),
            'files.*.max' => __('Each file must be 25 MB or smaller.'),
        ];
    }

    private function forgetComputed(): void
    {
        unset(
            $this->current,
            $this->isUnified,
            $this->comments,
            $this->tabCounts,
            $this->permissions,
            $this->composerSideValue,
            $this->notifyOptions,
            $this->mentionOptions,
            $this->transferSource,
        );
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
     * A comment of the task the viewer may see; anything else is a 404.
     */
    private function visibleComment(Task $task, int $commentId): Comment
    {
        $comment = Comment::query()
            ->visibleTo($this->viewer())
            ->where('task_id', $task->getKey())
            ->whereKey($commentId)
            ->firstOrFail();

        $comment->setRelation('task', $task);

        Gate::authorize('view', $comment);

        return $comment;
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * Run an action, moving its validation errors onto this component's properties.
     *
     * @template TResult
     *
     * @param  array<string, string>  $keys  action error keys mapped to property names
     * @param  \Closure(): TResult  $callback
     * @return TResult
     */
    private function withErrorsOn(array $keys, \Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (ValidationException $exception) {
            $messages = [];

            foreach ($exception->validator->errors()->messages() as $key => $keyMessages) {
                $messages[$keys[$key] ?? $key] = $keyMessages;
            }

            throw ValidationException::withMessages($messages);
        }
    }
};
?>

@php
    $task = $this->current;
    $viewer = auth()->user();
@endphp

<section class="scroll-mt-6 space-y-4" data-test="comments" data-flyout-section="feed">
    <div class="flex min-h-8 flex-wrap items-center justify-between gap-2">
        <flux:heading size="lg" level="3">{{ __('Comments') }}</flux:heading>

        @if ($task !== null && $this->comments->isNotEmpty())
            <flux:select variant="listbox" wire:model.live="sort" size="sm" class="w-auto! min-w-36" :aria-label="__('Sort comments')" data-test="comment-sort">
                <flux:select.option :value="$this::NEWEST_FIRST">{{ __('Newest first') }}</flux:select.option>
                <flux:select.option :value="$this::OLDEST_FIRST">{{ __('Oldest first') }}</flux:select.option>
            </flux:select>
        @endif
    </div>

    @if ($task !== null)
        @php
            $sides = $this->viewableSides;
            $isUnified = $this->isUnified;
            $comments = $this->comments;
            $tabCounts = $this->tabCounts;
            $permissions = $this->permissions;
            $composerSide = $this->composerSideValue;
            $transferSource = $this->transferSource;
            $showsTransfers = count($sides) > 1;
        @endphp

        @if (count($sides) > 1)
            <flux:tabs wire:model.live="mode" size="sm" data-test="comment-tabs">
                @foreach ($sides as $side)
                    <flux:tab :name="$side->value" wire:key="comment-tab-{{ $side->value }}">
                        {{ $side->label() }}
                        <x-comments.tab-count :count="$tabCounts[$side->value]" />
                    </flux:tab>
                @endforeach

                <flux:tab name="all" wire:key="comment-tab-all">
                    {{ __('All') }}
                    <x-comments.tab-count :count="$tabCounts['all']" />
                </flux:tab>
            </flux:tabs>
        @endif

        @if ($comments->isEmpty())
            <flux:text data-test="comments-empty">{{ __('No comments yet.') }}</flux:text>
        @else
            <ol class="space-y-3" data-test="comment-list">
                @foreach ($comments as $comment)
                    <li wire:key="comment-{{ $comment->id }}">
                        <x-comments.item
                            :comment="$comment"
                            :viewer="$viewer"
                            :can="$permissions[$comment->id]"
                            :unified="$isUnified"
                            :editing="$editingId === $comment->id"
                            :mentions="$editingId === $comment->id ? ($this->mentionOptions[$comment->side->value] ?? null) : null"
                            :transferred-from="$showsTransfers && $permissions[$comment->id]['transfer'] ? $comment->transferredFrom : null"
                            :transfers="$showsTransfers && $permissions[$comment->id]['transfer'] ? $comment->transfers : null"
                        />
                    </li>
                @endforeach
            </ol>
        @endif

        <div id="comment-composer-{{ $task->id }}" class="scroll-mt-24 space-y-4 rounded-lg border border-zinc-200 p-4 dark:border-white/10" data-test="comment-composer" data-flyout-section="comments">
            @if ($transferSource)
                <flux:callout icon="arrows-right-left" color="violet" data-test="comment-transfer-callout">
                    <flux:callout.heading>
                        {{ $transferSource->side === Side::Client
                            ? __('Transferring from a client comment — edit before sending')
                            : __('Transferring from a subcontractor comment — edit before sending') }}
                    </flux:callout.heading>

                    <flux:callout.text>{{ __('Only what you post here is shared. Tick the files to copy across.') }}</flux:callout.text>

                    <x-slot name="actions">
                        <flux:button size="sm" variant="primary" color="violet" icon="x-mark" wire:click="cancelTransfer" data-test="comment-transfer-cancel">{{ __('Cancel transfer') }}</flux:button>
                    </x-slot>
                </flux:callout>
            @endif

            @if ($isUnified && ! $transferSource)
                <flux:field>
                    <flux:label>{{ __('Post to') }}</flux:label>

                    <flux:radio.group wire:model.live="composerSide" variant="segmented" size="sm" class="sm:w-80" data-test="comment-side-picker">
                        @foreach ($sides as $side)
                            <flux:radio :value="$side->value" :label="$side === Side::Client ? __('Client') : __('Subcontractors')" wire:key="composer-side-{{ $side->value }}" />
                        @endforeach
                    </flux:radio.group>

                    <flux:error name="composerSide" />
                </flux:field>
            @endif

            <div
                @class([
                    'flex items-center gap-2 rounded-md border px-3 py-2 text-sm font-medium',
                    'border-blue-200 bg-blue-50 text-blue-800 dark:border-blue-400/30 dark:bg-blue-400/10 dark:text-blue-200' => $composerSide === Side::Client,
                    'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-400/30 dark:bg-amber-400/10 dark:text-amber-200' => $composerSide === Side::Subcontractor,
                    'border-zinc-200 bg-zinc-50 text-zinc-600 dark:border-white/10 dark:bg-white/5 dark:text-zinc-300' => $composerSide === null,
                ])
                role="status"
                data-test="comment-audience"
                data-side="{{ $composerSide?->value }}"
            >
                <flux:icon name="{{ $composerSide === null ? 'question-mark-circle' : 'eye' }}" variant="mini" class="shrink-0" />

                @if ($composerSide === Side::Client)
                    {{ __('Visible to :company (client)', ['company' => $task->project->company->name]) }}
                @elseif ($composerSide === Side::Subcontractor)
                    {{ __('Visible to subcontractors') }}
                @else
                    {{ __('Choose who can see this comment') }}
                @endif
            </div>

            {{-- A mention also ticks the person in the Notify picker below. --}}
            <div
                class="space-y-2"
                x-on:mention-added="$wire.notify.includes(String($event.detail.id)) || ($wire.notify = [...$wire.notify, String($event.detail.id)])"
            >
                <x-rich-editor
                    wire:model="body"
                    :placeholder="$composerSide === null ? __('Write a comment…') : __('Write a comment… Type @ to mention someone.')"
                    :aria-label="__('Comment')"
                    :mentions="$composerSide === null ? null : ($this->mentionOptions[$composerSide->value] ?? [])"
                    class="**:data-[slot=content]:min-h-28!"
                />

                <flux:error name="body" />
            </div>

            @if ($transferSource && $transferSource->attachments->isNotEmpty())
                <flux:checkbox.group wire:model="copyAttachmentIds" :label="__('Files from the original comment')" data-test="comment-transfer-files">
                    @foreach ($transferSource->attachments as $attachment)
                        <flux:checkbox
                            :value="(string) $attachment->id"
                            :label="$attachment->original_name"
                            :description="Illuminate\Support\Number::fileSize($attachment->size, maxPrecision: 1)"
                            wire:key="transfer-file-{{ $attachment->id }}"
                        />
                    @endforeach
                </flux:checkbox.group>

                <flux:error name="copyAttachmentIds" />
            @endif

            <div class="space-y-2">
                <flux:file-upload wire:model="files" multiple :label="__('Attach files')">
                    <flux:file-upload.dropzone
                        :heading="__('Drop files here or click to browse')"
                        :text="__('Up to :count files, 25 MB each', ['count' => $this::MAX_FILES])"
                        with-progress
                        inline
                    />
                </flux:file-upload>

                @if ($files !== [])
                    <div class="flex flex-col gap-2" data-test="comment-pending-files">
                        @foreach ($files as $index => $file)
                            <flux:file-item
                                :heading="$file->getClientOriginalName()"
                                :image="$file->isPreviewable() ? $file->temporaryUrl() : null"
                                :size="$file->getSize()"
                                wire:key="comment-file-{{ $index }}-{{ $file->getFilename() }}"
                            >
                                <x-slot name="actions">
                                    <flux:file-item.remove wire:click="removeFile({{ $index }})" :aria-label="__('Remove file: :name', ['name' => $file->getClientOriginalName()])" />
                                </x-slot>
                            </flux:file-item>
                        @endforeach
                    </div>
                @endif
            </div>

            @if ($composerSide !== null)
                <div wire:key="comment-notify-{{ $composerSide->value }}">
                    <flux:pillbox wire:model="notify" multiple searchable :label="__('Notify')" :placeholder="__('Nobody')" data-test="comment-notify">
                        @foreach ($this->notifyOptions as $person)
                            {{-- The pill shows selected-label; it carries the same masked name as the chip. --}}
                            <flux:pillbox.option
                                :value="(string) $person->id"
                                :selected-label="$viewer->canSee($person) ? $person->name : ($person->isClient() ? __('Client') : __('Team'))"
                                wire:key="notify-option-{{ $composerSide->value }}-{{ $person->id }}"
                            >
                                <x-user-chip :user="$person" :viewer="$viewer" />
                            </flux:pillbox.option>
                        @endforeach
                    </flux:pillbox>

                    <flux:error name="notify" />
                </div>
            @endif

            <div class="flex justify-end">
                <flux:button variant="primary" wire:click="post" icon="paper-airplane" data-test="comment-submit">
                    {{ __('Post comment') }}
                </flux:button>
            </div>
        </div>

        <flux:modal name="delete-comment-{{ $task->id }}" class="md:w-96">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Delete this comment?') }}</flux:heading>

                    <flux:text class="mt-2">{{ __('The comment and its files are removed for everyone.') }}</flux:text>
                </div>

                <div class="flex gap-2">
                    <flux:spacer />

                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="danger" wire:click="deleteComment" data-test="confirm-delete-comment">{{ __('Delete comment') }}</flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</section>
