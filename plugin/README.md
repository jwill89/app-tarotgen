# TarotGen.io — FFXIV Dalamud Plugin

A [Dalamud](https://github.com/goatcorp/Dalamud) plugin for **Final Fantasy XIV** that talks to the
[TarotGen.io](https://tarotgen.io) REST API: draw a tarot reading in-game (pick a public spread or a
free draw), view any reading by its share code, optionally link a TarotGen account to lock and track
readings, and report a problem with a card's image.

It is a **separate, self-contained C# subproject** in the TarotGen repo, built and packaged
independently by [DalamudPackager](https://github.com/goatcorp/DalamudPackager). The site's
`scripts/deploy.ps1` frontend/backend targets do **not** touch it; it has its own version and release
channel (`-Target plugin`).

## What it does (and deliberately does not)

**In scope:**

- **Generate a reading** — pick a public spread *or* a free draw (random card count), with reversals. No account needed: an unlinked install gets a **draw key** once (see "How it authenticates"). The spread pickers group the public spreads under the site's library categories, in the order the site lists them.
- **View a reading** by its share code / URL, including password-protected readings (guest enters the password). Each position lists its card, with what the position asks beneath it when the spread says (the New Reading preview shows the same), and cards drawn past the spread's positions are listed under it. A private reading says only its owner can open it, where its share code would be.
- **Optional account** — link a TarotGen account to give readings a title or a password, have them locked as they're drawn, and list them ("My Readings"). Guests never have to link.
- **Report a problem with a card's image** from the card lightbox — pick what's wrong (scan artifact, cropping, image quality, wrong card, or something else) and optionally describe it, so the site admins know what to fix.

**Out of scope** (lives on the website): admin, account/profile management, changelog viewing, PNG
export, echoing readings to game chat, the drag/rotate placement editor, custom spreads, drawing
additional cards into a reading, custom readings from hand-picked cards, and deck/spread submission.

## Build target

| | |
|---|---|
| Dalamud | **API 15** (Dalamud 15.x, FFXIV Patch 7.5) |
| Runtime | **.NET 10** — TFM `net10.0-windows`, `<Project Sdk="Dalamud.NET.Sdk/15.0.0">` |
| Language | C# |
| Platform | Windows (Dalamud is Windows-first; Wine/Linux via XIVLauncher is handled with fallbacks) |
| License | Open source (required for the official Dalamud repo; the site backend is otherwise proprietary) |

## Building

Requires the Dalamud dev SDK on disk (XIVLauncher installs it to `%AppData%\XIVLauncher\addon\Hooks\dev`)
plus the .NET 10 SDK, and the repo's `shared/` submodule (`git submodule update --init`):
`plugin/Directory.Build.props` imports the .NET analyzers and C# code style every build checks from
shared-tooling's `shared/lint/dotnet`. Any warning fails the build (the NuGet vulnerability advisories
excepted). Then:

```powershell
dotnet build plugin\TarotGen.Plugin\TarotGen.Plugin.csproj -c Debug     # compile
dotnet build plugin\TarotGen.Plugin\TarotGen.Plugin.csproj -c Release   # + DalamudPackager -> bin\Release\TarotGen.Plugin\latest.zip
```

`dotnet format <project> --verify-no-changes` checks the formatting of each of the three projects (`TarotGen.Plugin`, `TarotGen.Plugin.Tests`, `TarotGen.Plugin.Preview`), as CI's plugin job does after its Release builds.

Or open `TarotGen.Plugin.sln` in Visual Studio 2026 / Rider 2025.3. To try it in-game: `/xldev` →
Dev Plugin Locations → point at the built DLL, then `/tarot`. The plugin **version** comes from
`<Version>` in the `.csproj` — bump it to make Dalamud offer an update to installed testers.

## Tests and the window preview

Everything that doesn't touch the game lives in `TarotGen.Plugin/Core/`: the API client and its models, how a failed call becomes the message the player sees, what each tab holds and asks the site for (`ReadingSession`, `DrawSession`, `CatalogSession`, `MyReadings`, `CardReports`), the account-link and draw-key browser flows (PKCE over a loopback listener), the card images (which file, the disk cache, and what is loaded, retried and let go: `CardImage*`), the deck and spread pickers' grouping, and the spread geometry. What needs Dalamud stays outside it and decides as little as it can: `Plugin.cs`, the windows (`Windows/`), the DPAPI token store and the textures themselves (`Services/`).

`TarotGen.Plugin.Tests/` (xUnit v3) compiles `Core/` in, with no Dalamud, and talks to a fake site (`FakeServer.cs`, and `FakeAssets.cs` for the card images) that answers with the fixtures in `Fixtures/`, written by hand from `backend/openapi.json`'s schemas and the messages the controllers send, with made-up names. Time is a clock the tests move (`FakeClock.cs`), so no test sleeps. It runs on Microsoft.Testing.Platform, which `plugin/global.json` selects, so run it from `plugin/`:

```powershell
cd plugin
dotnet test --project TarotGen.Plugin.Tests
```

`TarotGen.Plugin.Preview/` draws every state of the window (each tab, the lightbox and its report form, the first-run pop-ups, the error messages) to a PNG without the game: it compiles the plugin's `Core/` and `Windows/` against this machine's Dalamud (`DALAMUD_HOME`, else XIVLauncher's dev folder), paints stand-in card faces, and has the windows talk to a stand-in site that answers with the tests' fixtures. Its scenes are in `Scenes.cs`; a new tab, pop-up or state gets one there.

```powershell
dotnet run --project plugin\TarotGen.Plugin.Preview\TarotGen.Plugin.Preview.csproj                 # -> plugin\previews\*.png
dotnet run --project plugin\TarotGen.Plugin.Preview\TarotGen.Plugin.Preview.csproj -- <folder> 1.5  # elsewhere, at a 1.5 font scale
```

Look at every picture before handing over a change to a window. `plugin/previews/` is git-ignored. CI builds the preview but doesn't run it, and runs the tests.

## Installing (testers)

The plugin is published to a self-hosted **custom Dalamud repo**. In-game:

1. `/xlsettings` → **Experimental** → **Custom Plugin Repositories**.
2. Add `https://tarotgen.io/plugin/repo.json`, then **Save**.
3. `/xlplugins` → find **TarotGen** → **Install**. Run `/tarot`.

## Publishing

From the repo root (needs the deploy settings in `scripts/deploy.config.ps1`; copy
`scripts/deploy.config.example.ps1`):

```powershell
.\scripts\deploy.ps1 -Target plugin
```

This refuses a `<Version>` that isn't higher than the published one, builds Release from clean, and
uploads `latest.zip`, `icon.png`, and a generated `repo.json` (the pluginmaster, its download links
carrying `?v=<version>`), which replace the folder behind `https://tarotgen.io/plugin/` in one swap,
the previous kept as `plugin.old`. The deploy then checks the published `repo.json` names the new
version, and puts the previous one back if it doesn't.

## How it authenticates

The plugin is a native `HttpClient`, so it uses a **Bearer token** rather than the site's session
cookie. Both of its credentials come from the same browser round trip (OAuth-style **loopback +
PKCE**, no copy-paste: the site page hands a one-time code back to a local loopback listener, and the
plugin swaps it, with its PKCE verifier, for the credential).

- **Account token** (`tg_pat_…`) — linking an account opens the site's `/authorize` page. The plugin then uses the token for the account routes it needs (locking a reading, My Readings) and draws as that account. It can be revoked at any time from the site's *Connected Apps* screen, a password change revokes it too, and it ends after 180 days without use; once the site turns it down (a 401), the plugin forgets it and says to connect again. Any other failure keeps it.
- **Draw key** (`tg_dk_…`, since 0.8.0) — the site asks a signed-out draw to pass a Cloudflare Turnstile challenge, which a game client can't show. So when the plugin isn't linked and has no key, New Reading offers **Get a draw key**: it opens the site's `/draw-key` page, the player passes the challenge once, and the key comes back the same way (`POST /api/plugin/draw-keys/token`). The plugin sends it as `Authorization: Bearer tg_dk_…` on draws only; it opens nothing else (no account routes), names no account (its readings are a guest's), and is rate-limited per key. If the site ever turns it down (a 401: revoked, or not used for 180 days), the plugin forgets it and offers to get a new one. A linked account doesn't need one, and keeps it in case it is unlinked later.

Viewing readings needs neither. Both credentials are **DPAPI-encrypted** at rest, separately
(plaintext fallback under Wine).

Plugins before 0.8.0 can't draw without a linked account once the site's Turnstile guard is live:
they have no way to get a draw key. An install upgraded from one of them, unlinked and without a key,
gets a one-time pop-up the next time its window opens, "Drawing now needs a draw key", with the steps
and buttons to get a key or link an account (`Configuration.DrawKeyNoticeSeen`). A new install learns
it in onboarding instead.

## Card images

The plugin shows the site's own images: the 400 px WebP copy (`assets/decks/{deck}/thumbs/Card_XXXX.webp`) in a spread or a grid, and the full-size WebP in the lightbox. Dalamud decodes through Windows' image codecs, and WebP's is an extension that not every Windows has, nor Wine, so where it's missing, or a card has no WebP copy, the plugin loads the PNG scan and cuts it down itself.

- **On disk** (`cards/` in the plugin's config folder): each file is written under another name and renamed once whole, with a small `.json` note of the site's ETag and date beside it. A kept file shows at once and is then compared with the site's at most once a day, which downloads it again only when it has changed, so a replaced scan arrives by itself. One that can't be decoded is deleted and downloaded again.
- **Loading:** four at a time, one of the four kept for the card in the lightbox. A download is given up on only when nothing arrives for 20 seconds. A failed card says "Couldn't load" and is tried again after 5 seconds, then at doubling waits up to 5 minutes (an hour when the site has no such file), or at once with **Try again** in the lightbox.
- **In memory:** 160 MB of textures, the longest unused let go first, and never one on screen.

## Backend it talks to

PHP **8.6 / Slim 4** on one DigitalOcean droplet — **Apache (event MPM) + PHP-FPM**, SQLite (WAL),
behind **Cloudflare**. The plugin calls `/decks`, `/spreads`, `/readings/*`, `/account/readings`, `/card-reports` and the `/plugin/*` code exchanges; browse the live reference at
[`/api/docs`](https://tarotgen.io/api/docs).

An API error is an RFC 9457 problem details body (`application/problem+json`). The plugin shows its `detail`; without one, the `message` of each entry in its `errors`, joined with "; "; from an older server, its `{ "error": "…" }` or `{ "errors": ["…"] }`; failing all of those, a sentence naming the status. Where the API says a code (`InvalidReadingID`) or words meant for a program (`Not authenticated`), `Core/ErrorMessage.cs` has the sentence the player sees, and the sentences for a site that can't be reached or takes too long.
