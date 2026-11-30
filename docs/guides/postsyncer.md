# PostSyncer

Content Machine configures PostSyncer per workspace and schedules or publishes
**posts and videos** from the dashboard. Video publishing uses the same safe
retry and reconciliation fences as post publishing. PostSyncer still delivers to Facebook,
Instagram, TikTok, YouTube, and the other connected accounts; CM only
orchestrates.

After cutover, Script Studio schedules through Content Machine. CM owns the
PostSyncer key and the publish job. Local `/api/posts/publish` should call
`POST /api/v1/posts/{human_id}/publish` (or the MCP `publish_post` tool), not
PostSyncer directly. Set `CONTENT_MACHINE_PUBLISH=1` on the Script Studio server
once that proxy is live (see personal-content `docs/postsyncer-setup.md`).

## Queue and worker (Railway)

Publishing is already a queued job. Do not add Redis unless the database
queue starts to hurt.

| Piece | Where | Role |
|---|---|---|
| `jobs` table | `cm-db` (Postgres) | Laravel `database` queue. `QUEUE_CONNECTION` is unset on Railway, so this is the default. |
| `PublishPostJob` | `cm-web` `postsyncer` connection, `postsyncer` queue | Same volume constraint as Telegram capture: attachment covers live under `storage/app/uploads`, mounted only on `cm-web`. The job resolves signed media URLs and must see those files. The queue name is separate because the database driver does not tag rows with a connection name. |
| `PublishVideoJob` | `cm-web` `postsyncer` connection, `postsyncer` queue | Drive URLs only today; no scratchpad attachment dependency. Unique and fenced per video operation. |
| `cm-worker` | Railway worker service | `queue:work --queue=default` plus `schedule:work` via supervisord. |
| `cm-web` scratchpad worker | same web container (`/init`; `SCRATCHPAD_QUEUE_WORKER=0` disables it) | s6-supervised default-connection `queue:work --queue=scratchpad` for Telegram photo/voice and voice transcription. |
| `cm-web` PostSyncer worker | same web container (`/init`; follows `SCRATCHPAD_QUEUE_WORKER`) | s6-supervised `queue:work postsyncer --queue=postsyncer --timeout=900` for **post and video publishes**. |
| `postsyncer:sync-scheduled` | every five minutes | Pulls PostSyncer status back onto scheduled records. |
| `accounts:check-health` | every 30 minutes | Read-only. Reads PostSyncer `GET /accounts` (`needs_reconnect`, `has_expired`, `sign_in_ends_at` within 7 days) and SocialReins `GET /v1/connections` (`status` expiring or reconnect). One alert per account per incident: a dashboard notice on every page and a Telegram message through the outbox to each linked member. Closes itself when the account is healthy again; an unreadable provider leaves open alerts as they are. |

`PublishPostJob` has a 900-second timeout and the dedicated `postsyncer` database
queue connection has a 960-second visibility window. `PublishVideoJob` also has a
900-second timeout on the same connection: it downloads each video and cover
from Drive and uploads them one by one to PostSyncer's file endpoint
(`upload.postsyncer.com/api/v1/media/upload/file`, 500 MB cap), because the
URL import stores no videos. Keep
`POSTSYNCER_QUEUE_RETRY_AFTER` above the longest worker timeout. Both publish
jobs are unique for the record and use a shared overlap lock whose expiry is
longer than the video timeout. Each queued job also carries the run token it
owns, so an old retry cannot write over a newer operation.

The actions checkpoint progress in private `posts.publish_progress` and
`videos.publish_progress` columns, not in public `postsyncer.groups`. Progress
records the normalized options, plan hash, stable per-group key, completed
PostSyncer ids, and the current group's upload or create reconciliation key
before calling PostSyncer.
After a later group fails, a retry with the original options skips completed
groups and finalizes public `postsyncer.groups` only after the entire plan is
complete.
While a job is queued or running, post and video edits take a row lock and are
rejected. A video with an uncertain create also stays locked until it is
reconciled. This keeps the saved plan and the external payload aligned.

Link-upload responses are checked before a create: `count_stored` must match
the returned media rows, every row must have a valid id, and at least one item
must be stored for each requested URL. A partial response never becomes a
text-only publish.

PostSyncer's documented media-upload and create APIs do not provide
idempotency-key support. If the process loses a media-upload or `POST /posts`
response, the current group is marked `uncertain` and must be reconciled before
retrying; it is never replayed automatically. Older partial video records
without progress metadata are rejected rather than guessed.

