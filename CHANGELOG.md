# Changelog

All notable changes to **TarotGen.io** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Releases before 5.0.0 were reconstructed from the Git history; their dates are the day the work landed.

## [Unreleased]

## [6.5.0] - 2026-12-24

### Changed

- A new reading password needs at least 8 characters. A reading that already has a shorter one still opens with it.
- The FFXIV plugin's link to an account, and the key it draws with, stop working after 180 days without use. The plugin then links again or gets a new key, and Connected Apps shows which links have expired.
- Messages sent through the contact form are deleted after a year, or with the account that sent them if that goes sooner. The privacy page says so.

### Security

- Wrong passwords for one reading are limited wherever they come from: 5 from one visitor, and 15 from everyone together, in five minutes. Whoever already has the reading open keeps it.
- The server's log of requests no longer keeps the code in an activation or password-reset link, or in the address Google sends a sign-in back to.
- When no mail server is set up, the live site's log no longer holds the text of an email it couldn't send, and so no link that would sign someone in.
- A file among the card images can't run as code, whatever kind of PHP file its name says it is.

## [6.4.0] - 2026-12-22

Needs a one-time step at deploy (docs/ops.md, Host setup).

### Changed

- The server runs on PHP 8.6.
- Forgot Password says so when what was typed isn't an email address, instead of answering that a link was sent.
- The API refuses a value of the wrong kind, such as a number for a name, and says which field is at fault. It used to read it as something else, or as nothing. The site and the plugin never send one.

### Security

- The limits on reading passwords, new readings and the site's forms no longer lapse for a moment while another request is being counted.
- A request to change password sign-in that doesn't say on or off is refused. It used to turn password sign-in back on.

## [6.3.3] - 2026-12-20

### Security

- The site's answers no longer name PHP or its version.
- The page for a missing file allows nothing to run in it or frame it.
- Each deploy ends by checking that what it shipped (the code, the app or the plugin) still belongs to root and the site's settings and database are closed to the server's other accounts, and says what to fix if either has drifted.

## [6.3.2] - 2026-12-19

### Changed

- The server keeps three days of daily database backups instead of 28. Older ones are kept off the server, for up to 28 days as before.

### Fixed

- The copy of the database made before each update is deleted after 14 days. Between updates it had no limit, so it could outlast the 28 days the privacy page allows.

### Security

- A deploy no longer copies the live database to the developer's machine, and the site is developed on made-up data. A copy taken to look into a problem has its passwords, sign-ins, linked accounts and email addresses cleared before it leaves the server.

## [6.3.1] - 2026-12-18

### Security

- The site runs as an account of its own, so a break-in at another site on the same server can't reach its accounts, readings or keys, nor one here reach theirs.
- The counts behind the sign-in and draw limits, and a compiled part of the app, were kept in the server's shared temporary folder, where another site could have tampered with them. They now sit in a folder only this site can open.
- The site can no longer change its own code, which belongs to root.
- Nothing in the card images' folder runs as code or changes how the server treats it.

## [6.3.0] - 2026-12-18

### Changed

- Signing up asks for an email and a display name. The password is chosen when you open the link you are emailed.
- Adding a passkey or linking a Google account asks for your password again, unless you signed in within the last ten minutes. An account that can't sign in with a password signs in again with its passkey or Google.
- Passkeys always ask for your fingerprint, face or PIN. A security key with no PIN set needs one first.
- Too many wrong passwords for one account hold up password sign-in to it for up to an hour, wherever they came from. A passkey, Google and a reset link still work.

### Added

- Resetting a password can also remove every passkey and unlink Google, for when someone else may have been in the account.

### Security

- Someone could sign up with your email address and a password of their own, and have it work once you activated the account. Accounts waiting to be activated lose the password typed at sign-up; their link asks for a new one.
- A copied session could be turned into a lasting way into an account, by adding a passkey or linking a Google account.
- Signing in to your own account wiped the count of wrong passwords tried on others. Sign-in, changing the password and deleting the account now count every wrong one.
- A deploy installs the PHP packages without running any package's own code, plugins and scripts included.

## [6.2.1] - 2026-12-13

### Fixed

- A number field left with text in it that isn't a number, which an input method can put there, went blank, and its form could be sent without the number. It now goes back to the last number it had.

## [6.2.0] - 2026-12-13

### Changed

