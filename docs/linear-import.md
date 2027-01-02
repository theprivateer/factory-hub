# Importing from Linear

The `linear:import` command reads Linear and brings Hub in line with it. For now it brings teams, as projects, labels with their groups, and Linear's projects, as initiatives. It only reads from Linear, and never deletes anything in Hub.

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

On your own computer, in a checkout of Hub. Your `.env` needs `HUB_ADMIN_EMAIL`, your address in Hub: you're the one who made what the import brings in. Set `HUB_ADMIN_NAME` too, or your name is taken from your address.

**Every command here starts with `DB_URL= DB_DATABASE=…`. Don't leave that off:** without it, the command changes your development database, and the import doesn't ask first. `DB_DATABASE` names the database to use, and the empty `DB_URL` stops one in `.env` from winning over it.

1. Clear any cached config, as with one the database named in a command is ignored. Then check:

   ```bash
   php artisan config:clear
   DB_URL= DB_DATABASE=hub_dry_run php artisan config:show database.connections.pgsql.database
   ```

   **It has to show `hub_dry_run`.** If it shows anything else, stop.

2. Make a database with Hub's own projects and labels in it, and you as an admin, and import into it:

   ```bash
   createdb -h 127.0.0.1 -U postgres hub_dry_run
   DB_URL= DB_DATABASE=hub_dry_run php artisan migrate --seed
   DB_URL= DB_DATABASE=hub_dry_run php artisan linear:import
   ```

   The import's first line names the database. Look at the projects and labels under "made": Hub's own list didn't have them. They're new in Linear, or they're retired labels that got through ([below](#retired-labels)).

   Every initiative is under "made", as Hub starts with none. "Read from Linear" says how many projects Linear gave. Each one is made, once for each of its teams, or skipped.

   To compare a few descriptions with Linear's, print one, with the initiative's name in place of `<name>`:

   ```bash
   DB_URL= DB_DATABASE=hub_dry_run php artisan tinker --execute 'echo App\Models\Initiative::query()->where("name", "<name>")->first()?->description;'
   ```

3. Import again. It should end "Nothing changed: Hub already matches Linear."

   ```bash
   DB_URL= DB_DATABASE=hub_dry_run php artisan linear:import
   ```

4. Do the same with a database that starts with nothing in it. The third command adds you, as the import doesn't:

   ```bash
   createdb -h 127.0.0.1 -U postgres hub_dry_run_empty
   DB_URL= DB_DATABASE=hub_dry_run_empty php artisan migrate
   DB_URL= DB_DATABASE=hub_dry_run_empty php artisan tinker --execute 'app(App\Actions\People\AddPerson::class)->handle("You", (string) config("hub.admin.email"), App\Enums\Role::Admin);'
   DB_URL= DB_DATABASE=hub_dry_run_empty php artisan linear:import
   ```

   This time everything is under "made". Look for anything missing. Then again, which should change nothing:

   ```bash
   DB_URL= DB_DATABASE=hub_dry_run_empty php artisan linear:import
   ```

5. Drop both databases:

   ```bash
   dropdb -h 127.0.0.1 -U postgres hub_dry_run
   dropdb -h 127.0.0.1 -U postgres hub_dry_run_empty
   ```

## The real run

On the server, over SSH. Don't use Forge's Commands panel: its history may keep what's printed, and the import has to ask you a question.

