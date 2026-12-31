# HTTP API for programs

A JSON API for programs: list projects and labels, upload files, create issues in Triage, and check how issues are going. Each route does what Hub's MCP tool of the same job does.

The address is Hub's own, then `/api/v1`. The examples use `https://hub.example.com` and made-up data.

## Signing in

Send a program's token with every request to Hub. An admin makes the program and then its token on Hub's server, and the token lasts a year:

```
php artisan program:create "Example"
php artisan program:token "Example" "What uses it"
```

```
Authorization: Bearer <token>
Accept: application/json
```

Only a program's token works. A person's token, a connected app's and a website sign-in are all refused with a 401.

To stop a token working, at once: `php artisan program:revoke "Example" "What uses it"`.

## Sending arguments

- A `GET` takes its arguments in the address. With curl, add `-g` if you type `ids[]=` into it.
- A `POST` takes a JSON object in its body, with `Content-Type: application/json`, and nothing after a `?` in the address.
- Text has to be UTF-8. An argument a route doesn't take is refused.
- Leave an argument out, or give `null`, for "not given". An empty string is not the same: where it makes no sense, it's refused.
- Project keys and label names match in any case. Titles are trimmed of spaces at either end.

Replies are JSON. Fields may be added later, so ignore any you don't know. Times are in UTC.

## Routes

### `GET /api/v1/projects`

No arguments. An issue is created in a project, named by its `key`.

```json
{
  "statuses": [{"name": "Triage", "type": "triage"}, {"name": "Done", "type": "completed"}],
  "projects": [{"key": "DEMO", "name": "Demo", "url": "https://hub.example.com/projects/DEMO"}]
}
```

`statuses` lists every status (shortened here), and every project uses the same ones.

### `GET /api/v1/labels`

No arguments. The labels that can be added to an issue. An issue takes one label from a `pick_one` group, and any number from a `pick_any` group or from `ungrouped`.

```json
{
  "groups": [{"name": "Type", "type": "pick_one", "description": null, "labels": [{"name": "Bug", "description": "Something is broken."}]}],
  "ungrouped": [{"name": "urgent-fix", "description": null}]
}
```

### `POST /api/v1/uploads`

Starts an upload of one file.

| Argument | |
|---|---|
| `name` | Required. The file's name with its ending, up to 255 characters, with no slashes. |
| `size` | Required. Its size in bytes, as a number (not text), from 1 to 26214400 (25 MB). |
| `sha256` | Required. Its SHA-256, as 64 hex characters. |

The endings taken are `.png`, `.jpg`, `.jpeg`, `.gif`, `.webp`, `.pdf`, `.txt`, `.log`, `.md`, `.csv`, `.json`, `.docx`, `.ics` and `.eml`.

```json
{
  "id": "0199a1b2-0000-7000-8000-000000000000",
  "name": "screen.png",
  "finished": false,
  "url": "https://files.example.com/a-signed-address",
  "headers": {
    "Content-Type": "image/png",
    "x-amz-checksum-sha256": "3q2+7wAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA="
  },
  "expires_at": "2026-01-15T09:15:00Z",
  "markdown": null
}
```

`headers` depends on where Hub keeps its files: two as above for R2, or none (`{}`) for Hub's own disk.

Then, within 15 minutes:

1. `PUT` the file's bytes, as they are, to `url`.
2. Send every header in `headers`, with its value as given.
3. **Never send your Hub token with the `PUT`.** The address is signed, and may belong to another company.
4. Finish the upload.

```
curl -fT screen.png \
  -H 'Content-Type: image/png' \
  -H 'x-amz-checksum-sha256: 3q2+7wAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' \
  'https://files.example.com/a-signed-address'
```

- A `PUT` that worked gets a 2xx (200 or 204). One that failed gets a reply from wherever `url` points, not one of Hub's errors below, so go by its status.
- After `expires_at`, call `POST /api/v1/uploads` again with the same `name`, `size` and `sha256` for a new address. A file that arrived in time can still be finished for at least a day after `expires_at`. Later than that, Hub may have deleted it, so start again and send the file again.

A file you've already uploaded, with the same name, size and SHA-256, has nothing to send or finish. It comes back with `"finished": true`, `"url": null`, `"headers": {}`, `"expires_at": null` and its `markdown`.

### `POST /api/v1/uploads/{id}/finish`

No arguments. Checks the file has arrived whole and records it. Sending it again gives the same reply. Only the program that started an upload can finish it.

```json
{
  "id": "0199a1b2-0000-7000-8000-000000000000",
  "name": "screen.png",
  "mime_type": "image/png",
  "size": 48213,
  "url": "https://hub.example.com/uploads/0199a1b2-0000-7000-8000-000000000000",
  "markdown": "![screen.png](/uploads/0199a1b2-0000-7000-8000-000000000000)"
}
```

Put `markdown` in an issue's `description` to show the file there. Fetching this `url` takes a token.

### `POST /api/v1/issues`

Creates an issue in Triage.

