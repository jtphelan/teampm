/*
 * @mentions in the rich editor. <x-rich-editor :mentions="[...]"> wraps its flux:editor in
 * x-data="mentionPicker" and lists the people who may be mentioned, as [{ id, name }], in data-mention-people (read
 * afresh each time, so a Livewire re-render that changes the comment's side changes the list).
 *
 * Typing "@" and the start of a name shows the matching people under the caret. ↑/↓ move, Enter or Tab inserts,
 * Escape closes; a click inserts too. The person goes into the editor as "@Full Name" with TipTap's highlight mark
 * (the editor bundles it and App\Actions\SanitizeHtml keeps <mark>), followed by a space. The server finds mentions
 * by name (App\Actions\Comments\MentionableUsers), so nothing else needs to be sent. Inserting dispatches
 * mention-added { id } so the composer can add the person to its Notify picker.
 *
 * The list is a manual popover: it sits in the top layer above the task flyout's dialog, and task-panel.js leaves the
 * flyout open on Escape while a popover is open.
 *
 * The TipTap editor is kept in a plain variable, not in the component's data: Alpine would wrap it in a reactive proxy,
 * and ProseMirror rejects transactions made through one ("Applying a mismatched transaction").
 */

const QUERY_PATTERN = /(?:^|\s)@([^\s@]{0,40}(?: [^\s@]{0,40})?)$/u
const MAX_RESULTS = 8

document.addEventListener('alpine:init', () => {
    window.Alpine.data('mentionPicker', () => {
        let boundEditor = null

        return {
            results: [],
            active: 0,
            range: null,

            init() {
                this.$el.addEventListener('flux:editor:ready', () => this.bind())
                this.$el.addEventListener('keydown', (event) => this.handleKeydown(event), { capture: true })

                this.$nextTick(() => this.bind())
            },

            destroy() {
                this.close()
            },

            editor() {
                return this.$el.querySelector('ui-editor')?.editor ?? null
            },

            /*
             * Follow the editor's text and caret. Flux may build a new TipTap editor after a morph, so this re-binds.
             */
            bind() {
                let editor = this.editor()

                if (!editor || editor === boundEditor) return

                boundEditor = editor

                editor.on('update', () => this.check())
                editor.on('selectionUpdate', () => this.check())
                editor.on('blur', () => this.close())
            },

            people() {
                try {
                    let people = JSON.parse(this.$el.dataset.mentionPeople ?? '[]')

                    return Array.isArray(people) ? people : []
                } catch {
                    return []
                }
            },

            check() {
                let editor = boundEditor
                let selection = editor?.state.selection

                if (!editor || !editor.isEditable || !selection?.empty || !selection.$from.parent.isTextblock) return this.close()

                let $from = selection.$from
                let textBefore = $from.parent.textBetween(Math.max(0, $from.parentOffset - 90), $from.parentOffset, null, '￼')
                let match = textBefore.match(QUERY_PATTERN)

                if (!match) return this.close()

                let query = match[1]
                let results = this.matching(query)

                if (results.length === 0) return this.close()

                let changed = results.map((person) => person.id).join() !== this.results.map((person) => person.id).join()

                this.results = results
                this.range = { from: $from.pos - query.length - 1, to: $from.pos }

                if (changed) this.active = 0

                this.open(editor.view.coordsAtPos(this.range.from))
            },

            matching(query) {
                let needle = query.toLocaleLowerCase()

                return this.people()
                    .filter((person) => {
                        let name = String(person.name).toLocaleLowerCase()

                        return needle === '' || name.startsWith(needle) || name.split(/\s+/).some((word) => word.startsWith(needle))
                    })
                    .slice(0, MAX_RESULTS)
            },

            open(coords) {
                let list = this.$refs.list

                list.style.left = `${Math.max(8, Math.min(coords.left, window.innerWidth - list.offsetWidth - 8))}px`
                list.style.top = `${coords.bottom + 6}px`

                if (!this.isOpen()) {
                    try {
                        list.showPopover()
                    } catch {
                        // Already open.
                    }
                }
            },

            close() {
                this.results = []
                this.range = null

                if (this.isOpen()) {
                    try {
                        this.$refs.list.hidePopover()
                    } catch {
                        // Already closed.
                    }
                }
            },

            isOpen() {
                try {
                    return !!this.$refs.list?.matches(':popover-open')
                } catch {
                    return false
                }
            },

            handleKeydown(event) {
                if (!this.isOpen() || this.results.length === 0) return

                let handled = true

                if (event.key === 'ArrowDown') {
                    this.active = (this.active + 1) % this.results.length
                } else if (event.key === 'ArrowUp') {
                    this.active = (this.active - 1 + this.results.length) % this.results.length
                } else if (event.key === 'Enter' || event.key === 'Tab') {
                    this.select(this.results[this.active])
                } else if (event.key === 'Escape') {
                    this.close()
                } else {
                    handled = false
                }

                if (handled) {
                    event.preventDefault()
                    event.stopPropagation()
                }
            },

            select(person) {
                let editor = boundEditor

                if (!editor || !person || !this.range) return

                editor
                    .chain()
                    .focus()
                    .insertContentAt(this.range, [
                        { type: 'text', text: `@${person.name}`, marks: [{ type: 'highlight' }] },
                        { type: 'text', text: ' ' },
                    ])
                    .unsetMark('highlight')
                    .run()

                this.close()
                this.$dispatch('mention-added', { id: person.id })
            },
        }
    })
})