- Recreate Draw, Arrange Draw, the reading editor, the spread editors and the submission forms ask before closing with unsaved work in them.
- Lists and pages that can't be loaded say so, with a "Try again" button, where they showed as empty or missing.
- The navigation can be used while a page is loading.
- The contact form, the submission forms and the admin forms say what is wrong beside the field it is about.
- A reading made without an account can be rearranged for 24 hours after it is drawn. Then its layout stays as it is.
- Changing a reading's password locks out anyone who had opened it with the old one.
- Opening an activation link a second time says the account is already active.
- Admin: a deck system can't be deleted while decks use it.
- Admin: deck and deck system card counts outside the allowed range are refused, and a spread always draws one card per position.
- Admin: Generate All Web Images works deck by deck, shows how far it is, and names any deck that failed.
- Admin: special cards need an ID and a name.
- FFXIV plugin 0.11.0 loads smaller card images in spreads and grids and frees the ones out of sight, so large draws use far less memory and data.
- The plugin shows a reading as soon as it is drawn. If it can't be locked, it says so and offers "Lock it".
- The plugin's deck and spread lists refresh by themselves, and it says when a spread or default you picked is no longer on the site.
- Linking the plugin allows 15 minutes in the browser, enough to sign up first.
- The API says whether whoever asks may arrange a reading's cards (`can_arrange`), and names a locked reading's code (`reading_id`). Its own version is now 2.1.0.

### Fixed

- A signed-in reader who opened an account, Daily Card or admin page in a new tab was sent to the login page.
- Signing in with Google always went to the home page. It now goes on to the page you were headed for.
- Resetting a password left you unable to sign in if you had turned password login off. The reset now turns it back on.
- If your activation email was lost or expired, signing up again was a dead end. It now sends a new link, and the login page says that Forgot Password works too.
- Signing in with Google to an account that was never activated left the password from that sign-up working.
- Signing in with a second Google account that has the same email silently replaced the linked one.
- A password change that an error interrupted could take effect while saying it had failed.
- Two changes at once could leave an account with no way to sign in.
- A session check the server couldn't answer signed the reader out on screen, and sent them to the login page though they were still signed in.
- In a tab left open through an update of the site, links to some pages did nothing, or the loading screen never ended. The page now loads afresh by itself, and says so when it can't.
- The site didn't start in a browser that blocks its storage.
- Drawing in a tab whose session had ended was refused with "Captcha verification failed" and no captcha to solve. The captcha now appears, or the reading is drawn with a note that it isn't saved to your account.
- When the captcha couldn't load, forms that need it stayed disabled without a word. They now say so and offer to try again.
- Pressing Enter twice on Generate New Draw made two readings.
- If "Save as spread" failed in Arrange Draw, the page moved on and the layout was lost.
- Clicking outside the reading editor discarded what had been typed in it.
- Drawing more cards, arranging or finalizing the same reading in two tabs could lose cards. The second tab is now asked to reload.
- Opening one reading soon after another could show the first one's cards when its answer came late.
- A reading that couldn't be loaded was shown as "Reading not found".
- "Copy link" said it had copied when the browser refused, and logging out said it had worked when it hadn't.
- The next person to sign in to a tab could still see the previous reader's personal spreads and favorites.
- A Daily Card page left open past midnight drew for the day before.
- A Daily Card draw that failed could leave a stray reading in My Readings.
- Favorites could hold spreads that no longer exist.
- Searching My Readings could drop letters typed while the list was loading.
- In Recreate Draw, undoing after a change of deck could bring back the earlier deck's cards.
- Saving a reading as an image left out cards whose scan didn't load without saying so.
- Deleting a reading or passkey that was already gone showed an error.
- A question such as "Delete this spread?" stayed open over the next page after going Back.
- A connection that went quiet, or dropped partway through an answer, could leave a page waiting for good. It now says so after a minute, or three for a save.
- Clearing or retyping the number of cards in a deck system or spread wiped the cards already entered. Lowering it and raising it again now brings them back.
- The contact form stayed blank and couldn't be filled in when a signed-in reader's account loaded after the page.
- If your session ended while you were saving a spread, deck or deck system, the page went to the login form and the work was lost. It now stays, so you can sign in from another tab and save again.
- Canceling the link prompt in the text editor removed the link.
- In the spread designer, an interrupted drag left the card following the pointer.
- Admin: text in a broken encoding could stop the reported cards, contacts and submitted decks from loading.
- Admin: an error while saving a deck system could erase its cards.
- Admin: approving a spread twice at once published it twice.
- Admin: saving a deck could undo another admin's approval or usable setting made meanwhile.
- Admin: Resend Email said it had worked when the email couldn't be sent.
- Admin: one deck failing to load emptied the whole list of special cards.
- Admin: searching readings from a later page could show nothing.
- Admin: an item someone else had already deleted couldn't be taken off a list.
- On a wide screen, the Tab key went through the links of the closed phone menu, unseen.
- Password-protected readings can be unlocked in the FFXIV plugin.
- A card image that fails to load in the plugin is tried again, with a "Try again" button in the full-size view. Slow connections no longer start over, and replaced scans arrive by themselves.
- Opening one reading soon after another in the plugin could show the wrong one.
- When the site no longer accepts the plugin's account link, the plugin says so and asks you to link again. My Readings no longer shows the previous account's list.
- The plugin says when a reading is private, instead of offering its code to share.
- The plugin lists cards drawn on the site but not yet placed in the spread.
- A title or password typed for one reading in the plugin is no longer used for the next, and turning off reversed cards is remembered.
- The plugin explains errors in plain sentences instead of codes such as "InvalidReadingID".

