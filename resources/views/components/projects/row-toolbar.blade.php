{{--
    The quick-actions toolbar of the project's task list. There is one for the whole list: resources/js/inline-editing.js
    opens it over a row when the row's round "‹" button is hovered, focused or tapped, and shows only the buttons that
    row allows (its `data-row-actions`). `$actions` is every action any row on the page allows, so a button that no row
    allows (such as Log time for clients) is never rendered.

    Field buttons open the inline editor anchored to the button. Shortcuts are task links (`data-task-link`, with a
    #comments, #files or #time hash) that resources/js/task-panel.js opens in the flyout, scrolled to that section.

    Usage: <x-projects.row-toolbar :actions="['due_on', 'status', 'comment']" />
--}}
@props([
    'actions' => [],
])

@php
    $icons = [
        'due_on' => 'calendar',
        'estimated_minutes' => 'hourglass',
        'assignees' => 'user-plus',
        'priority' => 'flag',
        'status' => 'check-circle',
        'tags' => 'tag',
        'comment' => 'chat-bubble-left',
        'files' => 'paper-clip',
        'time' => 'clock',
    ];
    $sections = ['comment' => 'comments', 'files' => 'files', 'time' => 'time'];
    $fields = array_values(array_intersect(App\Actions\Tasks\TaskRowActions::FIELDS, $actions));
    $shortcuts = array_values(array_intersect(App\Actions\Tasks\TaskRowActions::SHORTCUTS, $actions));
@endphp

@if ($fields !== [] || $shortcuts !== [])
    <div
        x-ref="toolbar"
        popover="manual"
        x-anchor.fixed.no-style.left.offset.-28="toolbarTrigger"
        x-bind:style="toolbarStyle($anchor)"
        class="inset-auto m-0 max-w-[calc(100vw-1rem)] overflow-visible border-0 bg-transparent p-0"
        data-test="row-toolbar"
    >
        <div
            role="toolbar"
            aria-label="{{ __('Quick actions') }}"
            class="flex items-center gap-0.5 rounded-full border border-zinc-200 bg-white p-0.5 shadow-lg dark:border-zinc-600 dark:bg-zinc-800"
        >
            @foreach ($fields as $field)
                <flux:tooltip :content="App\Actions\Tasks\TaskRowActions::label($field)" x-show="toolbarHas('{{ $field }}')" wire:key="row-toolbar-{{ $field }}">
                    <flux:button
                        size="sm"
                        variant="ghost"
                        square
                        :icon="$icons[$field]"
                        class="rounded-full!"
                        :aria-label="App\Actions\Tasks\TaskRowActions::label($field)"
                        aria-haspopup="dialog"
                        x-bind:aria-expanded="isEditingFromToolbar('{{ $field }}')"
                        data-toolbar-item
                        data-toolbar-field="{{ $field }}"
                    />
                </flux:tooltip>
            @endforeach

            @if ($fields !== [] && $shortcuts !== [])
                <div class="mx-0.5 h-5 w-px bg-zinc-200 dark:bg-zinc-600" x-show="toolbarHasFields()" aria-hidden="true"></div>
            @endif

            @foreach ($shortcuts as $shortcut)
                <flux:tooltip :content="App\Actions\Tasks\TaskRowActions::label($shortcut)" x-show="toolbarHas('{{ $shortcut }}')" wire:key="row-toolbar-{{ $shortcut }}">
                    <flux:button
                        size="sm"
                        variant="ghost"
                        square
                        :icon="$icons[$shortcut]"
                        class="rounded-full!"
                        href="#"
                        x-bind:href="shortcutHref('{{ $sections[$shortcut] }}')"
                        x-bind:data-task-link="toolbarTaskId"
                        :aria-label="App\Actions\Tasks\TaskRowActions::label($shortcut)"
                        data-toolbar-item
                    />
                </flux:tooltip>
            @endforeach

            <div class="mx-0.5 h-5 w-px bg-zinc-200 dark:bg-zinc-600" aria-hidden="true"></div>

            <flux:tooltip :content="__('Close')">
                <flux:button
                    size="sm"
                    variant="ghost"
                    square
                    icon="chevron-right"
                    class="rounded-full!"
                    :aria-label="__('Close quick actions')"
                    data-toolbar-item
                    data-toolbar-collapse
                />
            </flux:tooltip>
        </div>
    </div>
@endif
