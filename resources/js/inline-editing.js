/*
 * Inline editing in the project's task list. The list view of resources/views/pages/projects/⚡show.blade.php puts
 * x-data="inlineEditing" around its lists, the quick-actions toolbar (components/projects/row-toolbar.blade.php) and
 * the projects.inline-editor component (components/projects/⚡inline-editor.blade.php).
 *
 * Rows carry data attributes only; everything is delegated from the wrapper:
 * - [data-inline-edit="field"]: a cell (due date, assignees, priority, status) that opens the inline editor for that
 *   field of its row's task, anchored to the cell. Clicking it again closes the editor.
 * - [data-remove-tag="tagId"]: a tag's ×, which takes the tag off its row's task.
 * - [data-row-actions="field … shortcut …"]: the row's round "‹" button. Hovering it with a mouse, focusing it from
 *   the keyboard, or clicking or tapping it opens the toolbar over the right of the row, showing only that row's
 *   actions. Enter, Space or an arrow key on it moves into the toolbar, whose buttons the arrow keys move between.
 *   The toolbar collapses with its "›" button, on Escape, when the pointer leaves it (after a short delay), when
 *   focus or a click goes elsewhere, and when its row disappears. It stays open while an editor it opened is open.
 * - Toolbar field buttons ([data-toolbar-field]) open the editor anchored to the button. Toolbar shortcuts are task
 *   links (a[data-task-link] with a #comments, #files or #time hash), which resources/js/task-panel.js opens in the
 *   flyout.
 *
 * The editor is a single popover: opening it calls $wire.open(taskId, field) on the editor component, which renders
 * that one field's options for that one task. Picking a single value (a date, a priority, a status, an estimate)
 * closes it; tags and assignees stay open for more changes. Escape closes the editor only, and focus goes back to the
 * cell or button that opened it. Tab past either end of the editor closes it too.
 *
 * Both popovers are manual popovers (top layer) positioned with Alpine's x-anchor, so nothing in a row is clipped; the
 * toolbar is kept inside the viewport on narrow screens.
 */

let focusableSelector = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'

let collapseDelay = 300