### Security

- Emails are sent with PHPMailer 7.5.0, which closes eight vulnerabilities reported in earlier versions.

## [6.1.0] - 2026-12-03

### Changed

- Adopted the shared American English standard: the app's text now reads color, canceled, center, artifact and favorite.
- The card report reason `artefact` is now `artifact`, in the `reason` of `POST /card-reports` and in the admin card reports' submissions, earlier reports included. `POST /card-reports` still accepts `artefact` and stores it as `artifact`, so plugin builds already installed keep working.
- FFXIV plugin 0.10.0 reads in American English too, such as "Canceled" and "Scan artifact", and reports a scan problem as `artifact`.

### Fixed

- In a reading drawn without a spread, each card fills its frame, so the rounded corners clip the scan's background. A scan whose shape was a little off the deck's card shape stopped short of the frame, leaving its square corners showing.

## [6.0.0] - 2026-11-16

### Changed

- API errors are problem details (`application/problem+json`): the message a person reads is in `detail`, and a failed validation lists each field's problem in `errors`. A request that fails validation answers 422 instead of 400. A signed-in account without admin rights gets 403 from the admin API, as does a wrong password on a locked reading or a wrong current password when changing it; a display name someone else has is 409. Every "too many attempts" answer says when to try again (`Retry-After`). The API's own version is now 2.0.0.
- A name, note, question or other text longer than its limit is refused with a message naming the field, where it was cut short without a word, and a spread position off the canvas is refused rather than moved onto it.
- API timestamps are RFC 3339 in UTC, such as `2026-11-07T09:18:09Z`, where they were `2026-11-07 09:18:09`.
- Changing or resetting your password also disconnects every linked app, such as the FFXIV plugin, which then needs linking again.
- Everyone is signed out once, as the sign-in cookie has a new name.
- Rate limits count a visitor on IPv6 by their /64 block, so moving between addresses in it no longer resets a limit.
- Starting Google sign-in when it isn't set up returns to the sign-in page with a message, rather than to a bare error.
- Deploys need a new setting, the server's data folder, and move the site onto a document root that holds no code. Needs a one-time step at deploy (docs/ops.md, Upgrading to 6.0.0).
- After a backend deploy, the card scans and the site's other images are copied to the developer's machine as well as the database, fetching only what is new or changed (`-NoDbPull` skips both).
- All text, links, tags and buttons now stand out from their backgrounds at a 7:1 contrast. Hints and gray text are a little lighter, info and danger buttons are lighter with dark text, colored status text and tags are paler, and form fields have a clearer edge.
- Keyboard focus shows as a solid gold ring instead of a faint glow.
- On phones, the current page in the menu is underlined as well as colored.
- The API reference at `/api/docs` is now Swagger UI, served from the site itself, where it was Scalar from a CDN.
- FFXIV plugin 0.9.0 shows the site's error messages in their new form, and still reads older servers' messages. Readings' times show in your own time zone.

### Security

- Browsers are told to use HTTPS for the site for a year (HSTS).
- Pages send `Referrer-Policy: same-origin`, so no other site learns which page a visitor came from.
- The sign-in cookie is `__Host-` prefixed, so only this exact host, over HTTPS, can set or read it.
- No folder of the site's images can be listed.
- Pages admit no inline styles but their own, each carrying the response's one-time nonce, and the API reference runs with no inline code at all.

## [5.6.0] - 2026-11-11

### Changed