A `429` from PostSyncer's own API throttle is the exception. The throttle (60
requests a minute per key) answers before the request reaches any handler, so
nothing was stored. It is recognised by its message `Too Many Attempts`, or by
`X-RateLimit-Remaining: 0` on a call that is not a create. A publish job waits
it out (`Retry-After` or `X-RateLimit-Reset` plus 2 seconds, at most 60 seconds
a wait and 120 seconds a job, shared by every call) and sends the same request
again. If the limit outlasts that, the publish ends as a plain failure that can
be published again without reconciling.

Any other `429` (for example a social platform's limit relayed by a handler
that already stored the post) is never sent again and keeps an unknown outcome.
`POST /posts` is stricter: PostSyncer ignores idempotency keys on create and
there is no id to look up before a resend, so only the throttle message counts
and a create is sent again once at most. A `429` on the lookup that verifies a
finished create stays uncertain: the post exists.

`POST /api/v1/posts/{human_id}/publish` and the dashboard Schedule/Publish
buttons use the same enqueue path. The private progress checkpoint is an
internal database field and is not returned by the API; callers use
`publish_state`, `publish_error`, and the public `postsyncer.groups` result.
Redis is optional later; it is not a cutover blocker.

### Reconcile an uncertain media upload

PostSyncer does not provide an idempotency key for media registration. If the
upload response was lost, inspect the media records in the matching PostSyncer
workspace and supply their ids in the same order as the saved upload URLs:

```bash
php artisan postsyncer:reconcile-post-media WORKSPACE_ID P-68 MEDIA_ID[,MEDIA_ID...]
php artisan postsyncer:reconcile-video-media WORKSPACE_ID BV-68 MEDIA_ID[,MEDIA_ID...]
```

The command requires exactly one valid id per uploaded URL and changes the
checkpoint to a retryable create. It never uploads the URLs again.

If inspection confirms that PostSyncer stored no media for the upload, clear
the checkpoint through the API instead of supplying ids:

```bash
curl -X POST https://cm.harun.dev/api/v1/posts/P-68/reconcile-media-absent \
  -H "Authorization: Bearer $CONTENT_MACHINE_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"confirmed_absent":true}'
```

This only accepts an uncertain upload with an empty media-id list and an
unchanged publish plan. It clears the checkpoint so the next retry uploads the
URLs through Content Machine. If any media id exists, use the normal media
reconciliation command instead.

### Reconcile an uncertain create

PostSyncer does not accept an idempotency key on create. If a worker loses the
response after `POST /posts`, first find the created post in the matching
PostSyncer workspace. Then verify its content, media, platforms, and schedule
against the failed operation and run this on the Content Machine deployment:

```bash
php artisan postsyncer:reconcile-post WORKSPACE_ID P-68 POSTSYNCER_POST_ID
php artisan postsyncer:reconcile-video WORKSPACE_ID BV-68 POSTSYNCER_POST_ID
```

The commands call `GET /posts/{id}` and only record the id when the workspace
and group payload match. Retry the post or video from the dashboard or API
afterwards; the reconciled group is checkpointed and will not be created again.
If the matching remote record is `FAILED`, reconciliation refuses it by
default. Use `--confirm-failed` only after verifying that PostSyncer actually
accepted the content; Content Machine preserves the group's raw `FAILED` status,
stores the operator confirmation marker, and counts it as effectively delivered
without losing the failure signal on later status syncs.

If a read-only search confirms that no matching PostSyncer post exists, recover
an uncertain post create through Content Machine instead of replaying it blindly:

```bash
curl -X POST https://cm.harun.dev/api/v1/posts/P-68/reconcile-create-absent \
  -H "Authorization: Bearer $CONTENT_MACHINE_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"confirmed_absent":true}'
```

This only accepts an uncertain create with a saved payload and an unchanged
publish plan. It changes the current group to retryable while preserving its
checkpointed media ids, so the next retry creates the post without uploading
the same media again. Verify the matching workspace and payload are absent
before calling it.

### Recover a drifted plan

If local content changes after every external group has been checkpointed, a
normal retry refuses to finalize the operation because the saved payload and
the current plan differ. After verifying that the saved payload snapshots match
the remote posts, explicitly recover the operation:

```bash
php artisan postsyncer:recover-post-plan-drift WORKSPACE_ID P-68
php artisan postsyncer:recover-video-plan-drift WORKSPACE_ID BV-68
```

This only applies when every planned group has a saved post id and payload
snapshot. It rechecks each remote post before marking the operation successful;
it never creates a new PostSyncer post. Use `--confirm-failed` only when a saved
group is already an operator-confirmed remote `FAILED` record.

