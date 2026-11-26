/*
 * Task flyout history (stream C fills this in).
 *
 * Its future job, per the architecture rules in CLAUDE.md:
 * - Delegated click handler for `[data-task-link]`: skip modifier-key and middle clicks, `pushState` the task URL,
 *   open the `task-panel` flux:modal and call `$wire.open(id)` on the tasks.panel component.
 * - On close: go back in history when the panel pushed the entry, otherwise `replaceState` to the project URL plus
 *   the current query string.
 * - On `popstate`: re-read the path and open, switch or close the panel to match.
 * - On `livewire:navigating`: close the dialog so it never survives a wire:navigate page change.
 *
 * Until then a task link is a plain link, and a task URL renders the project page with the flyout already open.
 */

export {}
