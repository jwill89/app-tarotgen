# Operations

The runbook for the live site: the host's one-time setup, its backups and how to restore them, what to check after a deploy, the steps a release needs beyond `task deploy`, rolling back, and where the logs are. The deploy itself is documented in `Get-Help .\scripts\deploy.ps1 -Full` and in AGENTS.md, section 6.

The paths below are written as the deploy config's settings name them: `<site folder>` is `WebRoot` (the site's folder, which holds the code and `public/`, Apache's document root), `<data folder>` is `DataDir` (`TAROT_DATA_DIR`: the `.env` and the database), `<service user>` is `ServiceUser` (the account the site runs as), and `<cert>` is `CertName`. The site runs no service of its own: Apache serves `<site folder>/public`, sending its PHP to a PHP-FPM pool of the site's own, so it has no port (`AppPort`) and no `MemoryMax=` to record.

## Host setup

A PHP site on the shared droplet. Run these once as root, with the two folders and the account filled in; each is safe to run again.

```sh
site='<site folder>'
data='<data folder>'
account='<service user>'

# PHP 8.6 and the extensions the app and its packages need (ctype, filter, iconv, openssl,
# pdo and session come with PHP itself), the tools the deploy runs, and Apache's modules.
apt-get install -y php8.6-fpm php8.6-curl php8.6-gd php8.6-gmp php8.6-mbstring php8.6-sqlite3 php8.6-xml composer sqlite3
update-alternatives --set php /usr/bin/php8.6
a2enmod rewrite headers ssl remoteip setenvif http2 proxy_fcgi

# PHP-FPM's pools share one cache of compiled files; this has it check that a pool's account may read a file before handing it over.
grep -qs '^opcache.validate_permission=1' /etc/php/8.6/fpm/conf.d/99-site-accounts.ini \
  || { echo 'opcache.validate_permission=1' > /etc/php/8.6/fpm/conf.d/99-site-accounts.ini && systemctl restart php8.6-fpm; }
systemctl enable --now php8.6-fpm

# The site's account: a locked system account with a group of its own, no home and no shell.
id -u "$account" >/dev/null 2>&1 || useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$account"

# The site's folder (the deploy fills it) and the folder it sits in, root's, and its images, which the site's account writes (the
# WebP copies) and Apache serves: setgid with Apache's group, so each new file is open to it, and to no other site.
# A site still on the flat layout (og.php in the site's folder itself) gets public/ from its first
# 6.0.0 deploy, which carries the images over: an empty public/assets made first would be carried
# instead.
install -d -o root -g root -m 755 "$(dirname "$site")" "$site"
if [ ! -e "$site/og.php" ]; then
  install -d -o root -g root -m 755 "$site/public"
  install -d -o "$account" -g www-data -m 2750 "$site/public/assets" "$site/public/assets/decks"
fi

# The private data: the site's account reads the .env and owns the database's folder; only root changes the .env.
install -d -o root -g "$account" -m 750 "$data"
install -d -o "$account" -g "$account" -m 700 "$data/db"
[ -f "$data/.env" ] || echo "Copy backend/.env.example from the repo to $data/.env (root:$account, 640) and fill it in."
[ -f "$data/db/tarotdb.db" ] || runuser -u "$account" -- touch "$data/db/tarotdb.db"   # the first deploy migrates it

# TAROT_DATA_DIR for SSH sessions; the vhost sets it for the site, the cron file for its jobs.
grep -q '^TAROT_DATA_DIR=' /etc/environment || echo "TAROT_DATA_DIR=$data" >> /etc/environment

# Cloudflare's ranges, which the vhost trusts for the visitor's address, and the shared
# certificate, which must cover tarotgen.io.
[ -s /etc/apache2/cloudflare-ips.txt ] || echo 'Write /etc/apache2/cloudflare-ips.txt from https://www.cloudflare.com/ips/ first.'
openssl x509 -in '/etc/letsencrypt/live/<cert>/fullchain.pem' -noout -ext subjectAltName | grep -q 'DNS:tarotgen.io' \
  || echo 'The certificate does not cover tarotgen.io.'
```

