# AGENTS.md

Operational guide for AI agents and developers working in this repository. Read
this first to understand how the project is laid out, how the pieces fit
together, and the conventions to follow when making changes.

This file holds only what is specific to TarotGen.io. The rules every project follows are in [`shared/standards/README.md`](shared/standards/README.md) and the topic files it lists; where this file says nothing, or says something older, those rules win. Where this project differs from them on purpose, [§13](#13-departures-from-the-standards) says so and why; [§14](#14-not-yet-meeting-the-standards) lists what doesn't meet them yet.

---

## 1. What this project is

**TarotGen.io** (`tarotgen.io`) is a tarot reading generator and reading-sharing
platform. Visitors pick a deck and a spread (or freely choose a card count),
draw cards, then can save and share a permalink to the resulting reading.
Registered users get accounts (readings, custom spreads, favorites), and admins
manage decks, deck systems, spreads, users, and more.

It is a **single-page app (SPA) frontend + REST API backend**:

- **Frontend:** Vue 3 (`<script setup>` + TypeScript), Vue Router, Bulma CSS
  (layout/utilities), Reka UI (headless interactive primitives), TipTap
  (markdown editor), built with Vite.
- **Backend:** PHP 8.6+ (Composer platform pinned to `8.6.1`, production's version),
  Slim 4 framework with PHP-DI (autowiring) container, a layered architecture
  over a SQLite database.
- **Database:** SQLite (`db/tarotdb.db`) accessed through PDO, WAL mode.

---

## 2. Tech stack & versions

| Area        | Tooling |
|-------------|---------|
| Frontend    | Vue `^3.5`, vue-router `^5.1`, TypeScript `~6.0` (`vue-tsc` `3.4.1`; held: §10), Vite `^8`, Bulma `^1.0`, Reka UI `^2.10` |
| Editor/MD   | TipTap `^3.25` (`@tiptap/*`), `marked`, `dompurify`, `turndown` |
| Shared      | **shared-tooling**, the git submodule at `shared/` (its release in `shared/VERSION`) (`shared/README.md`): the lint configs, test settings, CI workflows, repo files, the deploy module (`SharedDeploy`) and the standards (`shared/standards/`) every jwill89 project shares. |
| Icons       | FontAwesome **Pro v7**, self-hosted from the site's own kit package, `@awesome.me/kit-91d12dd2d3` (classic solid and regular, duotone solid, brands), through `@fortawesome/fontawesome-svg-core`. Needs the Font Awesome token in `~/.npmrc` to install — see §6. |
| FE testing  | Vitest `^5` on `jsdom` with shared-tooling's settings (`vitestDefaults`) + `@vue/test-utils` (components/views), coverage via `@vitest/coverage-v8` (floor in `vite.config.ts`); Playwright `^1` end-to-end suite (`e2e/`) on shared-tooling's settings, with axe (`@jwill89/test-a11y`) |
| FE linting  | ESLint `^10`, Prettier, Stylelint `^18` and the tsconfigs all extend shared-tooling's `@jwill89/lint-web` (`shared/lint/web`: ESLint with `eslint-plugin-vue`, typescript-eslint's strict type-checked set, `eslint-plugin-vuejs-accessibility` and `curly`; Stylelint's standard + Vue configs; tsconfigs with `noUncheckedIndexedAccess`), plus this app's own rules (SCSS, the palette rule); Knip (unused code/deps) |
| Backend     | PHP `>=8.6`, Slim 4 (`slim/slim`, `slim/http`, `slim/psr7`), `php-di/slim-bridge` |
| Auth/email  | `lbuchs/webauthn` (passkeys), `phpmailer/phpmailer` (SMTP) |
| BE testing  | PHPUnit `^13` |
| BE linting  | `friendsofphp/php-cs-fixer` (PER-CS 3.0, `.php-cs-fixer.dist.php`), PHPStan `^2` (level 8 + strict, deprecation and PHPUnit rules, baselined), Rector (PHP 8.6 + dead-code sets), each starting from shared-tooling's `shared/lint/php`; composer-unused + composer-require-checker, composer-normalize |
| Plugin      | **FFXIV Dalamud plugin** (`plugin/`) — C# / **.NET 10** (`net10.0-windows`), Dalamud **API 15** (`Dalamud.NET.Sdk/15.0.0`), ImGui via `Dalamud.Bindings.ImGui`; analyzers and code style from `shared/lint/dotnet`. Windows-only, built independently — see §12. |
| Misc tooling| Python scripts for deck image cleanup (`scripts/`); `Taskfile.yml` ([Task](https://taskfile.dev)) for the day-to-day commands |

---

## 3. Repository layout

The repo is split into **`frontend/`** (Vue/Vite, the npm project root) and **`backend/`** (PHP, the composer project root). All frontend paths below are under `frontend/`, all backend paths under `backend/`. The deploy script (`scripts/deploy.ps1`) lays both out in the site's folder on the server: the backend's code, with its `public/` as Apache's document root and the SPA's `dist/` inside it.

```text
/
├── frontend/               # Vue 3 SPA — run npm from here
│   ├── index.html          # SPA entry HTML (Vite).
│   ├── package.json        # Frontend scripts & deps.
│   ├── vite.config.ts      # Vite + Vitest config (alias @ -> src, /api + /assets proxy, manualChunks).
│   ├── config/             # Vite plugins: changelog-plugin.ts serves the root CHANGELOG.md as `virtual:changelog`; swagger-ui-plugin.ts copies Swagger UI into dist/swagger-ui/ (§4).
│   ├── eslint.config.ts    # ESLint flat config: the shared @jwill89/lint-web (shared/lint/web) + project rules.
│   ├── prettier.config.js  # Prettier: the shared settings, as they are.
│   ├── stylelint.config.js # Stylelint: the shared config + SCSS and the palette rule (§5).
│   ├── knip.ts             # Knip: unused files/exports/deps; entry points it can't infer.
│   ├── playwright.config.ts # The end-to-end suite (§8), on shared/test/e2e; e2e/ holds its specs and PHP server scripts.
│   ├── playwright.api.config.ts # The attack on the API (§8), on a server and database of its own.
│   ├── .nvmrc              # Node version (CI reads it too).
│   ├── tsconfig*.json       # TS project config, extending the shared @jwill89/lint-web ones.
│   ├── .npmrc              # Font Awesome registry scopes + install-links (tracked; the token is in ~/.npmrc, §6).
│   ├── public/             # PWA assets (manifest, sw, icons), robots.txt, sitemap.xml, fonts/, swagger-ui/api-docs.js (starts /api/docs).
│   └── src/                # Frontend source (alias `@` -> src).
│       ├── main.ts         #   App bootstrap (mounts after session revalidation).
│       ├── App.vue         #   Root component (nav/layout).
│       ├── fontawesome.ts  #   FontAwesome icon registry — add every icon you use here (§5).
│       ├── constants.ts    #   Shared constants (storage keys, etc.).
│       ├── router/index.ts #   All routes + auth guards.
│       ├── views/          #   Route-level pages (lazy-loaded); views/admin/ for admin.
│       ├── components/     #   Reusable components; components/admin/ for admin.
│       ├── composables/    #   use* composables (state + API access logic).
│       ├── utils/          #   Pure helpers (datetime, markdown, deck, storage...).
│       ├── types/index.ts  #   Shared TypeScript interfaces (mirror API payloads).
│       ├── assets/         #   tokens.css (--myst-* vars), style.css, fonts.css (@font-face).
│       └── __tests__/      #   Vitest specs (*.spec.ts).
│
├── backend/                # PHP API — run composer from here
│   ├── public/             # The document root. Nothing outside it is reachable by URL.
│   │   ├── og.php          #   Serves the SPA shell for every page: per-response CSP nonce + /reading/{id} share meta.
│   │   ├── .htaccess       #   Rewrites (api/ → static files → every page via og.php), cache headers.
│   │   ├── api/            #   index.php, the API's front controller (env, session cookie, container), + its .htaccess.
│   │   └── assets/ dist/   #   The images (card scans; gitignored, host-only) and, on the host and in the e2e run, the built SPA.
│   ├── dev-router.php      # Local PHP built-in-server router (composer dev, document root public/); mimics .htaccess.
│   ├── composer.json       # Backend deps, PSR-4 autoload, `composer test`/`stan`/`dev`/`migrate`.
│   ├── phinx.php           # Phinx config: db/migrations/ against Paths::database() (§7).
│   ├── phpunit.xml         # PHPUnit config (unit + http suites).
│   ├── phpstan.neon        # PHPStan: the shared level 8 (shared/lint/php) + strict rules; phpstan-baseline.neon holds pre-existing findings.
│   ├── .php-cs-fixer.dist.php # Code style (the shared PER-CS 3.0 rules + PHP 8.5 migration set): `composer lint` / `lint:fix`.
│   ├── rector.php          # Rector: the shared dead-code set + PHP 8.6 (`composer rector`, `rector:check`).
│   ├── composer-require-checker.json # Symbols used but deliberately not required (swagger-php, dev-only).
│   ├── .env / .env.example # Environment (gitignored / template).
│   ├── api/                # The Slim app, outside the document root (public/api/index.php runs it).
│   │   ├── app.php         #   Builds the app: middleware, error handling, ALL route definitions.
│   │   ├── dependencies.php #  PHP-DI definitions (only PDO; rest autowired).
│   │   └── Routes/{Internal,Middleware}/  # Controllers + AbstractController; UserAuth/AdminAuth/OriginGuard.
│   ├── includes/Tarot/     # Domain code (PSR-4 `Tarot\`): Config, Database, Data,
│   │                       #   Repository, Service, Structure, Exception, Utility.
│   ├── tests/{Unit,Http}/  # PHPUnit tests (namespace `Tarot\Tests\`) — see §8.
│   ├── bin/                # Dev-only, not deployed: openapi.php (`composer docs`), seed.php (`composer seed`, §7).
│   ├── scripts/            # PHP/Python CLI utils (make_admin.php, gen_icons.php, indexnow.php, retention.php,
│   │                       #   generate_card_images.php, clean_deck_images.py with its requirements.in/.txt).
│   ├── db/                 # migrations/ (Phinx) + schema.sql (generated from them); the SQLite DB
│   │                       #   and the retired one-off scripts beside them are gitignored (§7).
│   └── vendor/             # Composer deps (generated).
│
├── plugin/                 # FFXIV Dalamud plugin — self-contained C# subproject (§12).
│   ├── TarotGen.Plugin.sln
│   ├── Directory.Build.props #  Imports the shared analyzers and C# code style (shared/lint/dotnet).
│   └── TarotGen.Plugin/    #   C# project (net10.0-windows, Dalamud.NET.Sdk); packaged by DalamudPackager.
│
├── shared/                 # Git submodule: shared-tooling (`git submodule update --init`).
├── deploy/                 # Templates every deploy fills from its settings and ships (§6):
│   ├── apache-vhost.conf   #   the site's one vhost (ports 80 and 443);
│   └── tarotgen.cron       #   /etc/cron.d/tarotgen (retention).
├── docs/                   # ops.md (the live site's runbook) and decisions.md (dated decisions, the contrast exceptions among them).
├── scripts/deploy.ps1      # Build & deploy orchestration (frontend + backend + plugin), on shared/deploy/pwsh;
│                           #   blank-live-copy.sql beside it clears a pulled database's secrets (§6).
├── Taskfile.yml            # `task` commands; includes shared/repo/Taskfile.yml as shared:*.
├── .editorconfig / .gitattributes # From shared/repo; the repo's own lines go below the project marker.
├── .markdownlint-cli2.jsonc # markdownlint: the shared config (shared/lint/markdown) + this repo's ignores.
├── .github/                # CI and plugin workflows; dependabot.yml.
├── README.md               # Human-facing quick orientation.
├── CLAUDE.md               # Imports this file and shared/standards/README.md for Claude Code.
├── .gitignore
└── (frontend/dist, */node_modules — generated)
```

---

## 4. Backend architecture (the layering rule)

Data flows through clearly separated layers. **Respect these boundaries** — do
not skip layers (e.g. don't run SQL from a controller).

```text
HTTP Request
   → Middleware (OriginGuard, UserAuth/AdminAuth)
   → Controller (api/Routes/Internal/*)   — request parsing, HTTP responses
   → Service (includes/Tarot/Service/*)    — business logic (optional layer)
   → Repository (includes/Tarot/Repository)— domain API over the Data layer
   → Data (includes/Tarot/Data/*)          — raw PDO/SQL, hydrates Structures
   → Structure (includes/Tarot/Structure/*)— entity objects returned upward
```

- **Controllers** extend `AbstractController`. Dependencies are **constructor-
  injected** (PHP-DI autowiring resolves concrete classes from type-hints).
  Return Slim responses via `$response->withJson([...], $status)`. **Every error is an RFC 9457 problem** (`application/problem+json`: `type`, `title`, `status`, `detail`, and `errors: [{message, location}]` on a failed validation), built by `Routes\Problem` alone: `respond()`, `invalid($r, 'body.field', $msg)` (a 422 for one field), `tooManyRequests()` (with `Retry-After`) and `fromException()` for an `ApiException` (422 by default, with an optional `location`). Input goes through `Tarot\Utility\Input`, never a cast: `text()` / `nullableText()` refuse a value over its length with a 422 naming the field rather than cutting it, and `string()`, `bool()` and `int()` refuse one of another kind rather than reading it as something near (`(bool) 'false'` is true). `id()` gives 0, which nothing has, for what isn't an id. Null counts as left out, and the spec says `nullable` where that is so. The refusal is an `ApiException`, which `ProblemErrorHandler` answers as its problem when no controller caught it. Slim's own 404, 405 (with `Allow`) and 500 answer as problems whatever the `Accept` (`Routes\ProblemErrorHandler`; a 500 says only something generic in production), `Routes\Middleware\JsonBodyParsing` answers 400 for a body that isn't a JSON object, and `Utf8Input` for a form or query string that isn't UTF-8. A stored row that isn't shows a replacement character (`Routes\ApiResponse`), so it can't take down the list it is in. In the spec, `Routes\ProblemResponses` gives every 4xx/5xx response the `ProblemDetails` schema and every 429 its `Retry-After`, so an operation declares only its statuses and their descriptions.
- **Data classes** extend `AbstractData`, which provides `fetchOne()`,
  `fetchAllAs()`, and `applyUpdate()` (dynamic, allow-listed UPDATE). The `PDO`
  handle is **injected**, never fetched from a global, so tests can pass an
  in-memory SQLite PDO.
- **Every row read fetches straight into a class** with `fetchOne()`/`fetchAllAs()`
  — there is no `FETCH_ASSOC` + hand-written `hydrate()`. The SELECT lists exactly
  the class's properties (never `*`). A derived value is computed in the SELECT
  (`… IS NOT NULL AS password_protected`, `EXISTS (…) AS has_passkeys`). A JSON
  column is decoded by the property's set hook (`Spread::$positions`). A secret
  goes into a class that keeps it `private` (`UserCredentials`). A row for
  internal use only gets a plain Structure with no `#[OA\Schema]`. A NULL into a
  non-nullable property is a TypeError, so match nullability to the column.
  `AbstractData`'s docblock has the details.
- **A change that depends on what was read** checks it where it writes: one conditional `UPDATE` or `DELETE` whose row count says who won, or `atomically()`, which runs several statements as one `BEGIN IMMEDIATE` change (`Tarot\Database\Transaction`) with the check inside it. Passwords are hashed before it, so it stays short. The one that lost gets a 409, or a 404 when what it was about is gone, never a 500.
- **`PDO::class`** is the only manual container definition (see
  `api/dependencies.php`); it comes from `Connection::getInstance()`. Everything
  else (repositories, services, controllers) is autowired. Sessions are stored
  through the same PDO: `app.php` hands it to `Session::useDatabase()`.

### Routing

All routes are declared in `api/app.php` (base path `/api`), grouped by
resource. Admin routes are under `/admin` and guarded by `AdminAuth`; account
self-service routes under `/account` are guarded by `UserAuth`. Trailing-slash
variants are allowed via `[/]`.

The API's paths and methods follow the guide's [api-and-realtime.md](shared/standards/api-and-realtime.md); [`API.md`](API.md) has this API's own conventions, such as its commands (`…/finalize`, `…/unlock`, `…/draw`) and `DELETE /<resource>/all`.

Public catalog reads (decks, deck systems, spreads) send `Cache-Control: public, max-age=300`, since the catalog changes slowly; viewer-specific reads, such as a single reading, send `private, no-store`.

### API docs (OpenAPI + Swagger UI)

Endpoints are documented with **swagger-php 7** spec attributes
(`use OpenApi\Spec as OAS`; `#[OAS\Operation\Get(...)]`, `new OAS\MediaType\Json(...)`)
on the controllers, plus `#[OAS\Schema]` on the `Structure` classes. `composer docs`
(`bin/openapi.php`) regenerates the committed `backend/openapi.json` (OpenAPI 3.1); it's
served raw at `GET /api/openapi.json` and rendered by **Swagger UI** at `GET /api/docs` (both
public, served by `ApiDocsController`). `OpenApiSpecTest` fails if the committed spec
drifts from the attributes — so **after changing a route or a response shape, run
`composer docs` and commit `openapi.json`** (and `npm run gen:types` for the frontend
types). `Routes\OpenApiSpec` holds the global metadata (info, server, security schemes,
tags), the shared schemas no Structure owns (`SpreadPosition`, the reading payloads,
`DeckSystemWithCards`), and `builder()`, the one build both `composer docs` and the test
run. That build drops swagger-php's `Properties` augmenter (it turned every property
initializer into a `default`) and adds `Routes\RequireStructureProperties`, which marks
every property of a `Tarot\Structure` schema required (their `jsonSerialize()` always
sends all of them) — except one marked `x: ['admin-only' => true]`, a field the public
endpoints strip with `jsonSerializeWithout()` (`submitted_by`).
**A schema nothing references is dropped** (swagger-php's `Cleanup` augmenter), from
`openapi.json` and from the generated types: point the endpoint that sends a Structure
at it (`ref: '#/components/schemas/…'`), never at a bare `type: 'object'`.
`HttpTestCase::assertDocumented()` checks a real response against the committed spec
(`$ref`, `oneOf`, `allOf`, arrays, nested refs).
Swagger UI is self-hosted: `swagger-ui-dist` is a pinned dependency of the frontend (it ships in the build, so `npm audit --omit=dev` sees it; its Scarf telemetry is off in `package.json`), `frontend/config/swagger-ui-plugin.ts` copies its bundle and stylesheet into `dist/swagger-ui/` (and `vite dev` serves them), and `frontend/public/swagger-ui/api-docs.js` starts it from a file of its own, with the validator off so the spec's address goes nowhere. `/api/docs` is a static page that loads only those files, under its own enforced policy with no inline script or style and no `eval` (`ApiDocsController::reference()`). To upgrade, raise `swagger-ui-dist` in `frontend/package.json`; there is no hash to recompute. The files keep their names across releases, so `.htaccess` sends them `no-cache`.

### Auth & security

- Sessions are PHP sessions stored in the database, keyed by a SHA-256 hash of the id. The cookie's name and flags come from `Session::cookieSettings()`, applied by `public/api/index.php`: HttpOnly, SameSite=Lax, for the whole site, and in production Secure under the name `__Host-tarotgen` (outside production, over plain HTTP, `tarotgen`). Admin is the `is_admin` flag on a user account, granted with `php scripts/make_admin.php you@example.com`. `AccountProtection` stops an admin demoting or deleting themselves, and guards the owner accounts named in `PROTECTED_ADMIN_EMAILS`.
- Each `sessions` row records its `user_id` (`DbSessionHandler`), so a password change ends the user's other sessions, a reset ends all of them, and deleting an account ends its sessions (`DbSessionHandler::destroyForUser`). A password change or reset also revokes every linked plugin's token (`AuthService::changePassword()`, `resetPassword()`), and a plugin code not yet exchanged, so a plugin links again afterwards; deleting the account takes its tokens with it (`ON DELETE CASCADE`), as it does its readings, spreads and contact messages. A reset also turns password login back on. An ended session is never written back by a request that was under way. "Sign out of other devices" ends sessions only.
- **Always one way to sign in** (`SignInMethods`): password (set and not
  switched off), passkeys, Google. Switching password login off, deleting the
  last passkey or unlinking Google is refused (409) when it would leave none.
- **The password is chosen from the emailed link, not at sign-up.** `UserData::create()` makes an account without one, and `AuthService::activate()` sets it: whoever opens the link has the inbox, and a password typed at sign-up could be a stranger's, waiting for the address's owner to activate the account around it. Keep it so for any new way to make an account.
- **A new way in needs a recent sign-in.** Adding a passkey (`registerOptions()`) and linking Google (`?intent=link`) are refused unless the session signed in, or confirmed the password (`POST /account/confirm-identity`), in the last ten minutes (`Session::isIdentityConfirmed()`): a copied cookie must not become a lasting way in. A reset can drop every passkey and the Google link with it (`remove_other_sign_ins`). The two passkey ceremonies keep their challenges apart, since anyone may ask for a sign-in one. Both require user verification (fingerprint, face or PIN).
- **Password guesses** are counted before the password is checked (`RateLimiter::take()`, given back only by one that works, never cleared): 10 per address per 15 minutes and 50 per account per hour at sign-in, 10 per account per 15 minutes for the three places that ask for it while signed in.
- **A reading's password** has at least 8 characters when it is set (`ReadingInput::PASSWORD_MIN`); a shorter one from before is never asked to change, and still opens its reading. Besides 10 tries per address per minute at any reading, wrong ones at one reading are limited to 5 per address and 15 from every address together per 5 minutes (`ReadingController::unlockReading()`), counted as sign-in's are. Once the 15 are used up the right password waits too, or the limit would tell a guesser which one is right. So the window is short, and one address's share is a third of the whole: someone guessing alone shuts out only themselves, and it takes three addresses or more, kept at it, to hold up anyone else. The owner, and whoever has the reading unlocked in their session, are never held up.
- **A plugin's credentials end when they aren't used**: a linked account's token and a draw key stop working 180 days (`BearerToken::UNUSED_DAYS`, which the privacy page states) after their last use, or after they were made if they never were. Every request that sends one records the use, a draw while Turnstile is off included, so one in use never ends. `PluginTokenData` works a token's end out in the SELECT, for the lookup and for Connected Apps alike, and sends it as `expires_at`.
- No account enumeration: the stand-in passkey credential ids come from `PasskeyDecoys`, keyed by `<TAROT_DATA_DIR>/db/passkey-decoy.key` (created on first use). The sign-up and password-reset emails go out **after the response** under PHP-FPM (`Tarot\Utility\AfterResponse`, run by `public/api/index.php`), so neither answer waits on SMTP only when an address has an account; where a response can't be finished early (CLI, the dev server) they are sent inline. An admin's resend stays inline (it reports whether the email went). Signing up again with an email whose account was never activated sends a new activation link and changes nothing else.
- **Google sign-in** (`GoogleAccounts`): an account nobody activated becomes Google's alone, and the links that sign-up left stop working. `GET /auth/google?redirect=` waits in the session, and only a path on this site is gone on to (`RETURN_PATH`), else `/`.
- **An unlocked reading** is remembered in the session by a mark tied to its password, so changing the password ends every unlock. A guest's reading has no owner to ask, so its cards can be laid out for 24 hours after the draw and then no more (`Reading::isArrangeableBy()`, sent as `can_arrange`).
- **Who may make a reading** (`POST /readings/generate`, `POST /readings`; `ReadingController::refuseDraw()`): with Turnstile configured, a request with no signed-in user (session, or a linked plugin's `tg_pat_` token) needs a passed challenge (`turnstile_token`, from New Draw and Recreate Draw) or an unlinked plugin's **draw key** (`Authorization: Bearer tg_dk_…`). Keys come from the `/draw-key` page (Turnstile, then PKCE to the plugin's loopback listener: `POST /plugin/draw-keys/authorize` → `/token`), are stored hashed in `plugin_draw_keys`, open nothing but draws (their readings are guests') and are rate-limited per key and per address (`DrawKeyService`). Without Turnstile (dev, the tests, the end-to-end suite) nothing more is needed.
- `OriginGuard` middleware is CSRF defense-in-depth (rejects cross-origin
  state-changing requests). Added last so it runs outermost.
- CORS is **opt-in** via `APP_ORIGIN`.
- **The visitor's address** is what Apache puts in `REMOTE_ADDR`: the vhost's `mod_remoteip` takes Cloudflare's `CF-Connecting-IP`, trusted only from Cloudflare's ranges (`/etc/apache2/cloudflare-ips.txt`). The app never reads that header itself. `Tarot\Utility\ClientIp` gives the rate limiters `REMOTE_ADDR`, with an IPv6 client counted by its /64.
- Passkeys/WebAuthn via `lbuchs/webauthn`; optional Google OAuth.
- In production the DI container is compiled to disk and error detail is hidden.

### og.php (every page) and the Content-Security-Policy

Every page route is rewritten to `og.php`, which serves the built `dist/index.html`
with two things only a server can add (the shell is never cached, so this costs a
little PHP per navigation):

- **An enforced CSP with a fresh nonce per response**
  (`Tarot\Utility\ContentSecurityPolicy`). Cloudflare injects scripts into our pages —
  Bot Fight Mode's JS detection (an inline script that differs on every request) and
  the Web Analytics beacon — and stamps the header's nonce onto them, so `script-src`
  needs no `'unsafe-inline'`. `style-src` takes the same nonce and nothing inline
  either: Vite writes `nonce="__CSP_NONCE__"` on the shell's own tags (the boot
  loader's `<style>`, the entry script, its CSS) and a `csp-nonce` meta tag
  (`html.cspNonce` in `vite.config.ts`), and `og.php` stamps the response's nonce over
  the placeholder (`ContentSecurityPolicy::stampNonce()`). Code that adds a `<style>`
  element passes `cspNonce()` (`src/utils/cspNonce.ts`): TipTap's `injectNonce`, and
  Reka's own (its select and combobox viewports) through the `ConfigProvider` in
  `App.vue`. `:style` bindings go through the CSSOM and need nothing, and
  `renderMarkdown()` strips `style` attributes. A new third-party script host must be
  added to that class, or it is blocked.
  `CSP_MODE=report-only` in the live `.env` downgrades to report-only without a deploy.
  `/index.html` and `/dist/index.html` also go through `og.php` (a static copy would
  be a CSP-free bypass). `/api/docs` sends its own policy.
- **Share meta for `/reading/{id}`:** crawlers can't run the SPA, so the generic title
  and og:/twitter: tags are swapped for the reading's (never leaking a
  password-protected reading). Other pages get the shell exactly as built.

---

## 5. Frontend architecture

- **API access:** the framework-free client lives in `composables/apiClient.ts`
  (re-exported from `useApi.ts`, so import either). Pick by how much you need to
  know about failures:
  - `apiFetch<T>()` — returns the data or `null`; for "just give me the list".
  - `apiRequest<T>()` — returns a discriminated `ApiResult<T>` with `ok`, `status`, `error` (the problem's `detail`), the parsed `data` (a problem's own fields; `fieldErrors(result)` lists a failed validation's `errors[]`), and `networkError`. Use it when a caller must tell failures apart or show *why* something failed (`useUser` does).
  - `useAdminApi()` — Vue-aware admin wrapper. `get`, `post`, `put`, `patch` and `del` toast a failure; `getResult` and `sendResult` hand it to a page or form that shows its own. A read answered 401 goes to the login page and returns after; a change answered 401 stays on the page (§13). A delete answered 404 counts as done, since someone else got there first.

  Every request ends: one unanswered after a minute (three for a change), or whose answer can't be read, is a `networkError` failure, so no `loading` or `saving` flag can be left set.

  All paths are relative to `/api`; build bodies with `sendJson(method, body)` (or
  `sendForm(params)` for the two form-encoded reading calls). The backend answers a failure with problem details, and `ApiResult.error` carries its `detail`, with your fallback when there is none. Note
  `apiClient.ts` imports nothing local (so `useUser` can use it without an import
  cycle); the Vue-aware `useAdminApi` stays in `useApi.ts`.

  **A raw `fetch(` anywhere else is a lint error** (`tarot/api-client-only` in
  `eslint.config.ts`). Calls belong in a composable: `useReadings` (generate,
  custom, get, unlock, draw more, finalize, placement), `useSubmissions` (public
  deck / deck-system / spread submissions), `useAccount` (incl. sign out of
  other devices and the journal export links), `usePasskeys`, `useUserSpreads`,
  `useDecks`, `useContact`, `useUser`, `useCardFrequency`, `useDailyCards`.
- **Types:** `src/types/api.generated.ts` is **generated** from `backend/openapi.json`
  via `npm run gen:types` (openapi-typescript). `src/types/index.ts`
  re-exports every entity the API sends as a backend `Structure` from it (`User`,
  `Deck`, `Spread`, `CardReport`, …), so a PHP property change reaches the frontend
  types with no hand copy. So do the payloads a controller assembles itself once
  the spec names them as a schema (`ReadingView`, `UsageStats`, `DeckSystemWithCards`
  in `OpenApiSpec.php`). Only client-side shapes are written by hand there. The HTTP
  tests' `assertDocumented()` keeps the spec honest about what each endpoint sends.
- **Routing/guards:** `src/router/index.ts`. Route `meta` flags drive guards:
  `admin` (requires `is_admin`), `userOnly` (requires login),
  `userGuest` (redirect away if logged in). Page titles come from `meta.title`.
- **Session bootstrap:** `startup.ts` (`start()`, called by `main.ts`) asks `/auth/me` and installs the router only then when the address is a page with a guard, since installing it starts the first navigation; any other page doesn't wait. Only the server's own answer changes who the app takes for signed in: an outage or a dropped connection says nothing about the session. The router asks again at most once a minute. After a refusal, `useUser().sessionEnded()` says whether the session is what ended.
- **A page whose code can't be fetched** (a deploy replaced it, the connection dropped) reloads the app at its address once (`utils/pageReload.ts`), and failing that says so: a toast, or `StartFailed.vue` for the first page. The loading screen in `index.html` offers a reload by itself after 12 s, in CSS alone, for when the app's own script never arrives.
- **Answers that come late or not at all:** a page that shows one thing after another drops an answer to an earlier question (`ReadingView`'s `visit`, `useAdminList`). A failed load is never an empty list: `LoadFailed.vue` says it with "Try again", and a composable's list comes with its own flag (`decksFailed`, `spreadsFailed`, `userSpreadsFailed`) or is `null`. A save in flight can't be started twice. Deleting something already gone counts as deleted. `LoadingOverlay` leaves the navigation usable while a page loads, and covers it (`covers-nav`) only for a save.
- **Unsaved work:** `useUnsavedChanges` asks before a page with some is left, and its `confirmDiscard()` before a dialog with some closes. `useConfirm` holds one question at a time: a new question, or leaving the page, answers the open one "no".
- **Signed-out drawing:** `useDrawChallenge` holds the captcha for the pages that make readings, and brings it up when a draw is refused because the session ended. `useSignInReturn` carries `?redirect=` through every way of signing in or up.
- **Constants/storage:** keys live in `src/constants.ts` under the `tarot.`
  namespace.
- **Icons:** FontAwesome is self-hosted from the site's kit package (`@awesome.me/kit-91d12dd2d3`, whose four styles are classic solid and regular, duotone solid and brands; each style is a module, `@awesome.me/kit-91d12dd2d3/icons/<family>/<style>`) and registered in `src/fontawesome.ts`. Only the icons actually used are imported (tree-shakeable) and collected into a `byPrefixAndName` lookup; templates render them with the `<FontAwesomeIcon>` component, e.g. `:icon="byPrefixAndName.fas['house']"`. **Footgun:** if you use a new icon in a template without adding its import + `index(...)` entry here, the lookup is `undefined` and it won't render — always register it. An icon in a style the kit lacks has no module to import: the owner adds the style to the kit on fontawesome.com first, and the kit's new version comes in through npm. There are no CDN requests.
- **Styling:** Bulma utility classes + CSS custom properties (`--myst-*`) in `src/assets/tokens.css` (the palette source of truth, mapped onto Bulma's own variables). Layout and spacing come from Bulma's helpers (§13). The theme is dark only (`data-theme="dark"` on `<html>`). Stylelint's palette rule takes `tokens.css` as the token file, and this app's own rule also refuses any `rgb()` but pure white or black, so a tint is always `color-mix()` over a token. Text on a gold fill (an `is-link` button) is dark ink, as on the aqua primary (`--bulma-link-invert-l` in `tokens.css`): Bulma's white read at 2.4:1. The quietest text, Bulma's `.has-text-grey` (hints, empty states), reads `--myst-text-gray` (`tokens.css` overrides the class, as it does `.has-text-success/info/warning/danger`, which read the `--myst-*-text` tokens). **Every text color reaches WCAG 2.2 AAA, 7:1, on every surface it sits on**, a hovered `--myst-surface-3` included, and print has its own, darker values; field edges (`--myst-control-border`) and the focus ring (`--myst-focus-ring`, a solid 2px ring) reach 3:1. `contrast.spec.ts` holds every pair (§8) and the end-to-end suite runs axe's AAA rules on the main pages; a new color or pair goes into the spec, and one that can only reach AA is a dated exception in `docs/decisions.md`. The current page in the navigation is `is-active`, and underlined as well as lit (desktop and the mobile menu). Bulma is a modular build (`src/assets/bulma.scss`): only the modules in use, and only the dark theme's variables; a Bulma class that does nothing is probably a module that isn't imported (see that file's header).
- **Admin list pages** sit in `components/admin/AdminListPage.vue` (column width, back-to-dashboard link, `PageHeader` with an `#actions` slot) and use `AdminSearchField` for the search box; the view keeps its own tables. A page's lists come from `useAdminList`: the one given as `list` holds back the page's content until it has loaded once, and the frame says when that one or any of `alongside` failed. `useBusyRows` gives each row its own busy state, and `useEditDialog` runs an edit dialog: it stays open until its save is answered, and asks before unsaved work in it is lost.
- **Form errors** are `useFormErrors`: `check()` for what the page can tell is missing, `showRefusal()` for the server's answer, whose `errors[]` land beside their fields (`FieldError.vue`) and whose rest shows by the button. Bind `control('<field>')` on the input. A list of rows sized by a number goes through `useKeptRows`, so lowering the number keeps what the cut rows held.
- **Form labels:** the custom controls that take an `id` and put it on their focusable element are `BaseSelect`, `NumberField`, `ToggleSwitch`, `DeckComboBox`, `SpreadComboBox` and `MarkdownEditor`. A caption over a group (`SegmentedControl`, several inputs) or over `MarkdownEditor` is a `<span class="label" :id>` that the group or editor names with `aria-labelledby`.
- **Interactive UI (Reka UI):** dialogs, menus, popovers, tooltips, comboboxes,
  selects, switches, segmented controls, number fields, disclosures, pagination,
  and toasts are Reka UI headless primitives wrapped in shared components
  (`BaseModal`, `ConfirmDialog`, `DeckComboBox`/`SpreadComboBox`,
  `SegmentedControl`, `ToggleSwitch`, `Tooltip`, …); use these.
- **Heading font:** headings read the `--myst-heading-font` CSS var, set once in
  `tokens.css` to the self-hosted **Crucial** (`src/assets/fonts.css`,
  `public/fonts/`). (The old multi-font audition switcher was retired.)

---

## 6. Build, run, and test commands

Run from the project root. Shell is **PowerShell** on Windows; chain with `;`.

`Taskfile.yml` runs the same commands from the repo root: `task setup`, `task dev` (both servers), `task gen` (the spec, then the frontend's types), `task lint`, `task test`, `task check`, `task vuln`, and `task deploy` (everything: the backend and frontend in one upload, then the plugin when its version is new; `deploy:frontend`, `deploy:backend` and `deploy:plugin` deploy one each). `task db:seed` fills a new local database with made-up data (§7); `task db:pull` fetches a copy of the live one to look into a live problem, and `task db:clean` deletes it. `task lint:scripts` runs the shared `shared:lint:scripts`; the other shared tasks are `shared:lint:md`, `shared:repo:check`, `shared:version:check` and `shared:update`.

### Frontend (npm) — run from `frontend/`

```powershell
cd frontend
npm install            # install deps (needs the Font Awesome token in ~/.npmrc and the shared/ submodule — see below)
npm run dev            # Vite dev server :5173 (proxies /api and /assets to localhost:80)
npm run build          # production build to frontend/dist/
npm run preview        # preview the production build
npm run type-check     # vue-tsc on tsconfig.app.json + tsconfig.node.json (the root tsconfig only lists references)
npm run lint           # eslint . (flat config; TS + Vue SFCs, incl. template accessibility)
npm run lint:fix       # eslint . --fix
npm run lint:css       # stylelint (styles in .css/.scss/.vue; incl. the palette rule, §5)
npm run knip           # unused files, exports and dependencies (knip.ts)
npm run format         # prettier --write . (format:check is CI's check)
npm test               # vitest run (single pass)
npm run test:watch     # vitest watch mode
npm run test:coverage  # vitest + coverage; fails below the floor in vite.config.ts
npm run test:e2e       # Playwright: builds the SPA, then the end-to-end suite on it and the real API (§8)
npm run test:api       # thousands of made-up requests to the real API, from openapi.json (§8; needs uv)
npm run gen:types      # regenerate src/types/api.generated.ts from backend/openapi.json
npm run gen:check      # gen:types, then fail if the committed api.generated.ts differs (CI)
```

> **The Font Awesome token goes in `~/.npmrc`** (`//npm.fontawesome.com/:_authToken=…`). `frontend/.npmrc` maps the `@fortawesome` and `@awesome.me` scopes to that registry and sets `install-links=true`. CI writes the token from the `FONTAWESOME_NPM_TOKEN` secret.
>
> **`@jwill89/lint-web` and `@jwill89/test-a11y` install from the submodule** (`file:../shared/lint/web`, `file:../shared/test/a11y`).

### Backend (composer / php) — run from `backend/`

```powershell
cd backend
composer install       # install PHP deps
composer dev           # PHP built-in server on :80, document root public/, via dev-router.php (the API backend)
composer test          # run PHPUnit (auto-discovers backend/phpunit.xml)
composer test:coverage # PHPUnit + coverage; fails below 95% of lines or 88% of methods (shared/test/php/coverage-check.php)
composer stan          # PHPStan static analysis (backend/phpstan.neon, level 8, --memory-limit=512M baked in)
composer lint          # php-cs-fixer check (the code style CI enforces)
composer lint:fix      # php-cs-fixer fix (apply it)
composer rector        # Rector: current PHP idioms, dead code out (rector.php); rector:check lists without changing
composer deps:check    # composer-unused + composer-require-checker (every package used, every use declared)
composer normalize     # composer.json key order/format
composer normalize:check # the same with --dry-run: fails if composer.json isn't normalized (CI)
composer docs          # regenerate backend/openapi.json from the swagger-php attributes
composer docs:check    # docs, then fail if the committed openapi.json differs (CI)
composer migrate       # run the pending migrations (db/migrations/) on Paths::database() (§7)
composer migrate:status # which migrations have run there
composer seed          # fill a new local database with made-up data (§7)
php scripts/dump_schema.php # regenerate db/schema.sql from the migrations (§7)
vendor\bin\phpunit     # run PHPUnit directly
```

> PHPStan runs the shared level 8 (`shared/lint/php/phpstan.neon`, which `phpstan.neon` includes) with `phpstan-phpunit` beside the shared rule sets, loaded by `phpstan/extension-installer`. The baseline (`phpstan-baseline.neon`) holds one pre-existing finding; regenerate it with `composer stan -- --generate-baseline`.

To serve the full app locally, run **two processes in two terminals**: from
`backend/` run `composer dev` (the PHP backend on port 80) and from `frontend/` run
`npm run dev` (the Vite SPA on :5173); `task dev` starts both. The Vite proxy forwards `/api` and `/assets`
to `http://localhost:80`, where `dev-router.php` reproduces the production `.htaccess` routing (`/api/*` → `public/api/index.php`, files under `/assets/*` served from `public/assets`, except that a card `composer seed` drew comes first) for PHP's built-in server, which has no `.htaccess`. Any PHP host serving `backend/public` on port 80 (e.g. Apache) works too. The seeded decks' cards need nothing in `backend/public/assets`; the site's own pictures (the logo, the lightbox arrows) come from there, where each backend deploy keeps a copy of the live artwork up to date.

> **swagger-php is dev-only on purpose.** PHP never loads an attribute's class
> unless something reads the attribute, and only `composer docs` (and
> OpenApiSpecTest) do, so production runs without the package; nothing at runtime
> calls `OpenApiSpec::builder()` or loads `RequireStructureProperties`, and
> deploy.ps1 doesn't ship `bin/`. `composer-require-checker.json` whitelists its
> symbols by name (the tool matches exactly); a new `OAS\*` attribute type fails
> `composer deps:check` until it is added there. So is `fastcgi_finish_request`,
> which PHP-FPM itself provides (no package or extension declares it).
>
> **Gotcha — don't `import` files under `/assets` in Vue.** `/assets` is proxied
> to the PHP host, so referencing e.g. the brand logo as `<img src="/assets/...">`
> would make `@vitejs/plugin-vue` compile it into an asset-module import that
> returns raw image bytes (not JS) and blanks the app. Bind it as a runtime
> string instead (`const brandLogo = '/assets/favicon.png'`; `:src="brandLogo"`).

### Always do after changes

- Before a change is done, `task check` passes: it runs what CI runs, in CI's order (the generated files, then lint with the shared docs checks, the specs' type-check, every test with its coverage floor, the plugin's tests and the audits at once, then the end-to-end suite). Log it to a file and read the failures.
- While working, the narrower checks: after **frontend** TS/Vue, `npm run type-check`, `npm run lint`, `npm run lint:css` (styles), `npm run knip` and the relevant `npm test` specs; after **backend** PHP, `composer test`, `composer stan`, `composer lint` and `composer rector:check` (after touching `composer.json`, `composer deps:check` and `composer normalize`); after a route or response shape, `task gen`; after the **plugin**, `task test:plugin`, `task preview:plugin` (look at the pictures) and `task lint:plugin`.
- After editing **`scripts/*.ps1`**: `task lint:scripts`, which runs `shared:lint:scripts` (`shared/lint/pwsh/Invoke-ScriptLint.ps1`: PSScriptAnalyzer with the shared settings on every tracked PowerShell file; CI's `scripts` job runs the same script). Install PSScriptAnalyzer once with `Install-PSResource PSScriptAnalyzer -Version 1.25.0 -Scope CurrentUser -TrustRepository`. The deploy script needs PowerShell 7.6 (`pwsh`). Shell the deploy runs on the host is replayed in WSL Ubuntu (`wsl.exe -d Ubuntu -u root --exec bash …`), never Git Bash, and an Apache test runs on a copy of `/etc/apache2` on spare ports.
- After editing **Markdown**: `task shared:lint:md` (part of `shared:docs:check`, CI's `docs` job).

### Deployment

The site runs on a DigitalOcean droplet: Apache on the event MPM and **PHP 8.6 FPM**, in a pool of the site's own (`deploy/php-fpm.conf`). The pool, the migrations, the retention job and the backups run as one locked account no other site uses (the `ServiceUser` setting). It owns the database's folder, `public/assets` and its own temporary folder (`<DataDir>/tmp`, where the rate limits' counts and the compiled DI container live); the code, the SPA and the plugin repository are root's, so a hole in the app can't change the app. It lives in one folder (the `WebRoot` setting): the PHP code, `vendor/` and the scripts, beside `public/`, which is Apache's document root and holds `og.php`, the API's front controller, the built SPA (`dist/`), the plugin repository (`plugin/`) and the images (`assets/`). The `.env` and the database live in the private data folder (`DataDir`, `TAROT_DATA_DIR`, §9). OPcache re-checks files every 2 s, so a deploy needs no FPM reload; The vhost sends every `.php` request to the pool, and reads no `.htaccess` in `public/assets`, which the site writes: one there could send a request to another site's pool. `SetEnv TAROT_DATA_DIR` in the vhost reaches FPM, where `.htaccess` `php_value` lines would be ignored (there are none). [`docs/ops.md`](docs/ops.md) is the runbook for the live site: host setup, backups and restores, the production-only checks, each release's upgrade steps, rolling back, logs and retention.

`scripts/deploy.ps1` is built on shared-tooling's **SharedDeploy** module (`shared/deploy/pwsh`, whose README describes each function) and needs PowerShell 7.6 and PuTTY's `plink` 0.85 or later, with the key loaded into Pageant first if it has a passphrase. The deploy config names its SSH user (`VpsUser`, with no default); the backend steps run `runuser` and install cron and systemd files, so that user needs root's rights.

```powershell
.\scripts\deploy.ps1                    # both (default): backend, then frontend, in one upload and one remote run
.\scripts\deploy.ps1 -Target frontend   # npm build + public/dist swapped in by renames
.\scripts\deploy.ps1 -Target backend    # PHP code built whole on the droplet, DB snapshot, swap, then phinx migrate, the PHP-FPM pool and the cron file
.\scripts\deploy.ps1 -Target plugin     # build the plugin (Release) + publish to its custom Dalamud repo (§12)
.\scripts\deploy.ps1 -Force             # the release again, though the droplet runs it
.\scripts\deploy.ps1 -Preview           # try the working tree, untagged, stamped preview-<date-time>
.\scripts\deploy.ps1 -Target backend -NoAssetSync # don't bring the copy of the artwork up to date afterwards
.\scripts\deploy.ps1 -PullDb            # no deploy: a copy of the live DB, secrets cleared, in the temp folder (task db:pull)
```

Settings resolve from the parameter, then `$env:DEPLOY_*`, then the gitignored `scripts/deploy.config.ps1` (copy `scripts/deploy.config.example.ps1`; `-ConfigPath` names another file): `VpsHost`, `VpsUser` (no default: it must be set somewhere), `KeyPath`, `WebRoot` (the site's folder), and `SiteUrl`, the public address the smoke check fetches and the plugin's download links are built from (default `https://tarotgen.io`). A backend or frontend run also needs `DataDir` (the private data folder, `TAROT_DATA_DIR`, which the vhost, the cron file and the migrations name; this project's own setting), `ServiceUser` (the account the site runs as) and the vhost's `ServerAdmin` and `CertName` (the folder under `/etc/letsencrypt/live` whose certificate covers every name), with no defaults, and takes the optional `ServerName` (the host of `SiteUrl` unless set; it also names the vhost file) and `ServerAlias` (more names, space-separated). `-NoBackup` removes the rollback copies once the run succeeds on the host, so a failed smoke check then only stops the run; the database snapshot is still taken. `Get-Help .\scripts\deploy.ps1 -Full` walks through the whole run.

The deploy **never** uploads the server-side data: the `.env`, the database, `public/assets` or the retired one-off scripts in `db/`. Nothing it ships outside `public/` is reachable by URL, so the `.htaccess` refuses only dotted names and the rollback copies (`dist.old`, `plugin.old`).

**One archive, one connection, one remote run**, as the shared module does it (Windows `tar.exe`, ustar; `plink -share`). Every command rides the one held connection; an upload or download of 1 MB or more (the archive, the artwork's sync, a `-PullDb` copy) takes a connection of its own for speed, and a reconnect after a drop takes one more. The module opens at most four in any 30 s, which keeps the run under the droplet's `ufw limit ssh` (6 connections in 30 s). The archive streams to the SSH user's home, and the remote run takes each target's step, API first:

- **the vhost** (`deploy/apache-vhost.conf`, filled from the settings when the archive is packed) goes in with the first of the backend and frontend steps, before that step changes anything. SharedDeploy installs it as `/etc/apache2/sites-available/<ServerName>.conf` where it differs (the previous kept as `.conf.old`), enables it, and disables every other enabled site serving its names, such as certbot's `-le-ssl` file; those stay in `sites-available`. It tries Apache with the change on a copy of its config first and refuses, changing nothing, if Apache would; Apache reloads once the rest of the run has succeeded, and a rollback puts the file and those sites back. Its port-443 site carries HSTS and the two lines that take the visitor's address from Cloudflare. Nobody edits the vhost on the host: a change goes in the template.
- **backend:** the database and the host's tools (`composer`, `php`, `sqlite3`, `gzip`, `runuser`) are checked first, then that the site's account has a group of its own, can read the `.env`, and owns the database and the images. The new code is built whole in `.deploy/next`: the upload, a copy of the live `vendor/` (only if it is root's throughout) with `composer install --no-dev --optimize-autoloader --no-plugins --no-scripts` run on it (as root, so nothing in `vendor/` may run; every deploy, so new code never runs on an old vendor; starting from the copy, it fetches only what `composer.lock` changed), the retired scripts in `db/` carried over (§7), and the folders of `public/` the backend doesn't ship (`dist`, `plugin`, `assets`) carried over as **hard links** (`cp -al`): nothing is copied, and the live ones stay as they are until the swap. Then the database is snapshotted (below) and every entry swapped in by renames, the previous ones kept in `.deploy/backend-prev`. Then, from the site's folder, `runuser -u <ServiceUser> -- env TAROT_DATA_DIR=<DataDir> php vendor/bin/phinx migrate`; if it fails, the previous code goes back, and Phinx's message, the snapshot and the exact `gunzip -c` command that restores it are printed (the database itself is never put back automatically). Then SharedDeploy's `Install-HostConfig` installs the PHP-FPM pool from `deploy/php-fpm.conf` and `/etc/cron.d/tarotgen` from `deploy/tarotgen.cron` (filled from `WebRoot`, `DataDir` and `ServiceUser` by `Expand-DeployTemplate`) where they differ, their previous copies kept in `/var/lib/shared-deploy/tarotgen`; the pool must answer on its socket.
- **frontend:** `public/dist` swapped in by renames, the previous kept as `public/dist.old`. A frontend or plugin run on a site with no `public/` or no pool yet refuses before anything changes.
- **plugin:** refuses a version not higher than the published `repo.json`'s (checked here before the build, too), then swaps `public/plugin` in, the previous kept as `public/plugin.old`.

**The snapshot** before the migrations is `<DataDir>/db/tarotdb.db.pre-<yyyyMMdd-HHmmss, UTC>.gz`, written as the site's account: `sqlite3 .backup` to a partial file, `PRAGMA integrity_check`, gzip, `gzip -t`, then the rename; the newest three are kept, for 14 days at most. It is taken before the swap, so a snapshot that fails changes nothing.

**The smoke check** then fetches the site from this machine, through Cloudflare, each request carrying SharedDeploy's own fresh `?deploy=` token (`Invoke-SmokeCheck`) so no edge-cached answer stands in for the origin's. With the backend, `/api/decks` must list a deck (the API and the database answer). `/` must answer; with the frontend it must name this build's entry script (`-EntryScript`), which must load. With the plugin, `repo.json` must carry this release's `?v=`. If a check fails, what the run changed goes back, the plugin and the frontend first, then the code, the pool and the cron file (`Restore-HostConfig`). The database stays as the migrations left it, and the snapshot's restore line is printed.

**After it passes**, a backend deploy takes two more steps on the same connection: the daily backup timer is installed, or found unchanged (`Install-BackupTimer`; ops.md, Backups), and unless `-NoAssetSync` the copy of the artwork (`public/assets`: the card scans and the site's own pictures, all public, 5 GB and over the size the host archives) is brought up to date in `backend/public/assets` (`Sync-LiveFolder`, fetching only what is new or changed and leaving out the WebP copies the site derives). No visitor's file is ever stored in that folder, and keep it so: a deploy copies it.

**The live database stays on the host.** Development runs on made-up data (§7), and a deploy fetches none of it. For a problem nothing else shows, `task db:pull` (`-PullDb`) fetches a copy whose secrets `scripts/blank-live-copy.sql` cleared on the host first, into the temp folder and never the repo; ops.md ("Looking into a live problem") says how to run the site on it. A column that could sign someone in, reach them or be used against another service is cleared in that file: `BlankLiveCopyTest` fails when a new one whose name says so is neither cleared nor on its short list of reasons.

**Automation.** `.github/workflows/ci.yml` calls shared-tooling's reusable workflows at the release the submodule holds:

- `frontend` (`web.yml`): an `npm audit` of what ships, then `gen:check`, `type-check`, `lint`, `lint:css`, `knip`, `format:check`, `test:coverage` and `build`, and the specs' type-check under `tsconfig.vitest.json`;
- `backend` (`php.yml`): `audit`, `validate`, `docs:check`, `normalize:check`, `deps:check`, `lint`, `rector:check`, `test:coverage` (pcov) and `stan`, and Psalm's taint analysis (`taint-source`; `task shared:php:taint` in `task lint:backend`), which fails where something a request brings reaches SQL, a file or a page unchecked;
- `e2e` (`e2e.yml`, after those two): the Playwright suite, then the attack on the API (§8);
- `plugin` (`dotnet.yml`): the plugin and its preview built in Release with warnings as errors, the tests, and `dotnet format` (§12);
- `scripts` (`pwsh.yml`): PSScriptAnalyzer on every tracked script;
- `docs` (`docs.yml`): markdownlint, `.editorconfig`, `.gitattributes` and `CLAUDE.md` against `shared/repo`, every workflow ref against the submodule's release, and the CHANGELOG's compare links;
- `osv` (`osv.yml`): OSV-Scanner over every lockfile and requirements file.

TarotGen's own `release` job waits for all seven. `plugin.yml` only packages the plugin (`latest.zip` + manifest, kept a week) when `plugin/`, `shared`, `.editorconfig` or the workflow itself changes. `.github/dependabot.yml` opens weekly grouped updates for npm, Composer, NuGet, the card-scan script's Python requirements (`uv`) and Actions; it skips TypeScript's major, vue-tsc 3.3.14 and the majors of the tools `lint/web` owns, and Composer's `conflict` holds PHPStan (§10). `FONTAWESOME_NPM_TOKEN` is also a **Dependabot** secret, for its npm job and for CI on its pull requests. The Font Awesome registry is declared there with no `scope:`, because with one Dependabot writes its own `.npmrc`, which loses `install-links=true`. `.github/workflows/scan.yml` runs `osv` on its own every Monday, so an advisory against a lockfile no one has changed still shows between pushes.

**A release with a migration** needs nothing by hand: the backend deploy snapshots the database and runs `phinx migrate` as above (§7, §10 "Schema changes"). A release that needs a step beyond the deploy lists it in `docs/ops.md` under `Upgrading to x.y.z`, and its CHANGELOG entry points there.

**Backups and retention** are in [`docs/ops.md`](docs/ops.md): the daily database copy (`tarotgen-backup.timer`, 10:00 UTC, 3 days kept on the host and 28 off it), the snapshots, the artwork's copy, the restore commands, and retention (`/etc/cron.d/tarotgen`, 10:30 UTC, only once that day's backup exists: guest readings older than 365 days or past the expiry a guest chose, contact messages older than 365 days, unredeemed draw-key codes, then `ANALYZE`). The retention windows and the backups' period are stated on the privacy page (`PrivacyPolicyView.vue`, "Data Retention"); `PrivacyPolicyView.spec.ts` checks them against `retention.php` and the deploy's `Install-BackupTimer -Keep` and `-SnapshotDays`. The 28 days the page promises are the most any copy may be kept, on the host or off it.

---

## 7. Database

- Single SQLite file at `Tarot\Config\Paths::database()`: `<TAROT_DATA_DIR>/db/tarotdb.db` in production, `backend/db/tarotdb.db` locally. `Tarot\Database\Connection` (a PDO singleton) opens it with the shared pragmas (`trusted_schema=OFF` among them, which `MigrationAdapter` sets on Phinx's own connection) and never creates it, so a mis-set `TAROT_DATA_DIR` is an error.
- **Schema changes are Phinx migrations** (`robmorgan/phinx`, since 2026-11-06), in
  `db/migrations/` (committed), run in order and recorded in the DB's `phinxlog`
  table. `phinx.php` points Phinx at `Paths::database()`, so `TAROT_DATA_DIR`
  picks the same file for the site, the scripts and the migrations; it opens the
  file `mode=rw`, so like `Connection` it **never creates a database** (a wrong
  path is an error). `composer migrate` runs what is pending, `composer
  migrate:status` lists what has run.
- **A new local DB** is `task db:seed` (`composer seed`, `bin/seed.php`): it makes the file, migrates it, fills it with made-up data through the app's own classes and checks, draws the decks' cards into `db/seed-assets`, and prints how to sign in. The random seed is fixed, so every run makes the same data. It refuses a database that already holds any, and any `.env` but one with `APP_ENV=development`. A new page or field gets something in it there, and `SeedTest` holds the counts. For an empty DB instead, create an empty file (`New-Item db/tarotdb.db`), then `composer migrate`.
- **The baseline** (`20261106000000_baseline.php` + its frozen `.sql`) is the schema
  the old one-off scripts had built, which production has. On an empty DB it
  builds it, seeds included. On any other DB it checks that every table and index
  it defines is there as defined (layout and identifier quotes aside), changes
  nothing and is recorded as run; anything else (a partly migrated or drifted DB,
  another app's DB) is **refused** with a list of what is missing or different,
  and nothing is recorded. A local dev DB that missed one of the old scripts gets
  that refusal: bring it up with the old script, or start from an empty file.
  `20261106000001_drop_retired_tables.php` then drops the share-relay and
  changelog tables `IF EXISTS` (AUDIT §2.1, §9.13; the docs say production
  already lost them, so there it does nothing).
- **Adding a migration:** `vendor\bin\phinx create AddThingToReadings` writes
  `db/migrations/<UTC timestamp>_add_thing_to_readings.php` with an empty
  `change()`. For SQL, replace it with `up()` (`$this->execute(...)`) and a
  `down()` where the change can be undone, else have `down()` throw
  `IrreversibleMigrationException`. Each runs in one transaction, so one that throws leaves nothing
  behind. Phinx's connection has foreign keys **off**, and `PRAGMA foreign_keys`
  can't change inside the transaction: a table rebuild (create, copy, drop,
  rename) must end with `PRAGMA foreign_key_check` and throw if it returns rows.
  Then run it (`composer migrate`), regenerate `db/schema.sql` (below) and commit
  both. Test it against a DB built from the old `schema.sql`
  (`tests/Unit/Database/BaselineMigrationTest.php` shows how).
- **`db/schema.sql` is generated, never edited:** `php scripts/dump_schema.php` runs
  every migration on an empty throwaway DB and writes what they built (objects in
  creation order, then each table's seed rows). It never reads your local DB, so
  local drift can't leak into it. The tests load it; `SchemaTest` fails when it
  isn't exactly what the migrations build.
- **On the droplet** the backend deploy runs them, after its snapshot (§6 "Deployment"): from the site's folder, `runuser -u <ServiceUser> -- env TAROT_DATA_DIR=<DataDir> php vendor/bin/phinx migrate`.
  By hand, run the same line after a backup (`sudo systemctl start
  tarotgen-backup`); `TAROT_DATA_DIR` also comes from `/etc/environment` in SSH
  sessions, but pass it explicitly anywhere else.
  The database's own user, which anything that writes in its folder runs as, is the site's account (`ServiceUser`).
- The old one-off scripts (`db/migrate_*.php`, `add_*`, `drop_*`, plus
  `check_state.php` and friends) stay where they are, gitignored, locally and in
  `<WebRoot>/db/` on the droplet. They are retired: the baseline is their end
  state, and nothing new goes there. The live `tarotdb.db` remains the source of
  truth for *data*, so treat it as precious and back it up before migrating.

---

## 8. Testing conventions

- **Frontend (Vitest):** specs are named after the unit. The setup file, `vitest.setup.ts`, stands in for `scrollIntoView`, pointer capture, `ResizeObserver`, `scrollTo`, and the Clipboard and Credential Management APIs. Composables and utils are tested as units; components and views with `@vue/test-utils` through `src/__tests__/helpers/app.ts`: `mountWithApp` (as `main.ts` mounts: the global FontAwesome components and a router on the real route table, `src/router/routes.ts`, without the guards; attached to `document.body`, where Reka portals dialogs, tooltips and combobox lists, so query `document.body` for those), `afterEach(cleanup)`, `stubApi({ 'GET /decks': { body: [...] } })` (an unexpected call fails the test, so a spec states every call its view makes), `testUser` and `signIn`. The module-level state to reset in `beforeEach` is the signed-in user, toasts and favorites. `npm run test:coverage` fails below the floor in `vite.config.ts`.
- **End-to-end suite (Playwright, `npm run test:e2e`, CI job `e2e`):** 36 tests on the built app and the real API, each finding things by role or label. `e2e/pages.spec.ts` opens each of the main pages by its address, checks its heading and what the server sent for it, and requires it to pass axe at WCAG 2.2 AA with axe's AAA rules added (`[...WCAG_22_AA, 'wcag2aaa']`, `@jwill89/test-a11y`) with no page error or CSP refusal (`e2e/breakage.ts`). `e2e/policy.spec.ts` holds the CSP in force, `e2e/smoke.spec.ts` draws a reading as a guest, reports a card and finds the report as admin, and `e2e/recovery.spec.ts` breaks what is around the app (a new tab, a slow or lost answer, a file a deploy replaced, an ended session, blocked storage) and checks there is a way on. A failure a page can meet that needs a real browser goes there; the rest is the page's own spec, where `holdAnswer(api, 'GET /readings/abc')` holds an answer back until the spec lets it go. Every spec takes its `test` from `e2e/fixtures.ts`, which holds every answer from the site to the shared security check (`watchSecurity`: its headers, no server version or error detail, safe cookies). `playwright.config.ts`
  spreads shared-tooling's `playwrightDefaults`. Its web server builds the SPA (`vite
  build`, so no `npm run build` first), runs `e2e/server/prepare.php`, then
  starts PHP's built-in server on `127.0.0.1:8123` with `e2e/server/router.php`
  (`backend/public/.htaccess`'s routing and headers: the SPA through `og.php` and its CSP, `/api`
  through the Slim app). `prepare.php` makes a throwaway `TAROT_DATA_DIR` in the
  OS temp dir (`tarotgen-e2e`; it refuses a path inside `backend/db/`) with a
  `.env` and a database the migrations build, seeded with a deck system, a deck,
  a spread, a guest's reading and an admin, and copies `dist/` to
  `backend/public/dist/` (gitignored), where `og.php` reads the shell. The server runs
  with `expose_php` off, as production's pool does, and `sys_temp_dir` inside that data dir, so the file-backed rate limiters
  start empty each run (earlier local runs can't trip them).
- **Attack on the API (`npm run test:api`):** `e2e/api.attack.ts` hands `openapi.json` to shared-tooling's `attackApi`, which has Schemathesis send every operation thousands of made-up requests for a minute, as a visitor, two readers who may not see each other's things, and an admin. It fails on a 5xx, a missing sign-in check, one reader's things given to the other, an answer's undocumented field, input the document rules out being taken, and an error's detail. So a request body documents every field, its limits and whether null is taken, as the code has them. `ATTACK_SEED` makes other requests and `ATTACK_SECONDS` more of them.
  `e2e/server/attack-server.ts` runs eight of PHP's built-in servers (each takes one request at a time) behind one port, `127.0.0.1:8124`, with mail, Google and Turnstile unset, on a data directory of its own (`tarotgen-attack`) that `prepare.php --api-only` makes, so it can run beside the end-to-end suite. `e2e/server/attack-router.php` turns a PHP warning into a 500, and keeps card images in that directory, away from `public/assets/decks`.
- **Contrast (`src/__tests__/contrast.spec.ts`):** builds the live theme on each run (compiles `src/assets/bulma.scss`, then lays `tokens.css` and `bulma-helpers.css` over it, print's `@media print` block included), resolves `var()`, `calc()`, `hsl()`/`rgb()` and `color-mix()` as the browser does, and holds about 200 pairs to their level: text 7:1 (large text 4.5:1), field edges, the focus ring, selected states and state icons 3:1. A pair that can only reach AA goes in its `exceptions` map with a dated line in `docs/decisions.md` (none today), and a `--myst-*` color token in no pair fails it. A new color or a new pair is added there.
- **Backend (PHPUnit):** namespace `Tarot\Tests\`, two suites (`phpunit.xml`), run under `date.timezone=Pacific/Kiritimati` (UTC+14).
  - `tests/Unit/` — one class at a time. Service-layer tests pass an **in-memory
    SQLite PDO** to Data classes for isolation.
  - `tests/Http/` — whole requests through the real app: extend `HttpTestCase`,
    which builds `api/app.php` on an in-memory database loaded from
    `db/schema.sql` (foreign keys on) and acts as one browser, carrying the
    session id from request to request (sessions really are stored, by
    `DbSessionHandler`). Helpers: `get`/`post`/`request`, `assertJsonResponse`,
    `createUser` + `signInAs` (no password hashing), `service()` for the
    container, `rows()` for what landed in the DB, `setEnv()`, `postMultipart()`,
    `interleave($table, $other)` with `assertInterleaved()`, which puts another
    request's write just before this one's, and
    `assertDocumented()` — the payload matches the response schema in the
    committed `openapi.json` (no missing or undocumented fields, nested schemas
    included). Env is blanked per
    test (no SMTP, Turnstile or OAuth; not production) and each test gets its own
    client IP for the file-backed rate limiters. `RouteGuardsTest` calls every route
    as a stranger and as an ordinary account; a new one that isn't an admin's is
    named in its lists, or it fails.
    `replaceService()` swaps in a stand-in for something that talks to the outside
    world (Google, SMTP) before the first request.
  - `tests/Unit/Database/` runs the real migrations (`Tarot\Database\Schema::migrate()`,
    phinx.php's settings) on scratch files: `SchemaTest` holds `db/schema.sql` to
    what they build, `BaselineMigrationTest` holds the baseline to leaving a DB
    built from `schema.sql` exactly as it was, and to refusing a partial one.
  - `composer test:coverage` (CI) fails when line or method coverage drops below
    the floors its last command passes to shared-tooling's
    `shared/test/php/coverage-check.php` (`--lines=95 --methods=88`, in
    `composer.json`); locally it needs Xdebug or pcov.

---

## 9. Configuration / environment

- Copy `.env.example` to `.env` and fill in values. Loaded by `Tarot\Config\Env` in `public/api/index.php` and `public/og.php` from `Tarot\Config\Paths::envFile()`.
- **`TAROT_DATA_DIR`** (process/Apache environment, not `.env`) names the private directory holding `.env` and `db/tarotdb.db`. In production it is the deploy config's `DataDir`, outside the site's folder, set by `SetEnv` in the Apache vhost (web), `/etc/environment` (SSH sessions) and `/etc/cron.d/tarotgen` (cron), the last two filled from the same setting. Unset locally, where it falls back to `backend/`.
- Read a setting through `Tarot\Config\Env`, never `getenv()` directly; only `Paths` reads `TAROT_DATA_DIR` from the process environment.
- Key vars: `APP_ENV` (`development`/`production`, case-insensitive),
  `APP_ORIGIN` (CORS), `APP_URL` (links in emails), `SMTP_*` / `MAIL_*`
  (transactional email), `GOOGLE_CLIENT_ID/SECRET/REDIRECT_URI` (optional
  OAuth), `CLOUDFLARE_TURNSTILE_*` (login and contact form, optional),
  `PROTECTED_ADMIN_EMAILS` (comma-separated accounts no one can demote or
  delete; set it on production).
- When `APP_ENV=production`: detailed errors are hidden, the session cookie is Secure and named `__Host-tarotgen`, and the DI container is compiled.
- `MAIL_FROM` defaults to `SMTP_USER`, then to `noreply@` the host of `APP_URL` (`Mailer::fromAddress()`).
- When SMTP is unconfigured outside production, the activation link is returned
  in the API response so sign-up still works in dev.

---

## 10. Conventions & expectations for changes

- **Tests:** coverage is held high on purpose (AUDIT §8: ~96% of backend lines, ~97% of frontend lines), with the floors in `vite.config.ts` and `backend/composer.json` (`test:coverage`). A route's HTTP test (`tests/Http`) checks its success path with `assertDocumented()`; a frontend spec mounts through the helpers in `src/__tests__/helpers/`. A change on the core path (draw → reading → lightbox → report → admin) updates `e2e/smoke.spec.ts`.
- **Versioning starts again from 5.0.0** (2026-10-28). The version lives in `frontend/package.json`, and the bump follows the guide's [docs-and-agents.md](shared/standards/docs-and-agents.md) ("Choosing the bump"). The admin dashboard's version tag shows `CHANGELOG.md`, read in at build time (`virtual:changelog`, `utils/changelog.ts`); the changelog table, page and API were retired in 5.4.0.
- **Refusals** use the guide's statuses. The cases here: a 404 for another user's reading or personal spread and for a pending deck, a 403 for a protected admin, and a 409 for a taken name, a change that would leave no way to sign in, a reading that changed since it was read, or a deck system that decks use. A failed validation is a 422 listing each field in `errors`, and a value over a limit is refused, never cut or moved into range (the one exception is in §13); 400 is only for a body that isn't a JSON object or a form or query string that isn't UTF-8, and for the plugin's token exchanges, whose `invalid_grant` RFC 6749 makes a 400. A signed-in user without the role gets 403 (a non-admin on `/admin/*`), as does a wrong password on a locked reading or a wrong current password. The frontend shows the problem's `detail` (`ApiResult.error` from action composables), with field errors inline.
- **Decided security rules** (2026-10-28; AUDIT "Open from §8"), to keep when adding features: personal data (readings, personal spreads, tokens, passkeys) is reachable only by its owner, and unapproved submissions only by admins (`AdminAuth::sessionIsAdmin()`). A new public form or auth endpoint gets a `RateLimiter` and, when configured, Turnstile, as login and contact do; the privacy page names every page using Turnstile (`PrivacyPolicyView.spec.ts` checks). Making a reading without a signed-in user needs Turnstile or a plugin draw key (§4, "Who may make a reading"; no bypass for anything else). A reading's journal fields (`question`, `querent`, tags) reach only its owner — never a shared or locked payload, an export of anyone else, or og.php's share meta (`ReadingShareMeta`). A **private** reading (`readings.is_private`; "password" is still just `password_hash`, and `visibility` is worked out in the SELECT) and an **expired** guest reading (`expires_at`) are a 404 to everyone but the owner, with generic share meta.
- **Schema changes** are Phinx migrations, made as §7 says and run by the backend deploy (§6 "Deployment"). Seed rows a fresh database needs, such as the starting `spread_categories`, go in a migration too.
- **Product boundaries (the owner's, after talking with practitioners):** the
  site is a tool for readers — no card interpretations and no AI readings.
  Reversals are an **on/off toggle**, never a rate or percentage setting:
  choosing a rate takes the spirit out of the draw, and the draw already models
  a physical "cut and turn" (`ReadingService::cutAndTurn()`), so reversals come
  in realistic runs (AUDIT §9 "Declined").
- **Held or deferred on purpose — leave them unless the reason is gone:** TypeScript stays on 6 until `vue-tsc` supports TypeScript 7.1; `sass-embedded` stays on 1 until Vite accepts 2 (its peer range is `^1.70.0`; `bulma.scss` already compiles to the same CSS on 2.2.0); `scrollBehavior` stays until vue-router's `ScrollRestoration` leaves `vue-router/experimental` (and Back should then restore position — the owner's call); favoriting from the keyboard inside the deck/spread combobox lists is an open design question (AUDIT §6.1).
- **Match existing patterns.** New backend resource? Add a `Structure`, `Data`,
  `Repository`, optional `Service`, a `Controller` extending
  `AbstractController`, a route group in `api/app.php`, and a `tests/Http` test
  for its status codes and auth. New frontend feature?
  Add a `use*` composable + view/component and a route with appropriate `meta`.
- **Layer discipline:** controllers don't touch SQL; SQL lives only in `Data`.
- **Time** comes from `Tarot\Utility\Clock` (`now()`, `in($seconds)` for expiries, `today()`), which writes UTC, never from `date()`. A timestamp is stored, compared and sent in one form, RFC 3339 in UTC to the second (`2026-11-07T09:18:09Z`, `Clock::FORMAT`), in a `DATETIME` column with `CHECK (col IS strftime('%Y-%m-%dT%H:%M:%SZ', col))` and, for a default of now, `DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))`; a date alone is a `DATE` column (`daily_cards.day`) with `CHECK (day IS date(day))`. SQL never uses `CURRENT_TIMESTAMP` or `datetime()`: a bound comes from `Clock` or from `strftime` in the column's form. The spec marks every timestamp `format: date-time` (or `date`), and `assertDocumented()` fails one in any other form. The frontend reads them with `parseTimestamp()` / `formatDate()` (`utils/datetime.ts`), never `new Date(x)` on its own. `sessions.expires` and the rate limiters keep Unix seconds, compared only with `time()`. The PHP suite runs fourteen hours ahead of UTC (`phpunit.xml`'s `date.timezone=Pacific/Kiritimati`), so code that leans on the machine's zone fails on every machine.
- Deck card images live at `assets/decks/{deck_id}/Card_XXXX.png` with a
  `Card_Back.png` — the master scans, never modified.
  `CardImageService` derives a full-size display `Card_XXXX.webp` (lightbox,
  export) and a 400 px `thumbs/Card_XXXX.webp`, regenerating any older than its
  PNG. The plugin loads those too, and the PNG only where Windows has no WebP codec or a card has no copy. For one reported card, Errored Cards' **Regenerate & resolve**
  (`POST /admin/card-reports/{id}/regenerate`) rebuilds that card's images
  whatever their timestamps (SFTP clients keep a file's old mtime) and resolves
  the report, then lists the URLs to purge. Run it from the admin Decks page, or for a backfill / after an SFTP upload:
  `runuser -u <ServiceUser> -- nice -n 19 php scripts/generate_card_images.php [deck_id …]`.
  The frontend builds these URLs only through `cardImageUrls()` /
  `cardBackImageUrls()` (`src/utils/cardImages.ts`). After replacing a scan,
  regenerate, then purge its URLs in Cloudflare (`/assets` is edge-cached 30 days).

---

## 11. Quick reference: where things live

| I want to…                          | Go to |
|-------------------------------------|-------|
| Add/modify an API endpoint          | `api/app.php` (route) + `api/Routes/Internal/*Controller.php` + `tests/Http/` |
| Change DB queries                   | `includes/Tarot/Data/*Data.php` |
| Add business logic                  | `includes/Tarot/Service/*Service.php` |
| Add an entity shape (PHP)           | `includes/Tarot/Structure/*.php` |
| Add a frontend page                 | `src/views/*.vue` + route in `src/router/index.ts` |
| Add reusable frontend logic         | `src/composables/use*.ts` |
| Change shared API types             | the PHP attributes, then `task gen` (§4); client-only shapes in `src/types/index.ts` |
| Use a new icon                      | register it in `src/fontawesome.ts` (import + its `index(...)` entry) |
| Change/add a heading font           | `public/fonts/` + `src/assets/fonts.css` + `--myst-heading-font` in `src/assets/tokens.css` |
| Change a DB schema                  | new migration in `db/migrations/` (`vendor\bin\phinx create`), then `php scripts/dump_schema.php` (§7) |
| Grant admin                         | `php scripts/make_admin.php <email>` |
| Adjust auth/session/CSRF            | `api/app.php` (middleware) + `Session::cookieSettings()` (cookie name and flags, applied in `public/api/index.php`) + `api/Routes/Middleware/*` |

---

## 12. The FFXIV Dalamud plugin (`plugin/`)

A self-contained **C# / .NET 10** Dalamud plugin (Dalamud **API 15**,
`Dalamud.NET.Sdk/15.0.0`, Windows-only) that talks to the same public API to
draw, view, and share readings in-game. It is **built and distributed
independently** of the site — the frontend/backend deploy targets don't touch it,
and it has its own version, package, and release channel.

- **Build:** `dotnet build plugin/TarotGen.Plugin/TarotGen.Plugin.csproj -c Release`
  (needs the Dalamud dev SDK on disk — XIVLauncher installs it to
  `%AppData%\XIVLauncher\addon\Hooks\dev`). A Release build runs **DalamudPackager**,
  which emits `bin/Release/TarotGen.Plugin/latest.zip` + manifest. The plugin
  **version** comes from `<Version>` in the `.csproj` — bump it to make Dalamud
  offer an update to installed testers.
- **Analysis:** every build runs shared-tooling's .NET analyzers (recommended
  level) and C# code style (`shared/lint/dotnet`: `analyzers.props` and
  `.globalconfig`), which `plugin/Directory.Build.props` imports, so the build
  needs the `shared/` submodule. The `.csproj` keeps **warnings as errors**
  (`TreatWarningsAsErrors`, for every build, local and deploy too), with the
  NuGet vulnerability advisories NU1901–NU1904 left as warnings, so a new
  advisory can't block a release (AUDIT §6.3). `dotnet format
  plugin/TarotGen.Plugin/TarotGen.Plugin.csproj --verify-no-changes` checks the
  formatting. CI's `plugin` job (shared-tooling's `dotnet.yml`) runs the Release
  build with warnings as errors and `dotnet format` on every push and pull
  request; `.github/workflows/plugin.yml` only packages it (`latest.zip` +
  manifest, as a week-long artifact) when `plugin/`, `shared` or `.editorconfig`
  changes. Both build on Linux: the Dalamud distribution goes into
  `DALAMUD_HOME`, and `EnableWindowsTargeting` lets the Windows target build
  there.
- **Distribute:** `scripts/deploy.ps1 -Target plugin` builds Release and uploads
  `latest.zip` / `icon.png` / a generated `repo.json` (the pluginmaster) to
  `$WebRoot/plugin`. Testers add `https://tarotgen.io/plugin/repo.json` as a
  custom repo under Dalamud's `/xlsettings`.
- **Layout:** `Plugin.cs` (composition root + lifecycle); `Core/` (namespace `TarotGen.Plugin.Core`), everything that doesn't touch the game: the API models, `TarotApiClient`, `LinkService`, `DrawKeyService`, `LoopbackCodeFlow`, `ErrorMessage` (reads RFC 9457 problem details: `detail`, then `errors[].message`, then an older server's `error`), `ReadingFormat`, `SpreadLayout`, `SpreadGeometry`, `Catalog` and `ICredentialStore`; what each tab holds and does (`ReadingSession`, `DrawSession`, `CatalogSession`, `MyReadings`, `CardReports`, `SpreadCards`), where an answer to anything but the latest request is dropped; and the card images (`CardImageFile`, which file to ask for, `CardImageStore`, the disk, `CardImageLoader`, and `CardImageCache`, the textures in memory, their budget and retries). `Services/` holds what needs Dalamud or Windows (`TokenStore`, DPAPI, and `CardTextureCache`, a thin layer that makes the textures); `Windows/` (`MainWindow`, `ReadingPanel`, `Ui`, `SpreadDraw`, `ICardTextures`); `Configuration.cs`.
- **Tests and preview:** `plugin/TarotGen.Plugin.Tests` (xUnit v3 on net10.0) compiles `Core/`'s sources in, with no Dalamud, against a fake server and hand-written fixtures (made-up names); `task test:plugin` runs it from `plugin/`, where `global.json` selects Microsoft.Testing.Platform (from the repo root `dotnet test` falls back to the old runner). `plugin/TarotGen.Plugin.Preview` draws every window and popup to PNGs in the git-ignored `plugin/previews/`, with the plugin's own window code against a stand-in site serving the tests' fixtures (`task preview:plugin`, `-- <folder> <font scale>`); look at the pictures before handing over a window change. CI's `plugin` job builds the plugin and the preview, runs the tests and `dotnet format` on all three projects.
- **Talks to the API over HTTPS** (not the session cookie). Viewing readings
  needs no auth. Drawing needs, where the site has Turnstile on, a linked
  account or a **draw key** (0.8.0+): the plugin gets one once on the site's
  `/draw-key` page and sends it only on draws (§4, "Who may make a reading").
  A linked account adds a per-account **Bearer token** for the account routes
  (`AccountAuth`). Both come through a browser loopback + PKCE flow
  (`LoopbackCodeFlow`; `/authorize` for the account, `/draw-key` for the key)
  and are stored DPAPI-encrypted (`TokenStore`); a 401 on a draw or an account route forgets the
  credential that was sent. The endpoints it uses are `/decks`, `/spreads`, `/readings/*`,
  `/account/readings`, `/card-reports` and the `/plugin/*` code exchanges. The chatless share relay (per-install
  client token, `plugin_clients` & co.) was removed; its tables were dropped in
  AUDIT §2.1 — a future relay gets a fresh design.
- **Conventions/gotchas:** ImGui is `Dalamud.Bindings.ImGui` (not `ImGuiNET`);
  **never block the framework thread** (all HTTP runs async off-thread; results are
  read in `Draw`); read local-player identity from `IPlayerState` (v15 removed
  `IClientState.LocalPlayer`). See [`plugin/README.md`](plugin/README.md) for the
  build/install walkthrough and the in/out-of-scope feature list.

---

## 13. Departures from the standards

Each is a place where this project differs from [`shared/standards/`](shared/standards/README.md) on purpose, with the reason that holds today.

- No restore drill is run on the host, by the owner's decision of 2026-11-15; the drill's steps stay in docs/ops.md for when one is wanted (deploy-and-ops.md, Restores).
- **The card count is clamped, not refused:** `number_of_cards` on `POST /readings/generate` and `count` on `POST /readings/{id}/draw` are cut to what the deck holds. Installed FFXIV plugins let a free draw ask for up to 78 cards whatever the deck, and a change may never break a client that has shipped, so a larger count becomes a 422 only once a plugin release that bounds it by the deck has reached its users (api-and-realtime.md, Requests and responses).
- **A session that ends during an admin's change** doesn't go to the login page: the form stays, and says to sign in again in another tab and try again. Those forms hold long work (a deck system is 78 cards or more) that the trip would throw away, and the tabs share one session (components.md, Sign-in in the UI).
- **camelCase JSON:** JSON fields and query parameters are snake_case, like the columns (`password_protected`, `turnstile_token`, `?older_than_days=`). Installed FFXIV plugins read them with `JsonNamingPolicy.SnakeCaseLower`, and a change may never break a client that has shipped, so the names move only once a plugin release that reads camelCase has reached its users (api-and-realtime.md, Paths and methods).
- **Layout** comes from Bulma's helpers (columns, spacing), which the guide counts as neither of its two ways (Tailwind or object classes): they go when the app adopts the component kit, which comes after the rollout and never in the same pass as a backend change (css.md, Layout; docs-and-agents.md, Working in a repo).
- **Markdown:** parts of this file, API.md, CONTRIBUTING.md, README.md, plugin/README.md and AUDIT.md are hard-wrapped near 80 columns. Re-flowing them all at once would bury every real change in one diff, so a paragraph becomes one line when it is next rewritten; MD013 is off, so markdownlint passes (docs-and-agents.md, Markdown and copy).

## 14. Not yet meeting the standards

None.
