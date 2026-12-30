# Developing Niyanta modules

Niyanta is a dependency-free PHP 8.2 modular monolith (no Composer, no Node, no Redis). It runs on plain shared hosting.

## Layout
```
index.php            front controller        cron.php        CLI scheduler
core/                framework (App, Router, DB, Auth, Gate, View, Validator, Settings, Storage, Mailer, Notify, Pdf, Cron, Modules, Migrator, Audit, Cache, Crypto, RateLimiter)
core/Controllers/    auth, dashboard, account, files, search, notifications, web-cron
core/migrations/     core tables (users, roles, permissions, settings, files, notifications, audit_logs, ...)
modules/<Name>/      module.php (manifest), migrations/, Controllers/, Services/, views/
views/               layouts/app.php, layouts/blank.php, partials/, errors/
assets/css/app.css   design system   assets/js/app.js  core UI   assets/img/icons.svg  icon sprite
assets/img/illustrations/*.svg   cartoon illustrations (use illus('name'))
storage/             private: uploads, backups, logs, cache, sessions (denied by .htaccess)
desktop/             Niyanta Tracker, the Electron time-tracking app (not deployed; see desktop/README.md and modules/Attendance/AGENT_API.md)
```
Namespaces: `Core\X` → `core/X.php`; `Modules\Crm\Controllers\ClientController` → `modules/Crm/Controllers/ClientController.php`.