`PublishPostJob`'s row lease and overlap lock make duplicate dispatches harmless.
The scheduled recovery sweep can re-enqueue a job if queue insertion fails.

## Settings → PostSyncer

Workspace owners configure PostSyncer from the Settings submenu. The
PostSyncer page has two tabs: **General** (`/settings/postsyncer`) for
the API key, then **Workspaces** (`/settings/postsyncer/workspaces`)
for language workspaces and accounts. Pick a default language workspace
(English by default) and add extra language workspaces only if you need
them. The old `/dashboard/settings/postsyncer` URL redirects to General.

| Field | Purpose |
|---|---|
| **API key** | Write-only after save. Rotated by pasting a new key. Encrypted at rest. |
| **API base** | Default `https://postsyncer.com/api/v1` |
| **Upload base** | Default `https://upload.postsyncer.com/api/v1` (reserved for optional file upload fallback; v1 uses link upload on the API base) |
| **Publish enabled** | Cutover flag. When off, Schedule/Publish buttons stay hidden even if the API key is set. Turn on only after settings validate and you are ready to move off Script Studio. |
| **Default language** | The workspace used for publishing. English if unset. |
| **Extra language workspaces** | Optional. Add Bangla or English only if you post in that language. |
| **Workspace** | Picker shows `Name (id)`. The account list stays hidden until you pick one. |
| **Accounts** | Pulled from that workspace only. Handle and platform, plus which post types Script Studio allows. No manual id or handle entry. |
| **Active** | Turn on the handles you want to use. Missing platforms stay off. |
| **Post-type rules** | Copied from Script Studio and saved with the page. Shown as a short type list on each pulled handle, not as a blank matrix. |
| **Refresh** | Reloads accounts for the workspace currently selected in the dropdown. |
| **Connection** | The Workspaces page says whether PostSyncer returned workspaces for the saved API key. |

Schedule and Publish stay disabled until the API key is set, the default
language workspace id is filled, and **Publish enabled** is on.
Every language present in the captions also needs a configured PostSyncer
workspace; the planner fails rather than publishing only part of a bilingual
post.

## PostSyncer API hosts (confirmed)

All authenticated calls use `Authorization: Bearer <api_key>`.

| Operation | Host + path |
|---|---|
| List workspaces | `GET https://postsyncer.com/api/v1/workspaces` (id + name for the picker) |
| List accounts | `GET https://postsyncer.com/api/v1/accounts` (filter client-side by `workspace_id`) |
| Link-upload media | `POST https://postsyncer.com/api/v1/media/upload/url` with `{ "workspace_id", "urls": ["…"] }` |
| Create / schedule post | `POST https://postsyncer.com/api/v1/posts` |
| Read a post for reconciliation | `GET https://postsyncer.com/api/v1/posts/{id}` |
| File upload (legacy / fallback) | `POST https://upload.postsyncer.com/api/v1/media/upload/file` on the **upload** subdomain, not the main API host |

CM registers Google Drive or attachment URLs through the link-upload endpoint,
then passes returned media ids into `POST /posts`.

### First comments (Facebook / Instagram / LinkedIn / YouTube)

When a caption group has a non-empty `first_comment`, `PublishPostAction` appends a
second `content` item:

```json
{ "text": "…", "is_first_comment": true, "first_comment_delay": 1 }
```

The planner keeps those platforms in their own PostSyncer group so Threads /
Twitter / Bluesky never receive the extra content item (PostSyncer may treat it
as a thread). Named cover images that fail to resolve refuse the publish instead
of falling through as text-only.

## Seed from personal-content

One-time import from the old Script Studio JSON:

```bash
php artisan postsyncer:seed {workspace_id} \
  --workspaces=/path/to/personal-content/web/workspaces.json \
  --post-types=/path/to/personal-content/web/post_types.json \
  --api-key="$POSTSYNCER_API_KEY"
```

This writes encrypted `api_key`, Bangla/English platform maps, post-type rules,
and sets `publish_enabled` to **true**. Review Settings → PostSyncer before
scheduling live content.

## Schedule / Publish on show pages

Open a **post** or **video** from Posts or Videos. When settings are ready and
**Publish enabled** is on, the detail page shows **Schedule** and **Publish
now**.

The dialog lets you pick:

- **When:** datetime in the workspace timezone (default Asia/Dhaka), or Now
- **Platforms:** intersection of the record's platforms, configured accounts,
  and post-type rules
- **Ask platforms:** English Twitter/Threads/Bluesky photo posts need an
  explicit confirm checkbox (same gate as Script Studio)

Bilingual posts auto-split into separate PostSyncer calls per language,
Twitter-thread isolation, and media-set grouping (ported from personal-content
`publish_post()`). All group ids land in the record's `postsyncer.groups` JSON.

