# Importing from Linear

The `linear:import` command reads Linear and brings Hub in line with it: teams, as projects, labels with their groups, Linear's projects, as initiatives, and issues with their numbers, reporters and links. Comments and files don't come yet. It only reads from Linear, and never deletes an issue, a person or a comment in Hub ([what it does undo](#what-a-later-run-undoes)).

Run it as often as you like: it finds what it brought in before, so nothing is made twice. Try it on a throwaway database first ([a dry run](#a-dry-run)), then [for real](#the-real-run) on the server.

Anything marked (**check**) hasn't been tried.

## The key

1. **Linear,** in your own settings, under security and access (**check** where): make a personal API key. If it offers a choice, make it read-only and let it see every team (**check**).
2. Put it in `.env`, and nowhere in the repository:

   ```
   LINEAR_API_KEY=<the key>
   ```

Anyone with the key can read what you can in Linear. [Delete it](#afterwards) once you've finished.

## The reporters

Linear has the names of the people issues came from, but not their addresses. Put them in `.env`, in quotes, and nowhere in the repository:

```
LINEAR_REPORTERS="Robin=robin@example.com, Sam=sam@example.com"
```

- It needs every name on a label in the Reporter group, and every name in the "Sent by … through Caitlin" line of a report. Yours too: Hub doesn't guess that a first name is you.
- Names match in any case. Two names can have one address, such as a short name and a long one.
- Someone Hub has already is found by their address and keeps their name there. Anyone else an issue came from is added as a member, under the name here. They can sign in from then on, but aren't sent anything.
- Nothing the import prints or logs has a name or an address from here.

## A dry run

On your own computer, in a checkout of Hub. Your `.env` needs `HUB_ADMIN_EMAIL`, your address in Hub: you're the one who made what the import brings in. Set `HUB_ADMIN_NAME` too, or your name is taken from your address. It also needs [`LINEAR_REPORTERS`](#the-reporters).

**Every command here that uses a database starts with `DB_URL= DB_DATABASE=…`, or names it at the end. Don't leave that off:** without it, the command changes your development database, and the import doesn't ask first. `DB_DATABASE` names the database to use, and the empty `DB_URL` stops one in `.env` from winning over it.

1. Clear any cached config, as with one the database named in a command is ignored. Then check:

   ```bash
   php artisan config:clear
   DB_URL= DB_DATABASE=hub_dry_run php artisan config:show database.connections.pgsql.database
   ```

   **It has to show `hub_dry_run`.** If it shows anything else, stop.

2. Make a database with Hub's own projects, labels and programs in it, and you as an admin, and import into it:

   ```bash
   createdb -h 127.0.0.1 -U postgres hub_dry_run
   DB_URL= DB_DATABASE=hub_dry_run php artisan migrate --seed
   DB_URL= DB_DATABASE=hub_dry_run php artisan linear:import
   ```

   Two of the programs, Caitlin and the capture processor, are who made the reports and the voice memos. `--seed` makes them here. On the server they're there already, or the import says so.

   The import's first line names the database. Look at the projects and labels under "made": Hub's own list didn't have them. They're new in Linear, or they're retired labels that got through ([below](#retired-labels)).

   Every initiative is under "made", as Hub starts with none. "Read from Linear" says how many projects Linear gave. Each one is made, once for each of its teams, or skipped.

   To compare a few descriptions with Linear's, print one, with the initiative's name in place of `<name>`:

   ```bash
   DB_URL= DB_DATABASE=hub_dry_run php artisan tinker --execute 'echo App\Models\Initiative::query()->where("name", "<name>")->first()?->description;'
   ```

   Then check the issues:

   - **How many:** "Read from Linear" has as many as Linear does today, archived ones and the trash included. Those made and skipped add up to it.
   - **Numbers:** the highest in each project, under "made in", is Linear's newest there, unless the newest is in the trash or has moved to another team. One in the trash is under "skipped".
   - **Reporters:** look at a few reports, old and new, for the right reporter, made by Caitlin. Look at every issue the notes list about reporters.
   - **Voice memos, sub-issues and links:** look at a few of each. Include the links of an archived issue, as Linear may leave them out without saying so (**check**).
   - **Duplicates:** each has its original. The notes list those that became Canceled, and links that became Related.

   To see an issue, print it, with its identifier in place of `<KEY-1>`:

   ```bash
   DB_URL= DB_DATABASE=hub_dry_run php artisan tinker --execute 'echo App\Models\Issue::findByIdentifier("<KEY-1>")?->load(["reporter", "actor", "labels", "parent", "outgoingLinks.relatedIssue", "incomingLinks.issue"])->toJson(JSON_PRETTY_PRINT);'
   ```

3. Import again. It should end "Nothing changed: Hub already matches Linear.", unless someone has changed something in Linear since.

   ```bash
   DB_URL= DB_DATABASE=hub_dry_run php artisan linear:import
   ```

   Then change one issue's label in Linear and import once more: only that issue should be under "changed".

4. Do the same with a database that starts with nothing in it. The third command adds you, as the import doesn't, and the next two the programs:

   ```bash
   createdb -h 127.0.0.1 -U postgres hub_dry_run_empty
   DB_URL= DB_DATABASE=hub_dry_run_empty php artisan migrate
   DB_URL= DB_DATABASE=hub_dry_run_empty php artisan tinker --execute 'app(App\Actions\People\AddPerson::class)->handle("You", (string) config("hub.admin.email"), App\Enums\Role::Admin);'
   DB_URL= DB_DATABASE=hub_dry_run_empty php artisan program:create Caitlin
   DB_URL= DB_DATABASE=hub_dry_run_empty php artisan program:create "Capture processor"
   DB_URL= DB_DATABASE=hub_dry_run_empty php artisan linear:import
   ```

   This time everything is under "made". Look for anything missing. Then again, which should change nothing:

   ```bash
   DB_URL= DB_DATABASE=hub_dry_run_empty php artisan linear:import
   ```

5. Last, make an issue in the first database, to see that Hub carries on from Linear's numbers, with a project's key in place of `<KEY>` and the one in `HUB_ADMIN_EMAIL` in place of `<your address>`:

   ```bash
   DB_URL= DB_DATABASE=hub_dry_run php artisan issue:create <KEY> "Next number" <your address>
   ```

   Its number should be one more than the highest Linear has used there, the trash included. Don't import into that database again: this issue would be in the way of Linear's next one.

6. Drop both databases:

   ```bash
   dropdb -h 127.0.0.1 -U postgres hub_dry_run
   dropdb -h 127.0.0.1 -U postgres hub_dry_run_empty
   ```

## The real run

On the server, over SSH. Don't use Forge's Commands panel: its history may keep what's printed, and the import has to ask you a question.

**From the first run until you move to Hub for good, make new issues only in Linear.** Hub gives a project's next number to an issue made there, and Linear gives the same number to its own next one. The import then refuses, as the number is in branches and links and can't change.

1. Make a backup, if [backups](backups.md#setting-up) are set up: `php artisan backup:run --only-db --config=backup.hourly`.
2. Add `LINEAR_API_KEY` and `LINEAR_REPORTERS` to the environment settings, check that `HUB_ADMIN_EMAIL` is there, and cache them, as [After changing a setting](deploying.md#after-changing-a-setting) says.
3. Remove any issue of Hub's own that has a number Linear uses, such as a test issue ([below](#an-issue-in-the-way)).
4. Run `php artisan linear:import`. It asks before it does anything, as **it replaces names, colours, summaries, descriptions, statuses and groups that were edited in Hub with Linear's, and everything about an issue from Linear that was edited in Hub**. Old descriptions stay in the history. An initiative in Hub with the same name as one of Linear's projects in that team becomes that one. Changes to issues in Hub wait until it's finished.
5. Run `php artisan linear:import` again. It should say that nothing changed.

### An issue in the way

"Hub already has another issue with this number" means that the issue was made in Hub, not brought in. Copy anything worth keeping into Linear first. **This deletes the issue for good, with its comments and history.** On the server, with its identifier in place of `<KEY-1>`:

```bash
php artisan tinker --execute 'App\Models\Issue::findByIdentifier("<KEY-1>")?->delete();'
```

### Afterwards

Once you've moved to Hub for good, delete the key from Linear, delete `LINEAR_API_KEY` and `LINEAR_REPORTERS` from the server's settings and from your own `.env`, and cache the server's settings again. Without the key the import refuses to run, so it can't undo later changes in Hub.

## What it does

- **Projects** are matched by their key. If a team's key has changed, its project's changes too, unless the project has issues: then the import refuses.
- **Labels** are matched by name, in any case. Copies of a label in several teams become one. If they differ, the workspace's is used, or else the oldest, and a note says so.
- **Initiatives** are Linear's projects, archived ones too. Each comes with its name, summary, status, description and the date it was created, and nothing else.
  - **Matching:** the initiative it became before, whatever its name is now, or else one in the same project with its name, in any case.
  - **In several teams:** it becomes an initiative in each of their projects, with a note. They're separate in Hub.
  - **Who made them:** the person at `HUB_ADMIN_EMAIL`, who also makes every change.
  - **Swapped names:** when initiatives take each other's names, the history of one shows a name such as "Being renamed 12" in between.
  - **Mentions of issues** in a description show as `<issue …>` tags for now.
- **Issues** come with everything in [Issues](#issues) below, archived ones too.
- **Left out:** archived teams and labels, retired labels, projects in Linear's trash, and the Reporter group with its labels, as the reporter is a person in Hub. An archived team's projects are left out too, unless they're in another team. What Linear gives of these is listed as skipped, with the reason. It doesn't give archived teams and labels, and may not give retired labels ([below](#retired-labels)) or projects in the trash (**check**).
- **Names in the Reporter group** are never printed. A label or group with one of those names, or that an earlier run brought in before Linear's label moved there, is listed as "(a name in Reporter)".
- **Retired since the last run:** a label that an earlier run brought in is retired in Hub too, once every copy of it is retired in Linear, if Linear says so ([below](#retired-labels)). It stays on the issues that have it.
- **Gone from Linear:** left alone in Hub, with a note. So is the initiative of a project that's now in the trash, or has left that team. But a new project with the same name in that team takes over its initiative, without a note. The old description stays in its history.

It's all or nothing. If Linear can't be read to the end, or Hub's rules refuse anything, nothing is saved and the exit code is 1.

### Issues

An issue is the one it became before, by its id in Linear, whatever its title or number is now. Every run compares every issue, and writes only what differs.

| In Hub | From Linear |
|---|---|
| Number | The same one. Gaps stay, and the next new issue gets the one after the highest Linear has used there. That counts issues in the trash, and those that have moved to another team since. |
| Title, description, priority | The same. |
| Status | The one with the same name and type. |
| Labels | The same. One that's been retired stays on the issues that have it. One that Hub never had is left off, with a note. |
| Initiative | The one Linear's project became in the issue's project. None, with a note, if that project was left out. |
| Created, updated, started and completed | The same, to the second. |
| Parent and links | The same, across projects too, unless the other issue was left out. |
| Reporter | The person on its Reporter label, or else in its "Sent by … through Caitlin" line, or else you. |
| Who made it | Caitlin, if it has that line or the label `user-reported`. Or else the capture processor, if it has the label `voice-memo`. Or else you. Set once, and never changed. |

- **History:** a new issue starts with one status change and the first version of its description, by you, on the day of the import. Linear's own history doesn't come. After that, each run adds what it changes, by you.
- **Moved to another team in Linear:** it stays the same issue in Hub, with its comments and history, and takes its new number. A note says what it was.
- **In Linear's trash** (**check** what Linear gives of it): left out, and listed as skipped. To keep one, restore it in Linear first. One an earlier run brought in stays as it is, with a note, and so does one that has gone from Linear.
- **Milestones** don't come.
- **Duplicates:** an issue is in Duplicate in Hub exactly when it has an original, so:

  | In Linear | In Hub |
  |---|---|
  | Duplicate, with an original | The same |
  | Duplicate, and Hub doesn't have its original | Canceled, with a note |
  | Duplicate of several | A duplicate of the one Hub made first, and related to the others, with a note |
  | A "duplicate of" link, in another status | That status, and the link becomes Related, with a note |

- **Links to an issue that was left out** are left out too, with a note. A sub-issue whose parent was left out comes with no parent, and a note.

### What a later run undoes

On the issues it brought in, a run puts back everything in the table above but who made it, so an edit made in Hub is undone, though it stays in the history. Besides that, it removes only:

- a label that the issue doesn't have in Linear;
- a link the import made, once it's gone from Linear;
- a "duplicate of" link made in Hub, if the issue isn't in Duplicate in Linear, or has another original there.

Other links made in Hub stay. So do comments, and the issues made in Hub.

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
| "LINEAR_REPORTERS isn't in the form…" | Write it as in [The reporters](#the-reporters): each name once, with a whole address, and no comma at the end. |
| "the Reporter label or footer names someone who isn't in LINEAR_REPORTERS" | Look at the issues it lists in Linear, and add the name. |
| "Someone in LINEAR_REPORTERS couldn't be added" | Only an admin can add people. Check that the address in `HUB_ADMIN_EMAIL` is an admin's in Hub. |
| "Hub has no program called…" | If it's there under another name, rename it. Otherwise make it with `program:create`. |
| "Hub already has another issue with this number" | See [An issue in the way](#an-issue-in-the-way). |
| "Hub has no status…" | Move those issues to one of Hub's statuses in Linear, or rename the status there. |
| "the title is empty or longer than 255 characters" | Shorten it in Linear. |
| "An issue can have only one … label" | Take one of them off in Linear. |
| "the parents go round in a loop", "the blocks go round in a loop" or "the duplicates go round in a loop" | Remove one of the links between the issues it lists, in Linear, or in Hub if it was made there. |
| "an issue can't be linked to itself" | Remove that link in Linear. |
| "The database refused it" | Run it again. If it goes on, Hub needs a change. |
| Anything else about a project, a label, an initiative or an issue | Put it right in Linear. |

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
