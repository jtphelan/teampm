<?php

use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

/*
 * The global search palette: a modal opened from the top bar's search button or with Cmd/Ctrl+K.
 *
 * It finds the projects the viewer may see by name (admins also by company name) and the tasks they may see by title,
 * by "#id", or by the description of their own side only: the client description for clients, the subcontractor
 * description for subcontractors, both for admins. Every query goes through the visibleTo scopes, so a hidden or
 * trashed task, another company's project and the other side's description never match, and a search for them looks
 * exactly like a search for something that doesn't exist.
 *
 * The query is the only state. The results are uncached computed properties and link to their pages with
 * wire:navigate; the arrow keys move through them and Enter opens the active one.
 */
new class extends Component
{
    /**
     * The most results of each kind.
     */
    public const int RESULT_LIMIT = 8;

    /**
     * The longest query that is searched; anything longer is cut.
     */
    public const int QUERY_LIMIT = 100;

    public string $query = '';

    /**
     * Visible projects whose name (or, for admins, company name) contains the query, active ones first.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        $search = $this->search();

        if ($search === '') {
            return new Collection;
        }

        $viewer = $this->viewer();

        return Project::query()
            ->visibleTo($viewer)
            ->with('company:id,name')
            ->where(fn (Builder $query) => $query
                ->whereContains('projects.name', $search)
                ->when($viewer->isAdmin(), fn (Builder $query) => $query
                    ->orWhereHas('company', fn (Builder $company) => $company->whereContains('name', $search))))
            ->orderByRaw('projects.archived_at is not null')
            ->orderBy('projects.name')
            ->orderBy('projects.id')
            ->limit(self::RESULT_LIMIT)
            ->get();
    }

    /**
     * Visible tasks whose title or own-side description contains the query, or whose id a "#id" query names: that
     * task first, then unfinished tasks, most recently updated first.
     *
     * Descriptions are sanitized HTML, so the query is also matched in its HTML-escaped form ("R&D" is stored as
     * "R&amp;D").
     *
     * @return Collection<int, Task>
     */
    #[Computed]
    public function tasks(): Collection
    {
        $search = $this->search();

        if ($search === '') {
            return new Collection;
        }

        $viewer = $this->viewer();
        $taskId = $this->taskIdFrom($search);
        $descriptionTerms = array_unique([$search, htmlspecialchars($search, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')]);

        return Task::query()
            ->visibleTo($viewer)
            ->with(['project:id,name', 'taskList:id,name'])
            ->where(function (Builder $query) use ($viewer, $search, $taskId, $descriptionTerms): void {
                $query->whereContains('tasks.title', $search);

                if ($taskId !== null) {
                    $query->orWhere('tasks.id', $taskId);
                }

                foreach ($viewer->visibleSides() as $side) {
                    foreach ($descriptionTerms as $term) {
                        $query->orWhereContains('tasks.'.$side->descriptionColumn(), $term);
                    }
                }
            })
            ->orderByRaw('case when tasks.id = ? then 0 else 1 end', [$taskId ?? 0])
            ->orderByRaw('case when tasks.status = ? then 1 else 0 end', [TaskStatus::Completed->value])
            ->orderByDesc('tasks.updated_at')
            ->orderByDesc('tasks.id')
            ->limit(self::RESULT_LIMIT)
            ->get();
    }

    /**
     * The trimmed query, cut to QUERY_LIMIT characters.
     */
    private function search(): string
    {
        return trim(mb_substr($this->query, 0, self::QUERY_LIMIT));
    }

    /**
     * The task id a "#123" query names.
     */
    private function taskIdFrom(string $search): ?int
    {
        return preg_match('/^#(\d{1,9})$/', $search, $matches) === 1 ? (int) $matches[1] : null;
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
    $search = trim($query);
    $projects = $this->projects;
    $tasks = $this->tasks;
@endphp

<div
    x-data="{
        active: 0,
        navigating: false,
        observer: null,
        offs: [],

        init() {
            this.observer = new MutationObserver(() => this.activate(0))
            this.observer.observe(this.list(), { childList: true, subtree: true })

            let onKeydown = (event) => this.handleShortcut(event)
            let onShow = (event) => event.detail?.name === 'search-palette' && requestAnimationFrame(() => this.input().select())
            let onNavigating = () => this.handleNavigating()

            {{-- Capture phase: focused Flux selects and pillboxes stop letter keys for their type-ahead. --}}
            window.addEventListener('keydown', onKeydown, true)
            document.addEventListener('modal-show', onShow)
            document.addEventListener('livewire:navigating', onNavigating)

            this.offs.push(() => window.removeEventListener('keydown', onKeydown, true))
            this.offs.push(() => document.removeEventListener('modal-show', onShow))
            this.offs.push(() => document.removeEventListener('livewire:navigating', onNavigating))
        },

        destroy() {
            this.observer?.disconnect()
            this.offs.forEach((off) => off())
        },

        dialog() {
            return this.$root.querySelector('dialog')
        },

        input() {
            return this.$root.querySelector('[data-search-input]')
        },

        list() {
            return this.$root.querySelector('[data-search-results]')
        },

        results() {
            return Array.from(this.list().querySelectorAll('[data-search-result]'))
        },

        activate(index) {
            let results = this.results()

            this.active = results.length ? (index + results.length) % results.length : 0

            results.forEach((result, i) => {
                result.toggleAttribute('data-active', i === this.active)
                result.setAttribute('aria-selected', i === this.active ? 'true' : 'false')
            })

            let current = results[this.active]

            current ? this.input().setAttribute('aria-activedescendant', current.id) : this.input().removeAttribute('aria-activedescendant')

            return current
        },

        move(step) {
            this.activate(this.active + step)?.scrollIntoView({ block: 'nearest' })
        },

        async choose(event) {
            if (event.isComposing) return

            let input = this.input()

            if (this.list().dataset.query !== input.value.trim()) {
                await this.$wire.$set('query', input.value)
                await this.$nextTick()
            }

            let result = this.results()[this.active]

            if (! result) return

            if (event.metaKey || event.ctrlKey) {
                window.open(result.href, '_blank')

                return
            }

            this.follow(result)
        },

        {{-- A plain click on a task result goes through follow(); modifier and middle clicks keep the browser's default. --}}
        click(event, result) {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return

            event.preventDefault()

            this.follow(result)
        },

        {{--
            A task in the project behind the palette opens in that page's flyout ($followLink asks resources/js/task-panel.js,
            which keeps the page's view and filters); any other result navigates.
        --}}
        follow(result) {
            let taskId = result.dataset.searchTask

            if (taskId === undefined) return Livewire.navigate(result.href)

            {{-- Called from inside the modal, where $root is Flux's dialog, so close it by name rather than via dialog(). --}}
            this.$flux.modal('search-palette').close()
            this.$followLink(result.href, Number(taskId))
        },

        handleShortcut(event) {
            if (typeof event.key !== 'string' || event.key.toLowerCase() !== 'k') return
            if (! (event.metaKey || event.ctrlKey) || event.altKey || event.shiftKey) return
            {{-- The rich text editor keeps Cmd/Ctrl+K for inserting a link. --}}
            if (event.defaultPrevented || event.target?.closest?.('[contenteditable=true], ui-editor')) return

            event.preventDefault()

            this.dialog()?.open ? this.input().select() : this.$flux.modal('search-palette').show()
        },

        handleNavigating() {
            this.navigating = true

            if (this.dialog()?.open) this.dialog().close()
        },

        reset() {
            if (this.navigating) return

            if (this.input().value !== '' || this.$wire.query !== '') this.$wire.$set('query', '')
        },
    }"
    data-test="search-palette"
>
    <flux:modal
        name="search-palette"
        variant="bare"
        class="my-[12vh] w-[calc(100%-2rem)] max-w-xl overflow-y-hidden"
        x-on:close="reset()"
    >
        <div class="flex max-h-[76vh] flex-col overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-lg dark:border-zinc-600 dark:bg-zinc-700">
            <div class="relative shrink-0">
                <div class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3.5 text-zinc-400">
                    <flux:icon.magnifying-glass variant="mini" />
                </div>

                <input
                    type="text"
                    wire:model.live.debounce.200ms="query"
                    autofocus
                    autocomplete="off"
                    spellcheck="false"
                    maxlength="{{ $this::QUERY_LIMIT }}"
                    role="combobox"
                    aria-expanded="true"
                    aria-autocomplete="list"
                    aria-controls="search-palette-results"
                    aria-label="{{ __('Search projects and tasks') }}"
                    placeholder="{{ __('Search projects and tasks…') }}"
                    class="h-12 w-full border-0 border-b border-zinc-200 bg-transparent ps-11 pe-20 text-base font-medium text-zinc-800 outline-hidden placeholder:text-zinc-400 sm:text-sm dark:border-zinc-600 dark:text-white"
                    x-on:keydown.down.prevent="move(1)"
                    x-on:keydown.up.prevent="move(-1)"
                    x-on:keydown.enter.prevent="choose($event)"
                    data-search-input
                    data-test="search-input"
                />

                <div class="absolute inset-y-0 end-0 flex items-center gap-1 pe-2">
                    <flux:icon.loading variant="micro" class="text-zinc-400" wire:loading wire:target="query" />

                    <flux:modal.close>
                        <flux:button variant="subtle" size="sm" square icon="x-mark" :aria-label="__('Close search')" />
                    </flux:modal.close>
                </div>
            </div>

            <div
                id="search-palette-results"
                role="listbox"
                aria-label="{{ __('Search results') }}"
                class="min-h-0 overflow-y-auto overscroll-y-contain p-1.5"
                data-query="{{ $search }}"
                data-search-results
            >
                @if ($search === '')
                    <p class="px-3 py-6 text-center text-sm text-zinc-500 dark:text-zinc-400">
                        {{ __('Find projects and tasks by name, or a task by its number, like #12.') }}
                    </p>
                @elseif ($projects->isEmpty() && $tasks->isEmpty())
                    <p class="px-3 py-6 text-center text-sm text-zinc-500 dark:text-zinc-400" data-test="search-no-results">
                        {{ __('Nothing matches “:query”.', ['query' => $search]) }}
                    </p>
                @else
                    @if ($projects->isNotEmpty())
                        <div role="group" aria-labelledby="search-palette-projects" data-test="search-projects">
                            <div id="search-palette-projects" class="px-2 pt-2 pb-1 text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('Projects') }}</div>

                            @foreach ($projects as $project)
                                <a
                                    href="{{ route('projects.show', $project) }}"
                                    wire:navigate
                                    wire:key="search-project-{{ $project->id }}"
                                    id="search-result-project-{{ $project->id }}"
                                    role="option"
                                    aria-selected="false"
                                    tabindex="-1"
                                    class="flex items-center gap-3 rounded-md px-2 py-2 text-sm data-active:bg-zinc-100 dark:data-active:bg-zinc-600"
                                    x-on:mousemove="active === results().indexOf($el) || activate(results().indexOf($el))"
                                    data-search-result
                                    data-search-project="{{ $project->id }}"
                                >
                                    <flux:icon.folder class="size-5 shrink-0 text-zinc-400" />

                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate font-medium text-zinc-800 dark:text-white">{{ $project->name }}</span>
                                        <span class="block truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $project->company->name }}</span>
                                    </span>

                                    @if ($project->isArchived())
                                        <flux:badge size="sm" color="zinc">{{ __('Archived') }}</flux:badge>
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    @endif

                    @if ($tasks->isNotEmpty())
                        <div role="group" aria-labelledby="search-palette-tasks" data-test="search-tasks">
                            <div id="search-palette-tasks" class="px-2 pt-2 pb-1 text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('Tasks') }}</div>

                            @foreach ($tasks as $task)
                                <a
                                    href="{{ route('projects.tasks.show', [$task->project, $task]) }}"
                                    wire:key="search-task-{{ $task->id }}"
                                    id="search-result-task-{{ $task->id }}"
                                    role="option"
                                    aria-selected="false"
                                    tabindex="-1"
                                    class="flex items-center gap-3 rounded-md px-2 py-2 text-sm data-active:bg-zinc-100 dark:data-active:bg-zinc-600"
                                    x-on:mousemove="active === results().indexOf($el) || activate(results().indexOf($el))"
                                    x-on:click="click($event, $el)"
                                    data-search-result
                                    data-search-task="{{ $task->id }}"
                                >
                                    @if ($task->status === TaskStatus::Completed)
                                        <flux:icon.check-circle variant="solid" class="size-5 shrink-0 text-green-600 dark:text-green-400" />
                                    @else
                                        <flux:icon.check-circle class="size-5 shrink-0 text-zinc-400" />
                                    @endif

                                    <span class="min-w-0 flex-1">
                                        <span class="flex min-w-0 items-baseline gap-2">
                                            <span class="truncate font-medium text-zinc-800 dark:text-white">{{ $task->title }}</span>
                                            <span class="shrink-0 text-xs text-zinc-400 tabular-nums">#{{ $task->id }}</span>
                                        </span>
                                        <span class="block truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $task->project->name }} › {{ $task->taskList->name }}</span>
                                    </span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                @endif
            </div>
        </div>
    </flux:modal>
</div>
