---
name: deploy-website
description: Deploy Hub to production on Forge with the Forge CLI - decide whether what's merged into main since the live release needs a deploy at all, run the checks, check migrations and anything the server needs first, trigger the deploy, and confirm the new commit is live. Use when asked to deploy, ship or release Hub, after merging PRs that change the running site, or to ask whether main needs deploying.
---

# Deploying Hub

Merging into `main` doesn't deploy: push to deploy is off in Forge. A deploy is a production change, migrations
included, so deploy only when Phil asks or agrees.

**First, read `.claude/deploy-website.local`** in the main checkout. It isn't in git, and holds three lines, made up
here:

```
SITE=hub.example.com
SSH=forge@203.0.113.10
FORGE_SERVER_ID=1234567
```

`<SITE>`, `<SSH>` and `<FORGE_SERVER_ID>` below are its values. If the file is missing or a value is empty, stop and
point to step 15 of `docs/deploying.md`. Don't guess, or look in other repositories or on Forge. The real values never
go in a commit, a pull request or an issue. Until the server has been set up as `docs/deploying.md` says, there's
nothing to deploy to.

## Steps

1. **What's live, and what would go.** `ssh -o BatchMode=yes <SSH> 'git -C ~/<SITE>/current rev-parse HEAD'` gives
   `<live>`. If it can't be read, stop. Then `git fetch -q`, and note `git rev-parse origin/main` as `<new>`: only that
   commit may be deployed. Read `git log --oneline <live>..<new>` and `git diff --stat <live> <new>`.
2. **Does it need a deploy?** List `git diff --name-status --no-renames <live> <new>` without the paths that don't
   affect the site:
   - `.claude/`, `.github/`, `docs/`, `tests/`, `AGENTS.md`, `README.md`, `.gitignore`, `.gitattributes`,
     `.editorconfig`, `.env.example`, `phpunit.xml`, `phpstan.neon`, `pint.json`.
   - Everything else counts, including `public/`, `composer.lock`, `package-lock.json`, `.npmrc` and `vite.config.js`.
   - If nothing is left, say so, with anything step 3 finds in `.env.example` or its three guides, and stop. But if
     Phil asks for a deploy because a setting changed, carry on, even when `<new>` is `<live>`.
3. **Can it go live?**
   - **Migrations:** `git diff --name-status --no-renames <live> <new> -- database/migrations`. Read each added one and
     say what it does. One that drops, renames or rewrites data needs Phil's explicit OK. They run before the new
     release goes live, so the old code meets the new schema for a moment: say if it would break. If one that's in
     `<live>` was changed, renamed or removed (`M` or `D`), stop and tell Phil: an edit to one that has run never runs,
     and `migrate:status` won't show it.
   - **Queued jobs:** compare `app/Jobs`. Jobs already waiting, retries among them, run on the new code, and the old
     worker runs on the new schema until `queue:restart`. Say if either could fail, such as after a job class is
     renamed or moved, or its constructor or properties change.
   - **Settings:** compare `.env.example` and `config/`. List new or changed ones by name only. Phil sets them in Forge
     before the deploy, which then picks them up. Never read or change the server's `.env` (no `forge env:pull` or
     `env:push`, no `config:show`).
   - **By hand:** compare `docs/deploying.md`, `docs/github-app.md`, `docs/backups.md`, and the PHP version, extensions
     and Node the app needs. Say what Phil has to do on the server, in Forge, on GitHub or in Cloudflare.
   - **Programs and Claude clients:** compare `routes/`, `app/Http/Resources`, `app/Http/Controllers/Api`,
     `app/Http/Requests/Api`, `app/Mcp` and `docs/api.md`. Adding a field is fine. A renamed or removed field, tool,
     argument or address, or a newly required one, needs Phil's explicit OK, as callers have to change first.
   - **When:** with a migration, deploy between 45 past and 15 past the hour, and not between 14:55 and 15:45 UTC, so
     that it doesn't meet a backup or the GitHub catch-up. The times are in `routes/console.php`: check they haven't
     changed. Without a migration, any time will do.
4. **The checks,** in the main checkout with nothing uncommitted (if there is, stop and say so):
   `git switch main && git pull --ff-only`. `git rev-parse HEAD` has to be `<new>`: if not, start again at step 1, and
   if it still isn't, stop and say why. Run `composer install` or `npm ci` if step 1 shows its lock file changed. Then
   `npm run build && composer ci:check`. Stop if anything fails.
5. **Ask,** unless Phil already said to deploy these commits, knowing what's in them, and step 3 found nothing that
   needs his OK or his hands. Tell him the commits, what changes for people, migrations, settings, what he has to do,
   and anything that could break a caller or a waiting job. Don't start step 6 until he says yes, and that any settings
   or other changes are done.
6. **Deploy.**
   - With a migration: wait until `date -u` is inside step 3's window, then back up the database:
     `ssh <SSH> 'cd ~/<SITE>/current && php8.4 artisan backup:run --only-db --config=backup.hourly'`. If it fails, stop.
   - Straight before deploying: with a migration, check `date -u` again (if the window has closed, go back to the
     backup); `git fetch -q`, and if `origin/main` isn't `<new>`, go back to step 1; and run
     `forge server:switch <FORGE_SERVER_ID>`, every time, as the CLI's current server can't be relied on. If that
     fails, stop.
   - `forge deploy <SITE>`, once, in the background or with a long time limit, as it builds on the server.
7. **Confirm it's live:**
   - first, this deploy has finished, and its output, or `forge deploy:logs <SITE>` (which can show an older deploy's
     log, so check its time), ends without an error. The queue restarts after the release goes live, so the live commit
     alone doesn't show this;
   - the live commit (step 1) is `<new>`. A newer one merged at the last moment: tell Phil, and check it as in step 3;
   - `https://<SITE>/up` and `https://<SITE>/login` give 200. `/up` doesn't check the database, and `/login` reads its
     session from it;
   - on the server, in `current`, `php8.4 artisan migrate:status` shows nothing pending;
   - `storage/logs/laravel-<date>.log` (UTC) has no new errors since the deploy began. No file means none. Don't paste
     log lines anywhere public.

   **If the command was cut off,** don't deploy again. Keep checking the live commit and the deploy log, with its time,
   for up to 15 minutes. If it still isn't clear, say the outcome is unknown, not that it failed, and ask Phil to look
   in Forge.

   **If it failed,** say what the deploy log said, which commit is live, and **whether the migrations ran**. They run
   before the release is activated, so the old code may be on the new schema, and the old release's `migrate:status`
   won't show it. Don't try again, roll back or restore: suggest what to do and let Phil decide. Forge's rollback
   brings back the code, not the database.
8. **Say** the commit that's live, what it brought and anything to try, and that open Hub tabs need reloading.

## The Forge CLI and the server

- Use `ssh` for the read-only checks above and the one backup. Anything else that reaches production only when Phil
  asks, and never `env:push`.
- If the CLI warns it's out of date, ignore that.
- A session running unattended never deploys.