DNS: `tarotgen.io` is a proxied (orange-cloud) A and AAAA record in Cloudflare, pointing at the droplet. The vhost, the PHP-FPM pool, the cron file and the backup timer are installed by the deploy, never by hand; `deploy/apache-vhost.conf`, `deploy/php-fpm.conf` and `deploy/tarotgen.cron` are their templates.

The site keeps its rate limits' counts and its compiled DI container in `<data folder>/tmp`, which the deploy makes and the pool names as PHP's temporary folder. Both can be deleted at any time: the counts start again and the next request compiles the container.

## Backups

Kept on the host, for the database:

- **Daily:** `tarotgen-backup.timer` (SharedDeploy's `Install-BackupTimer`, installed and kept by every backend deploy) runs `tarotgen-backup.service` as `<service user>` at 10:00 UTC, with up to 15 minutes' spread (a missed run happens at the next boot). It copies the live database with `VACUUM INTO`, checks it with `PRAGMA integrity_check`, gzips it and checks that with `gzip -t`, and keeps it as `<data folder>/db/backups/tarotgen-YYYY-MM-DD.db.gz` (UTC date) for 3 days. Take one by hand (before changing production by hand, say) with `sudo systemctl start tarotgen-backup`, which replaces that day's copy.
- **Before each backend deploy's migrations:** `<data folder>/db/tarotdb.db.pre-<yyyyMMdd-HHmmss, UTC>.gz`, written the same way by `Backup-RemoteDatabase`; the newest three are kept, for 14 days at most (the daily job removes the older ones).

Kept off the host:

- **The database:** the owner's own copy off the host holds the daily copies of the last 28 days, so an older one than the host's three comes from there. 28 days is also what the privacy page promises, so no copy is kept longer.
- **The artwork**, `<site folder>/public/assets`, on the owner's PC by each backend deploy unless it runs with `-NoAssetSync`: the card scans (`decks/<id>/Card_XXXX.png`, `Card_Back.png`) and the site's own pictures (favicon, share banner, lightbox arrows), which no repo holds. All of it is public, and nothing a visitor sends is stored there. A folder up to **250 MB** would be archived daily on the host; this one is far over that (5.4 GB on 2026-11-15, 5.0 GB without the WebP copies; 29 decks, 2,228 scans), so it gets no archive on the droplet. Instead each deploy brings a copy of it up to date in `backend/public/assets` on the owner's PC, fetching only what is new or changed, each file checked against the host's SHA-256 (`Sync-LiveFolder`). The WebP copies (`Card_XXXX.webp`, `thumbs/`) are left out: `generate_card_images.php` derives them from the scans. That copy is the artwork's backup; nothing local is deleted when the host loses a file.

## Looking into a live problem

Development runs on made-up data (`task db:seed`). For a problem only the live data shows, `task db:pull` takes a copy on the host, clears its secrets there (`scripts/blank-live-copy.sql`: sessions, passwords, passkeys, tokens, linked Google accounts and email addresses) and downloads it to `<temp folder>\live-copies\TarotGen.io\tarotdb.db`. It still holds what people wrote, so it stays in that folder, and goes as soon as the problem is understood.

To run the site on it, in a terminal of its own:

```powershell
$copy = Join-Path $env:TEMP 'live-copies\TarotGen.io'
$null = New-Item -ItemType Directory "$copy\db"
Move-Item "$copy\tarotdb.db" "$copy\db"
# No SMTP settings, so nothing can be sent, and links that open this copy rather than the live site.
Set-Content "$copy\.env" 'APP_ENV=development', 'APP_URL=http://localhost:5173'
$env:TAROT_DATA_DIR = $copy
task dev
```

Nobody's password works on it. Sign up at `/register` instead, where the activation link is shown on the page, and make that account an admin with `php scripts/make_admin.php <email>` from `backend/`, in a terminal with the same `TAROT_DATA_DIR`. Stop the site before `task db:clean`, which deletes the whole folder.

## Restore steps

The database, from a daily copy or a deploy's snapshot. First stop the site's writes by taking it offline, then put the copy over the database in place as `<service user>`, which keeps its owner and mode:

```sh
a2dissite tarotgen.io && systemctl reload apache2
runuser -u '<service user>' -- sh -c "rm -f '<data folder>/db/tarotdb.db-wal' '<data folder>/db/tarotdb.db-shm' && gunzip -c '<the copy>' > '<data folder>/db/tarotdb.db'"
runuser -u '<service user>' -- sqlite3 '<data folder>/db/tarotdb.db' 'PRAGMA integrity_check; PRAGMA foreign_key_check;'
a2ensite tarotgen.io && systemctl reload apache2
```

The daily job's header on the host (`/usr/local/libexec/shared-deploy/tarotgen-backup`) and the deploy's own messages print the same line with the paths filled in.

The images, from the copy on the owner's PC. Pack it there with Windows' tar as pax, so names keep their UTF-8, and send it on a deploy connection:

```powershell
& (Resolve-TarTool) --format=pax --exclude=.shared-deploy-sync -czf assets-restore.tar.gz -C backend\public assets
$null = Invoke-Upload -Path assets-restore.tar.gz -Destination 'assets-restore.tar.gz'
```

Then on the host, as root, move the live folder aside, unpack beside it, give it back to the site's account and rebuild the WebP copies:

```sh
mv '<site folder>/public/assets' '<site folder>/public/assets.before-restore'
tar -xzf ~/assets-restore.tar.gz -C '<site folder>/public'
chown -R '<service user>':www-data '<site folder>/public/assets'
find '<site folder>/public/assets' -type d -exec chmod 2750 {} + ; find '<site folder>/public/assets' -type f -exec chmod 640 {} +
cd '<site folder>' && runuser -u '<service user>' -- nice -n 19 php scripts/generate_card_images.php
```

Purge `/assets/*` in Cloudflare afterwards if any scan changed (it is edge-cached for 30 days).

## Restore drill

Not run on the host, by the owner's decision of 2026-11-15 (AGENTS.md, Departures). When one is wanted:

1. On the host, as `<service user>`, decompress the newest daily copy into a scratch file: `runuser -u '<service user>' -- sh -c "umask 077; gunzip -c '<data folder>/db/backups/tarotgen-<date>.db.gz' > '<data folder>/tmp/tarotgen-drill.db'"`.
2. `sqlite3 '<data folder>/tmp/tarotgen-drill.db' 'PRAGMA integrity_check; PRAGMA foreign_key_check;'` prints `ok` and nothing else.
3. Compare `SELECT COUNT(*)` of `users`, `readings`, `decks` and `spreads` with the live database's; the copy may be up to a day behind.
4. `rm '<data folder>/tmp/tarotgen-drill.db'`, and write the date here.

Last run on the host: never.

## Production-only checks

After every deploy, in a fresh browser tab with the console open:

1. The home page loads with no Content-Security-Policy refusal in the console: Cloudflare's injected scripts (Bot Fight Mode, Web Analytics) carry the response's nonce only there.
2. Draw a reading as a guest, and open `/login` and `/contact`: the Turnstile check passes, the reading saves, and the console shows no `style-src` refusal (Turnstile runs only on production, so its styles are checked only here).
3. A shared reading's page (`/reading/<id>`) carries its own title and image in its share meta (view the source, or a link-preview tool).
4. Sign in with a password, a passkey and Google: each lands signed in, and the session cookie is `__Host-tarotgen`, Secure and HttpOnly.
5. A password-reset email arrives (it goes out after the response).
6. `/api/docs` renders the API reference (Swagger UI), with no refusal in the console.
7. `https://tarotgen.io/plugin/repo.json` lists the plugin's version with `?v=` on its links.
8. The response headers carry `Strict-Transport-Security`, `Referrer-Policy: same-origin` and `X-Content-Type-Options: nosniff`.

## When the policy blocks something

`CSP_MODE=report-only` in `<data folder>/.env` turns the Content-Security-Policy to report-only without a deploy: set it first when production blocks something, then fix the policy (`Tarot\Utility\ContentSecurityPolicy`) and remove the setting.

## Upgrading to 6.3.1

The site moves from the account every site shared (www-data) to one of its own, `<service user>`, in a PHP-FPM pool of its own. Every block below starts with the site's own values: fill them in each time. In order:

1. On the dev machine, add `$DeployServiceUser` to `scripts/deploy.config.ps1` (the example file says what it holds): a new account's name, which no other site uses.

2. **On the droplet, as root, just before `task deploy`.** The deploy refuses, changing nothing, until this is done. 6.3.0 keeps working with it, and goes on working if the deploy rolls back. After a rollback, the previous release's daily backup can't write its folder until a deploy goes through, so don't leave it like that overnight. Every line is safe to run again; the first run keeps the previous owners and modes.

   ```bash
   site='<site folder>'
   data='<data folder>'
   account='<service user>'
   keep=/root/tarotgen-6.3.1-before
   if [ -d "$data" ] && [ ! -e "$keep" ]; then
     install -d -m 700 "$keep"
     find "$data" "$site" -path "$site/vendor" -prune -o -printf '%m %u:%g %p\n' | gzip -9 > "$keep/modes.txt.gz"
   fi

   # PHP-FPM's shared cache checks each pool's right to a file (every PHP site needs this once).
   echo 'opcache.validate_permission=1' > /etc/php/8.5/fpm/conf.d/99-site-accounts.ini && systemctl restart php8.5-fpm

   # The site's account, with www-data's group as a second one until step 4.
   id -u "$account" >/dev/null 2>&1 || useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$account"
   usermod -a -G www-data "$account"

   # What the site writes becomes the account's. The group stays www-data's, which 6.3.0 writes through.
   chown -R "$account:www-data" "$data/db" "$site/public/assets"
   chmod 2770 "$data/db"
   for f in tarotdb.db tarotdb.db-wal tarotdb.db-shm passkey-decoy.key; do [ ! -e "$data/db/$f" ] || chmod 660 "$data/db/$f"; done
   find "$site/public/assets" -type d -exec chmod 2775 {} + ; find "$site/public/assets" -type f -exec chmod 664 {} +
   ```

3. `task deploy`. The site answers with errors for a few seconds while it moves from one account to the other. The rate limits' counts start again.

4. **On the droplet, once the [production-only checks](#production-only-checks) pass.** This closes the site's files to www-data, so to every other site. After it, going back to 6.3.0 needs step 2 again, and the `.env` and `<data folder>` given to www-data's group.

   ```bash
   site='<site folder>'
   data='<data folder>'
   account='<service user>'
   gpasswd -d "$account" www-data
   chown root:"$account" "$data" "$data/.env" && chmod 750 "$data" && chmod 640 "$data/.env"
   chown -R "$account:$account" "$data/db" && chmod 00700 "$data/db"
   chown -R "$account:www-data" "$site/public/assets"
   find "$site/public/assets" -type d -exec chmod 2750 {} + ; find "$site/public/assets" -type f -exec chmod 640 {} +
   systemctl reload php8.5-fpm
   # What the site kept in the host's own temporary folder.
   rm -rf /tmp/tarot_di_cache /tmp/tarot_rl_*.json
   # The account is shut in and the others out: each of these says "Permission denied".
   runuser -u www-data -- cat "$data/.env" >/dev/null
   runuser -u www-data -- ls "$data/db" >/dev/null
   runuser -u "$account" -- touch "$site/api/x"
   ```

5. Check that the card images still load, and that `ls -l <data folder>/tmp` shows `tarot_di_cache` and, after a sign-in, `tarot_rl_user_login.json`. The next morning, `systemctl status tarotgen-backup` and `journalctl -t tarotgen-retention` show both jobs ran.

6. Once every PHP site on the host has an account of its own: `chown root:root <folder>`, with the folder that holds every site's (`<site folder>`'s parent). Until then the separation isn't whole: Apache's user, www-data, may open the site's PHP-FPM socket, and so may a site that still runs as www-data. Leave Apache's own PHP setup and the shared pool in place: without them, a site whose vhost names no pool would send its PHP source to visitors.

## Upgrading to 6.0.0

The site moves onto a `public/` document root, the database's timestamps are rebuilt in RFC 3339 form, and the cron file goes in through `Install-HostConfig`. This is also the first deploy to install the site's vhost: 5.6.0's step for it never reached the host, where certbot's `tarotgen.io-le-ssl.conf` still served port 443 on 2026-11-16, so Upgrading to 5.6.0's steps 2 to 4 run with this deploy.

Deployed on 2026-11-16, with every step below done that day:

- `sudo apachectl -S` shows `tarotgen.io.conf` alone serving ports 80 and 443 for both names, certbot's file disabled and kept; the three migrations are recorded, every reading's time is in RFC 3339 form, and the database's integrity and foreign-key checks are clean.
- The browser found no policy report on Home, New Draw, `/login`, `/contact` or `/api/docs` while the policy was report-only, nor after it was enforced again; Turnstile loads on all three of its pages, and the headers, the `__Host-tarotgen` cookie and the plugin's `repo.json` are as the production-only checks want them.
- The first copy of the images came in one plain SSH stream, 5.0 GB in 23 minutes, since the deploy's shared connection then ran at well under 1 MB/s (shared-tooling 2.16.0 gives such copies a connection of their own). `Sync-LiveFolder` then found all 2,237 files current.
- The flat layout's leftovers are gone, after a check that `public/assets` held every deck and all 6,693 files.

Still to check by hand: a guest draw and its reading's share meta (Turnstile asked for its checkbox), the three sign-ins, and a password-reset email.

Done before the deploy, on 2026-11-16:

- `$DeployDataDir` is in `scripts/deploy.config.ps1`, taken from the host's `TAROT_DATA_DIR`. The config already held the vhost's settings: `CertName`, `ServerAdmin`, `ServerName` and `ServerAlias` (`www.tarotgen.io`, which the live sites serve too). The certificate covers `tarotgen.io` but not `www.tarotgen.io`, as before; Cloudflare still reaches it.
- The host has what the release needs: Apache's modules (rewrite, headers, ssl, remoteip, setenvif, http2, proxy_fcgi), Cloudflare's ranges in `/etc/apache2/cloudflare-ips.txt`, PHP 8.5.14 with every extension the host setup lists, the deploy's tools, 17 GB free, ten daily backups, and no `public/` yet, which the deploy makes.

The steps, in order:

1. Just before the deploy, as root: give the site's folder and its `.deploy` (www-data's until now) to root, as the host setup has it, and turn the policy to report-only. 5.6.0 runs on both.

   ```sh
   chown root:root '<site folder>' '<site folder>/.deploy' && chmod 755 '<site folder>' '<site folder>/.deploy'
   cp -p '<data folder>/.env' '<data folder>/.env.bak-6.0.0' && printf '\nCSP_MODE=report-only\n' >> '<data folder>/.env'
   ```

