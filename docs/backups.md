# Backups

Hub backs up to a private R2 bucket with [spatie/laravel-backup](https://spatie.be/docs/laravel-backup): the database every hour, and the database, the Passport keys and the files kept on the server every night. Each zip is encrypted with AES-256. With files in R2, finished uploads are also copied into that bucket every night, as they are ([putting them back](#putting-uploaded-files-back)). The settings are in `config/backup.php` and the times in `routes/console.php`.

The names here are made up. Cloudflare's, Forge's and other tools' wording may differ. Anything marked (**check**) hasn't been tried.

## What's backed up

| Set | When (UTC) | Folder | Holds | Kept |
|---|---|---|---|---|
| Hourly | 40 past each hour | `hub-hourly/` | The database | 2 days |
| Nightly | 15:30 | `hub/` | The database, both Passport keys and `storage/app/private` | 7 days |
| Copied uploads | 16:25 | `hub-files/` | Finished uploads kept in R2 (`FILES_DISK=files_r2`), one object each | For good |

- **The copies aren't zips, and Hub doesn't encrypt them,** just as it doesn't the originals. So they open in Cloudflare without the archive's password, and whoever gets the backups token can read every attachment, not only encrypted zips.
- **The copy only adds.** It never deletes or writes over anything in the backups bucket. It takes only what's missing, and checks each file against its SHA-256 before sending it.

The next four points are about the zips only. The copies are never cleared, have no size limit, and are in neither `backup:list` nor the daily check.

- **Clearing runs once a day**, at 15:00 for the nightly set and 15:05 for the hourly one. So the schedule leaves at most 8 nightly backups, and up to about 72 hourly ones just before a clear-out.
- **The newest backup in each set is never deleted,** however old.
- **Each set has a size limit:** 2000 MB nightly, 1000 MB hourly. Past it, clearing deletes the oldest first, even ones still within their days.
- **Checking** is at 23:00. It emails if a set's newest backup is too old (2 hours hourly, 1 day nightly), there's none, the set is over its size limit or the bucket can't be reached.

| Thing | In the backup | Without it |
|---|---|---|
| The database, all of it | Hourly and nightly | Everything is lost. |
| `storage/oauth-private.key` and `oauth-public.key` | Nightly | Every program's token stops working and needs a new one. Connected apps may have to connect again. |
| Files kept on the server (`FILES_DISK=files`) | Nightly, under `app/private/files/uploads` | Their images and attachments give a 404. Those added since that night are lost. |
| **Files in R2** (`FILES_DISK=files_r2`) | Not in the zips. Copied each night to `hub-files/` | Losing the server doesn't lose them, and one deleted from the files bucket, or lost with it, can be [put back](#putting-uploaded-files-back). Lost for good: those added since the last copy, and everything if the Cloudflare account goes, as both buckets are in it. R2 keeps no old versions. |
| `.env`, with `APP_KEY` | **No, on purpose:** it holds the archive's password and the bucket's keys | Keep a copy in a password manager. Without `BACKUP_ARCHIVE_PASSWORD` **no backup opens**. Without `APP_KEY` no data is lost, but everyone signs in again and apps connected through OAuth have to reconnect. |
| Unfinished uploads, code, the Flux Pro licence, logs, cache files | No | The code comes from GitHub, and the licence from the Flux account. |

**Whoever has the server can delete its backups,** as its token must be able to, to clear old ones. The bucket lock in [Setting up](#setting-up) stops that for the copied uploads, though not for the zips.

## Setting up

1. In Cloudflare, make a private R2 bucket for backups alone, such as `example-hub-backups`, and leave public access off. Then make an API token with **Object Read & Write** on that bucket only: R2's **Overview**, **Account Details**, **Manage** beside API Tokens (**check**). The secret is shown once.

   **With files in R2, lock the copies.** In the bucket's settings, add a bucket lock rule for the prefix `hub-files/`, with no end date (**check** where). R2 then refuses to delete or write over anything under it, whichever token asks, with `409 ObjectLockedByBucketPolicy`. A rule can be removed in the dashboard, or by a token that may change the bucket's settings, which the server's Object Read & Write one shouldn't be able to (**check**).

   The prefix has to be exactly `hub-files/`. A rule for `hub` would also cover `hub/` and `hub-hourly/`, and old backups could no longer be cleared.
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

   With files in R2, copy the uploads too, then run it a second time:

   ```
   php artisan upload:back-up
   ```

   The first run ends with how many it copied and `Problems: 0.`, and the second with `Copied: 0.` With nothing uploaded yet, both copy none.

8. `php artisan schedule:list` should show two backups, two clear-outs and the check, and with files in R2 `upload:back-up` at 16:25 UTC. The scheduler has to be running every minute.
9. **Have something outside Hub watch the scheduler,** such as Forge's heartbeats, set up as [the deploying guide's heartbeat step](deploying.md#11-the-scheduler-and-its-heartbeat) says (**check**). If the scheduler, the server or the database stops, there are no backups and no check, and Hub can't say so.

Leave `BACKUP_DISK` empty everywhere else. A second copy of Hub using the same bucket would clear out production's backups.

## When an email comes

Emails are sent at once, without the queue: one for each backup or clear-out that fails, one for a copy of uploaded files with any problem, and once a day for each set the check finds unhealthy. Nothing is sent when all is well. A backup or clear-out that's killed outright, such as by a restart or running out of memory, sends nothing: the daily check is what notices. It can leave an unencrypted dump in `storage/app/backup-temp*` until that set's next run.

**The daily check doesn't look at the copied uploads.** A copy that's killed every night isn't noticed, and nor is one that has dropped out of the schedule. A killed copy can also leave one file, unencrypted and up to 25 MB, in the server's temporary folder.

**While Hub is in maintenance mode, nothing is backed up, copied or checked.**

A failure email holds the error and a stack trace with server paths. `pg_dump`'s error can name the database, its user and host, and R2's the account's endpoint and the bucket. Hub's log has the same errors. The copy's email names uploads by their paths, never by the names they were given.

| It says | What to do |
|---|---|
| "Set BACKUP_ARCHIVE_PASSWORD" | Set it, and cache the config again. If it's set, PHP's zip extension can't encrypt with AES. |
| `pg_dump: command not found` (**check** the wording) | Set `DB_DUMP_BINARY_PATH` to the folder it's in. |
| `server version mismatch` | `pg_dump` is older than the server. Install a newer one, or point `DB_DUMP_BINARY_PATH` at it. |
| It can't connect to the disk, or can't write a file, or the destination can't be reached | Check the four bucket settings, and that the token is still there and has Object Read & Write on that bucket. |
| There are no backups, or the latest is too old | Look for an earlier failure email and in Hub's log, and check the scheduler is running. Then run that set's command by hand. |
| Too much storage | Run `php artisan backup:list`. Clearing brings a set under its limit once a day. If it keeps coming back, the limit in `config/backup.php` needs raising. |
| "Copying uploaded files to the backups bucket failed" | See below. |

### When the copy of uploaded files fails

The email has the counts and up to 20 problems, each with the upload's path, such as `uploads/<id>.png`. `php artisan upload:back-up` prints them all, and tries again, so run it once you've put something right. Where R2 or the network failed, Hub's log has the whole error.

| It says | What to do |
|---|---|
| "failed: before it finished" | Nothing more was copied. Check the settings of both buckets, and that both tokens are still there. |
| "missing from the files bucket" | Hub has a record of the upload, but neither bucket has the file. If you have the original, upload it to that path in the files bucket. If not, [remove its record](#removing-a-file-on-purpose), or it's named every night. **Before removing any record,** check `FILES_R2_BUCKET`, and that other files open in Hub. |
| "doesn't match its SHA-256" | It wasn't copied. A download that was cut off does this, and the next night tries again. If it keeps coming back, the file in the files bucket isn't the one that was uploaded: put the original back, or [remove it](#removing-a-file-on-purpose). |
| "the file in the backups bucket is … bytes" | The copy is wrong, and is left alone. **First check** that `uploads/<id>.<ext>` is in the files bucket at the size the email gives after "not". If it isn't, delete neither. If it is, delete the copy under `hub-files/` in Cloudflare, [lifting the lock](#removing-a-file-on-purpose) first and adding it again after. The next run makes the copy again. |
| "couldn't be copied" | The words in brackets are R2's code or the kind of error. The next night tries again. `NoSuchBucket` means a bucket's name is wrong, or the bucket has gone. `ObjectLockedByBucketPolicy` can mean a send that had worked was tried again and refused by the lock (**check**); the next run should be clean. |
| "Stopped early" | 10 files in a row failed, so not all were tried. A bucket is likely out of reach: check the settings and tokens of both. |

## Putting uploaded files back

For files kept in R2. The copies are in the backups bucket, under `hub-files/uploads/`.

**One file.** An upload's id is in its address in Hub. In Cloudflare, download `hub-files/uploads/<id>.<ext>` from the backups bucket, and upload it into `uploads/` in the files bucket, **only if it isn't there** (**check** that the dashboard does both). Its name has to stay the same.

**Everything that's missing.** If the files bucket itself is gone, first make it again, CORS rule and token included ([the deploying guide's R2 step](deploying.md#5-r2-for-files)), put its settings in `.env`, and cache the config as [After changing a setting](deploying.md#after-changing-a-setting) says. Then, on the server, as the user the site runs as:

```
php artisan upload:restore
```

It copies back each finished upload that the files bucket doesn't have, checking it against its SHA-256. It never writes over a file that's there: one with the wrong size is named and left. Check that `hub-files/uploads/<id>.<ext>` is in the backups bucket at the size the message gives after "not". Only then delete the wrong one from the files bucket, and run the command again. It sends no email. It needs `FILES_DISK=files_r2` and `BACKUP_DISK`.

### Removing a file on purpose

Take it out of **both** buckets, then delete its record. Deleted from the files bucket alone, `upload:restore` would bring it back. Deleted from both with its record left, the nightly email names it.

1. Delete `uploads/<id>.<ext>` from the files bucket.
2. With the lock on, remove the `hub-files/` rule in the backups bucket's settings (**check**). While it's off, nothing protects any copy.
3. Delete `hub-files/uploads/<id>.<ext>` from the backups bucket, then **add the rule again**.
4. On the server, delete the record. It prints `1`:

   ```
   php artisan tinker --execute 'echo App\Models\Upload::query()->whereKey("<id>")->delete();'
   ```

Descriptions and comments that link to it will give a 404. The database's backups still hold the record until they're cleared.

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
6. With `FILES_DISK=files`, copy the nightly backup's `app/private/files` to `storage/app/private/files`, owned by the site's user, or uploads fail. With `files_r2`, there's nothing to copy if the files bucket is still there. If it's gone, or has lost files, step 9 puts them back.
7. Deploy, run `php artisan migrate --force`, cache the config, and start the worker and the scheduler. GitHub jobs that were waiting when the backup was made run again, which is safe. On GitHub, [redeliver](github-app.md#8-when-one-fails) the deliveries sent since the backup that are under 3 days old. Then run `php artisan github:catch-up`, which only reads pull requests Hub shows as open or a draft ([what it misses](github-app.md#catching-up)).
8. Check: `php artisan migrate:status` shows nothing pending, you can sign in, an issue with an image shows it (if files in R2 were lost, not until step 9), and a program's existing token still works.
9. Set `BACKUP_DISK` again. If the files bucket is gone, make it again and put its new settings in `.env`, as [Putting uploaded files back](#putting-uploaded-files-back) says. **Then** cache the config, as [After changing a setting](deploying.md#after-changing-a-setting) says. If files in R2 were lost, run `php artisan upload:restore` and try step 8's image again. Then run step 7 of [Setting up](#setting-up), and delete the downloads and the dump on the server. An upload made after the last copy can't be restored: both commands name it as missing, until you upload the original or [remove its record](#removing-a-file-on-purpose).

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