While a job runs, `publish_state` shows `queued` or `running` and buttons
disable. On success the pipeline status moves to **Scheduled** (future time) or
**Posted** / **Published** (publish now). On failure, status stays unchanged,
`publish_state` is `failed`, and **Retry** resumes unfinished groups rather than
recreating the full plan when no external create has an unknown outcome. A
response-loss/timeout state is `uncertain` in `publish_progress` and requires
manual reconciliation first. The retry path preserves the original `when` and
platform subset, so omitting `when` on a retry cannot turn a scheduled publish
into publish-now or expand a partial retry to other platforms.

## Drive URL fields

### Videos

On the video show page, before scheduling:

- **Video Drive URL** (`video_drive_url`): required. A live Google Drive file
  share link. CM checks that Anyone with the link can fetch it, then sends
  PostSyncer the download form (`drive.usercontent.google.com/download?id=…`).
  A folder link or a private file is rejected.
- **Cover Drive URL** (`cover_drive_url`): optional. Same public-file rule.
  Used as `content[0].cover_image` for YouTube / Instagram / Facebook.

Paste in the video overview, or push from local via
`PATCH /api/v1/videos/{human_id}` / MCP `update_video`.
`POST /api/v1/media-urls/check` and MCP `check_drive_url` probe a link
without saving it.

### Posts

- Prefer **attachments** uploaded in CM (public/signed URLs sent to link-upload).
- Otherwise **Image Drive URLs** (`image_drive_urls`, one per line) for carousel
  or photo posts without attachments.

Text-only posts schedule when the post-type matrix allows it for the selected
platforms.

## Connect Google Drive

Content Machine can browse the Drive folder used for video exports. Open
**Settings → Google Drive**, connect the workspace's Google account, and choose
the folder. Video and cover fields then get a **Pick from Drive** button.

The connection uses the Drive API to list files and add an `Anyone with the
link` reader permission to a file when you pick it for publishing. That last
step is required because PostSyncer downloads media without a Google login. It
does not move or upload files.

The deployment needs a Google OAuth web client with these variables:

```dotenv
GOOGLE_DRIVE_CLIENT_ID=
GOOGLE_DRIVE_CLIENT_SECRET=
GOOGLE_DRIVE_REDIRECT_URI=https://cm.example/settings/google-drive/callback
```

Register the exact redirect URI in Google Cloud Console. The OAuth consent
screen must allow the Drive scope for the account you connect.

## Status tabs

List pages mirror Script Studio's pipeline tabs with live counts.

**Posts:** Ideation · Draft · Ready · Scheduled · Posted · Blocked · Archived
(default **Draft**). Ideation lists open post ideas (`kind = post`).

**Videos:** Ideation · Draft · Pending · Ready · Recorded · Scheduled ·
Published · Archived · Dropped (default **Pending**). Ideation lists open video
ideas. The Posted stage is labeled **Published** in the UI.

Search and language filters apply on every tab except Ideation.

## Cutover checklist

1. Run `postsyncer:seed` (or fill Settings manually) and confirm **Refresh
   accounts** looks correct.
2. Set **Publish enabled** on in CM Settings → PostSyncer.
3. Schedule one draft **post** through `POST /api/v1/posts/{human_id}/publish`
   with a future `when` (never omit `when` on a probe). Confirm PostSyncer ids
   and `SCHEDULED`, then delete the PostSyncer post so it never goes live.
4. Script Studio no longer talks to PostSyncer. Local video/post work uploads
   to CM (`content_machine.py`). Schedule only through CM, dashboard or
   `POST /api/v1/posts|videos/{human_id}/publish`.

The Laravel scheduler already runs on Railway `cm-worker` (`php artisan
schedule:work`). `postsyncer:sync-scheduled` every five minutes live-checks
PostSyncer and marks a scheduled post or video `posted` once every group is
`PUBLISHED`. Do not add a separate cron service.

The sync shares PostSyncer's 60 requests a minute with publishing, so a run
makes at most 20 requests (`SyncScheduledPostsAction::MAX_REQUESTS_PER_RUN`),
least recently checked group first. A group due in the last day is checked every
run, `FAILED` included, so a post PostSyncer delivers late is picked up within
minutes; a `PUBLISHED` group never again; a group still in the future or more
than a day overdue once a day. Only an answered lookup counts as a check. A
`429`, or fewer than 30 requests left in the window, ends the run; the next one
continues.

Markdown `**PostSyncer:**` lines in personal-content post files remain an
archive after cutover; CM records are the source of truth.
