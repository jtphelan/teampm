{{--
    A flux:editor whose toolbar is limited to the formatting App\Actions\SanitizeHtml keeps: headings, bold, italic,
    underline, strike, lists, blockquotes, links and code. No alignment, colours or images, so nothing a user formats
    is silently stripped on save. The toolbar cannot be overridden; every other attribute (wire:model, label,
    placeholder, ...) is passed through.

    :mentions turns on @mentions (resources/js/mentions.js): a list of the people the viewer may mention, each
    ['id' => …, 'name' => …], already limited to people the viewer can see (App\Actions\Comments\MentionableUsers).
    Only ids and names are output. Null (the default) leaves mentions off.

    Usage: <x-rich-editor wire:model="body" :label="__('Description')" />
           <x-rich-editor wire:model="body" :mentions="$people" />
--}}
@props([
    'mentions' => null,
])

@if ($mentions === null)
    <flux:editor
        {{ $attributes->except('toolbar') }}
        toolbar="heading | bold italic underline strike | bullet ordered blockquote | link code"
    />
@else
    <div x-data="mentionPicker" data-mention-people="{{ json_encode(array_values($mentions)) }}" data-test="mention-picker">
        <flux:editor
            {{ $attributes->except('toolbar') }}
            toolbar="heading | bold italic underline strike | bullet ordered blockquote | link code"
        />

        <div
            x-ref="list"
            popover="manual"
            wire:ignore
            role="listbox"
            aria-label="{{ __('People to mention') }}"
            class="fixed m-0 max-h-64 w-64 overflow-y-auto rounded-lg border border-zinc-200 bg-white p-1 shadow-lg [inset:auto] dark:border-zinc-600 dark:bg-zinc-700"
            data-test="mention-list"
        >
            <template x-for="(person, index) in results" :key="person.id">
                <button
                    type="button"
                    role="option"
                    tabindex="-1"
                    x-on:mousedown.prevent="select(person)"
                    x-on:mouseenter="active = index"
                    x-bind:aria-selected="index === active"
                    x-bind:class="index === active ? 'bg-zinc-100 dark:bg-zinc-600' : ''"
                    class="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-start text-sm text-zinc-800 dark:text-white"
                >
                    <span class="text-zinc-400" aria-hidden="true">@</span>
                    <span class="truncate" x-text="person.name"></span>
                </button>
            </template>
        </div>
    </div>
@endif