1. Make a backup, if [backups](backups.md#setting-up) are set up: `php artisan backup:run --only-db --config=backup.hourly`.
2. Add `LINEAR_API_KEY` to the environment settings, check that `HUB_ADMIN_EMAIL` is there, and cache them, as [After changing a setting](deploying.md#after-changing-a-setting) says.
3. Run `php artisan linear:import`. It asks before it does anything, as **it replaces names, colours, summaries, descriptions, statuses and groups that were edited in Hub with Linear's**. An initiative's old description stays in its history. An initiative in Hub with the same name as one of Linear's projects in that team becomes that one.
4. Run `php artisan linear:import` again. It should say that nothing changed.

### Afterwards

Once you've moved to Hub for good, delete the key from Linear, from the server's settings and from your own `.env`, and cache the server's settings again. Without the key the import refuses to run, so it can't undo later changes in Hub.

## What it does

- **Projects** are matched by their key. If a team's key has changed, its project's changes too, unless the project has issues: then the import refuses.
- **Labels** are matched by name, in any case. Copies of a label in several teams become one. If they differ, the workspace's is used, or else the oldest, and a note says so.
- **Initiatives** are Linear's projects, archived ones too. Each comes with its name, summary, status, description and the date it was created, and nothing else.
  - **Matching:** the initiative it became before, whatever its name is now, or else one in the same project with its name, in any case.
  - **In several teams:** it becomes an initiative in each of their projects, with a note. They're separate in Hub.
  - **Who made them:** the person at `HUB_ADMIN_EMAIL`, who also makes every change.
  - **Swapped names:** when initiatives take each other's names, the history of one shows a name such as "Being renamed 12" in between.
  - **Mentions of issues** in a description show as `<issue …>` tags for now.
- **Left out:** archived teams and labels, retired labels, projects in Linear's trash, and the Reporter group with its labels, as the reporter is a person in Hub. An archived team's projects are left out too, unless they're in another team. What Linear gives of these is listed as skipped, with the reason. It doesn't give archived teams and labels, and may not give retired labels ([below](#retired-labels)) or projects in the trash (**check**).
- **Retired since the last run:** a label that an earlier run brought in is retired in Hub too, once every copy of it is retired in Linear, if Linear says so ([below](#retired-labels)). It stays on the issues that have it.
- **Gone from Linear:** left alone in Hub, with a note. So is the initiative of a project that's now in the trash, or has left that team. But a new project with the same name in that team takes over its initiative, without a note. The old description stays in its history.

It's all or nothing. If Linear can't be read to the end, or Hub's rules refuse anything, nothing is saved and the exit code is 1.

## When it refuses

| What it says | What to do |
|---|---|
| "Set LINEAR_API_KEY first" | Do [The key](#the-key). If it's set, cache the config again. |
| "LINEAR_API_KEY has a space or another character…" | Copy the key again, with nothing before, after or inside it. |
| "Linear refused Hub" or "Linear didn't give what Hub asked for" | Check the key. If it's right, Hub may need a change. |
| "Linear gave no teams" | Check which teams the key can see. |
| "Linear's limit is reached" | Wait until the time it gives. |
| "Linear is having trouble" or "Linear couldn't be reached" | Wait, then run it again. |
| "Linear's answer isn't in the form Hub expects", "Linear's answer couldn't be read" or "Linear sent Hub to another address" | Hub needs a change. |
| "There's already a label or group called…" | A label and a group can't share a name in Hub. Rename one in Linear. If Linear has only one, the other is an old one in Hub: on a throwaway database, start again. |
| "A project's key can't change once it has issues." | Put the key back in Linear. |
| "Nobody in Hub has the address in HUB_ADMIN_EMAIL" | Set it to your address in Hub, and cache the config again. In a dry run, add yourself to the database, as its step 4 does. |
| "… already has an initiative called…" | Two in one project can't share a name, in any case. Rename one of them, in Linear or in Hub. |
| "The database refused it" | Run it again. If it goes on, Hub needs a change. |
| Anything else about a project, a label or an initiative | Put it right in Linear. |

## Retired labels

Linear doesn't say whether it gives retired labels at all (**check**, in the first dry run):

- **If it does,** they're listed as skipped, and one retired since the last run is retired in Hub too.
- **If it doesn't,** they aren't listed, and none is made. One that an earlier run brought in gets the note "it isn't in Linear any more, or the key can't see it", and stays in use in Hub. Retire it by hand, as below.

A retired label can also come without a sign that it's retired, such as when the account that retired it was deleted. It's then listed as made. Retire it by hand too.

To retire one by hand, on the server, with its name in place of `<name>`:

```bash
php artisan tinker --execute 'app(App\Actions\Labels\RetireLabel::class)->handle(App\Models\Label::findByName("<name>"));'
```

The import never brings a label back from being retired, so you only do this once. There's no need to in a dry run, as its database is thrown away.