2. Run `task deploy` at a quiet hour; the backend goes first, which the move needs (a frontend- or plugin-only deploy refuses until it has). On the host, the deploy:
   1. builds the new code with `public/` holding the API's front controller, `og.php` and the `.htaccess`, and carries the site's `dist`, `plugin` and `assets` into it as hard links (nothing is copied, and the old folders stay as they are);
   2. snapshots the database, swaps the code in, and runs the migrations: the one that rebuilds every timestamp column takes a few seconds;
   3. installs `/etc/cron.d/tarotgen` from the template, and the vhost with its document root at `<site folder>/public`, HSTS and the two lines that take the visitor's address from Cloudflare, disabling certbot's `tarotgen.io-le-ssl.conf`;
   4. publishes the plugin, 0.9.0.

   Between the swap and Apache's reload at the end of the run, the API answers 404 for a few seconds, once.
3. If the deploy rolls back, put the database back with the restore command it prints: 5.6.0's code can't write to the rebuilt tables.
4. The first pull of the images afterwards fetches about 5 GB into `backend/public/assets` (later ones fetch only what changed). Run the deploy with `-NoAssetSync` to put it off.
5. Everyone signs in again once: the session cookie has a new name. Linked plugins keep working, as their tokens don't use the cookie.
6. Check `sudo apachectl -S` on the host: `tarotgen.io.conf` alone serves ports 80 and 443 for `tarotgen.io` and `www.tarotgen.io`.
7. Run the production-only checks above and watch the console for `style-src` reports: the pages' policy now refuses inline styles that don't carry the response's nonce, and Turnstile and Cloudflare's injected scripts run only on production. Once there are none, enforce the policy again:

   ```sh
   sed -i '/^CSP_MODE=/d' '<data folder>/.env' && rm '<data folder>/.env.bak-6.0.0'
   ```

