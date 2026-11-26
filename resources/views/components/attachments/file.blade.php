{{--
    One stored file as a download link: an icon for its type, its name and its size, plus optional details and
    actions. The link always goes through the attachments.show route, which authorizes the download; storage URLs
    are never rendered. Only render files the viewer may see (Attachment::visibleTo).

    Usage:
        <x-attachments.file :attachment="$attachment">
            <x-slot:details>· uploaded by …</x-slot:details>
            …actions…
        </x-attachments.file>
--}}
@props([
    'attachment',
    'details' => null,
])

@php
    $mimeType = $attachment->mime_type;

    $icon = match (true) {
        str_starts_with($mimeType, 'image/') => 'photo',
        str_starts_with($mimeType, 'video/') => 'film',
        str_starts_with($mimeType, 'audio/') => 'musical-note',
        $mimeType === 'application/pdf' => 'document-text',
        in_array($mimeType, [
            'application/zip',
            'application/x-zip-compressed',
            'application/gzip',
            'application/x-gzip',
            'application/x-tar',
            'application/x-7z-compressed',
            'application/vnd.rar',
            'application/x-rar-compressed',
        ], true) => 'archive-box',
        in_array($mimeType, [
            'text/csv',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ], true) => 'table-cells',
        str_starts_with($mimeType, 'text/') => 'document-text',
        default => 'document',
    };
@endphp

<div
    {{ $attributes->class('flex min-w-0 items-center gap-3 rounded-lg border border-zinc-200 bg-white px-3 py-2 dark:border-white/10 dark:bg-white/5') }}
    data-attachment="{{ $attachment->id }}"
>
    <flux:icon name="{{ $icon }}" variant="mini" class="shrink-0 text-zinc-400 dark:text-zinc-500" />

    <div class="min-w-0 flex-1">
        <a
            href="{{ route('attachments.show', $attachment) }}"
            class="block truncate text-sm font-medium text-zinc-800 hover:underline dark:text-white"
            title="{{ $attachment->original_name }}"
            data-test="attachment-link"
        >{{ $attachment->original_name }}</a>

        <div class="flex min-w-0 flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-zinc-500 dark:text-zinc-400">
            <span class="tabular-nums">{{ Illuminate\Support\Number::fileSize($attachment->size, maxPrecision: 1) }}</span>

            {{ $details }}
        </div>
    </div>

    @if ($slot->isNotEmpty())
        <div class="flex shrink-0 items-center gap-1">{{ $slot }}</div>
    @endif
</div>
