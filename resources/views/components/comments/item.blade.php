{{--
    One comment inside comments.thread: the author (masked per viewer, with a hover profile card when visible), when it was posted, an "edited" marker and an
    email icon, the sanitized body or the inline editor, its files, and a "…" menu with the actions the viewer may
    take. Wire actions (edit, saveEdit, cancelEdit, confirmDelete, startTransfer, showComment) belong to the thread.

    Transfer links are only passed for viewers who may transfer the comment (admins); nothing about a transfer is
    rendered otherwise.

    Usage:
        <x-comments.item :comment="$comment" :viewer="$viewer" :can="['edit' => true, 'delete' => true, 'transfer' => false]"
            :unified="false" :editing="false" :transferred-from="null" :transfers="collect()" />
--}}
@props([
    'comment',
    'viewer',
    'can' => [],
    'unified' => false,
    'editing' => false,
    'mentions' => null,
    'transferredFrom' => null,
    'transfers' => null,
])

@php
    $isClientSide = $comment->side === App\Enums\Side::Client;
    $postedAt = $comment->created_at?->setTimezone($viewer->timezone);
    $editedAt = $comment->edited_at?->setTimezone($viewer->timezone);
    $canEdit = (bool) ($can['edit'] ?? false);
    $canDelete = (bool) ($can['delete'] ?? false);
    $canTransfer = (bool) ($can['transfer'] ?? false);
    $hasMenu = $canEdit || $canDelete || $canTransfer;
    $transfers ??= collect();
@endphp

<article
    id="comment-{{ $comment->id }}"
    @class([
        'scroll-mt-24 rounded-lg border border-zinc-200 bg-white p-4 transition-shadow dark:border-white/10 dark:bg-white/5',
        'border-s-4' => $unified,
        'border-s-blue-400 dark:border-s-blue-500' => $unified && $isClientSide,
        'border-s-amber-400 dark:border-s-amber-500' => $unified && ! $isClientSide,
    ])
    data-comment="{{ $comment->id }}"
    data-test="comment"
>
    <header class="flex items-start gap-2">
        <div class="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-1">
            <x-user-chip :user="$comment->author" :viewer="$viewer" size="xs" :card="true" />

            @if ($unified)
                <x-side-badge :side="$comment->side" />
            @endif

            <span class="flex items-center gap-1.5 text-xs text-zinc-500 dark:text-zinc-400">
                @if ($postedAt)
                    <flux:tooltip :content="$postedAt->format('M j, Y g:i A T')">
                        <time datetime="{{ $postedAt->toIso8601String() }}" tabindex="0">{{ $postedAt->diffForHumans() }}</time>
                    </flux:tooltip>
                @endif

                @if ($editedAt)
                    <span aria-hidden="true">·</span>

                    <flux:tooltip :content="__('Edited :time', ['time' => $editedAt->format('M j, Y g:i A T')])">
                        <span tabindex="0" data-test="comment-edited">{{ __('edited') }}</span>
                    </flux:tooltip>
                @endif

                @if ($comment->source === App\Enums\CommentSource::Email)
                    <flux:tooltip :content="__('Sent by email')">
                        <flux:icon.envelope variant="micro" class="text-zinc-400" :aria-label="__('Sent by email')" data-test="comment-via-email" />
                    </flux:tooltip>
                @endif
            </span>
        </div>

        @if ($hasMenu && ! $editing)
            <flux:dropdown position="bottom" align="end">
                <flux:button variant="ghost" size="xs" square icon="ellipsis-horizontal" :aria-label="__('Comment actions')" />

                <flux:menu>
                    @if ($canEdit)
                        <flux:menu.item icon="pencil-square" wire:click="edit({{ $comment->id }})">{{ __('Edit') }}</flux:menu.item>
                    @endif

                    @if ($canTransfer)
                        <flux:menu.item icon="arrows-right-left" wire:click="startTransfer({{ $comment->id }})" data-test="comment-transfer">
                            {{ $isClientSide ? __('Send to subs') : __('Send to client') }}
                        </flux:menu.item>
                    @endif

                    @if ($canDelete)
                        @if ($canEdit || $canTransfer)
                            <flux:menu.separator />
                        @endif

                        <flux:menu.item variant="danger" icon="trash" wire:click="confirmDelete({{ $comment->id }})">{{ __('Delete') }}</flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        @endif
    </header>

    <div class="mt-3">
        @if ($editing)
            <div class="space-y-3">
                <x-rich-editor wire:model="editBody" :aria-label="__('Edit comment')" :mentions="$mentions" class="**:data-[slot=content]:min-h-28!" wire:key="comment-editor-{{ $comment->id }}" />

                <flux:error name="editBody" />

                <div class="flex gap-2">
                    <flux:button size="sm" variant="primary" wire:click="saveEdit">{{ __('Save') }}</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="cancelEdit">{{ __('Cancel') }}</flux:button>
                </div>
            </div>
        @elseif (filled($comment->body_text))
            <x-rich-text :html="$comment->body" />
        @endif
    </div>

    @if ($comment->attachments->isNotEmpty())
        <div class="mt-3 grid gap-2 sm:grid-cols-2" data-test="comment-attachments">
            @foreach ($comment->attachments as $attachment)
                <x-attachments.file :attachment="$attachment" wire:key="comment-attachment-{{ $attachment->id }}" />
            @endforeach
        </div>
    @endif

    @if ($transferredFrom || $transfers->isNotEmpty())
        <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs" data-test="comment-transfer-links">
            @if ($transferredFrom)
                <button
                    type="button"
                    wire:click="showComment({{ $transferredFrom->id }})"
                    class="inline-flex items-center gap-1 text-zinc-500 hover:text-zinc-800 hover:underline dark:text-zinc-400 dark:hover:text-white"
                >
                    <flux:icon.arrow-uturn-left variant="micro" />
                    {{ $transferredFrom->side === App\Enums\Side::Client ? __('Transferred from a client comment') : __('Transferred from a subcontractor comment') }}
                </button>
            @endif

            @foreach ($transfers as $transfer)
                <button
                    type="button"
                    wire:click="showComment({{ $transfer->id }})"
                    wire:key="comment-transfer-link-{{ $transfer->id }}"
                    class="inline-flex items-center gap-1 text-zinc-500 hover:text-zinc-800 hover:underline dark:text-zinc-400 dark:hover:text-white"
                >
                    <flux:icon.arrow-uturn-right variant="micro" />
                    {{ $transfer->side === App\Enums\Side::Client ? __('Transferred to a client comment') : __('Transferred to a subcontractor comment') }}
                </button>
            @endforeach
        </div>
    @endif
</article>
