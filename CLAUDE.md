@AGENTS.md

# TeamPM

TeamPM is a project manager for an agency, modelled on Teamwork. The agency's staff (admins) run projects for client companies and bring in subcontractors to do the work. Clients and subcontractors sign in to the same app, but each sees only their own side of every task.

The main feature: **every task has two sides.** The Client side and the Subcontractor side each have their own description, comment feed and files.
- Admins see both sides, plus a unified feed.
- Clients and subcontractors only ever see their own side.

Around that core sit task lists with list and board views, a task flyout, time tracking and reports, a dashboard and My Work, global search, email notifications you can reply to, and a public form and API that clients use to send in tasks.

**Stack:**
- PHP 8.4 and Laravel 13
- Livewire 4 with single-file (⚡) components, Flux UI Pro 2 and Blaze
- Tailwind CSS 4, built with Vite
- Fortify for sign-in, password reset, two-factor auth and passkeys. Registration is off; people join by invitation. "Forgot password" also helps invited people without an account: a working invitation is emailed again with the same expiry (`EmailInvitationLink`); for an expired one the page says so and an admin is asked to resend it (`RequestNewInvitation`). Opening an expired invitation link does the same.
- MySQL 8.4 (tests use in-memory SQLite) and a database queue
- Postmark for outgoing and incoming email; Cloudflare R2 for attachments in production
- PHPUnit 12, Larastan and Pint, plus Laravel Boost for docs search and database tools
- DDEV for local development (see below)

The full build plan lives in the approved plan. The rules below are the parts every change must follow.

## Glossary

- **User type** (`App\Enums\UserType`): `Admin`, `Client`, `Subcontractor`. It's global, not per project.
  - Admins see every project.
  - Clients and subcontractors see only projects they're members of (`project_user`).
- **Side** (`App\Enums\Side`): `Client` (code `c`) or `Subcontractor` (code `s`).
  - Admins have both sides, clients have `Client`, subcontractors have `Subcontractor`.
  - Comments have one side. Attachments (task and project files) and notebooks have an `audience`: Client, Subcontractor, Both or Admins only.
- **Company**: a client company. Client users belong to one, and every project belongs to one. A subcontractor may also belong to one (the firm they work through); it's shown to admins only and grants no access.
- **Hidden flags**: `hidden_from_clients` and `hidden_from_subcontractors`, on tasks and on task lists.
- **Activity**: one thing that happened in a project (task created, status changed, comment posted, file uploaded, time logged, …), recorded by `RecordActivity`. It stores ids and scalar values only, never titles, names or text, and has an `audience` (`AttachmentAudience`, including Admins only). The project Activity page (`projects/{project}/activity`) and the flyout's History section list them.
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
| Project files (`projects/{project}/files`) | all, including Admins only; upload and delete | audience Client or Both | audience Subcontractor or Both |
| Notebooks (`projects/{project}/notebooks`) | all, including Admins only; create, edit and delete | read, audience Client or Both | read, audience Subcontractor or Both |
| Unified comment feed | yes | no | no |
| Activity feed and task history | all, including Admins only entries (hidden flags, deleted tasks) | shared task changes plus client-side entries | shared task changes plus sub-side entries; own time only |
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
- `visibleTo(User)` scopes on `Project`, `TaskList`, `Task`, `Comment`, `Attachment`, `Notebook`, `TimeEntry` and `Activity`. `Activity::visibleTo` requires the activity's audience and every record it points at to be visible through that record's own scope.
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
- `RecordActivity` (the one place that decides each activity's audience; actions call it inside their transaction) and `ActivityFeed` (the viewer's feed)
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
- Every attachment has a `project_id`. Task files also have a `task_id` (kept in step by the model). Project files have none and may have a `folder`.
- Task files, project files and notebooks may all be `AttachmentAudience::AdminsOnly`. An admin's upload to a task starts at `AttachmentAudience::suggestedFor()`, the audience that fits who can see the task.
- Use the `attachments` disk: local in dev and tests, Cloudflare R2 in production.
- Downloads go through the `attachments.show` route, which authorizes and then redirects to a short-lived `temporaryUrl` with a forced download disposition.
- Never put storage URLs in Livewire state or emails.

**Sanitize HTML.**
- Editor HTML always goes through `App\Actions\SanitizeHtml` before saving.
- Inbound email text is escaped, never ingested as HTML.

## Conventions

- Write PHP 8.4-compatible code: DDEV and production run 8.4, and the lock file (Symfony 8) needs it. Avoid 8.5+ features such as the pipe operator.
- Create files with `ddev artisan make:*`. Pages are SFCs:
  - `ddev artisan make:livewire pages::projects.index` creates `resources/views/pages/projects/⚡index.blade.php`.
  - Nested components go in `resources/views/components/<area>/⚡name.blade.php`.
- Use a Flux component whenever one exists. Search Flux docs with Boost `search-docs` before using an unfamiliar component.
- Enums use TitleCase keys and string values, with a `label()` method. `TaskPriority` is int-backed so it sorts.
- Date columns end in `_on` and datetime columns end in `_at`. Foreign keys restrict deletes; only pivot tables cascade. Users are deactivated, never deleted.
- Tests are PHPUnit feature tests (`ddev artisan make:test --phpunit Name`).
  - Create test data with factory states: `admin()`, `client($company)`, `subcontractor()`, `hiddenFromClients()`, …
  - Use `freezeTime()` for anything time-based and `Http::preventStrayRequests()` around HTTP calls.

