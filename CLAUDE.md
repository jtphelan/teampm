@AGENTS.md

# TeamPM

A Teamwork-inspired project manager for an agency. It's built with Laravel 13, Livewire 4 (single-file ⚡ components), Flux UI Pro 2 and Fortify.

The main feature: **every task has two sides.** The Client side and the Subcontractor side each have their own description, comment feed and files.
- Admins see both sides, plus a unified feed.
- Clients and subcontractors only ever see their own side.

The full build plan lives in the approved plan. The rules below are the parts every change must follow.

## Glossary

- **User type** (`App\Enums\UserType`): `Admin`, `Client`, `Subcontractor`. It's global, not per project.
  - Admins see every project.
  - Clients and subcontractors see only projects they're members of (`project_user`).
- **Side** (`App\Enums\Side`): `Client` (code `c`) or `Subcontractor` (code `s`).
  - Admins have both sides, clients have `Client`, subcontractors have `Subcontractor`.
  - Comments have one side. Attachments have an `audience`: Client, Subcontractor, Both or Admins only.
- **Company**: a client company. Client users belong to one, and every project belongs to one.
- **Hidden flags**: `hidden_from_clients` and `hidden_from_subcontractors`, on tasks and on task lists.
- **Comment transfer**: an admin-only action that copies a comment, without its @mentions, into the other side's composer for editing before posting. It sets `comments.transferred_from_id`.
- **Public submission**: a task sent through a project's public form (`/submit/{slug}`) or API (`POST /api/v1/submissions`, project key) by someone not signed in. Allowed senders are the project's client members and addresses on its approved domains. An unverified address confirms by email first (`task_submissions`), which creates a passwordless, verified client account that joins the project. The task is created through `CreateTask` as that client. The pages and API are never indexed or linked publicly.

## Visibility and permission matrix (non-negotiable)

| | Admin | Client | Subcontractor |
|---|---|---|---|
| Projects | all | member of | member of |
| Tasks and lists | all | all in project, unless `hidden_from_clients` | all in project, unless `hidden_from_subcontractors` |
| Client description, comments, files | yes | yes | **never** |
| Sub description, comments, files | yes | **never** | yes |
| Admins only files (task files) | yes | **never** | **never** |
| Unified comment feed | yes | no | no |
| Status, priority, due date, tags, estimate | yes | yes | yes |
| Logged time | all | **never** | own entries and own totals only |
| Assignees shown | all | admins and clients | admins and subs |
| Client people's names | yes | yes | masked as "Client" (company and project names are visible) |
| Create tasks | yes | yes (starts hidden from subs) | yes (starts hidden from clients) |
| Set when creating a task (`CreateTask::creatableFields()`) | every field, both descriptions, hide flags | title, client description, priority, due date, assignees (admins and clients), existing tags | title, sub description, status (NotStarted, InProgress, QA), assignees (admins and subs), existing tags |
| Edit task fields (`TaskPolicy::updateField()`) | all | priority, due date, assignees (admins and clients), existing tags on any visible task; title and client description on own tasks | status (NotStarted, InProgress, QA), assignees (admins and subs), existing tags on any visible task; title and sub description on own tasks |
| Mark Completed, estimate, hide flags, delete | yes | no | no |
| Comment | both sides | client side | sub side |
| Edit or delete own comments | yes | yes | yes |
| Transfer a comment to the other side | yes | no | no |
| Track and log time | yes | no | yes |
| Time reports | all | no | no (own entries on /time, with a CSV export of them) |
| Manage companies, people, tags, invitations | yes | no | no |
| Public request settings (form, domains, API key) | yes | no | no |

Anything a user can't view returns **404, not 403** (`Response::denyAsNotFound()`).

## Architecture rules

**Enforce visibility in one place.** Never re-implement visibility in a component or view.
- `User`: `isAdmin()`, `isActive()`, `visibleSides()`, `canSee(User $other)`.
- `visibleTo(User)` scopes on `Project`, `TaskList`, `Task`, `Comment` and `Attachment`.
- Policies in `app/Policies`. There is no admin `Gate::before`; every ability is explicit.
- `TaskPolicy::updateField()` is the only allowlist of which task fields each user type may change; `assign` and `manageTags` delegate to it.
- `SyncTaskAssignees` only replaces the assignees the actor can see: the other side's assignees stay, and any id the actor can't see is rejected with the same generic error.
- `Tag::usableBy()` is the only place that decides which existing tags a user may pick (non-admins: tags on tasks they can see, or on no task at all).
- `CreateTask::creatableFields()`, `creatableStatuses()` and `assignableUsers()` are the only allowlist of what each user type may set on a new task; the New task modal (`projects.new-task`) renders from them.

