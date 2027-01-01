# Backups

Hub backs up to a private R2 bucket with [spatie/laravel-backup](https://spatie.be/docs/laravel-backup): the database every hour, and the database, the Passport keys and the files kept on the server every night. Each zip is encrypted with AES-256. The settings are in `config/backup.php` and the times in `routes/console.php`.

The names here are made up. Cloudflare's, Forge's and other tools' wording may differ. Anything marked (**check**) hasn't been tried.

## What's backed up

| Set | When (UTC) | Folder | Holds | Kept |
|---|---|---|---|---|
| Hourly | 40 past each hour | `hub-hourly/` | The database | 2 days |
| Nightly | 15:30 | `hub/` | The database, both Passport keys and `storage/app/private` | 7 days |

- **Clearing runs once a day**, at 15:00 for the nightly set and 15:05 for the hourly one. So the schedule leaves at most 8 nightly backups, and up to about 72 hourly ones just before a clear-out.
- **The newest backup in each set is never deleted,** however old.
- **Each set has a size limit:** 2000 MB nightly, 1000 MB hourly. Past it, clearing deletes the oldest first, even ones still within their days.
- **Checking** is at 23:00. It emails if a set's newest backup is too old (2 hours hourly, 1 day nightly), there's none, the set is over its size limit or the bucket can't be reached.

| Thing | In the backup | Without it |
|---|---|---|
| The database, all of it | Hourly and nightly | Everything is lost. |
| `storage/oauth-private.key` and `oauth-public.key` | Nightly | Every program's token stops working and needs a new one. Connected apps may have to connect again. |
| Files kept on the server (`FILES_DISK=files`) | Nightly, under `app/private/files/uploads` | Their images and attachments give a 404. Those added since that night are lost. |
| **Files in R2** (`FILES_DISK=files_r2`) | **No. These backups don't hold them.** | Losing the server doesn't lose them. Deleting them, or losing the files bucket or the Cloudflare account, does: R2 keeps no old versions. |
| `.env`, with `APP_KEY` | **No, on purpose:** it holds the archive's password and the bucket's keys | Keep a copy in a password manager. Without `BACKUP_ARCHIVE_PASSWORD` **no backup opens**. Without `APP_KEY` no data is lost, but everyone signs in again and apps connected through OAuth have to reconnect. |
| Unfinished uploads, code, the Flux Pro licence, logs, cache files | No | The code comes from GitHub, and the licence from the Flux account. |

**Whoever has the server can delete its backups,** as its token must be able to, to clear old ones.

## Setting up

1. In Cloudflare, make a private R2 bucket for backups alone, such as `example-hub-backups`, and leave public access off. Then make an API token with **Object Read & Write** on that bucket only: R2's **Overview**, **Account Details**, **Manage** beside API Tokens (**check**). The secret is shown once.
2. Put these in the server's `.env`:

   ```
   BACKUP_DISK=backups_r2
   BACKUPS_R2_ACCESS_KEY_ID=
   BACKUPS_R2_SECRET_ACCESS_KEY=
   BACKUPS_R2_BUCKET=example-hub-backups
   R2_ENDPOINT=<the account's S3 endpoint>
   BACKUP_ARCHIVE_PASSWORD=<the password>
   BACKUP_MAIL_TO=you@example.com
   ```

   Make the password with `openssl rand -hex 32`, and **use only letters and digits**. In `.env` a `#` cuts an unquoted value short without a word, so the backups would open only with what came before it, not with the password you saved. A space stops Hub reading `.env` at all.

   `R2_ENDPOINT` is the one the files bucket uses, if Hub has one. `BACKUP_MAIL_TO` is one address: with none, or anything else, backups still run, nobody is emailed, and failures are only in Hub's log. Mail has to be set up too (`MAIL_MAILER` and its settings).

3. **Save a copy of `.env` in a password manager.** A backup made before you change the password still needs the old one.
4. Where the config is cached, run `php artisan config:cache`, and again after any change here. Until then, setting or emptying `BACKUP_DISK` does nothing.
5. Check `pg_dump` is there and is at least as new as the Postgres server: `pg_dump --version` (**check** on Forge). If it isn't on the scheduler's PATH, set `DB_DUMP_BINARY_PATH` to its folder.
6. Run these as the user the site runs as. Straight away, **before the first backup**:

   ```
   php artisan backup:monitor
   ```

   It should fail, and send an email for each set saying there are no backups. That shows the address and the mailer work. If the scheduler has already made an hourly backup, only the nightly set's email comes. If an email says the destination can't be reached, fix the four bucket settings.

7. Make one of each, and list them:

   ```
   php artisan backup:run
   php artisan backup:run --only-db --config=backup.hourly
   php artisan backup:list
   ```

8. `php artisan schedule:list` should show two backups, two clear-outs and the check. The scheduler has to be running every minute.
9. **Have something outside Hub watch the scheduler,** such as Forge's heartbeats, set up as [the deploying guide's heartbeat step](deploying.md#11-the-scheduler-and-its-heartbeat) says (**check**). If the scheduler, the server or the database stops, there are no backups and no check, and Hub can't say so.

Leave `BACKUP_DISK` empty everywhere else. A second copy of Hub using the same bucket would clear out production's backups.

## When an email comes

Emails are sent at once, without the queue: one for each backup or clear-out that fails, and once a day for each set the check finds unhealthy. Nothing is sent when all is well. A run that's killed outright, such as by a restart or running out of memory, sends nothing: the daily check is what notices. It can leave an unencrypted dump in `storage/app/backup-temp*` until that set's next run.

**While Hub is in maintenance mode, nothing is backed up or checked.**

A failure email holds the error and a stack trace with server paths. `pg_dump`'s error can name the database, its user and host, and R2's the account's endpoint and the bucket. Hub's log has the same errors.

| It says | What to do |
|---|---|
| "Set BACKUP_ARCHIVE_PASSWORD" | Set it, and cache the config again. If it's set, PHP's zip extension can't encrypt with AES. |
| `pg_dump: command not found` (**check** the wording) | Set `DB_DUMP_BINARY_PATH` to the folder it's in. |
| `server version mismatch` | `pg_dump` is older than the server. Install a newer one, or point `DB_DUMP_BINARY_PATH` at it. |
| It can't connect to the disk, or can't write a file, or the destination can't be reached | Check the four bucket settings, and that the token is still there and has Object Read & Write on that bucket. |
| There are no backups, or the latest is too old | Look for an earlier failure email and in Hub's log, and check the scheduler is running. Then run that set's command by hand. |
| Too much storage | Run `php artisan backup:list`. Clearing brings a set under its limit once a day. If it keeps coming back, the limit in `config/backup.php` needs raising. |

## Restoring onto a new server

Everything changed after the backup you restore is lost, apart from what step 7 brings back from GitHub.

1. **Download first.** In Cloudflare's dashboard, open the bucket, and **Download** the newest zip in `hub-hourly/` (the database) and the newest in `hub/` (keys and files) (**check**). Their names are the time they were made, in UTC. To undo a mistake rather than replace a lost server, choose backups from before the damage, as the newest may already have it, and download them before clearing deletes them.
2. Open each into a folder of its own with 7-Zip, which asks for the password (**check**: not tried on a Hub backup):

   ```
   brew install sevenzip
   7zz x -o<a new folder> <the zip>
   ```

   macOS's own `unzip` can't open AES-256. The dump is `db-dumps/postgresql-<database>.sql`. Use the newer of the two.

3. On the new server, use a Postgres at least as new as the `pg_dump` that made the dump; the dump's first lines give its version. Make an empty database that **Hub's database user owns**, as since Postgres 15 others can't create tables in it. Make the user first if the server hasn't:

   ```
   createuser -h 127.0.0.1 -U <a Postgres admin> --pwprompt <Hub's database user>
   createdb -h 127.0.0.1 -U <a Postgres admin> -O <Hub's database user> <database>
   ```

   Put the saved `.env` in place, with the same `APP_KEY` and the new database's settings, but **leave `BACKUP_DISK` empty until step 9**. A backup of the empty database would become the newest, and clearing could then delete the real ones. Keep the scheduler off until step 7, and restore before anything runs `migrate`, such as a deploy script.
4. Copy the dump to the server and load it. Any error undoes the lot. Use a `psql` at least as new as the `pg_dump` that made it, as recent dumps hold a `\restrict` line that older ones don't know.

   ```
   psql -v ON_ERROR_STOP=1 --single-transaction -h 127.0.0.1 -U <Hub's database user> -d <database> -f postgresql-<database>.sql
   ```

5. Copy both `oauth-*.key` files into `storage/`, owned by the site's user, with `chmod 600` on the private one.
6. With `FILES_DISK=files`, copy the nightly backup's `app/private/files` to `storage/app/private/files`, owned by the site's user, or uploads fail. With `files_r2`, there's nothing to copy.
7. Deploy, run `php artisan migrate --force`, cache the config, and start the worker and the scheduler. GitHub jobs that were waiting when the backup was made run again, which is safe. On GitHub, [redeliver](github-app.md#8-when-one-fails) the deliveries sent since the backup that are under 3 days old. Then run `php artisan github:catch-up`, which only reads pull requests Hub shows as open or a draft ([what it misses](github-app.md#catching-up)).
8. Check: `php artisan migrate:status` shows nothing pending, you can sign in, an issue with an image shows it, and a program's existing token still works.
9. Set `BACKUP_DISK` again, cache the config, and run step 7 of [Setting up](#setting-up). Delete the downloads and the dump on the server.

## Testing a restore, on a Mac

The tests read a dump but don't restore one, so this is the only proof that a backup restores. Do it once the server has made its first nightly backup.

1. Do steps 1 and 2 above.
2. Make a database for this alone, **never the development one**, owned by the user that loads the dump, and load the dump into it. The Postgres server, `createdb` and `psql` have to be at least as new as the `pg_dump` that made the dump. If Postgres's tools aren't on your PATH, give their full path (DBngin keeps them in `/Users/Shared/DBngin/postgresql/<version>/bin`).

   ```
   createdb -h 127.0.0.1 -U postgres -O postgres hub_restore_test
   psql -v ON_ERROR_STOP=1 --single-transaction -h 127.0.0.1 -U postgres -d hub_restore_test -f postgresql-<database>.sql
   ```

3. Count the rows here and on production, allowing for what's changed since the backup:

   ```
   psql -h 127.0.0.1 -U postgres -d hub_restore_test -c 'select (select count(*) from issues) issues, (select count(*) from comments) comments, (select count(*) from uploads) uploads, (select count(*) from users) users'
   ```

4. In a checkout of Hub with no cached config, `DB_DATABASE=hub_restore_test php artisan migrate:status` should show nothing pending, unless the checkout is newer than the server.
5. Compare `shasum` of both downloaded keys with the server's.
6. Run `dropdb -h 127.0.0.1 -U postgres hub_restore_test`, delete the downloaded files, and fill in the date below.

## Last tested

Not yet.