## Local development: always use DDEV

Run everything in the main checkout through **DDEV**: Artisan, Composer, tests, Pint, PHPStan and npm.
- **Never use Laravel Herd** (or Valet) for this project. Its web server ports conflict with DDEV's router.
- Don't run `php`, `composer` or `npm` on the host either. The host PHP isn't 8.4, so Composer's platform check refuses to run, and `node_modules` holds Linux bindings.
- When AGENTS.md, a skill or the Boost guidelines say `php artisan …`, `vendor/bin/…`, `composer …` or `npm …`, run `ddev artisan …`, `ddev exec vendor/bin/…`, `ddev composer …` or `ddev npm …` instead.

The site is https://teampm.ddev.site, with MySQL 8.4 and Mailpit at https://teampm.ddev.site:8026.
- Run `ddev start` first. The Boost MCP server runs inside DDEV (`ddev exec php artisan boost:mcp`).
- A queue worker (`queue:listen`) runs as a DDEV daemon.
- Mutagen syncs files between the host and the container. Run `ddev mutagen sync` after editing and before running tests, so the container sees the change.
- DDEV compiles Blade views to `/tmp/teampm-views` inside the container (`VIEW_COMPILED_PATH`). If you see `filemtime(): stat failed`, run `ddev artisan view:clear`.
- Don't run `optimize`, `route:cache` or `config:cache`. Mutagen syncs `bootstrap/cache`, and a cached route list breaks tests such as the dev-login ones. If it happens, run `ddev artisan optimize:clear`.

| Task | Command |
|---|---|
| Artisan against the dev DB | `ddev artisan …` (for example `ddev artisan migrate:fresh --seed`) |
| Tests (in-memory SQLite) | `ddev artisan test --compact` or `ddev artisan test --compact --filter=Name` |
| Format | `ddev exec vendor/bin/pint --dirty --format agent` |
| Static analysis | `ddev exec vendor/bin/phpstan analyse --memory-limit=1G` |
| Frontend build | `ddev npm run build` |
| Full CI check | `ddev composer test` |
| Import from Teamwork (one-off, run each with `ddev artisan`) | `teamwork:fetch` (`--files` for contents) → `teamwork:map`, edit `storage/app/teamwork/mapping.json` → `teamwork:import --dry-run` → `teamwork:import` → `teamwork:verify`. Every step can be repeated. |
| Create an admin (registration is off) | `ddev artisan users:create-admin` (or `--send-reset-link`); the demo seeder refuses to run in production |

**Worktrees (parallel agents)** are the exception: they run on the host, not in DDEV, and need PHP 8.4 or later on the host. Run `composer worktree:setup` in a fresh worktree.
- It copies `auth.json` from the main checkout, creates `.env` from `.env.example` (SQLite), installs dependencies, migrates and seeds, then builds assets.
- Serve with `php artisan serve --port=<unique port>` for browser checks; use plain `npm run build` there.

**Seeded logins** (local seeder, password `password`):
- `admin@teampm.test`
- `client@teampm.test`
- `sub@teampm.test`

In the `local` environment with `DEV_LOGIN_ENABLED=true` in `.env`, `GET /dev/login/{admin|client|sub}` signs you in as that user, so you can switch roles quickly. `composer worktree:setup` turns it on; `.env.example` leaves it off. While it's off, the route returns 404, so sign in through the `/login` form instead.

## Browser testing: always use Chrome DevTools MCP

Every UI change gets a browser check through the `chrome-devtools` MCP server (configured in `.mcp.json`) before it's called done.
- Use Chrome DevTools for every browser check. Don't substitute the in-app browser pane, Claude in Chrome or `curl`.
- Test against https://teampm.ddev.site (or a worktree's `php artisan serve` URL), never a Herd URL.
- `.mcp.json` gives the server its own Chrome profile (`~/.chrome-mcp/teampm`). If the server reports the browser is already running for that profile, another session is using it: use the `chrome-devtools-mcp` plugin's server instead, or close the other session's browser.
- Open a page with `new_page` and an `isolatedContext` name to test signed out, or to keep each role's session separate.

1. Make sure assets are built (`ddev npm run build`, or `npm run build` in a worktree) and the app is up (`ddev start`, or `php artisan serve` in a worktree).
2. Open the page with `new_page` or `navigate_page`. Sign in with `/dev/login/{role}` or through the `/login` form (`fill_form`, then `click`).
3. **Check every role the change affects:** admin, client and subcontractor. For side-split features, confirm the other side's content is absent, not just hidden visually. Use `take_snapshot` and look at the text.
4. Use `take_snapshot` (the accessibility tree) to find elements, then `click`, `fill` and `press_key` to drive the flow.
5. `list_console_messages` must show no errors. `list_network_requests` must show no unexpected 4xx or 5xx responses (Livewire update calls included).
6. `take_screenshot` the result, and check mobile width with `resize_page` (375×812) for layout work.
7. For the flyout, test opening from the list, deep-linking a task URL, and back and forward, closing and switching tasks through the breadcrumb.

## Definition of done

1. Feature tests cover the behaviour and its permission and side boundaries, and they pass.
2. `ddev exec vendor/bin/pint --dirty --format agent` is clean and `ddev exec vendor/bin/phpstan analyse --memory-limit=1G` passes.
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
