# Importing from Linear

`php artisan linear:import` reads Linear and brings Hub in line with it. For now it brings teams, as projects, and labels with their groups. It only reads from Linear, and never deletes anything in Hub.

Run it as often as you like: it finds what it brought in before, so nothing is made twice. Try it on a throwaway database first ([a dry run](#a-dry-run)), then [for real](#the-real-run) on the server.

Anything marked (**check**) hasn't been tried.

## The key

1. **Linear,** in your own settings, under security and access (**check** where): make a personal API key. If it offers a choice, make it read-only and let it see every team (**check**).
2. Put it in `.env`, and nowhere in the repository:

   ```
   LINEAR_API_KEY=<the key>
   ```

Anyone with the key can read what you can in Linear. [Delete it](#afterwards) once you've finished.

## A dry run

On your own computer, in a checkout of Hub. The database's name here is made up: use one that doesn't exist yet.

1. Clear any cached config. With one, `DB_DATABASE` below is ignored, and the commands change your development database.

   ```bash
   php artisan config:clear
   ```

2. Make a database with Hub's own projects and labels in it, and import into it:

   ```bash
   createdb -h 127.0.0.1 -U postgres hub_dry_run
   DB_DATABASE=hub_dry_run php artisan migrate --seed
   DB_DATABASE=hub_dry_run php artisan linear:import
   ```

   **Check the database's name on the first line** before you read on. Then look at what's under "made": Hub's own list didn't have it. It's new in Linear, or it's a retired label that got through ([below](#retired-labels)).

3. Run the import again. It should end "Nothing changed: Hub already matches Linear."
4. Do steps 2 and 3 once more with another name and without `--seed`, which starts from nothing. This time everything is under "made". Look for anything missing.
5. Drop both databases, such as with `dropdb -h 127.0.0.1 -U postgres hub_dry_run`.

## The real run

On the server, over SSH. Don't use Forge's Commands panel: its history may keep what's printed, and the import has to ask you a question.

1. Make a backup, if [backups](backups.md#setting-up) are set up: `php artisan backup:run --only-db --config=backup.hourly`.
2. Add `LINEAR_API_KEY` to the environment settings, and cache them, as [After changing a setting](deploying.md#after-changing-a-setting) says.
3. Run `php artisan linear:import`. It asks before it does anything, as **it replaces names, colours, descriptions and groups that were edited in Hub with Linear's**.
4. Run it again. It should say that nothing changed.

### Afterwards

Once you've moved to Hub for good, delete the key from Linear, from the server's settings and from your own `.env`, and cache the server's settings again. Without the key the import refuses to run, so it can't undo later changes in Hub.

## What it does

- **Projects** are matched by their key. If a team's key has changed, its project's changes too, unless the project has issues: then the import refuses.
- **Labels** are matched by name, in any case. Copies of a label in several teams become one. If they differ, the workspace's is used, or else the oldest, and a note says so.
- **Left out:** archived teams and labels, retired labels, and the Reporter group with its labels, as the reporter is a person in Hub. All but the archived ones are listed as skipped, with the reason.
- **Retired since the last run:** a label that an earlier run brought in is retired in Hub too, once every copy of it is retired in Linear. It stays on the issues that have it.
- **Gone from Linear:** left alone in Hub, with a note.

It's all or nothing. If Linear can't be read to the end, or Hub's rules refuse anything, nothing is saved and the exit code is 1.

## When it refuses

| What it says | What to do |
|---|---|
| "Set LINEAR_API_KEY first" | Do [The key](#the-key). If it's set, cache the config again. |
| "Linear refused Hub" or "Linear didn't give what Hub asked for" | Check the key. If it's right, Hub may need a change. |
| "Linear gave no teams" | Check which teams the key can see. |
| "Linear's limit is reached" | Wait until the time it gives. |
| "Linear is having trouble" or "Linear couldn't be reached" | Wait, then run it again. |
| "Linear's answer isn't in the form Hub expects", "Linear's answer couldn't be read" or "Linear sent Hub to another address" | Hub needs a change. |
| "There's already a label or group called…" | A label and a group can't share a name in Hub. Rename one in Linear. If Linear has only one, the other is an old one in Hub: on a throwaway database, start again. |
| "A project's key can't change once it has issues." | Put the key back in Linear. |
| "The database refused it" | Run it again. If it goes on, Hub needs a change. |
| Anything else about a project or a label | Put it right in Linear. |

## Retired labels

Linear doesn't always say that a label is retired, so one can get through and be listed as made. Retire it in Hub, with its name in place of `<name>`:

```bash
php artisan tinker --execute 'app(App\Actions\Labels\RetireLabel::class)->handle(App\Models\Label::findByName("<name>"));'
```

The import never brings a label back from being retired, so you only do this once.
