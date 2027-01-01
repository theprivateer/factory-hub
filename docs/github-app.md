# Hub's GitHub App

GitHub tells Hub about pull requests through a GitHub App, which sends them to `/webhooks/github`. There are two apps: **Hub**, for the hosted site, and **Hub (dev)**, for trying it on a development site through a tunnel. For now, Hub only records each delivery and marks it handled.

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

Then clear the deliveries, which hold the titles and text of private pull requests. This empties `github_deliveries` and nothing else:

```
php artisan tinker --execute 'App\Models\GitHubDelivery::query()->delete();'
```

Or leave `php artisan schedule:work` running, which deletes each one after 30 days. `composer dev` doesn't start it, and without it they stay for good.

## 6. The worker, on the server

- Keep `QUEUE_CONNECTION=database`, and `DB_QUEUE_CONNECTION` unset. A delivery and its job are saved together only because both are in Hub's own database.
- Keep a worker running: `php artisan queue:work database --queue=default`.
- Run `php artisan queue:restart` in the deploy script, so the worker picks up new code.
- Run Laravel's scheduler. Deliveries hold the titles and text of private pull requests, and it deletes them after 30 days, with failed jobs of the same age.

With no worker, deliveries wait for up to 30 days, and are then deleted unhandled. While the site is down or in maintenance mode they fail, and have to be sent again (step 8).

## 7. Check it

Open a test pull request. On the app's **Advanced** page, **Recent deliveries** should show a 202 for it. GitHub may also send a `ping` when the webhook is set up (**check**), which gets a 200.

| Status | Meaning | What to do |
|---|---|---|
| 200 | Hub has no use for it, or has already handled it. | Nothing. |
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