| Argument | |
|---|---|
| `project` | Required. A project's key, such as `DEMO`. |
| `title` | Required. Up to 255 characters. |
| `description` | Markdown, up to 100,000 characters. |
| `labels` | A list of up to 20 label names. |
| `reporter_email` | The address of the person the issue came from, up to 255 characters. Without it, the reporter is Hub's default. Someone who isn't in Hub yet is added, and can then sign in. |
| `reporter_name` | Their name, up to 255 characters. Needed to add someone new, and only allowed with `reporter_email`. |
| `key` | Your own text for this one issue, up to 255 characters, such as a report's number. |

```json
{
  "project": "DEMO",
  "title": "The kettle leaks",
  "description": "It drips.\n\n![screen.png](/uploads/0199a1b2-0000-7000-8000-000000000000)",
  "labels": ["Bug"],
  "reporter_email": "sam@example.com",
  "reporter_name": "Sam Example",
  "key": "report-42"
}
```

The reply is **201** when the issue was made, and **200** when `key` had already made it:

```json
{
  "id": "DEMO-12",
  "title": "The kettle leaks",
  "url": "https://hub.example.com/issues/DEMO-12",
  "status": "Triage",
  "status_type": "triage",
  "priority": "No priority",
  "labels": [{"name": "Bug", "group": "Type"}],
  "initiative": null,
  "parent": null,
  "links": {"related": [], "blocks": [], "blocked_by": [], "duplicate_of": [], "duplicated_by": []},
  "branch": "feature/demo-12-the-kettle-leaks",
  "reporter": {"name": "Sam Example"},
  "created": true,
  "person_added": false
}
```

Keep `id`: it's how you ask after the issue later.

**Always send a `key`.** Sent again with the same key, the call gives back the issue it made, as it is now, and never makes a second one or adds anyone, even when two tries overlap. Use a new key for each issue. A key used again with another project or title is refused. Each program's keys are its own: another program's can't clash with yours.

### `GET /api/v1/issues`

Finds issues. Give `ids`, `title`, or both.

| Argument | |
|---|---|
| `ids[]` | 1 to 50 issue ids, such as `ids[]=DEMO-12&ids[]=DEMO-13`. |
| `title` | An exact title, with the same capitals. |
| `project` | A project's key, for its issues only. |
| `created_since` | Created at this moment or later: a date (`2026-01-15`, from 00:00 UTC) or a time with its zone (`2026-01-15T09:30:00Z`). In an address, write a `+` as `%2B`, or use `Z`. |

```json
{
  "total": 1,
  "issues": [{
    "id": "DEMO-12",
    "title": "The kettle leaks",
    "status": "Done",
    "status_type": "completed",
    "url": "https://hub.example.com/issues/DEMO-12",
    "priority": "No priority",
    "labels": [{"name": "Bug", "group": "Type"}],
    "created_at": "2026-01-15T09:00:00Z"
  }],
  "missing_ids": []
}
```

- Issues come oldest first, 50 at most, with no further pages. `total` says how many matched, so ask more narrowly when it's higher.
- Every argument given has to match. An id with no issue is listed in `missing_ids`, and the rest still come back. **An id whose issue `title`, `project` or `created_since` leaves out is in neither `issues` nor `missing_ids`.**
- Text that isn't shaped like an id is refused.
- To ask after more than 50 issues, make several calls.
- Go by `status_type`: `triage`, `backlog`, `unstarted`, `started`, `completed`, `canceled` or `duplicate`. An issue marked as a duplicate stays itself; it doesn't turn into its original.

## Errors

Every error from Hub is JSON with a `message`, and a 422 has `errors` too, keyed by argument (or by a word such as `reporter`, `upload`, `query` or `body`):

```json
{"message": "The title field is required.", "errors": {"title": ["The title field is required."]}}
```

Go by the status. The messages are for people and logs, and their wording may change.

| Status | Meaning |
|---|---|
| 400 | The address itself isn't valid. |
| 401 | No token, or one that's wrong, revoked, out of date or not a program's. |
| 404, 405 | No such route or method. |
| 413 | The body is too big. A web server in front of Hub may have a lower limit of its own, and its 413 may not be JSON. |
| 422 | Something is wrong with what was sent, including an unknown project, label or upload. Nothing was changed. |
| 429 | Too many requests: 300 a minute for each program. Wait as long as `Retry-After` says. |
| 500 | Hub's fault. |

## Retrying

- **Retry** a 429, a 5xx, or no answer at all, after a pause.
- **Don't retry** a 401 or a 422 unchanged: it will fail the same way. There are two exceptions:
  - Finishing an upload before its file has arrived: send the file, then finish again.
  - A `reporter` 422 whose message asks you to send the same call again. A person's address changed in Hub at that very moment, which is very rare.
- Creating an issue is safe to retry only with a `key`. Without one, look for it first with `title` and `created_since`, remembering that two issues can share a title.
- Starting and finishing an upload are always safe to repeat.
