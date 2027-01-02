# Putting Hub on a server

This takes Hub from an empty server to signed in, on [Laravel Forge](https://forge.laravel.com), then lists [every setting](#every-setting) and [what to check](#checks-on-the-real-server).

The names here are made up: use your own for `hub.example.com`, `you@example.com` and the bucket names. Forge's, Cloudflare's and other tools' wording may differ. Anything marked (**check**) hasn't been tried.

**Where a command runs** is said each time:

- **your computer:** a terminal on your own machine;
- **the server:** over SSH, as the site's user, in the site's `current` folder (`cd ~/hub.example.com/current`). If `php -v` doesn't say 8.4, use `php8.4` for `php`;
- **Forge:** Forge's website.

You'll need a Flux Pro licence, a Cloudflare account with R2, and a Mailgun domain that's ready to send, with an API key that can send for it.

## 1. The server

**Forge:** a server with **PHP 8.4** and **Postgres**, the newest version offered. It also needs Node 22 for building the pages, and PHP's `intl`, `pdo_pgsql` and `zip` extensions.

Set the server's **maximum upload size to at least 10 MB** (**check** that it changes both PHP's and nginx's limit). A 5 MB file sent to Hub as base64 makes a request of about 7 MB. Larger files go straight to R2 and don't pass through the server.

**How you know,** on the server (before there's a site, in the home folder): `php8.4 -m` lists `intl`, `pdo_pgsql` and `zip`, `node -v` starts `v22`, and `pg_dump --version` answers. [Server check 4](#checks-on-the-real-server) tries the upload limit.

## 2. The database

**Forge:** make a database, such as `hub`, and choose the user Hub will sign in as (Forge's `forge` user will do). That user has to be able to make tables: since Postgres 15, that takes owning the database or being a superuser, and without it the first `migrate` fails.

**How you know,** on the server (it asks for the database password):

```bash
psql -h 127.0.0.1 -U forge -d hub -c 'select pg_get_userbyid(datdba) from pg_database where datname = current_database()'
```

It should print the user's name. If it prints another and the first deploy can't make tables, make Hub's user the owner, as a Postgres admin: `ALTER DATABASE hub OWNER TO forge;`.

## 3. DNS

Point `hub.example.com` **straight at the server**, not through a proxy (in Cloudflare, a grey cloud, "DNS only"). Hub trusts no proxy, so through one everyone would share the proxy's addresses in the sign-in limits.

**How you know,** on your computer: `dig +short hub.example.com` prints the server's address.

## 4. The site

**Forge:**

1. Make a site for `hub.example.com` from Hub's repository, branch `main`, with PHP 8.4.
2. Turn **zero-downtime deployments** on. It can only be chosen when the site is made.
3. Turn **push to deploy** off, so that merging changes nothing live. Later deploys are [step 15](#15-deploying-from-now-on).
4. Make sure `storage` is a path shared between releases, and add it if it isn't (**check** whether Forge adds it by itself). It holds the keys that apps' tokens are signed with, and unshared, each deploy loses them.
5. Add **Composer credentials** for `composer.fluxui.dev`: your Flux account's email and licence key.
6. Turn on the **certificate** (Let's Encrypt).

If Forge deploys as soon as the site is made (**check**), that deploy fails for want of settings, which is fine.

**How you know:** Forge shows the certificate as active. The shared `storage` is checked in step 8.

## 5. R2 for files

Do this before anyone uploads. Changing `FILES_DISK` later doesn't move the files already there.

1. **Cloudflare:** make an R2 bucket, such as `example-hub-files`, and leave public access off.
2. Make an API token with **Object Read & Write** on that bucket only (R2's **Overview**, then **Manage** beside API Tokens, **check**). The secret is shown once. Note the account's S3 endpoint too: `https://<account id>.r2.cloudflarestorage.com`, or with `.eu.` before `r2` for a bucket in the EU.
3. In the bucket's settings, under its CORS policy, on the **JSON** tab (**check**), put this, with your own address and no slash at the end. It can take half a minute to work.

   ```json
   [
     {
       "AllowedOrigins": ["https://hub.example.com"],
       "AllowedMethods": ["PUT"],
       "AllowedHeaders": ["content-type", "x-amz-checksum-sha256"],
       "MaxAgeSeconds": 3600
     }
   ]
   ```

Only uploads from a browser need the rule. Downloads are redirects.

**How you know:** [server checks 5 and 6](#checks-on-the-real-server). Hub relies on R2 refusing a file that doesn't match, which hasn't been tried, so do both before anyone uploads.

## 6. The settings

1. **Your computer,** in a copy of Hub: make the app key. It prints one and changes nothing.

   ```bash
   php artisan key:generate --show
   ```

2. **Forge,** the site's environment settings: replace what's there with this, filling in the empty ones.

   ```dotenv
   APP_NAME=Hub
   APP_ENV=production
   APP_KEY=
   APP_DEBUG=false
   APP_URL=https://hub.example.com

   HUB_ADMIN_NAME='Your Name'
   HUB_ADMIN_EMAIL=you@example.com

   LOG_CHANNEL=stack
   LOG_STACK=daily
   LOG_LEVEL=info

   DB_CONNECTION=pgsql
   DB_HOST=127.0.0.1
   DB_PORT=5432
   DB_DATABASE=hub
   DB_USERNAME=forge
   DB_PASSWORD=

   SESSION_DRIVER=database
   SESSION_SECURE_COOKIE=true
   QUEUE_CONNECTION=database
   CACHE_STORE=database

   MAIL_MAILER=mailgun
   MAILGUN_DOMAIN=
   MAILGUN_SECRET=
   MAILGUN_ENDPOINT=api.mailgun.net
   MAIL_FROM_ADDRESS=hub@mail.example.com
   MAIL_FROM_NAME="${APP_NAME}"

   FILES_DISK=files_r2
   FILES_R2_ACCESS_KEY_ID=
   FILES_R2_SECRET_ACCESS_KEY=
   FILES_R2_BUCKET=example-hub-files
   R2_ENDPOINT=

   BACKUP_DISK=
   ```

   - **Put a value with a `#`, a space or a `$` in single quotes.** Unquoted, a `#` cuts the value short without a word, and a space stops Hub reading the settings at all.
   - A value with a single quote in it can't go inside single quotes. Put it in double quotes instead, with a backslash before each `\`, `"` and `$` in it. So `it's$5` is written `"it's\$5"`.
   - For a Mailgun domain in the EU, `MAILGUN_ENDPOINT=api.eu.mailgun.net`.
   - Leave `BACKUP_DISK` empty until [step 13](#13-backups).

3. **Save a copy of the whole thing in a password manager,** and update it whenever it changes. Backups don't hold it.

**How you know:** [server check 1](#checks-on-the-real-server), once deployed.

## 7. The deploy script and the first deploy

**Forge:** set the site's deploy script to this, then deploy.

```bash
$CREATE_RELEASE()

cd $FORGE_RELEASE_DIRECTORY

$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader
npm ci
npm run build
$FORGE_PHP artisan optimize
$FORGE_PHP artisan migrate --force

$ACTIVATE_RELEASE()

$RESTART_QUEUES()
$FORGE_PHP artisan queue:restart
```

Forge stops a deploy at the first command that fails, so a failed build never goes live (**check**). Keep `npm ci` and `npm run build` on lines of their own: joined into one line, a failed `npm ci` may not stop the deploy.

Hub needs no `storage:link`. `queue:restart` reaches a worker however it was set up.

**How you know:** the deploy's log ends without an error, and on your computer this prints `200`:

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://hub.example.com/up
```

`/up` says the app runs. It doesn't check the database.

## 8. Once only: the sign-in keys and the first data

**The server.** First check `storage` is shared:

```bash
ls -ld storage
```

The line should start with `l`, a link. If it starts with `d`, stop and fix the sharing (step 4): the next deploy would lose the keys. Then:

```bash
php artisan passport:keys
php artisan db:seed --force
```

The first makes the two keys that apps' and programs' tokens are signed with. The second makes you an admin, and makes the projects, labels and programs.

**Don't seed again.** It would undo renamed projects and edited labels. Keep `HUB_ADMIN_EMAIL` set all the same: it's also the reporter of an issue a program makes without naming one.

**How you know:** `ls -l storage/oauth-private.key storage/oauth-public.key` shows both, and this prints your address and no other:

```bash
php artisan tinker --execute 'echo App\Models\User::query()->pluck("email")->implode(", ");'
```

## 9. Sign in

Open `https://hub.example.com`, give your address, and follow the link in the email. It works once, within 15 minutes.

**How you know:** you're in, on the Triage page. If there's an error or no email, check the `MAIL` settings, and on the server look at the log: `tail -n 50 storage/logs/laravel-*.log`.

## 10. The queue worker

**Forge:** add a queue worker to the site: connection `database`, queue `default`, timeout **60** seconds, one process (**check** the form's fields). The timeout has to stay under the 90 seconds after which the queue hands a job out again, so leave `DB_QUEUE_RETRY_AFTER` unset.

The worker handles GitHub's deliveries. Sign-in emails and backup emails don't use it.

**How you know,** on the server, this shows Hub's one worker and no other site's:

```bash
ps aux | grep '[q]ueue:work' | grep hub.example.com
```

If it shows nothing, Forge's command may not have the site's folder in it (**check**). Run it without the last `grep`, and for each worker's process id (the second column), `ls -l /proc/<process id>/cwd` shows the folder it runs in. [Server check 8](#checks-on-the-real-server) shows the worker does a job.

## 11. The scheduler and its heartbeat

1. **Forge:** turn on the site's **Laravel Scheduler**, which runs `schedule:run` every minute.
2. Turn on **Monitor with heartbeats** for that scheduled job, and set **Notify me after** to a few minutes, such as 5. Forge gives an address for the job to ping (**check**, including that your Forge plan has heartbeats).

   If the toggle's job doesn't offer it, **turn the Laravel Scheduler toggle off first**, then make the scheduled job yourself, every minute, as the site's user, and turn on monitoring for that one: `php8.4 /home/forge/hub.example.com/current/artisan schedule:run` (**check**). With both on, `schedule:run` runs twice each minute and tasks run twice.
3. **Forge,** the environment settings: add `HUB_HEARTBEAT_URL=<the address>`.
4. **The server:** cache the settings, as [After changing a setting](#after-changing-a-setting) says.

Each minute, once the database has answered, Hub pings the address. The pings stop, and Forge tells you, if the scheduler, the server or the database stops, or while Hub is in maintenance mode. It doesn't notice a stopped queue worker.

A ping that fails writes the address to Hub's log, so anyone who can read the log could send pings of their own.

**How you know:** `php artisan schedule:list` on the server shows `heartbeat` every minute, and within a few minutes Forge shows the heartbeat as healthy (**check**).

## 12. The GitHub App

Follow [Hub's GitHub App](github-app.md) for the **Hub** app (not the dev one): its steps 1 to 4. Its settings go in the environment settings in Forge, then follow [After changing a setting](#after-changing-a-setting), also where that guide says to cache the config. Its step 6 is done by steps 7, 10 and 11 here.

**How you know:** [server check 8](#checks-on-the-real-server).

## 13. Backups

Follow [Setting up](backups.md#setting-up) in the backups guide, which sets `BACKUP_DISK` and the rest. The backups have a bucket and a token of their own, apart from the files'. Where that guide says to cache the config, follow [After changing a setting](#after-changing-a-setting).

**How you know:** its step 7 lists a backup in each set.

## 14. Tokens for programs

**Hub,** on the **Admin** page: choose **Create token** beside a program. The token is shown once, in your browser. Copy it straight to where the program keeps its secrets.

**Don't run `php artisan program:token` in Forge's Commands panel,** whose history may keep what a command prints. The same goes for `config:show`, which prints secrets.

**How you know:** the token is listed under its program, and **Last used** fills in once the program calls.

## 15. Deploying from now on

A merge doesn't deploy. To deploy, ask Claude Code, in the main checkout, to deploy Hub: it follows the [`deploy-website` skill](../.claude/skills/deploy-website/SKILL.md).

**Your computer,** once:

1. Install the Forge CLI and sign in (**check**):

   ```bash
   composer global require laravel/forge-cli
   forge login
   ```

2. In the main checkout, make `.claude/deploy-website.local` with these three lines, and your own values: the site's address, how you reach the server over SSH, and the server's Forge id.

   ```
   SITE=hub.example.com
   SSH=forge@203.0.113.10
   FORGE_SERVER_ID=1234567
   ```

**Never commit that file.** Git ignores it.

**How you know:** `git status` doesn't list the file, and `ssh <SSH> 'git -C ~/hub.example.com/current rev-parse HEAD'`, with your `SSH` value, prints a commit (**check**). After the next merge it prints the same one until you deploy.

## After changing a setting

**The server:**

```bash
php artisan config:cache
php artisan queue:restart
```

Until then, Hub carries on with the old settings.

Even then, the website may keep the old settings until PHP-FPM is reloaded, while commands on the server already see the new ones (**check**). So after a change the website uses, reload PHP-FPM in Forge, or deploy the site again.

## Every setting

Every name in `.env.example` is here. `.env.example` is for development, so don't copy it to the server as it is.

**Wrong if copied from `.env.example`:**

| Name | What it's for | If it's wrong |
|---|---|---|
| `APP_ENV` | `production` on the server | As `local`, seeding adds a test admin, and commands that wipe the database are allowed. |
| `APP_DEBUG` | `false` on the server | As `true`, an error page can show settings, secrets among them. |
| `APP_URL` | Hub's address, with `https` | The sign-in link and other addresses point elsewhere. |
| `LOG_STACK` | `daily` | `single` is one file that only grows. |
| `LOG_LEVEL` | `info` | `debug` logs more than the server needs. |
| `DB_USERNAME` | The database's user | Hub can't reach the database. |
| `MAIL_MAILER` | `mailgun` | As `log`, nothing is sent, and sign-in links are written to the log. |
| `FILES_DISK` | `files_r2` | As `files`, files are kept on the server, and in the nightly backup. |

**Empty there, and needed:**

| Name | What it's for | Without it |
|---|---|---|
| `APP_KEY` | Encrypts cookies and other data | No page loads. Changing it signs everyone out, and apps connected through OAuth have to reconnect. |
| `DB_PASSWORD` | The database user's password | Hub can't reach the database. |
| `HUB_ADMIN_NAME` | Your name, for the seeder | Your name is taken from your address. |
| `HUB_ADMIN_EMAIL` | Makes you an admin, and is the default reporter and who made what's imported | Seeding makes no one, a program has to name a reporter, and [importing from Linear](linear-import.md) refuses. |
| `MAILGUN_DOMAIN` | The domain mail is sent through | No sign-in email. |
| `MAILGUN_SECRET` | Mailgun's API key | No sign-in email. |
| `FILES_R2_ACCESS_KEY_ID` | The files token | Uploads fail. |
| `FILES_R2_SECRET_ACCESS_KEY` | The files token's secret | Uploads fail. |
| `FILES_R2_BUCKET` | The files bucket | Uploads fail. |
| `R2_ENDPOINT` | The R2 account's address, for files and backups | Requests go to the wrong place and fail. |

**Not in `.env.example`, to add:** `SESSION_SECURE_COOKIE=true`, which keeps the session cookie to https.

**To check:**

| Name | What it should be |
|---|---|
| `APP_NAME` | `Hub`. Without it, emails say "Laravel". |
| `DB_CONNECTION` | `pgsql`. Without it Hub tries SQLite. |
| `DB_HOST`, `DB_PORT` | `127.0.0.1` and `5432` for a database on the same server. |
| `DB_DATABASE` | The database from step 2. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Who mail is from, at your Mailgun domain. |
| `MAILGUN_ENDPOINT` | `api.mailgun.net`, or `api.eu.mailgun.net` in the EU. |

**Keep as they are:**

- `QUEUE_CONNECTION`, `CACHE_STORE` and `SESSION_DRIVER`: all `database`.
- `LOG_CHANNEL`: `stack`.
- `SESSION_LIFETIME`, `SESSION_ENCRYPT`, `SESSION_PATH` and `SESSION_DOMAIN`.

**Set in a later step:**

| Names | Where |
|---|---|
| `HUB_HEARTBEAT_URL` | [Step 11](#11-the-scheduler-and-its-heartbeat) |
| `GITHUB_WEBHOOK_SECRET`, `GITHUB_APP_CLIENT_ID`, `GITHUB_APP_PRIVATE_KEY` | [Step 12](#12-the-github-app) |
| `BACKUP_DISK`, `BACKUPS_R2_ACCESS_KEY_ID`, `BACKUPS_R2_SECRET_ACCESS_KEY`, `BACKUPS_R2_BUCKET`, `BACKUP_ARCHIVE_PASSWORD`, `BACKUP_MAIL_TO`, `DB_DUMP_BINARY_PATH` | [Step 13](#13-backups) |

**Leave out:**

- `LINEAR_API_KEY` and `LINEAR_REPORTERS`: only while [importing from Linear](linear-import.md). Delete both afterwards.
- `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_USE_PATH_STYLE_ENDPOINT`: Hub's disks don't use them, and with an R2 key missing, the AWS library could try these in its place.
- `REDIS_CLIENT`, `REDIS_HOST`, `REDIS_PASSWORD`, `REDIS_PORT`, `MEMCACHED_HOST`.
- `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`: for SMTP.
- `FILESYSTEM_DISK`, `BROADCAST_CONNECTION`, `BCRYPT_ROUNDS`, `LOG_DEPRECATIONS_CHANNEL`.
- `APP_LOCALE`, `APP_FALLBACK_LOCALE`, `APP_FAKER_LOCALE`, `APP_MAINTENANCE_DRIVER`, `APP_MAINTENANCE_STORE`, `CACHE_PREFIX`, `PHP_CLI_SERVER_WORKERS`, `VITE_APP_NAME`.

**Keep unset:** `DB_QUEUE_CONNECTION`, as a delivery from GitHub and its job are saved together only in Hub's own database, and `DB_QUEUE_RETRY_AFTER` (step 10). Passport needs no `PASSPORT_*` settings: its keys are the two files from step 8.

## Checks on the real server

Do these in order. They leave some things behind that Hub can't delete, so upload nothing private:

- **A test project,** "Deployment check", with the key `CHECK`.
- **One test issue** in it.
- **The files you finish uploading** to that issue. Hub has no way to delete a finished upload. Check 10 copies them to the backups bucket, where a bucket lock keeps them.

Check 9 stops the scheduler for a while.

**Before you start,** make the test project, on the server:

```bash
php artisan tinker --execute 'echo app(App\Actions\Projects\CreateProject::class)->handle("Deployment check", "CHECK")->key;'
```

It prints `CHECK`. It can only be made once: a second try is refused because the key has already been taken. Hub can't delete it. It has its own project because issues imported from elsewhere keep their numbers, so a test issue in a real project would take a number that an imported one needs.

Then, in Hub, make one issue in that project, titled such as "Test the server". It's `CHECK-1`, and Hub can't delete it either.

1. **The site.** On your computer:

   ```bash
   curl -s -o /dev/null -w '%{http_code}\n' https://hub.example.com/up
   curl -sI http://hub.example.com/up
   curl -sI https://hub.example.com/login
   curl -s https://hub.example.com/robots.txt
   ```

   In order: `200`; a `301` to the https address (**check**); headers that include `x-frame-options` and `x-content-type-options` (**check** that Forge's nginx adds them; if not, add `add_header X-Frame-Options "SAMEORIGIN";` and `add_header X-Content-Type-Options "nosniff";` to the site's nginx configuration); and `Disallow: /`.

   On the server, `php artisan about` shows environment `production`, debug mode off, config and routes cached, mail `mailgun`, and queue and session `database`.

2. **Signing in.** The email comes from the sender you set, its link starts `https://hub.example.com`, and following it signs you in.

3. **Apps can find where to sign in.** On your computer:

   ```bash
   curl -s https://hub.example.com/.well-known/oauth-protected-resource/mcp
   curl -s https://hub.example.com/.well-known/oauth-authorization-server
   ```

   Every address in both starts `https:\/\/`, and none `http:\/\/`.

4. **The upload limit.** On your computer, send 8 MB with no token:

   ```bash
   head -c 8000000 /dev/zero > /tmp/hub-8mb
   curl -s -o /dev/null -w '%{http_code}\n' -H 'Accept: application/json' -H 'Content-Type: application/json' --data-binary @/tmp/hub-8mb https://hub.example.com/api/v1/issues
   rm /tmp/hub-8mb
   ```

   It should print `401`: the request got through and was refused for having no token. `413` means the limit in step 1 is too low.

5. **R2, without a browser.** On the server:

   ```bash
   printf 'hub upload check\n' > /tmp/hub-check.txt
   php artisan upload:start /tmp/hub-check.txt --person=you@example.com
   ```

   **Before running anything else,** look at the address in quotes at the end of the `curl` command it prints. It has to start with your `R2_ENDPOINT`. If it starts with Hub's own address, `FILES_DISK` is wrong: set it to `files_r2`, cache the settings as [After changing a setting](#after-changing-a-setting) says, and run `upload:start` again. If it starts with anything else, fix `R2_ENDPOINT` in the same way.

   Then run the `curl` command, as it is, and `php artisan upload:finish <id> --person=you@example.com`. It should say "Finished upload". Put the Markdown it prints in the test issue.

   Then check R2 refuses the wrong file. The second line below changes the file after the upload has started, and keeps its size:

   ```bash
   printf 'first file\n' > /tmp/hub-swap.txt
   php artisan upload:start /tmp/hub-swap.txt --person=you@example.com
   ```

   ```bash
   printf 'other file\n' > /tmp/hub-swap.txt
   ```

   Now run the `curl` command it printed. **It has to fail**. The command hides R2's own message, so you see only:

   ```
   curl: (22) The requested URL returned error: 400
   ```

   `400` is what to expect (**check**). A `403` more likely means the link had expired (it lasts 15 minutes) or R2 refused the signature, which doesn't prove R2 checks the file. In that case, start again from the first of these three commands and run the `curl` command straight away. Don't run `upload:finish`. **If `curl` succeeds, stop, and don't let anyone upload:** Hub checks only the size of a file on R2, so it needs a change.

   While you're here, start the two uploads that check 12 needs. Send the first with its `curl` command, and don't send the second or finish either. Note both ids.

   ```bash
   printf 'left behind and sent\n' > /tmp/hub-left-1.txt
   printf 'left behind, never sent\n' > /tmp/hub-left-2.txt
   php artisan upload:start /tmp/hub-left-1.txt --person=you@example.com
   php artisan upload:start /tmp/hub-left-2.txt --person=you@example.com
   ```

   Then `rm /tmp/hub-check.txt /tmp/hub-swap.txt /tmp/hub-left-1.txt /tmp/hub-left-2.txt`.

6. **R2, from the browser.** Attach a screenshot, a PDF and a `.txt` file to the test issue. The image shows, the PDF opens, and the text file downloads under its own name. Try once more with a name of about 80 Japanese characters. If check 5 worked and this doesn't, look at the CORS rule (step 5).

7. **Apps over MCP.** On your computer, `claude mcp add --transport http hub https://hub.example.com/mcp`, then `/mcp` in Claude Code to sign in (**check**). In claude.ai, add a custom connector with the same address (**check** where). Each asks you to approve it, and then shows under **Connections** on the Admin page.

   In claude.ai, ask it to upload a short text file with `upload_file` and add it to the test issue. This tries something browsers don't: Hub writing to R2 itself, with an `x-amz-acl: private` header. If it fails, R2 has likely refused the header: backups send it too, and Hub needs a change.

8. **GitHub and the worker.** In a repository where the app is installed, open a test pull request that names the test issue, `CHECK-1`, in its description, without `Fixes`, `Closes` or `Resolves`. On the app's **Advanced** page it shows a 202, and within a minute the issue shows the pull request, so the worker runs. On the server, `php artisan github:catch-up` ends with a count of what it read and no failure. Then close the pull request without merging it. It stays listed on the issue.

9. **The scheduler.** On the server, `php artisan schedule:list` shows 12 tasks, the backups, `upload:back-up` and `heartbeat` among them. After the next 40 past the hour, `php artisan backup:list` shows a new hourly backup that you didn't make.

   Then, **Forge:** turn off whichever runs the scheduler (step 11), the Laravel Scheduler toggle or the job you made, until the heartbeat's alert comes, and on again. Only one of the two is ever on. Nothing scheduled runs while it's off, backups included. The heartbeat should go back to healthy.

10. **Backups.** The checks in [Setting up](backups.md#setting-up) have passed. Download the newest nightly zip from the bucket, and on your computer run `unzip -l <the zip>`, which lists the names without the password (**check**). They are `db-dumps/…`, `oauth-private.key`, `oauth-public.key` and perhaps some under `app/private/`. None starts `home/`. Delete the download.

    Then the copy of uploaded files. On the server, run `php artisan upload:back-up`: it ends `Problems: 0.`, and a second run copies none. In Cloudflare, the files from checks 5 to 7 are under `hub-files/uploads/` in the backups bucket, and those you never finished aren't. Delete **one of those test files** from the **files** bucket (its id is in its address in Hub), check it no longer opens in Hub (**check**), run `php artisan upload:restore`, and it opens again.

11. **After two hours away,** open Hub again, and press something on a page you left open. Both should work (**check**).

12. **After two days,** the two uploads left in check 5 are gone, as is the refused one. On the server, with their ids, this prints `0`:

    ```bash
    php artisan tinker --execute 'echo App\Models\Upload::query()->whereKey(["<first id>", "<second id>"])->count();'
    ```

    In Cloudflare, the files bucket has no `uploads/<first id>.txt`.

13. **Before moving real work to Hub,** do the [test restore](backups.md#testing-a-restore-on-a-mac) in the backups guide.

Then set the test issue to Canceled.