document.addEventListener('alpine:init', () => {
    let Alpine = window.Alpine

    Alpine.data('inlineEditing', () => ({
        toolbarTrigger: null,
        toolbarTaskId: null,
        toolbarActions: [],
        toolbarHref: '',
        toolbarHovered: false,
        editorAnchor: null,
        editor: null,
        collapseTimer: null,
        usingKeyboard: false,
        suppressFocusOpen: false,
        offs: [],

        init() {
            let root = this.$el

            this.listen(root, 'click', (event) => this.handleClick(event))
            this.listen(root, 'pointerover', (event) => this.handlePointerOver(event))
            this.listen(root, 'pointerout', (event) => this.handlePointerOut(event))
            this.listen(root, 'focusin', (event) => this.handleFocusIn(event))
            this.listen(root, 'focusout', (event) => this.handleFocusOut(event))
            this.listen(document, 'keydown', (event) => this.handleKeydown(event))
            this.listen(document, 'pointerdown', (event) => this.handlePointerDown(event), { capture: true })

            let off = window.Livewire?.hook('morph.removed', ({ el }) => this.handleRemoved(el))

            if (typeof off === 'function') this.offs.push(off)
        },

        destroy() {
            clearTimeout(this.collapseTimer)
            this.offs.forEach((off) => off())
            this.offs = []
        },

        listen(target, name, handler, options = {}) {
            target.addEventListener(name, handler, options)

            this.offs.push(() => target.removeEventListener(name, handler, options))
        },

        /*
         * The editor component registers itself (x-init) so the list can open it.
         */
        registerEditor($wire, el) {
            this.editor = { $wire, panel: el.querySelector('[data-inline-editor-panel]') }
        },

        // Toolbar state for its buttons' bindings.

        toolbarHas(action) {
            return this.toolbarActions.includes(action)
        },

        toolbarHasFields() {
            return this.toolbarActions.some((action) => !!this.toolbar()?.querySelector(`[data-toolbar-field="${action}"]`))
        },

        shortcutHref(section) {
            return this.toolbarHref === '' ? '#' : `${this.toolbarHref}#${section}`
        },

        /*
         * The toolbar sits over the right of its row, ending at the "‹" button. On a narrow screen it is wider than the
         * space left of the button, so keep it inside the viewport.
         */
        toolbarStyle(anchor) {
            let width = this.toolbar()?.offsetWidth ?? 0
            let left = Math.max(8, Math.min(anchor.x, window.innerWidth - width - 8))

            return `left: ${left}px; top: ${anchor.y}px`
        },

        isEditingFromToolbar(field) {
            return this.editorAnchor !== null && this.editorAnchor.dataset?.toolbarField === field
        },

        // Events.

        handleClick(event) {
            let target = event.target instanceof Element ? event.target : null

            if (!target) return

            let removeTag = target.closest('[data-remove-tag]')

            if (removeTag) {
                event.preventDefault()

                return this.removeTag(removeTag)
            }

            let cell = target.closest('[data-inline-edit]')

            if (cell) {
                event.preventDefault()

                return this.toggleEditor(cell, this.taskIdOf(cell), cell.dataset.inlineEdit)
            }

            let trigger = target.closest('[data-row-actions]')

            // A click from the keyboard (Enter or Space) has no pointer position: move into the toolbar.
            if (trigger) return this.openToolbar(trigger, { focusFirst: event.detail === 0 })

            let toolbarField = target.closest('[data-toolbar-field]')

            if (toolbarField) return this.toggleEditor(toolbarField, this.toolbarTaskId, toolbarField.dataset.toolbarField)

            if (target.closest('[data-toolbar-collapse]')) return this.collapseToolbar({ focusTrigger: event.detail === 0 })

            // A title or a toolbar shortcut opens the flyout (resources/js/task-panel.js). Collapse once this click is
            // over: the shortcut's data-task-link is bound to the toolbar's task, and task-panel.js reads it after us.
            if (target.closest('a[data-task-link]')) {
                setTimeout(() => {
                    this.closeEditor()
                    this.collapseToolbar()
                })
            }
        },

        handlePointerOver(event) {
            if (event.pointerType !== 'mouse') return

            let target = event.target instanceof Element ? event.target : null
            let trigger = target?.closest('[data-row-actions]')

            if (trigger) return this.openToolbar(trigger)

            if (target && this.toolbar()?.contains(target)) {
                this.toolbarHovered = true
                clearTimeout(this.collapseTimer)
            }
        },

        handlePointerOut(event) {
            if (event.pointerType !== 'mouse' || !this.toolbarTrigger) return

            let toolbar = this.toolbar()
            let from = event.target instanceof Element ? event.target : null
            let to = event.relatedTarget instanceof Element ? event.relatedTarget : null
            let isOver = (el) => !!el && (this.toolbarTrigger?.contains(el) || toolbar?.contains(el))

            if (!isOver(from) || isOver(to)) return

            this.toolbarHovered = false
            this.scheduleCollapse()
        },

        handleFocusIn(event) {
            if (this.suppressFocusOpen) return

            let trigger = event.target instanceof Element ? event.target.closest('[data-row-actions]') : null

            if (trigger && trigger.matches(':focus-visible')) this.openToolbar(trigger)
        },

        handleFocusOut(event) {
            if (!this.usingKeyboard || !this.toolbarTrigger) return

            let to = event.relatedTarget instanceof Element ? event.relatedTarget : null

            if (to && (this.toolbarTrigger.contains(to) || this.toolbar()?.contains(to) || this.editor?.panel?.contains(to))) return

            // The focus moved on from the row's toolbar (and its editor) to something else on the page.
            if (to) {
                this.closeEditor()
                this.collapseToolbar()
            }
        },

        handlePointerDown(event) {
            this.usingKeyboard = false

            let target = event.target instanceof Element ? event.target : null

            if (!target) return

            let inPanel = !!this.editor?.panel?.contains(target)
            let inToolbar = !!this.toolbar()?.contains(target)

            // A press on the editor's own anchor is left to its click, which toggles the editor.
            if (this.isEditorOpen() && !inPanel && !this.editorAnchor?.contains(target)) this.closeEditor()

            if (this.toolbarTrigger && !inToolbar && !inPanel && !this.toolbarTrigger.contains(target)) this.collapseToolbar()
        },

        handleKeydown(event) {
            if (['Tab', 'Enter', ' ', 'Escape'].includes(event.key) || event.key.startsWith('Arrow')) this.usingKeyboard = true

            if (event.key === 'Escape') return this.handleEscape(event)

            let target = event.target instanceof Element ? event.target : null

            if (!target) return

            if (this.isEditorOpen() && this.editor.panel.contains(target)) return this.handleEditorKeydown(event, target)

            if (!this.toolbarTrigger) return

            // From the "‹" button, the arrow keys move into the toolbar (as do Enter and Space); Tab moves on.
            if (target === this.toolbarTrigger && (event.key === 'ArrowLeft' || event.key === 'ArrowDown')) {
                event.preventDefault()

                return this.toolbarItems()[0]?.focus()
            }

            if (this.toolbar()?.contains(target)) this.handleToolbarKeydown(event, target)
        },

        handleEscape(event) {
            if (this.isEditorOpen()) {
                event.preventDefault()

                return this.closeEditor({ restoreFocus: true })
            }

            if (!this.toolbarTrigger) return

            let hadFocus = this.toolbar()?.contains(document.activeElement) || document.activeElement === this.toolbarTrigger

            event.preventDefault()
            this.collapseToolbar({ focusTrigger: hadFocus })
        },

        handleToolbarKeydown(event, target) {
            let items = this.toolbarItems()
            let index = items.indexOf(target.closest('[data-toolbar-item]'))

            if (index === -1) return

            let focusItem = (to) => {
                event.preventDefault()
                items[(to + items.length) % items.length]?.focus()
            }

            if (event.key === 'ArrowRight') return focusItem(index + 1)
            if (event.key === 'ArrowLeft') return focusItem(index - 1)
            if (event.key === 'Home') return focusItem(0)
            if (event.key === 'End') return focusItem(items.length - 1)

            if (event.key !== 'Tab') return

            // The toolbar sits outside the row in the DOM: Tab out of either end goes back to the row's place on the page.
            if (event.shiftKey && index === 0) {
                event.preventDefault()

                return this.collapseToolbar({ focusTrigger: true })
            }

            if (!event.shiftKey && index === items.length - 1) {
                event.preventDefault()

                let trigger = this.toolbarTrigger

                this.collapseToolbar()
                this.focusAfter(trigger)
            }
        },

        handleEditorKeydown(event, target) {
            let panel = this.editor.panel

            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                let options = [...panel.querySelectorAll('[data-inline-options] button')].filter((el) => el.getClientRects().length > 0)

                if (options.length === 0) return

                let isSearch = target.matches('input[type="text"], input:not([type])')

                if (isSearch && event.key === 'ArrowUp') return

                event.preventDefault()

                let index = options.indexOf(target.closest('button'))
                let next = isSearch ? 0 : index + (event.key === 'ArrowDown' ? 1 : -1)

                return options[Math.max(0, Math.min(options.length - 1, next))]?.focus()
            }

            if (event.key !== 'Tab') return

            let focusables = this.focusablesIn(panel)
            let first = focusables[0]
            let last = focusables[focusables.length - 1]

            if ((event.shiftKey && target === first) || (!event.shiftKey && target === last)) {
                event.preventDefault()
                this.closeEditor({ restoreFocus: true })
            }
        },

        handleRemoved(el) {
            if (!(el instanceof Element)) return

            if (this.editorAnchor && el.contains(this.editorAnchor)) this.closeEditor()
            if (this.toolbarTrigger && el.contains(this.toolbarTrigger)) this.collapseToolbar()
        },

        // The toolbar.

        openToolbar(trigger, { focusFirst = false } = {}) {
            let toolbar = this.toolbar()

            if (!toolbar) return

            clearTimeout(this.collapseTimer)

            if (this.toolbarTrigger !== trigger) {
                // Finish the open edit before moving to another row.
                if (this.isEditorOpen()) return

                let row = trigger.closest('[data-task-row]')

                this.toolbarTrigger = trigger
                this.toolbarTaskId = this.taskIdOf(trigger)
                this.toolbarActions = (trigger.dataset.rowActions ?? '').split(' ').filter((action) => action !== '')
                this.toolbarHref = row?.querySelector('a[data-task-link]')?.getAttribute('href') ?? ''
            }

            if (!toolbar.matches(':popover-open')) toolbar.showPopover()

            if (focusFirst) this.$nextTick(() => this.toolbarItems()[0]?.focus())
        },

        scheduleCollapse() {
            clearTimeout(this.collapseTimer)

            this.collapseTimer = setTimeout(() => {
                if (this.isEditorOpen() || this.toolbarHovered) return
                if (this.usingKeyboard && this.toolbar()?.contains(document.activeElement)) return

                this.collapseToolbar()
            }, collapseDelay)
        },

        collapseToolbar({ focusTrigger = false } = {}) {
            clearTimeout(this.collapseTimer)

            let toolbar = this.toolbar()
            let trigger = this.toolbarTrigger

            if (this.isEditorOpen() && toolbar?.contains(this.editorAnchor)) this.closeEditor()

            if (toolbar?.matches(':popover-open')) toolbar.hidePopover()

            this.toolbarTrigger = null
            this.toolbarTaskId = null
            this.toolbarActions = []
            this.toolbarHovered = false

            if (focusTrigger && trigger?.isConnected) {
                this.suppressFocusOpen = true
                trigger.focus({ preventScroll: true })
                this.suppressFocusOpen = false
            }
        },

        toolbar() {
            return this.$refs.toolbar ?? null
        },

        toolbarItems() {
            return [...(this.toolbar()?.querySelectorAll('[data-toolbar-item]') ?? [])].filter((el) => el.getClientRects().length > 0)
        },

        // The editor.

        toggleEditor(anchor, taskId, field) {
            if (this.editorAnchor === anchor && this.isEditorOpen()) return this.closeEditor({ restoreFocus: true })

            this.openEditor(anchor, taskId, field)
        },

        openEditor(anchor, taskId, field) {
            let panel = this.editor?.panel

            if (!panel || !taskId || !field) return

            this.editorAnchor = anchor

            if (!panel.matches(':popover-open')) panel.showPopover()

            Promise.resolve(this.editor.$wire.open(taskId, field))
                .then(() => this.$nextTick(() => this.focusEditor(anchor)))
                .catch(() => this.closeEditor())
        },

        /*
         * Close the editor after picking a value.
         */
        done() {
            this.closeEditor({ restoreFocus: true })
        },

        closeEditor({ restoreFocus = false } = {}) {
            let panel = this.editor?.panel
            let anchor = this.editorAnchor

            if (panel?.matches(':popover-open')) panel.hidePopover()

            this.editorAnchor = null

            if (restoreFocus && anchor?.isConnected) anchor.focus({ preventScroll: true })

            // An editor opened from the toolbar kept it open; let it go once the pointer has left it.
            if (this.toolbarTrigger && !this.toolbarHovered) this.scheduleCollapse()
        },

        isEditorOpen() {
            return !!this.editor?.panel?.matches(':popover-open')
        },

        focusEditor(anchor) {
            let panel = this.editor?.panel

            // Another cell may have taken the editor over while this one was loading.
            if (!panel?.matches(':popover-open') || this.editorAnchor !== anchor) return

            let target = panel.querySelector('[data-autofocus]')
                ?? panel.querySelector('[data-inline-options] [aria-pressed="true"]')
                ?? panel.querySelector('ui-calendar td[data-selected] button')
                ?? this.focusablesIn(panel)[0]

            target?.focus({ preventScroll: true })
        },

        removeTag(button) {
            let taskId = this.taskIdOf(button)
            let tagId = Number(button.dataset.removeTag)

            if (!taskId || !tagId) return

            button.closest('[data-flux-badge]')?.classList.add('opacity-50')

            this.editor?.$wire.removeTag(taskId, tagId)
        },

        // Helpers.

        taskIdOf(el) {
            let id = Number(el.closest('[data-task-row]')?.dataset.taskRow)

            return Number.isInteger(id) && id > 0 ? id : null
        },

        focusablesIn(container) {
            return [...container.querySelectorAll(focusableSelector)].filter((el) => el.tabIndex >= 0 && el.getClientRects().length > 0)
        },

        /*
         * Focus whatever follows `el` in the page's tab order, skipping the toolbar and the editor.
         */
        focusAfter(el) {
            if (!el?.isConnected) return

            let skipped = (candidate) => this.toolbar()?.contains(candidate) || this.editor?.panel?.contains(candidate)
            let focusables = this.focusablesIn(document).filter((candidate) => !skipped(candidate))
            let next = focusables[focusables.indexOf(el) + 1] ?? el

            this.suppressFocusOpen = true
            next.focus()
            this.suppressFocusOpen = false
        },
    }))

    /*
     * Client-side search over an editor's options ([data-option-label], lower-cased), for tags and assignees.
     */
    Alpine.data('inlineOptionSearch', () => ({
        search: '',

        term() {
            return this.search.trim().toLowerCase()
        },

        matches(el) {
            return this.term() === '' || (el.dataset.optionLabel ?? '').includes(this.term())
        },

        get hasMatches() {
            return this.term() === '' || this.options().some((el) => this.matches(el))
        },

        options() {
            return [...this.$root.querySelectorAll('[data-option-label]')]
        },

        pickFirst() {
            this.options().find((el) => this.matches(el))?.click()
        },
    }))
})