**Business logic lives in `app/Actions`.** SFCs stay thin, because Larastan doesn't analyse `resources/views`.
- `CreateTask`, `UpdateTask`, `MoveTask`
- `SubmitTask`, `ConfirmSubmission`, `FulfilSubmission`, `ResolveSubmitter` (public submissions)
- `PostComment` (it handles transfers too), `StoreAttachment`, `CopyAttachment`
- `StartTimer`, `StopTimer`, `LogTime`
- `NotifiableUsers`
- The UI, email and webhook code all call the same actions.

**Livewire leak rules:**
- Public properties hold only models, `#[Locked]` IDs, and form fields the viewer may edit. Every public property is serialized into the page's HTML snapshot.
- Viewer-dependent data goes in an uncached `#[Computed]`. Never use `#[Computed(cache: true)]`, `@js($model)` or `@json($model)` for it.
- Every action re-queries through `visibleTo` and its parent relation, re-checks `trashed()`, then authorizes. Hydrated models skip global scopes.
- Counts, "last activity" and creator names must be scoped to the viewer's side. Render people with `<x-user-chip :user :viewer>`, which masks people the viewer can't see.

**Task flyout:**
- `pages::projects.show` serves three routes: `projects/{project}`, `projects/{project}/lists/{taskList}` and `projects/{project}/tasks/{task}`.
- `mount()` authorizes the task. Don't put `can:` middleware on the task route.
- `tasks.panel` (a `flux:modal flyout`) contains `tasks.detail`, keyed by task id. `tasks.detail` contains `comments.thread`, `attachments.task-files` and `time.task-timer`.
- `resources/js/task-panel.js` intercepts `[data-task-link]` clicks and manages `pushState` and `popstate`.

**Breadcrumbs:**
- The `navigation.breadcrumbs` component goes in `<x-slot:breadcrumbs>` and renders in the layout's top bar.
- Each segment is a link plus a `chevrons-up-down` dropdown listing its siblings.
- Sibling lists always go through `visibleTo`.

**Email:**
- One recipient per message.
- Reply-To is the recipient's signed address: `{project}_{task}_{c|s}_{user}_{v}{mac}@REPLY_DOMAIN`.
- Templates are specific to each side, and `shouldSend()` re-checks access.
- Inbound mail arrives at `POST /webhooks/postmark/inbound` (basic auth, no web middleware). It is processed by the queued `ProcessInboundEmail` job, which creates the comment through `PostComment`.

**Files:**
- Use the `attachments` disk: local in dev and tests, Cloudflare R2 in production.
- Downloads go through the `attachments.show` route, which authorizes and then redirects to a short-lived `temporaryUrl` with a forced download disposition.
- Never put storage URLs in Livewire state or emails.

**Sanitize HTML.**
- Editor HTML always goes through `App\Actions\SanitizeHtml` before saving.
- Inbound email text is escaped, never ingested as HTML.

## Conventions

- Write PHP 8.4-compatible code. The lock file (Symfony 8), CI, DDEV and production all run 8.4; the local CLI is 8.6, so avoid 8.5+ features such as the pipe operator.
- Create files with `php artisan make:*`. Pages are SFCs:
  - `php artisan make:livewire pages::projects.index` creates `resources/views/pages/projects/⚡index.blade.php`.
  - Nested components go in `resources/views/components/<area>/⚡name.blade.php`.
- Use a Flux component whenever one exists. Search Flux docs with Boost `search-docs` before using an unfamiliar component.
- Enums use TitleCase keys and string values, with a `label()` method. `TaskPriority` is int-backed so it sorts.
- Date columns end in `_on` and datetime columns end in `_at`. Foreign keys restrict deletes; only pivot tables cascade. Users are deactivated, never deleted.
- Tests are PHPUnit feature tests (`php artisan make:test --phpunit Name`).
  - Create test data with factory states: `admin()`, `client($company)`, `subcontractor()`, `hiddenFromClients()`, …
  - Use `freezeTime()` for anything time-based and `Http::preventStrayRequests()` around HTTP calls.

## Environment and commands

Local dev runs on **DDEV**: https://teampm.ddev.site, MySQL 8.4, Mailpit at https://teampm.ddev.site:8026.
- A queue worker (`queue:listen`) runs as a DDEV daemon.
- DDEV compiles Blade views to `/tmp/teampm-views` inside the container (`VIEW_COMPILED_PATH`), so host test runs and DDEV page loads don't overwrite each other's compiled Livewire views. If you see `filemtime(): stat failed`, run `php artisan view:clear` on the side that fails.
- Don't run `php artisan optimize` (or `route:cache`/`config:cache`) in the main checkout: mutagen syncs `bootstrap/cache` between the host and DDEV, and a cached route list breaks tests such as the dev-login ones. If it happens, run `php artisan optimize:clear` and `ddev artisan optimize:clear`.
- Run `ddev start` first. The Boost MCP server runs inside DDEV (`ddev exec php artisan boost:mcp`).

