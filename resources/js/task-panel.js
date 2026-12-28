/*
 * Task flyout history. The tasks.panel component (resources/views/components/tasks/⚡panel.blade.php) puts
 * x-data="taskPanel({ projectPath })" on its root and leaves the `task-panel` dialog to this script.
 *
 * - Task links are plain links: <a href="/projects/{project}/tasks/{task}" data-task-link="{task}">. A delegated
 *   click handler opens links to this project's tasks in the flyout: it skips modifier-key and middle clicks, pushes
 *   the task URL onto the history, opens the dialog and calls $wire.open(id). A link without a query string of its
 *   own takes the page's (?view=board and the filters), so reloading the task URL shows the same page behind it.
 * - Closing goes back past the entries the panel pushed, or, when the task URL was opened directly, replaces it with
 *   the project URL plus the current query string. Then $wire.close().
 * - Back/forward (popstate) re-reads the path: a task URL of this project opens that task, any other URL of this
 *   project closes the flyout.
 * - livewire:navigating closes the dialog synchronously, so a wire:navigate page change never caches it open.
 * - When the page loads (or is restored from Livewire's back-button cache) on a task URL, the dialog opens.
 * - Escape while a dropdown, popover or command menu inside the flyout is open closes only that popover. Flux's
 *   popovers are manual popovers that close themselves on Escape without cancelling the keydown, so the dialog would
 *   otherwise take the same keypress as a close request and close the whole flyout. A second Escape closes it.
 *
 * Entries the panel pushes carry { taskPanel: { taskId, depth } } and deliberately no `alpine` key, so Livewire's
 * navigate popstate handler leaves them alone. `depth` counts the panel entries stacked above the page's own entry.
 *
 * A task link may carry a #feed (the comments), #comments (the comment composer), #files or #time hash; the flyout then
 * scrolls to that section once it shows the task (the comment counts and the quick-actions toolbar link to them).
 *
 * $followLink(href, taskId) lets elements that can't be anchors (flux:command items) and the search palette's task
 * results behave like these links: a task of this project opens in the flyout, anything else navigates.
 */

let openTaskLinkEvent = 'task-panel:open-link'