## Module manifest (`modules/<Name>/module.php`)
Returns an array: `key, name, description, icon, order, version, requires[], permissions, nav, routes, widgets, search, cron, file_access`.
- **permissions**: `'crm.clients.view' => ['label' => '...', 'roles' => ['manager']]`, roles get the grant by default on install/sync. Key prefix MUST be the module key (Gate denies everything of a disabled module).
- **routes**: `function (Core\Router $r) { $r->get('/clients', [ClientController::class, 'index'], 'crm.clients.view'); }`, third arg is a permission string, an array (any-of) or options `['perm' => ..., 'throttle' => [max, seconds], 'auth' => false, 'csrf' => false]`. Routes are automatically blocked when the module is disabled. `{id}` and `{*_id}` params match digits only. Every POST is CSRF-checked automatically.
- **widgets**: list of `['zone' => 'hero'|'kpis'|'main'|'side' (hero: beside the greeting), 'order' => int, 'perm' => perm|[perms], 'render' => fn(array $user): string]`. KPI widgets render one `<div class="tile bg-lav">…</div>` each. `render` may also return `['html' => string, 'order' => int, 'attention' => attention(n, one, many, url, icon, sub, red)]`: `order` replaces the fixed order (work waiting: 5-39, information: 40-69, empty cards: 70+), `attention` items show in "Needs your attention" at the top, red first. Without a `zone` and html only the attention items are used.
- **search**: `fn(string $q, array $user): array` returning `['Clients' => [['title'=>..,'meta'=>..,'url'=>'/clients/5','icon'=>'briefcase'], ...]]`, MUST scope to records the user may see (max ~8 per group).
- **cron**: `'name' => ['every' => minutes | 'daily' => 'HH:MM' | 'weekly' => 'N HH:MM' | 'monthly' => 'D HH:MM', 'run' => callable returning a short status string]`.
- **global_scripts**: `['js/x.js' => 'perm']`, loaded on every app page for users holding the permission (keep them tiny).
- **global_styles**: `['css/x.css' => 'perm']` loaded on every app page.
- **topbar** / **body_end**: `fn(array $user): string` HTML slots in the layout (top-bar buttons; drawers/dialogs before </body>).
- **Feature switches** (core/features.php): disabling a feature denies its permissions and blocks its routes, but anything gated by another permission (or none) must also check the feature. Use `feature_on('leave')` in views/services (`'ai'` is the AI assistant switch) and `route_on('/path')` to test whether a link target is still on. Declarative keys: route option `'feature' => name|[names]` (any-of, on top of the permission's own feature), `'feature'` on `nav` entries, `widgets`, `cron` jobs and settings fields/sections (SettingsSchema), and `global_scripts`/`global_styles` values `['perm' => ..., 'feature' => ...]`. Notifications and search results whose URL points at a switched-off feature are dropped automatically. Settings tabs map to features in `SettingsSchema::TAB_FEATURES`.
- **file_access**: `'client' => fn(array $user, int $entityId, array $file, string $mode): bool`, authorises downloads of files attached via `Storage::attach($upload, 'crm', 'client', $id, 'category')`. Download link: `url('/files/'.$id)`; inline view `/files/{id}/view`; delete POST `/files/{id}/delete` (mode 'delete').

Validator note: rules are split on `|`; for a `regex:` rule containing `|` pass the rules as an array (`['required', 'regex:/a|b/']`).

## Controllers
Extend `Core\Controller`. Helpers: `$this->view('crm::clients/index', [...])`, `$this->validate([...rules])` (throws → redirect back with `errors()`/`old()`), `$this->redirect('/path')`, `$this->back()`, `$this->json()`, `$this->flash('Saved')`, `$this->abort(403)`, `$this->authorize('perm')`, `$this->can('perm')`, `$this->user()`, `$this->uid()`, `$this->findOr404('table', $id)`.
**Record-level scoping is mandatory**: route permission is not enough, e.g. a manager without `crm.clients.view_all` sees only clients in `client_managers`; employees only projects in `project_members`. Write one private `scope()`/`visible($id)` helper per controller and use it for index, show, edit, update, delete and related records.
Log meaningful changes with `Audit::log('crm.client.update', 'client', $id, ['meta'])`. Use `DB::transaction()` for multi-table writes (invoices + items + totals, payroll runs).

## Database
`DB::all/first/value/column/pairs/find/insert/insertMany/update/delete/paginate/transaction`, always bound params (`?`). `DB::like($q)` for LIKE, `DB::in($ids)` for IN lists. `DB::paginate($sql, $params, 20)` → `['items','total','page','pages','per']`, render with `pager($p)`. Avoid N+1: fetch related rows with one `IN (...)` query or JOIN/GROUP BY.
Migrations: `migrations/YYYY_MM_DD_NNNNNN_name.php` returning `['up' => [sql...], 'down' => [sql...]]`. Never edit a shipped migration; add a new one. All modules are migrated even when disabled.

## Views
Plain PHP. ALWAYS escape with `e()`. Helpers: `url()`, `asset()`, `csrf_field()`, `icon('name','sm')`, `illus('name','class')`, `avatar($name,$img,'sm')`, `badge($status,$label)`, `money()`, `fdate()`, `fdatetime()`, `hours($seconds)`, `ago()`, `pager($p)`, `empty_state($title,$text,$illus,$actionHtml)`, `partial('partials/page_head', ['title','subtitle','crumbs'=>[[label,url]],'actions'=>html])`, `old()`, `error_for('field')`, `selected()`, `checked()`, `can()`, `setting()`, `wa_link($phone)`, `str_limit()`, `query_merge([...])`.
Layout gets `$title`; pass `'styles' => ['css/crm.css']` for module CSS and `'scripts' => ['js/crm.js']` in view data to load extra JS files (must live in `assets/js/`).
**CSP**: no inline `<script>` and no inline event handlers (`onclick`, `onchange`). Put JS in `assets/js/<module>.js`; use `data-*` hooks. Core JS already provides: `data-modal="dialogId"` + `<dialog class="modal">` with `[data-close]`, `data-confirm="msg"` on forms/links, `data-autosubmit` on selects, `data-copy`, `data-tabs`/`data-tab`/`data-panel`+`data-group`, `form[data-ajax]` (+`data-reload`), `table[data-line-items]` invoice line calculator (see CRM), `window.Niyanta.req(path, {body})` fetch helper with CSRF, `Niyanta.toast(msg, 'error')`.

**Write with Goraiya**: a text field for real sentences gets `data-write="task description"` (what is written, up to 60 characters) on its `<textarea>`, a rich editor the same on its `[data-rte]` form; `js/write.js` adds the button and does the rest, also in dialogs and for fields added later. Not for settings, addresses, keys or lists.

**Goraiya's changes** (`Modules\Ai\Services\Actions`): the chat offers the MCP write actions the person's role(s) allow. The model only *prepares* one: `propose()` runs it as that person in a transaction that is always undone, with notifications muted, and stores a card (`ai_actions`, `pending`) with the exact values. Only the person's click (`POST /ai/actions/{id}/confirm`) runs it, with every permission checked again. So an action's effects must be database-only (queue mails and calendar calls). A new write tool goes into the MCP module and into `Actions::AREAS`, `HEAD` and, for a before/after view, `snapshot()`; one that sends or decides something also into `TWO_STEP`. Each action is in exactly one area; a test compares Goraiya's list with the one of the AI connection, so neither can miss one.

**Ready tasks** (`Modules\Projects\Services\ReadyTasks`): a service has a task list (`service_tasks`) that becomes real tasks when a project is created through `ProjectWrite::create` or `ServiceCatalog::bulkCreate`. Finish tasks only through `TaskWrite::status` or `::update`: they tell the people whose tasks waited for it that they can start.

**Dictation**: `N.dictate(textarea, box)` in `js/dictate.js` types what is spoken, through the browser's own speech recognition (Chrome, Edge, Safari). Browsers without a speech service (Brave, Chromium, Firefox) answer `network`: then it records up to two minutes, `POST /ai/dictate` (`Services\Dictation`) has the WAV written down by the first active model that can listen (OpenRouter, Groq, OpenAI, Gemini, Mistral; not Anthropic) and keeps nothing. Switch: `ai.dictation`.

## Design system (assets/css/app.css)
Light side panel (dark grey in dark mode like the page, each with a soft blue corner and a thin line between them, colours in the `--sb-*` variables), light content, dashboard number tiles always through `kpi_tile()`, rounded cards (24px), multi-coloured pastel accents: lav, mint, lemon, peach, sky, pink (`bg-*` strong, `soft-*` light, `pill-*` badges). Components: `.card`, `.card-head`, `.grid .g2/.g3/.g4/.g-main/.g-side`, `.tile` (+ `.dark`, `.num`, `.lbl`, `.tile-ic`, `.corner` illustration), `.hero` (+ illustration), `.btn` (`primary, ghost, soft, mint, danger, sm, icon`), `.pill`, `.table` in `.table-wrap`, `.form` / `.form-grid` / `.field` / `.full`, `.filters`, `.tabs`, `.list` / `.list-item`, `.kanban` / `.kcol` / `.kcard`, `.timeline` / `.tl-item` / `.tl-dot` / `.tl-card`, `.progress>span`, `.ring` (`style="--v:60" data-label="60%"`), `.bars` chart, `.cal` mini calendar, `.week`, `.timer-card`, `.kv` (dl), `.quick`, `.avatars`, `.empty`, `.alert.info/warn/error/ok`, `.chips/.chip`, `.shots`, `.ai-out`, `.totals`, `dd.details` dropdown (`details.dd > summary + .dd-menu`). Use an illustration on empty states and hero cards. Must work in light and dark themes (use CSS variables, never hardcode white backgrounds).

## Code style
Compact: opening braces on the statement line; closing braces at the end of the last statement line, **no line may contain only a brace**. Two-space indent. Keep CSS/JS minified-style (one rule per line for CSS, compact JS).

## Testing
`php tests/run.php` runs the test suite against the database in `tests/config.php` (MySQL). Dev server: `php -S 127.0.0.1:8080 tests/dev-router.php`.

## Columns without empty space
Two columns of cards use `.grid.g-side` (wide + 340px) or `.grid.g-main` (2:1) with one wrapper per column; `app.js` ("level columns") keeps both equally high: the last cards take the full width, or side cards move over. For equal cards in any order add `masonry` to the grid (`<div class="grid g2 masonry">`). Do not set `align-items:start` on card grids. Long lists that are rarely needed go in `<details class="card fold"><summary><h3>Title</h3><span class="muted small">Last 15</span><?= icon('chevron-down', 'sm') ?></summary>`.

## Morning summary
`Modules\Projects\Services\Morning` loads the facts of a day once and filters them per manager in PHP, so the page, the dashboard card and the daily notification always show the same numbers. More lines for managers (for example new client requests) go in `Morning::extra()`: a list of `[icon, text, url]`. It runs once per manager in the cron, so load shared data once.

## Private client link
`/c/<secret>` is public: `App` opens no session for `/c/`, the routes have `auth` and `csrf` off, and the secret in the address is the only key (`ClientLink`, stored encrypted and as a hash, cut out by `ErrorLog::redact`). Everything the client may see or send goes through `Modules\Crm\Services\Portal`, where every query starts from the client of the link and files are reached only through a folder with `client_visible`. Wrong or old secrets and foreign ids all throw a 404, which `ClientPortalController::guard()` turns into one neutral page: never answer them differently, and never show tasks, people, hours or money there. The state of a request follows its task in SQL (`ClientRequests::STATE`), so nothing has to be updated when a task changes. Files for projects use `Storage::PROJECT` (documents and media) and `Storage::mediaMax()`; `Response::file` answers byte ranges, so videos can be moved forward.

## Commits
Short subject in plain words saying what changes for the people using it. No credit to the tools used to write the code: no "Generated by" or "Co-Authored-By" lines in commits, tags, pull requests, release notes or code.

## Before a page counts as done
Look at the whole screenshot, not only at the part you changed, in light and dark mode and at 390, 820 and 1440 px:
- Text is easy to read on what is behind it (contrast 4.5:1, large text 3:1). White text never goes on `--mint`, `--lemon`, `--peach` or `--sky`; chips on coloured cards use `rgba(14,10,50,.3)`. Coloured text uses the `-d` colours, links use `--link`. No `opacity` on text.
- Nothing is cut off, repeated, alone on a line or out of line with its neighbours; no empty half cards.
- Fonts are the app's own and not smaller than 11px (10px only in the week grid on the narrowest phones); numbers next to each other do not touch, also with long values like 10:45.
- Every problem seen in a screenshot is fixed, also when the change did not cause it.
- Counts read right: `plural($n, 'task')`, `LeaveService::days($n)`, never "task(s)".