| Task | Command |
|---|---|
| Artisan against the dev DB | `ddev artisan …` (for example `ddev artisan migrate:fresh --seed`) |
| Tests (host, in-memory SQLite) | `php artisan test --compact` or `php artisan test --compact --filter=Name` |
| Format | `vendor/bin/pint --dirty --format agent` |
| Static analysis | `vendor/bin/phpstan analyse --memory-limit=1G` |
| Frontend build | `ddev npm run build` in the main checkout (its `node_modules` holds Linux bindings); plain `npm run build` in worktrees |
| Full CI check | `composer test` |
| Create an admin (registration is off) | `php artisan users:create-admin` (or `--send-reset-link`); the demo seeder refuses to run in production |

**Worktrees (parallel agents):** run `composer worktree:setup` in a fresh worktree.
- It copies `auth.json` from the main checkout, creates `.env` from `.env.example` (SQLite), installs dependencies, migrates and seeds, then builds assets.
- Serve with `php artisan serve --port=<unique port>` for browser checks; don't use DDEV in worktrees.

**Seeded logins** (local seeder, password `password`):
- `admin@teampm.test`
- `client@teampm.test`
- `sub@teampm.test`

In the `local` environment with `DEV_LOGIN_ENABLED=true` (set in your `.env`; `composer worktree:setup` sets it), `GET /dev/login/{admin|client|sub}` signs you in as that user, so you can switch roles quickly.

## Browser testing with Chrome DevTools MCP

Every UI change gets a browser check through the `chrome-devtools` MCP server before it's called done.

1. Make sure assets are built (`ddev npm run build`, or `npm run build` in a worktree) and the app is up (DDEV, or `php artisan serve` in a worktree).
2. Open the page with `new_page` or `navigate_page`. Sign in with `/dev/login/{role}` or through the `/login` form (`fill_form`, then `click`).
3. **Check every role the change affects:** admin, client and subcontractor. For side-split features, confirm the other side's content is absent, not just hidden visually. Use `take_snapshot` and look at the text.
4. Use `take_snapshot` (the accessibility tree) to find elements, then `click`, `fill` and `press_key` to drive the flow.
5. `list_console_messages` must show no errors. `list_network_requests` must show no unexpected 4xx or 5xx responses (Livewire update calls included).
6. `take_screenshot` the result, and check mobile width with `resize_page` (375×812) for layout work.
7. For the flyout, test opening from the list, deep-linking a task URL, and back and forward, closing and switching tasks through the breadcrumb.

## Definition of done

1. Feature tests cover the behaviour and its permission and side boundaries, and they pass.
2. `vendor/bin/pint --dirty --format agent` is clean and `vendor/bin/phpstan analyse --memory-limit=1G` passes.
3. UI work has a Chrome DevTools MCP check for each affected role, with no console errors.
4. Nothing from one side can reach the other side: not in HTML, Livewire snapshots, emails, counts or dropdowns.

## Parallel stream ownership (Phase 2)

Streams branch from `build/v1` after the foundation lands.

**Never edit these in a stream:** `composer.*`, foundation migrations, models, policies, providers, layouts, `routes/web.php`, `DatabaseSeeder`, `TestCase`.
- A schema change goes in a **new** migration.
- A missing policy ability goes in a small separate change to `build/v1` first.

| Stream | Owns |
|---|---|
| A. Admin and access | `pages/admin/**`, `pages/invitations/**`, `app/Actions/Admin/**`, invitation notification |
| B. Project workspace | `pages/projects/⚡index`, `pages/projects/⚡show` (list), `components/projects/**`, `app/Actions/TaskLists/**` |
| C. Flyout and navigation | `components/tasks/**`, `components/navigation/**`, `resources/js/task-panel.js` |
| D. Conversations and files | `components/comments/**`, `components/attachments/**`, `AttachmentController` |
| E. Email | `app/Notifications/**`, `app/Listeners/**`, `app/Actions/Email/**`, `app/Jobs/**`, webhook controller and middleware, `routes/webhooks.php`, `resources/views/mail/**` |
| F. Time | `components/time/**`, `pages/time/**`, `pages/reports/**`, `app/Actions/Time/**` |
