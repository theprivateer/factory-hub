---
name: deploy-website
description: Deploy Hub to production on Forge with the Forge CLI - decide whether what's merged into main since the live release needs a deploy at all, run the checks, check migrations and anything the server needs first, trigger the deploy, and confirm the new commit is live. Use when asked to deploy, ship or release Hub, after merging PRs that change the running site, or to ask whether main needs deploying.
---

# Deploying Hub

Merging into `main` doesn't deploy: push to deploy is off in Forge. A deploy is a production change, migrations
included, so deploy only when Phil asks, or after asking him.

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

1. **What's live.** `ssh -o BatchMode=yes <SSH> 'git -C ~/<SITE>/current rev-parse HEAD'`. If the live commit can't be
   read, stop. Then `git fetch -q`, `git log --oneline <live>..origin/main` and `git diff --stat <live> origin/main`.
2. **Does it need a deploy?** List `git diff --name-only <live> origin/main` without the paths that don't affect the
   site:
   - `.claude/`, `.github/`, `docs/`, `tests/`, `AGENTS.md`, `README.md`, `.gitignore`, `.gitattributes`,
     `.editorconfig`, `.env.example`, `phpunit.xml`, `phpstan.neon`, `pint.json`.
   - Everything else counts, including `public/`, `composer.lock`, `package-lock.json`, `.npmrc` and `vite.config.js`.
   - If nothing is left, say so and stop, but still mention anything step 3 finds in `.env.example` or
     `docs/deploying.md`.
3. **Can it go live?**
   - **Migrations:** `git diff --name-only <live> origin/main -- database/migrations`. Read each and say what it does.
     One that drops, renames or rewrites data needs Phil's explicit OK. They run before the new release goes live, so
     the old code meets the new schema for a moment: say if it would break.
   - **Settings:** compare `.env.example` and `config/`. List new or changed ones by name only. Phil sets them in Forge
     before the deploy, which then picks them up. Never read or change the server's `.env` (no `forge env:pull` or
     `env:push`, no `config:show`).
   - **The server:** if `docs/deploying.md` changed its deploy script, worker, scheduler or nginx steps, say what Phil
     has to change in Forge.
   - **Programs and Claude clients:** compare `routes/`, `app/Http/Resources`, `app/Http/Controllers/Api`,
     `app/Http/Requests/Api`, `app/Mcp` and `docs/api.md`. Adding a field is fine. A renamed or removed field, tool,
     argument or address, or a newly required one, needs Phil's explicit OK, as callers have to change first.
   - **When:** with a migration, start between 45 past and 15 past the hour, and not between 14:55 and 15:45 UTC, so
     that it doesn't meet a backup or the GitHub catch-up. The times are in `routes/console.php`: check they haven't
     changed. Without a migration, any time will do.
4. **The checks,** in the main checkout with nothing uncommitted (if there is, stop and say so):
   `git switch main && git pull --ff-only`. Run `composer install` or `npm ci` if step 1 shows its lock file changed.
   Then `npm run build && composer ci:check`. Note the commit, which has to be `origin/main`'s. Stop if anything fails.
5. **Ask,** unless Phil already said to deploy this and step 3 found nothing that needs his OK or his hands: the
   commits, what changes for people, migrations, settings, and anything that could break a caller.
6. **Deploy.**
   - `git fetch -q` again: if `origin/main` isn't the commit that was checked, go back to step 1.
   - `forge server:current` has to be `<FORGE_SERVER_ID>`'s server. If not, `forge server:switch <FORGE_SERVER_ID>`.
   - With a migration, back up the database first:
     `ssh <SSH> 'cd ~/<SITE>/current && php8.4 artisan backup:run --only-db --config=backup.hourly'`. If it fails, stop.
   - `forge deploy <SITE>`, once. If the command is cut off, don't run it again: go to step 7.
7. **Confirm it's live:**
   - the live commit (step 1) is the one that was checked;
   - `https://<SITE>/up` gives 200;
   - on the server, in `current`, `php8.4 artisan migrate:status` shows nothing pending;
   - `storage/logs/laravel-<date>.log` (UTC) has no new errors since the deploy began. No file means none. Don't paste
     log lines anywhere public.

   **If it failed,** read `forge deploy:logs <SITE>` (it can show an older deploy's log, so check its time), and say
   what it said, which commit is live, and **whether the migrations ran**. They run before the release is activated,
   so the old code may be on the new schema, and the old release's `migrate:status` won't show it. Don't try again,
   roll back or restore: suggest what to do and let Phil decide. Forge's rollback brings back the code, not the
   database.
8. **Say** the commit that's live, what it brought and anything to try, and that open Hub tabs need reloading.

## The Forge CLI and the server

- Use `ssh` for the read-only checks above and the one backup. Anything else that reaches production only when Phil
  asks, and never `env:push`.
- If the CLI warns it's out of date, ignore that.
- A session running unattended never deploys.