- `task deploy` deploys the newest release tagged on main, built from a checkout of its own, so later commits and uncommitted changes never reach the site. A release the server already runs is skipped unless `-Force` is given, and `-SkipBuild` now goes with `-Preview` alone.
- Deploys ship the site's Apache vhost and retire the separate HTTPS file certbot wrote for it. Needs a one-time step at deploy (docs/ops.md, Upgrading to 5.6.0).

## [5.5.1] - 2026-11-07

### Changed

- The database pull after a backend deploy makes its copy on the server as the database's own user, beside the database.

## [5.5.0] - 2026-11-06

### Added

- A daily database backup: a checked, compressed copy is kept on the server for 28 days. The backend deploy installs it and keeps it current.
- Schema changes are migrations, run by the backend deploy after it snapshots the database.
- `task` commands for the day-to-day work (`task dev`, `task check`, `task deploy`).

### Changed

- Building the frontend needs Node 26 and the Font Awesome token in `~/.npmrc`.
- Deploys upload one archive over a single SSH connection and run once on the server. They need PowerShell 7.4 and PuTTY's plink 0.85 or later, and `-Target both` deploys the backend first.
- A backend deploy builds the new code on the server, snapshots the database (the newest three are kept), swaps the code in and runs the migrations. If they fail, the previous code goes back and the command that restores the snapshot is printed.
- Every deploy is checked through Cloudflare afterwards: the API and database after a backend deploy, the home page and its script after a frontend one, `repo.json` after a plugin one. If a check fails, the deploy's changes go back.
- After a backend deploy passes, it pulls a copy of the live database into `backend/db/tarotdb.db` (`-NoDbPull` skips it).
- New deploy options `-SiteUrl` and `-ConfigPath`; `-VpsUser` has no default.
- The nightly retention run moves to 10:30 UTC and waits until that day's backup exists.
- The privacy page says deleted data can stay in the backups for up to 28 days (it said 14).
- Signing up and asking for a password reset no longer wait for the email to send.

### Removed

- The old nightly backup, replaced by the daily one.

### Fixed

- Forgot Password answered more slowly for an address with an account, so timing it could tell whether an address had one. It now answers before the email is sent.
- Text on the gold buttons was too faint to read comfortably; it is dark now, as on the aqua buttons.
- Gray hint text was too faint on the dark surfaces; it is lighter now, and darker when printed.
- A screen reader could announce a face-down card's name before it was turned. Face-down cards are announced by their position only, and the lightbox shows a face-down card's back with no Report button.

## [5.4.0] - 2026-10-30

### Added

- A Turnstile check on New Draw and Recreate Draw for signed-out visitors, against bots drawing in bulk. Signed-in readers never see it.
- Draw keys for the FFXIV plugin: an install not linked to an account gets a key once, from the `/draw-key` page behind the same check, and draws with it from then on. A key only draws, and is rate-limited per key and per address.
- FFXIV plugin 0.8.0: New Reading offers "Get a draw key" when the plugin has neither a key nor a linked account, and an install upgraded from an earlier version gets a one-time pop-up explaining the change. A key or link the site no longer accepts is forgotten, with the site's reason shown.
- The changelog is in the admin dashboard: the version tag opens these notes.

### Changed

- Where Turnstile is configured, a reading made without a signed-in user needs a passed check or a plugin draw key. Unlinked plugins older than 0.8.0 are told to update.
- The nightly retention run also deletes draw-key codes that expired without being redeemed.
- The privacy page names Cloudflare Turnstile and where it runs, and says what is kept of a plugin draw key.

### Removed

- The hand-written changelog: the public `/changelog` page (it now goes to the home page), the admin editor and their API routes.

## [5.3.0] - 2026-10-30

### Changed

- Admin Spreads is split into pages (the list, the editor, Categories and Submissions), and editing a spread is in the address, so Back, Cancel and Save return to the list. The dashboard menu shows waiting spread submissions.
- Admin Deck Systems likewise: the list, the editor (it asks before you leave with unsaved changes) and Submissions (with a card preview). The dashboard menu shows waiting deck-system submissions.

### Fixed

- Saving a deck system in the admin could undo another admin's approval made while the form was open.

## [5.2.0] - 2026-10-30

### Added