document.addEventListener('alpine:init', () => {
    let Alpine = window.Alpine

    Alpine.magic('followLink', (el) => (href, taskId = null) => {
        try {
            el.closest('[popover]')?.hidePopover()
        } catch {
            // The popover was already closed.
        }

        if (taskId !== null) {
            let event = new CustomEvent(openTaskLinkEvent, { cancelable: true, detail: { href, taskId } })

            if (!document.dispatchEvent(event)) return
        }

        window.Livewire.navigate(href)
    })

    Alpine.data('taskPanel', ({ projectPath }) => ({
        projectPath,
        root: null,
        offs: [],
        leaving: false,
        closingFromHistory: false,
        returningToPage: false,
        pendingCloses: 0,

        init() {
            this.root = this.$el

            this.listen(document, 'click', (event) => this.handleClick(event))
            this.listen(document, openTaskLinkEvent, (event) => this.handleOpenLinkRequest(event))
            this.listen(window, 'popstate', () => this.handlePopState())
            this.listen(document, 'livewire:navigating', () => this.handleNavigating())
            this.listen(window, 'task-deleted', (event) => this.handleTaskDeleted(event))
            this.listen(document, 'keydown', (event) => this.handleEscape(event), { capture: true })

            let dialog = this.dialog()

            if (dialog) this.listen(dialog, 'close', () => this.handleDialogClose())

            let taskId = this.taskIdFromPath(window.location.pathname)

            if (taskId !== null) this.$nextTick(() => this.load(taskId))
        },

        destroy() {
            this.offs.forEach((off) => off())
            this.offs = []
        },

        listen(target, name, handler, options = {}) {
            target.addEventListener(name, handler, options)

            this.offs.push(() => target.removeEventListener(name, handler, options))
        },

        handleClick(event) {
            if (event.defaultPrevented || event.button !== 0) return
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return

            let link = event.target instanceof Element ? event.target.closest('a[data-task-link]') : null

            if (!link || link.hasAttribute('download')) return
            if (link.target && link.target !== '_self') return

            let taskId = this.taskIdFromHref(link.href)

            if (taskId === null) return

            event.preventDefault()

            this.openTask(taskId, link.href)
        },

        handleEscape(event) {
            if (event.key !== 'Escape' || event.defaultPrevented) return
            if (!this.isOpen() || !this.hasOpenPopover()) return

            // Cancelling the keydown stops the dialog's close request; the popover still closes itself.
            event.preventDefault()
        },

        handleOpenLinkRequest(event) {
            let taskId = this.taskIdFromHref(event.detail.href)

            if (taskId === null) return

            event.preventDefault()

            this.openTask(taskId, event.detail.href)
        },

        handlePopState() {
            if (this.leaving) return

            let taskId = this.taskIdFromPath(window.location.pathname)

            if (this.returningToPage) {
                this.returningToPage = false

                // The page's own entry was a task URL that was opened directly: it now shows the project.
                if (taskId !== null) this.replaceWithProjectUrl()

                return
            }

            if (taskId !== null) return this.load(taskId)

            if (!this.isProjectPath(window.location.pathname)) return

            if (this.isOpen()) {
                this.closingFromHistory = true
                this.hide()
            }
        },

        handleNavigating() {
            this.leaving = true
            this.hide()
        },

        handleTaskDeleted(event) {
            if (event.detail?.taskId === this.$wire.taskId) this.hide()
        },

        handleDialogClose() {
            if (this.leaving) return

            this.pendingCloses++
            Promise.resolve(this.$wire.close()).finally(() => this.pendingCloses--)

            if (this.closingFromHistory) {
                this.closingFromHistory = false

                return
            }

            this.leaveTaskUrl()
        },

        openTask(taskId, href) {
            let url = new URL(href, window.location.href)

            if (url.search === '') url.search = window.location.search

            if (url.pathname !== window.location.pathname) {
                let depth = (window.history.state?.taskPanel?.depth ?? 0) + 1

                window.history.pushState({ taskPanel: { taskId, depth } }, '', url.pathname + url.search + url.hash)
            }

            this.load(taskId)
        },

        load(taskId) {
            let isShowingTask = this.$wire.taskId === taskId && this.pendingCloses === 0

            this.show()

            if (isShowingTask) return this.scrollToSection()

            Promise.resolve(this.$wire.open(taskId)).then(() => this.scrollToSection())
        },

        /*
         * A task URL with a #feed, #comments, #files or #time hash scrolls the flyout to that section
         * ([data-flyout-section]) once the task is shown. The feed can be taller than the flyout, so it lines up with
         * the top; the others are centered.
         */
        scrollToSection() {
            let section = window.location.hash.slice(1)

            if (!/^[a-z]+$/.test(section)) return

            this.$nextTick(() => {
                this.dialog()?.querySelector(`[data-flyout-section="${section}"]`)?.scrollIntoView({ behavior: 'smooth', block: section === 'feed' ? 'start' : 'center' })
            })
        },

        leaveTaskUrl() {
            if (this.taskIdFromPath(window.location.pathname) === null) return

            let depth = window.history.state?.taskPanel?.depth ?? 0

            if (depth > 0 && depth < window.history.length) {
                this.returningToPage = true
                window.history.go(-depth)

                return
            }

            this.replaceWithProjectUrl()
        },

        replaceWithProjectUrl() {
            let { taskPanel, ...state } = window.history.state ?? {}

            window.history.replaceState(Object.keys(state).length ? state : null, '', this.projectPath + window.location.search)
        },

        dialog() {
            return this.root?.querySelector('dialog[data-modal="task-panel"]') ?? null
        },

        isOpen() {
            return !!this.dialog()?.open
        },

        hasOpenPopover() {
            try {
                return !!this.dialog()?.querySelector(':popover-open:not([data-flux-tooltip-content])')
            } catch {
                // This browser doesn't support :popover-open.
                return false
            }
        },

        show() {
            let dialog = this.dialog()

            if (dialog && !dialog.open) dialog.showModal()
        },

        hide() {
            let dialog = this.dialog()

            if (dialog?.open) dialog.close()
        },

        isProjectPath(pathname) {
            return pathname === this.projectPath || pathname.startsWith(this.projectPath + '/')
        },

        taskIdFromHref(href) {
            let url = new URL(href, window.location.href)

            return url.origin === window.location.origin ? this.taskIdFromPath(url.pathname) : null
        },

        taskIdFromPath(pathname) {
            let match = pathname.replace(/\/+$/, '').match(/^(.*)\/tasks\/(\d+)$/)

            return match && match[1] === this.projectPath ? Number(match[2]) : null
        },
    }))
})
