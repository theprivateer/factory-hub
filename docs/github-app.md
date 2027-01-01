# Hub's GitHub App

GitHub tells Hub about pull requests through a GitHub App, which sends them to `/webhooks/github`. There are two apps: **Hub**, for the hosted site, and **Hub (dev)**, for trying it on a development site through a tunnel. Hub uses them to link pull requests to its issues ([below](#linking-pull-requests-to-issues)), and to close an issue once the pull requests that fix it have merged ([below](#closing-issues)). Once step 4 is done, Hub also asks GitHub each hour about the pull requests it shows as open or a draft, in case it missed something ([below](#catching-up)).

The names and addresses here are made up. GitHub's own pages may word things differently. Anything marked (**check**) hasn't been confirmed there yet.

## 1. Make a secret

Make one for each app, and never use the same one for both: it's how each Hub refuses the other app's deliveries.

```
openssl rand -hex 32
```

Put it in that Hub's `.env`, and nowhere in the repository:

```
GITHUB_WEBHOOK_SECRET=<the secret>
```

Where the config is cached, run `php artisan config:cache` again. With no secret set, Hub refuses every delivery.

## 2. Register the app

On GitHub: **Settings**, **Developer settings**, **GitHub Apps**, **New GitHub App**.

| Field | Hub | Hub (dev) |
|---|---|---|
| Name (34 characters at most, and not taken by anyone on GitHub) | such as "Example Hub" | such as "Example Hub (dev)" |
| Homepage URL | Hub's address | the same |
| Callback URL | empty | empty |
| Webhook | Active, `https://hub.example.com/webhooks/github` | **Active** unticked and no address for now: step 5 sets both (**check** that GitHub allows this; if not, start step 5's tunnel first) |
| Secret | its own, from step 1 | its own, from step 1 |
| SSL verification | on | on |
| Permissions | Pull requests: read-only. Metadata: read-only (**check** that it's there). Nothing else | the same |
| Events | Pull request only | the same |
| Where it can be installed | Only on this account | the same |

Hub takes a delivery sent as JSON or as a form, so a content type, if GitHub asks for one (**check**), can be either.

## 3. Install it

Open the app's settings (**Edit**), then **Install App**.

- **Hub:** All repositories, which covers new ones too.
- **Hub (dev):** only one or two repositories (**check** that they can be chosen), so that other private pull requests don't reach a development database.

## 4. The private key

Hub signs in to GitHub with it, to catch up with what it missed ([below](#catching-up)). Without it, everything else still works, but Hub never catches up, and nothing says so. Make one for each app, and never use the same one for both.

1. On GitHub: **Settings**, **Developer settings**, **GitHub Apps**, **Edit** beside the app. Under **Credentials**, **Key pairs**, choose **New key**. A `.pem` file downloads. GitHub keeps only the public half, so it can't be downloaded again.
2. Turn the file into one line of base64:

   ```
   openssl base64 -A -in <the downloaded file>
   ```

3. Put that line, and the app's client ID (**check** where it's shown: it should be on the app's settings page), in that Hub's `.env`, and nowhere in the repository:

   ```
   GITHUB_APP_CLIENT_ID=<the client ID>
   GITHUB_APP_PRIVATE_KEY=<the line of base64>
   ```

4. Where the config is cached, run `php artisan config:cache` again.
5. Delete the downloaded file.

Anyone with the key can read every pull request the app can, private ones included. It doesn't expire. If it may have leaked, make a new one, put it in `.env` as above, and then delete the old one on GitHub. Do that straight away.

## 5. The tunnel, for Hub (dev)

1. In the site's `.env`, check that `QUEUE_CONNECTION=database` and that `DB_QUEUE_CONNECTION` isn't set, as on the server (step 6).
2. Run `php artisan migrate`, and start a worker: `php artisan queue:work`, or `composer dev`, which includes one.
3. In the site's folder, run `herd share`.
4. Put the address it prints, then `/webhooks/github`, in the app's webhook URL. Do it again if the address changes (**check** whether it does each time).
5. Tick **Active** on the app, and save. Until then GitHub sends nothing. Do this each time you test, as you untick it afterwards.
6. Test it, as in step 7.

**A tunnel makes the whole development site public.** When you've finished, stop it and untick **Active** on the app.

Then clear the deliveries, which hold the titles and text of private pull requests, and the pull requests linked to issues, which keep their titles. This empties `github_deliveries`, `pull_requests` and the links between pull requests and issues, and nothing else:

```
php artisan tinker --execute 'App\Models\GitHubDelivery::query()->delete(); App\Models\PullRequest::query()->delete();'
```

For the deliveries, you can leave `php artisan schedule:work` running instead, which deletes each one after 30 days. `composer dev` doesn't start it, and without it they stay for good. With step 4's settings, it also catches up each hour with any open pull requests you haven't cleared.

## 6. The worker, on the server

- Keep `QUEUE_CONNECTION=database`, and `DB_QUEUE_CONNECTION` unset. A delivery and its job are saved together only because both are in Hub's own database.
- Keep a worker running: `php artisan queue:work database --queue=default`.
- Run `php artisan queue:restart` in the deploy script, so the worker picks up new code.
- Run Laravel's scheduler. Deliveries hold the titles and text of private pull requests, and it deletes them after 30 days, with failed jobs of the same age. The titles of pull requests linked to issues stay. Once step 4 is done, it also catches up each hour ([below](#catching-up)).

With no worker, deliveries wait for up to 30 days, and are then deleted unhandled. While the site is down or in maintenance mode they fail. Step 8 says what to do about those.

## 7. Check it

Open a test pull request. On the app's **Advanced** page, **Recent deliveries** should show a 202 for it. GitHub may also send a `ping` when the webhook is set up (**check**), which gets a 200.

| Status | Meaning | What to do |
|---|---|---|
| 200 | Hub has no use for it, has already handled it, or ignores the pull request because it isn't from a branch of the repository. The reply's message says which. | Nothing. |
| 202 | Recorded, and waiting for the worker. | Nothing. |
| 401 | The signature is missing or wrong. | Make the app's secret and `GITHUB_WEBHOOK_SECRET` the same. |
| 422 | Signed, but Hub couldn't read it. | Look in Hub's log, which names the fields that were wrong. |
| 503 | No secret is set, or Hub is in maintenance mode. The reply's message says if it's the secret. | Set `GITHUB_WEBHOOK_SECRET`, and cache the config again if it's cached. |

## 8. When one fails

GitHub doesn't try again by itself. If step 4 is done and Hub already shows the pull request as open or a draft, leave it: the next hourly run [catches up](#catching-up).

Otherwise, send the delivery again within 3 days. Under **Recent deliveries**, open it and choose **Redeliver**. It's safe to send one twice: Hub handles each delivery once.

If Hub answered 202 but the job then failed, which is after 5 tries over about 20 minutes, either redeliver it or run it again on the server:

```
php artisan queue:failed
php artisan queue:retry <id>
```

## Catching up

At 20 past each hour, the scheduler runs:

```
php artisan github:catch-up
```

It asks GitHub for every pull request that Hub shows as open or a draft, and links it and closes issues by the same rules as a delivery. So a merge that Hub missed usually closes its issue on the next run. It needs the two settings from step 4. With neither, the scheduler skips it and says nothing.

**The first run may close several issues at once,** from all the merges Hub has missed of pull requests it shows as open or a draft. Any run can close an issue you reopened by hand, if the pull request that fixes it merged and Hub never heard.

It's safe to run by hand, at any time and more than once. To read particular pull requests, whatever Hub shows, give their addresses:

```
php artisan github:catch-up https://github.com/example/demo/pull/7 https://github.com/example/demo/pull/8
```

For a long list, put one on each line of a file: `xargs php artisan github:catch-up < urls.txt`.

**What it doesn't do by itself:**

- **Find a pull request Hub has never had,** such as one opened while Hub was down. If it's still open, its next delivery links it. If it has merged too, redeliver the merge within 3 days (step 8), which closes the issue as usual. Do that before giving its address here, or the merge is no longer new to Hub and closes nothing.
- **Read one that Hub shows as closed or merged.** If one was closed, then reopened and merged while Hub was down, give its address.

**Give the address of one that Hub has never had, and that has merged already,** and Hub links it and shows "Fixes · Merged", but leaves the issue alone. Move the issue by hand.

If a merge's own delivery never came, what the pull request says now decides which issues it fixes, edits made after the merge included.

**An issue can still stay open.** Say two pull requests fix HUB-5, and one was closed without merging while Hub was down. If Hub hears of the other's merge first, the closed one still looks open, and keeps HUB-5 open. Finding out later that it was closed doesn't close HUB-5, so move it by hand. This happens when:

- the merge's delivery comes before the next hourly run
- you give only the merged one's address
- a run reads the merged one but can't read the closed one.

### What it prints

It prints a line for each pull request that wasn't simply read, then how many of each:

| What it prints | Why | What to do |
|---|---|---|
| names no issue | Hub has never linked it, and keeps nothing of it. | Nothing, or check its text against the tables below. |
| from a fork | Hub ignores those. | Nothing. |
| not found | It's been deleted, the app can't see its repository, or its repository was renamed and another took the old name. One that Hub shows as open stays open, and can keep an issue open. A scheduled run doesn't log it. | If the app should see it, check where it's installed (step 3). If its repository was renamed, give its address under the new name. If it's gone for good, [remove it from Hub](#one-that-fails-every-hour). |
| not a pull request's address | It has to be like `https://github.com/example/demo/pull/7`. | Correct it. |
| failed | The line says why. | See below. |
| not tried | The run stopped first, and says why. | See below. |

**The next hourly run tries again, but only the pull requests that Hub shows as open or a draft.** If you gave the address of one that's new to Hub, closed or merged, give it again yourself once the problem has passed.

| What a failure says | What to do |
|---|---|
| "Set GITHUB_APP_…" or "GITHUB_APP_PRIVATE_KEY isn't…" | Do step 4 again, and cache the config if it's cached. |
| "GitHub wouldn't sign Hub in" | Check that the client ID and the key are the same app's, that the key is still on GitHub, and that the server's clock is right. |
| The app "isn't installed on any account", or is on more than one | Install it on your account only (step 3). |
| "GitHub refused Hub" | Check the app's permissions (step 2), and that it's installed (step 3) and not suspended. |
| "GitHub is having trouble" or "GitHub couldn't be reached" | Wait. The run stops after 3 pull requests in a row. |
| "GitHub's limit is reached" | Wait until the time it gives. |
| "Another repository has that name now" | See [below](#one-that-fails-every-hour). |
| "Its repository doesn't belong to the account…" | If Hub shows it as open or a draft, see [below](#one-that-fails-every-hour). Otherwise, nothing: Hub only reads your own account's pull requests. |
| "Hub couldn't save it" | Wait. If it goes on, look at the database. |
| "GitHub's answer couldn't be read", "GitHub's answer to signing in couldn't be read", "GitHub gave an answer Hub has no use for" or "GitHub sent Hub to another address that it won't follow" | Wait. If it goes on, Hub's code needs a change. |

A run that fails ends with exit code 1 and an entry in Hub's log, with the counts and the reasons but no repository's name. If the scheduler ran it, Laravel adds a second entry, which says only that the command failed. A pull request that isn't found fails the run only if you gave addresses.

### One that fails every hour

Two failures are about one pull request that Hub shows as open or a draft, and come back each hour until you deal with it. The log doesn't name it, so run `php artisan github:catch-up` by hand to see which it is.

- **"Another repository has that name now":** its repository was renamed, and another took the old name. Give its address under the new name, and Hub keeps that from then on. If its repository was deleted or moved to another account instead, remove it from Hub.
- **"Its repository doesn't belong to the account…":** its repository moved to another account. Remove it from Hub.

To remove one of these, or one that's "not found" and gone for good, first find its id in Hub, with the name and number that the run printed:

```
php artisan tinker --execute 'echo App\Models\PullRequest::query()->where("repository_name", "example/demo")->where("number", 7)->get(["id", "title", "state"])->toJson(JSON_PRETTY_PRINT);'
```

If that shows two, one belongs to the repository that has the name now. Look at its page on GitHub, and choose the one with the other title. Then, with the id:

```
php artisan tinker --execute 'App\Models\PullRequest::query()->whereKey(<id>)->delete();'
```

This removes that pull request and its links to issues, and nothing else. It doesn't close an issue that the pull request was keeping open, so move that by hand if it's finished.

## Linking pull requests to issues

The worker links a pull request to each issue it names. An issue's page and the `get_issue` tool show its pull requests, each with its repository, number, title, link, state (draft, open, merged or closed) and whether it says it fixes the issue. Linking changes nothing else about the issue, and its history doesn't mention it. Only a merge can change the issue ([below](#closing-issues)).

A pull request names an issue by the project's key and the issue's number, so renaming the issue changes nothing. For HUB-5:

| Where | Links | Doesn't link |
|---|---|---|
| Branch | Starts `feature/hub-5`, then `-` or the end, in any case | No `feature/`, such as `fix/hub-5-x`. `feature/hub-5x`, `feature/hub-05-x`, or a second id later in the name |
| Title and description | `HUB-5` in capitals | `hub-5`, or part of something longer, such as `HUB-55`, `P-HUB-5`, `HUB-5.txt` or an address ending `/issues/HUB-5` |
| Description only | Text, including a link's text | Code and raw HTML, comments included |

- One mention is enough, even "HUB-5 comes later".
- Links are only added. Editing a pull request to stop naming an issue leaves the link.
- An id with no issue is ignored. If the issue is made later, it links on the pull request's next delivery, or when Hub next [catches up](#catching-up) if it already shows the pull request as open or a draft.
- A description over 50 KB isn't read. The branch and title still are.
- A pull request from a fork, or whose source repository has gone, is ignored: nothing of it is kept.
- Nothing is kept of a pull request that has never named an issue. One that has named one stays, with its title, after its deliveries are deleted.
- Deliveries handled before Hub linked pull requests aren't gone over again. Any new delivery for the pull request links it.

## Closing issues

When a pull request that says `Fixes HUB-5` merges, HUB-5 moves to Done, unless another pull request that says it fixes HUB-5 is still open or a draft. Then it moves when the last of them merges. Nothing else on GitHub changes an issue's status.

A pull request says it fixes an issue with `Fixes`, `Closes` or `Resolves`, in any case, then a colon if you like, then a space and the id, in its title or description:

| Counts | Doesn't count |
|---|---|
| `Fixes HUB-5`, `closes: HUB-5`, `**Resolves HUB-5**` | `Fix HUB-5`, `Fixed HUB-5`, `Fixes the leak in HUB-5` |
| `Fixes HUB-5, closes HUB-6`: both | `Fixes HUB-5 and HUB-6`: HUB-5 only |
| `It never closes HUB-5`, as Hub doesn't understand "never" | The branch's name, code and raw HTML |
| | Formatting or a new line between the word and the id, such as `Fixes **HUB-5**` or `Fixes [HUB-5](…)` |

- **Only pull requests that say they fix the issue matter.** One that just mentions it neither closes it nor keeps it open. Nor does one closed without merging.
- **A merge into any branch counts,** not only into `main`.
- **Any open status moves to Done,** Triage and Backlog included. An issue that's Done, Canceled or Duplicate already is left alone, and so are the issue's parent and sub-issues.
- **What the pull request says when it merges is what counts.** Before then, an edit can add or remove `Fixes`. After it, an edit can still link an issue, but doesn't close it.
- **If Hub has the pull request but missed its merge,** the next delivery that says it has merged counts instead, or the next time Hub [catches up](#catching-up), whichever is first. What the pull request says then decides, edits made after the merge included, and the issue closes as usual. Redelivering the merge after that changes nothing.
- **Each merge closes an issue once.** If you reopen the issue, only a merge that's new to Hub closes it again.
- **Closing or editing the last pull request that kept an issue open doesn't close the issue,** even if the others have merged. Move it by hand.

The history says that GitHub made the change. "GitHub" is a program that Hub makes the first time it closes an issue, and from then on it's listed in Admin with the others. It needs no token, so leave it without one. If there's a program with that name already, in any case, Hub uses it.

### When an issue doesn't close

Look at the pull requests on the issue's page:

| What it shows | Why | What to do |
|---|---|---|
| "Fixes · Open" or "Fixes · Draft" on one | It's waiting for that one. | Merge it, or move the issue by hand. |
| "Merged", without "Fixes" | It didn't say it fixes the issue when it merged, it merged before Hub kept this, or the issue was made after the merge. | Move the issue by hand. |
| "Fixes · Open", but it has merged on GitHub | Hub hasn't had or handled the delivery, and hasn't caught up yet. | If step 4 is done, wait for the next hourly run, or [run it now](#catching-up) to see what's wrong. If not, redeliver the merge within 3 days (step 8). If it keeps happening, check the scheduler and the worker (step 6). |
| "Fixes · Closed", but it has merged on GitHub | It was reopened and merged while Hub was down. | [Catch up](#catching-up) with its address, which closes the issue as usual. |
| "Fixes · Merged" on all that fix it, or "Fixes · Closed" on some | The issue was reopened after the merge, the last one that kept it open was closed or edited, Hub first heard of the pull request after it merged, or the issue was made after the merge and the pull request was edited later to name it. | Move the issue by hand. |
| The pull request isn't there | It doesn't name the issue, or Hub hasn't had or handled the delivery. | Check its text against the tables above, then the delivery (step 8). After 3 days, [catch up](#catching-up) with its address, and move the issue by hand if it has merged. |