8. Last, once 6.0.0 is staying (5.6.0 can't be put back by hand without them), remove what the flat layout left in `<site folder>`: `.htaccess`, `og.php`, `dist`, `dist.old`, `plugin`, `plugin.old` and `assets` (its files are hard links that `public/assets` also holds, so removing it frees nothing and loses nothing). Check `<site folder>/public/assets/decks` lists the decks before removing `assets`.

   ```sh
   cd '<site folder>' && ls public/assets/decks | wc -l && rm -rf .htaccess og.php dist dist.old plugin plugin.old assets
   ```

## Upgrading to 5.6.0

The deploy now ships the site's Apache vhost (`deploy/apache-vhost.conf`, both ports) and retires the files certbot wrote for it. One step comes before the first deploy; the rest the deploy does itself.

1. In the git-ignored `scripts/deploy.config.ps1`, add the two settings the vhost needs, as `scripts/deploy.config.example.ps1` shows: `$DeployCertName`, the folder under `/etc/letsencrypt/live` whose certificate covers every name the site serves, and `$DeployServerAdmin`, the address Apache shows on its error pages. Add `$DeployServerName` and `$DeployServerAlias` only if the site serves more than the host of its address (`tarotgen.io`); every name needs the certificate to cover it.
2. Run `task deploy`. Before it changes anything else on the host, the deploy:
   1. fills the template and uploads it with the release;
   2. finds the other enabled sites serving the same names, which is certbot's `tarotgen.io-le-ssl.conf` (the port-443 site);
   3. tries Apache with the new file enabled and those sites gone, on a copy of its config, and stops, changing nothing, if Apache refuses it;
   4. installs `/etc/apache2/sites-available/tarotgen.io.conf` over certbot's port-80 file, keeping the previous one as `tarotgen.io.conf.old`, enables it, and disables `tarotgen.io-le-ssl.conf` (it stays in `sites-available`).
3. The backend and frontend steps then run as always. Apache reloads once they have succeeded, and the smoke check fetches the site through Cloudflare. If the check fails, the previous vhost files and the disabled site go back with the code.
4. Check `sudo apachectl -S` on the host: `tarotgen.io.conf` alone serves ports 80 and 443 for the site's names.

From then on, a change to the vhost goes into the template and ships with the next deploy. Nobody runs `certbot --apache` for the site: the certificate renews by DNS and only its files change.

## Rolling back

A deploy whose smoke check fails puts back what it changed itself, the plugin and the frontend first, then the code, the pool, the cron file and the vhost; the database stays as the migrations left it, and the deploy prints the snapshot's restore command (above). When that didn't happen, put the previous release back by hand with the same functions, on one connection from the repo's root:

```powershell
Import-Module .\shared\deploy\pwsh\SharedDeploy.psd1
$s = Resolve-DeploySetting -ConfigPath scripts\deploy.config.ps1 -Value @{} -Required VpsHost, VpsUser, KeyPath, WebRoot
$null = $s | Open-DeployConnection
try {
    Restore-RemoteDirectory -Live "$($s.WebRoot)/public/plugin"          # public/plugin.old
    Restore-RemoteDirectory -Live "$($s.WebRoot)/public/dist"            # public/dist.old
    Restore-RemoteItemSet -Root $s.WebRoot -Backup '.deploy/backend-prev' -ServerName 'tarotgen.io' `
        -Item 'public', 'api', 'includes', 'scripts', 'db', 'openapi.json', 'phinx.php', 'composer.json', 'composer.lock', 'vendor'
    Restore-HostConfig -Name 'tarotgen'                                  # the pool's and the cron file's previous copies
} finally { Close-DeployConnection }
```

Run only the lines for the parts that went wrong. The previous vhost comes back with `-ServerName` (`tarotgen.io.conf.old`, and any site it retired). Code from before a release's migrations may not run on the migrated database: then restore the snapshot from before them too. A deploy run with `-NoBackup` kept none of these copies: then ship a release that undoes the change, since the deploy always ships the newest tag.

## Logs

- PHP and Apache errors: `/var/log/apache2/error.log` (`AH01071 … PHP message:` lines) and `/var/log/php8.6-fpm.log`, beside the droplet's other sites': filter by `<site folder>`. Requests: `/var/log/apache2/access.log`, where one whose address, or whose referring page's, carries a `token` or a `code` (an account link, the way back from Google) is logged without its query and that page.
- The daily backup: `journalctl -u tarotgen-backup`.
- Retention: `journalctl -t tarotgen-retention` (a run, or a skip when that day's backup is missing).
- A deploy prints its own steps; the host keeps nothing of them beyond the release it recorded (`~/.shared-deploy/tarotgen-backend` and `-frontend` of the SSH user).

## Retention

`/etc/cron.d/tarotgen` (from `deploy/tarotgen.cron`) runs `scripts/retention.php` as `<service user>` at 10:30 UTC, after the backup's window, and only when that day's backup exists. It deletes guest readings (`user_id IS NULL`) older than 365 days and those past the expiry a guest chose, contact messages older than 365 days (one from an account goes with the account before that) and plugin draw-key codes that expired unredeemed, then runs `ANALYZE`. Preview a run without changing anything (the same DELETEs in a transaction that is rolled back), also under cron's bare environment:

```sh
cd '<site folder>' && runuser -u '<service user>' -- env TAROT_DATA_DIR='<data folder>' php scripts/retention.php --dry-run
env -i TAROT_DATA_DIR='<data folder>' runuser -u '<service user>' -- php '<site folder>/scripts/retention.php' --dry-run
```

## Retired files on the host

Removed on 2026-11-16, with the owner's approval, once the daily copies were confirmed (ten in `<data folder>/db/backups`): `<old backups>`, the folder the old nightly job wrote to, with the old nightly copies (14, from 2026-10-29 to 2026-11-06), the cron file from before the 2026-10-28 move of the data out of the web root, and the two copies of the old `.env`, vhost and `/etc/environment` that move kept. What the 6.0.0 deploy left in `<site folder>` from the flat layout was removed the same day (Upgrading to 6.0.0, step 8). Kept on purpose: the deploy's rollback copies (`.deploy/backend-prev`, `tarotgen.io.conf.old`, certbot's disabled `tarotgen.io-le-ssl.conf`, the cron file's previous copy) and `/root/tarotgen-6.0.0-prep.txt`, the site folder's owners before 6.0.0.
