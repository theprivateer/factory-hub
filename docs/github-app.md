# Hub's GitHub App

GitHub tells Hub about pull requests through a GitHub App, which sends them to `/webhooks/github`. There are two apps: **Hub**, for the hosted site, and **Hub (dev)**, for trying it on a development site through a tunnel. Hub uses them to link pull requests to its issues ([below](#linking-pull-requests-to-issues)), and to close an issue once the pull requests that fix it have merged ([below](#closing-issues)).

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

Hub doesn't use one yet. If GitHub won't install the app without one (**check**), generate it and keep it somewhere safe, never in the repository.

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

For the deliveries, you can leave `php artisan schedule:work` running instead, which deletes each one after 30 days. `composer dev` doesn't start it, and without it they stay for good.

## 6. The worker, on the server

- Keep `QUEUE_CONNECTION=database`, and `DB_QUEUE_CONNECTION` unset. A delivery and its job are saved together only because both are in Hub's own database.
- Keep a worker running: `php artisan queue:work database --queue=default`.
- Run `php artisan queue:restart` in the deploy script, so the worker picks up new code.
- Run Laravel's scheduler. Deliveries hold the titles and text of private pull requests, and it deletes them after 30 days, with failed jobs of the same age. The titles of pull requests linked to issues stay.

With no worker, deliveries wait for up to 30 days, and are then deleted unhandled. While the site is down or in maintenance mode they fail, and have to be sent again (step 8).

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

GitHub doesn't try again by itself. Under **Recent deliveries**, open the delivery and choose **Redeliver**, within 3 days. It's safe to send one twice: Hub handles each delivery once.

If Hub answered 202 but the job then failed, which is after 5 tries over about 20 minutes, either redeliver it or run it again on the server:

```
php artisan queue:failed
php artisan queue:retry <id>
```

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
- An id with no issue is ignored. If the issue is made later, it links on the pull request's next delivery.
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
- **If Hub has the pull request but missed its merge,** the next delivery that says it has merged counts instead. What the pull request says in that delivery decides, edits made after the merge included, and it closes the issue. Redelivering the merge after that changes nothing.
- **Each merge closes an issue once.** If you reopen the issue, only another pull request that fixes it, merging later, closes it again.
- **Closing or editing the last pull request that kept an issue open doesn't close the issue,** even if the others have merged. Move it by hand.

The history says that GitHub made the change. "GitHub" is a program that Hub makes the first time it closes an issue, and from then on it's listed in Admin with the others. It needs no token, so leave it without one. If there's a program with that name already, in any case, Hub uses it.

### When an issue doesn't close

Look at the pull requests on the issue's page:

| What it shows | Why | What to do |
|---|---|---|
| "Fixes · Open" or "Fixes · Draft" on one | It's waiting for that one. | Merge it, or move the issue by hand. |
| "Merged", without "Fixes" | It didn't say it fixes the issue when it merged, it merged before Hub kept this, or the issue was made after the merge. | Move the issue by hand. |
| "Fixes · Open", but it has merged on GitHub | Hub hasn't had or handled the delivery. | Check the worker, then the delivery (steps 6 and 8). |
| "Fixes · Merged" on all that fix it, or "Fixes · Closed" on some | The issue was reopened after the merge, the last one that kept it open was closed or edited, Hub first heard of the pull request after it merged, or the issue was made after the merge and the pull request was edited later to name it. | Move the issue by hand. |
| The pull request isn't there | It doesn't name the issue, or Hub hasn't had or handled the delivery. | Check its text against the tables above, then the delivery (step 8). |