- Journal fields: a reading can record the question asked, who it was for, and tags. They are yours alone, never shown on a shared reading or its link preview, and can be set when drawing or later.
- Find your readings: My Readings has a filter bar with search (name, notes, question, who it was for), deck, spread, tag, dates and daily cards. Filters stay in the address, so Back works.
- Who can open a reading: anyone with the link (the default), anyone with the password, or private (only you; everyone else sees "not found" and the link preview stays generic).
- Guests can have a reading deleted sooner, after 1, 7 or 30 days instead of the usual year.
- A spreads library (`/spreads`): browse public spreads by category, search them, preview each layout and its positions, then draw with a spread or copy it to My Spreads. "Spreads" replaces "Create a Spread" in the top menu.
- Position descriptions: each position in a spread can say what it asks ("What's blocking you"). They show while drawing, on the reading and in print.
- New Draw's spread picker groups public spreads by category.
- FFXIV plugin 0.7.0: its spread pickers group by category and the reading panel shows position descriptions. It also works with older servers, without the grouping.
- Admin: a category manager (add, rename, reorder, remove; a category still holding spreads can't be removed), a category on every public spread, and a "Publish in" choice when approving a submitted spread.

### Changed

- The journal export includes question, querent, tags and who can open each reading; the CSV gains those columns after Reading Name.

## [5.1.0] - 2026-10-30

### Added

- Daily card: signed-in readers draw one card a day from the Daily Card page, choosing the deck and reversals each time, and look back over a month calendar of past draws. Each is a real one-card reading, marked "Daily card" in My Readings, and the day stays drawn even if its reading is deleted.
- Card frequency on your Dashboard: which cards turn up most in your readings, upright and reversed, for one deck or all of them, over the last 30 days, 90 days, year or all time.
- Print a reading: a Print button and a print layout with every card face up and numbered, a table of positions and cards, and your notes, in ink-friendly colors.
- Export your journal from Account Settings, as JSON (every reading with its spread and cards) or CSV (one row per card).
- Sign out of all other devices from Account Settings.
- Admin: the dashboard counts open card reports, and Errored Cards has Regenerate & resolve: once a new scan is uploaded, one click rebuilds that card's web images, closes the report, and lists the image URLs to purge from the CDN cache.

## [5.0.0] - 2026-10-28

### Added

- Reasons on card reports: reporting a card from the lightbox asks what's wrong (scan artifact, cropped or crooked, poor image quality, wrong card, or something else) and optionally for details. The admin Errored Cards page shows each card's reasons, and a View reports dialog lists every report.
- Nightly database backups, kept for 14 days, and a retention job that removes guest readings after a year. Readings made while signed in are never touched, as the privacy page states.

### Changed

- A new look, elevated celestial minimalism: neutral charcoal surfaces with gold and silver line art, and a single aqua accent reserved for the primary action and active or selected states. Text uses solid colors that meet WCAG AA contrast, with no opacity-dimmed text.
- All headings use the self-hosted Crucial typeface.
- A new brand mark, a gold four-pointed star in a ring, replaces the old icon everywhere: favicon, app icons, boot loader and the FFXIV plugin icon.
- Dialogs, menus, popovers, tooltips, comboboxes, selects, switches, segmented controls, number fields, pagination and toasts were rebuilt for consistent behavior and keyboard accessibility.
- The admin dashboard is a console layout, with a grouped side menu showing live counts and insights up top, instead of the old stat-card grid.
- My Readings loads a page at a time instead of every reading at once.
- Every API error is a JSON `{ "error": … }` body, Slim's own 404 and 405 included, and the API reference at `/api/docs` describes every endpoint's response as sent.
- Signed-in pages load faster: a session's expiry is refreshed at most once every 5 minutes, and the spread picker loads its lists together.
- Card images are cached at the edge and in the browser, and the lightbox and image export use full-size WebP instead of the master PNG scans.
- The stylesheet is 29% smaller, thumbnails load lazily, and readings are faster to list.
- Deploys upload one checksummed archive per target instead of file by file.

### Removed

- The unused heading-font switcher, its three alternate fonts and a Google Fonts request that loaded on every page.

### Fixed

- Leftover old-theme colors in the reading image (PNG) export, the Markdown editor's placeholder and the plugin feature icons now use the new palette.
- Deck and spread search never filtered: typing in either picker showed every entry. It filters now, and Enter picks the first match.
- Every deck list failed once a deck system still in use was deleted, or a deck's artist or purchase link was cleared.
- Deleting someone else's personal spread answered "deleted" without removing it, but did remove every user's favorites of it.
- Reset on New Draw and Recreate Draw kept the owner options, so a password typed earlier still locked the next reading.
- Forgot Password reported success when the request had failed.
- Requests that should be refused now get a reason instead of a server error or a false success: duplicate names (409), unknown ids (404), missing required names (400), and a few cases around passkeys, favorites and deleted accounts.
- A personal spread saved with malformed or no positions stored a 0-card spread; its card count now always follows its positions.
- A plugin token showed as "last used" from the moment it was issued.
- Admin: the special-cards list lost the other decks after a save while filtered, and table sorting didn't work from the keyboard.
- A PHP warning on every login and logout, timestamps that mixed time zones, and a server error on a reading-id collision.
- The spread picker went blank after a reset, and the first edit on a spread canvas couldn't be undone.
- The Turnstile script loaded once per widget, the cookie notice couldn't be dismissed with storage blocked, and Space didn't log out from the mobile menu.

### Security

- Changing your password signs out your other devices, a password reset signs out every session, and deleting an account ends its sessions. Linked plugins keep working, and are revoked under Connected Apps.
- No more account enumeration. Registering with an address that already has an account answers like any sign-up (the owner gets an email instead), a password login for an unknown address takes as long as a wrong password, and passkey sign-in options look alike for every address.
- Admins can't remove their own admin rights or delete themselves, and accounts listed in `PROTECTED_ADMIN_EMAILS` can't be demoted or deleted by anyone.
- You can't lock yourself out: switching password login off, deleting your last passkey or unlinking Google is refused when it would leave no way to sign in. Password login can now be switched off with only Google linked, and Google-only accounts are shown how to set a password by an emailed link.
- `APP_ENV` is read case-insensitively, so `Production` can't run as development.
- Private data lives outside the web root: the database and `.env` are in a separate data directory (`TAROT_DATA_DIR`), and the web server refuses the code and tooling directories outright.
- An enforced Content-Security-Policy on every page, with a fresh nonce per response, instead of a report-only one.
- The FFXIV plugin's account-link check accepts only real loopback addresses.
- A deleted account's leftover session can no longer submit anything.
- Personal spreads are private to their owner. A reading could be made from anyone's personal spread by its id; now only the owner (or their linked plugin) can use it, and anyone else gets the same answer as for an unknown id.
- Unapproved submissions are visible only to admins. Pending decks and deck systems could be read by id; now everyone else gets a 404, and readings can't be drawn from a pending deck.
- The contact form is protected by Turnstile (when configured), and the plugin's token exchange is rate-limited.
- Dependencies with published security advisories were updated.

## [4.1.0] - 2026-07-04

### Added

- A Final Fantasy XIV Dalamud plugin that draws and views readings in-game: pick a public spread or a free draw, see the spread with positioned and rotated cards, open any reading by its share code, and click a card for a full-size lightbox.
- Optional account linking for the plugin through a browser sign-in, with no copy-paste, which unlocks locking and finalizing a reading, favorites-sorted pickers and My Readings. The link can be revoked under Connected Apps in Account Settings.
- A chatless reading share: push a reading to another plugin user, who gets a passive in-game popup. Recipients choose who may send to them (party members, anyone, or nobody) and can block a sender.
- The plugin is published through a custom Dalamud repository (`https://tarotgen.io/plugin/repo.json`) that testers add in Dalamud's settings, with `deploy.ps1 -Target plugin` to build and publish it.
- Plugin account linking API: `POST /api/plugin/authorize` and `POST /api/plugin/token`, with linked tokens listed and revoked at `GET` and `DELETE /api/account/tokens`. Read-only account routes accept a session or a plugin token; destructive and profile routes stay session-only.
- Chatless share API: guest authorization, client registration, inbox, share and block endpoints under `/api/plugin`.
- Card scan-error reports: a "Report scan issue" button in the card lightbox (`POST /api/card-reports`), and an admin Errored Cards page listing reported scans with thumbnail, deck, card, count and dates, with resolve and reopen.
- A "Connect the plugin" page (`/authorize`) offering to sign in and link your account, or continue as a guest.
- A new optional setting, `PLUGIN_IDENTITY_SALT`.

### Security

- The share relay never stores a plaintext roster of players: a recipient's character is kept only as a keyed hash. Sharing answers the same whether or not a recipient exists, accepts or has blocked the sender, so it can't be used to probe who runs the plugin.
- Card reports are rate-limited by an overall cap per address plus a per-address, per-card cooldown, so a card's count can't be inflated.
- The plugin authenticates with bearer tokens over HTTPS, separate from the site's session cookie.

## [4.0.0] - 2026-07-01

### Added

- An OpenAPI 3.1 specification of the API, served at `GET /api/openapi.json`, with an interactive reference (Scalar) at `GET /api/docs`.

### Changed

- Breaking: nearly every endpoint path, and several methods, changed. The site was updated in step, and no aliases for the old paths are kept.
- Resources are plural nouns: `/deck` is `/decks`, `/deck-system` is `/deck-systems`, `/spread` is `/spreads`, `/reading/{id}` is `/readings/{id}`, `/contact` is `/contacts`, and the passkey routes move under `/auth/passkeys`.
- Creates return 201 and deletes return 204. A random reading is `POST /readings/generate`, a custom one is `POST /readings`, and `finalize` is `POST /readings/{id}/finalize` (it was `PUT`).
- Flag toggles are `PATCH` on the resource instead of bespoke `POST` actions: a deck's `usable`, a user's `is_admin`, a contact's `is_read` and the account display name (`PATCH /account`). State transitions stay as `POST /<resource>/{id}/<verb>` (`approve`, `draw`, `unlock`, …).
- Sign-in and session endpoints are under `/auth/*` (`/auth/login`, `/auth/register`, `/auth/activate`, `/auth/me`, …), and the password change is `POST /account/change-password`.
- The retention cleanup is a bulk delete: `DELETE /admin/readings/all?older_than_days=` returning `{ "deleted": N }`.
- Special cards are nested under their deck (`/admin/decks/{deck_id}/special-cards/{card_id}`), and favorites are removed by path (`DELETE /account/favorites/{type}/{id}`) rather than by request body.

## [3.4.0] - 2026-06-30

### Added

- A written REST API reference (`API.md`) documenting every endpoint with its method, auth requirement, request body, responses, rate limits and caching.

## [3.3.0] - 2026-06-28

### Added

- Cloudflare Turnstile on the login form, a privacy-friendly CAPTCHA that guards password sign-in; submission stays disabled until the challenge is solved. With no keys set (`CLOUDFLARE_TURNSTILE_SITEKEY`, `CLOUDFLARE_TURNSTILE_SECRET`), the widget stays hidden and login proceeds unchallenged.
- `GET /api/config` exposes the non-secret Turnstile site key to the site.
- The application version is shown on the admin dashboard header.

### Changed

- `POST /api/user/login` requires a valid `turnstile_token` before credentials are checked, when Turnstile is configured. A failed challenge counts against the per-address login rate limit.
- Deploy connection settings (host, SSH key path, web root) moved out of `scripts/deploy.ps1` into a gitignored `scripts/deploy.config.ps1`.

### Fixed

- The admin panel blanked the whole app for signed-in admins, because of a "Cards" link to a page that doesn't exist. The link is gone, and a single failing component no longer takes down the app.

### Security

- A report-only Content-Security-Policy plus `X-Frame-Options`, `X-Content-Type-Options` and `Referrer-Policy` headers on the app shell.

## [3.2.0] - 2026-06-24

### Changed

- The codebase is split into `frontend/` and `backend/`; the deploy flattens both into the web root.

### Fixed

- A batch of refinements across the site's views and admin screens: consistency, edge-case handling and input validation.

## [3.1.0] - 2026-06-11

### Added

- Additional draws within a reading: a finalized reading can be unlocked to draw more cards, extending the spread rather than starting over.
- Font Awesome Pro v7 duotone icons across the app, and a page for previewing heading fonts.

## [3.0.0] - 2026-06-04

### Added

- User accounts with email and password registration, email activation (single-use links, 24-hour expiry), login, logout and a session check.
- Password reset with short-lived (1-hour) single-use links and a response that doesn't reveal whether an account exists.
- Self-service account management: change display name, change password and delete the account along with its readings.
- Sign in with Google. It links by verified email, registers new users, and refuses unverified Google emails.
- Passkeys: register, rename and delete them, sign in without a password, and switch password login off per account.
- Argon2id password hashing and a shared password-strength policy.
- Deck systems: card definitions (the 78-card structure, naming, meanings) are separate from individual decks, so many decks can share one system.
- Readings in three modes (free draw, spread-based and custom layouts), with card placement, reversals and finalization.
- Spreads (admin-curated and user-submitted), favorites (readings and decks), a public contact form and a public changelog.
- Community submissions of decks, spreads and deck systems, with an admin approval queue.
- An admin section for admin accounts: a dashboard with usage insights (readings per day, top decks and spreads) and management of decks, deck systems, special cards, spreads, submissions, readings, the changelog, users and contact messages. Deck thumbnails are generated.
- A Vue single-page app with a dark tarot look, a toast system and a Markdown editor.
- An installable web app (manifest, service worker, icons) and per-reading Open Graph and Twitter previews for sharing.
- IndexNow notifications to push changed URLs to search engines.

### Changed

- The single-entrypoint PHP and jQuery site was rebuilt as a single-page app on a new API.
- Sessions are stored in the database, with session-fixation protection and a 30-day "remember me" option.

### Removed

- The old server-rendered pages and jQuery interactions.

### Security

- CSRF defense: state-changing requests are rejected unless their origin matches the site.
- Hardened session cookies (`HttpOnly`, `SameSite=Lax`, `Secure` in production), `X-Frame-Options` and `X-Content-Type-Options` headers, opt-in credentialed CORS (never `*`), and per-address rate limiting on registration, login and password-reset requests.

## [2.0.0] - 2026-04-17

### Added

- A Vue-driven reading interface in place of the jQuery interactions.
- Card reversal viewing and flipping in the card viewer, hover effects on cards, and a loading screen for slower draws.

### Changed

- Refreshed the Bulma-based styling.
- The maximum reversal probability is capped at 50%.

### Removed

- The jQuery and lightbox dependencies.

## [1.0.0] - 2025-04-08

Initial release.

### Added

- A server-rendered PHP tarot reading generator with a jQuery front end and a lightbox card viewer.

[Unreleased]: https://github.com/jwill89/app-tarotgen/compare/v6.5.0...HEAD
[6.5.0]: https://github.com/jwill89/app-tarotgen/compare/v6.4.0...v6.5.0
[6.4.0]: https://github.com/jwill89/app-tarotgen/compare/v6.3.3...v6.4.0
[6.3.3]: https://github.com/jwill89/app-tarotgen/compare/v6.3.2...v6.3.3
[6.3.2]: https://github.com/jwill89/app-tarotgen/compare/v6.3.1...v6.3.2
[6.3.1]: https://github.com/jwill89/app-tarotgen/compare/v6.3.0...v6.3.1
[6.3.0]: https://github.com/jwill89/app-tarotgen/compare/v6.2.1...v6.3.0
[6.2.1]: https://github.com/jwill89/app-tarotgen/compare/v6.2.0...v6.2.1
[6.2.0]: https://github.com/jwill89/app-tarotgen/compare/v6.1.0...v6.2.0
[6.1.0]: https://github.com/jwill89/app-tarotgen/compare/v6.0.0...v6.1.0
[6.0.0]: https://github.com/jwill89/app-tarotgen/compare/v5.6.0...v6.0.0
[5.6.0]: https://github.com/jwill89/app-tarotgen/compare/v5.5.1...v5.6.0
[5.5.1]: https://github.com/jwill89/app-tarotgen/compare/v5.5.0...v5.5.1
[5.5.0]: https://github.com/jwill89/app-tarotgen/compare/v5.4.0...v5.5.0
[5.4.0]: https://github.com/jwill89/app-tarotgen/compare/v5.3.0...v5.4.0
[5.3.0]: https://github.com/jwill89/app-tarotgen/compare/v5.2.0...v5.3.0
[5.2.0]: https://github.com/jwill89/app-tarotgen/compare/v5.1.0...v5.2.0
[5.1.0]: https://github.com/jwill89/app-tarotgen/compare/v5.0.0...v5.1.0
[5.0.0]: https://github.com/jwill89/app-tarotgen/compare/v4.1.0...v5.0.0
[4.1.0]: https://github.com/jwill89/app-tarotgen/compare/v4.0.0...v4.1.0
[4.0.0]: https://github.com/jwill89/app-tarotgen/compare/v3.4.0...v4.0.0
[3.4.0]: https://github.com/jwill89/app-tarotgen/compare/v3.3.0...v3.4.0
[3.3.0]: https://github.com/jwill89/app-tarotgen/compare/v3.2.0...v3.3.0
[3.2.0]: https://github.com/jwill89/app-tarotgen/compare/v3.1.0...v3.2.0
[3.1.0]: https://github.com/jwill89/app-tarotgen/compare/v3.0.0...v3.1.0
[3.0.0]: https://github.com/jwill89/app-tarotgen/compare/v2.0.0...v3.0.0
[2.0.0]: https://github.com/jwill89/app-tarotgen/compare/v1.0.0...v2.0.0
[1.0.0]: https://github.com/jwill89/app-tarotgen/releases/tag/v1.0.0
