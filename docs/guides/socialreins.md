# SocialReins publish driver

A workspace publishes through PostSyncer (the default) or through SocialReins. The
driver is chosen per workspace in **Settings > SocialReins**; the PostSyncer settings,
jobs and tests are not touched by it. Changing the driver or its routed languages is
blocked while a publish is queued or running.

## Language routing

**Languages through SocialReins** limits the driver to some languages, for a staged run
(tick only Bangla to leave everything with English on PostSyncer). Nothing ticked means
every language, as before.

- A post or video goes through SocialReins only if the driver is SocialReins and every
  language it carries is ticked. Otherwise it goes through PostSyncer whole. Languages never
  split one subject across the two (platforms can, see the split below).
- A post carries every language it has captions for, as `PostPublishPlanner` reads them. A
  video carries its one `language`. Publish options (`platforms`) do not change the answer,
  so publishing a mixed post to one platform still goes through PostSyncer.
- A language that is only the planners' fallback (an empty or `both` language with untagged
  captions) is not known, so that subject goes through PostSyncer.
- A Telegram publish request follows the same rules as any other publish, with or without ticked languages. The SocialReins run keeps the request id in its stored options and closes the request when it settles: published once the post is handed over (scheduled counts, as on PostSyncer, so `/cancel` no longer applies), failed when the run fails. A retry reopens a failed request. A late webhook or reconcile never closes a request that an edit moved back to awaiting approval. A dashboard retry names no request: it adopts the post's one failed request when the bot is still connected, and otherwise publishes without it. Once the PostSyncer half of a split is live, a bot disconnect does not stop the SocialReins half.
- A subject already on a driver stays there for retry, take down, reconcile and status,
  whatever the settings say later. SocialReins: `publish_progress.driver`, or
  `socialreins_groups` with a pending or live group. PostSyncer: `postsyncer.groups` with a
  post id, or a `publish_progress` without a driver. A subject fully taken down from
  SocialReins follows the settings again.
- With languages ticked, one ticked language with a set and token makes SocialReins ready,
  so the default language may have no set. A subject in a ticked language with no set fails
  with a clear error.

| Field | Purpose |
|---|---|
| **Publish driver** | `postsyncer` (default) or `socialreins`. Stored as `settings.publish_driver`. |
| **API base URL** | Default `https://brain.socialreins.com/v1`. Public HTTPS only (no userinfo, query or fragment, no private or loopback address). Every call re-checks DNS and pins the checked addresses, and redirects are never followed, so the tokens go only to that host. Changing it clears the saved tokens and webhook secret. |
| **Languages through SocialReins** | Stored as `settings.socialreins.routed_languages`. See [Language routing](#language-routing). |
| **Set id + token, per language** | One SocialReins set per language (English, Bangla) and its set-limited API token (`sr_set_live_...`). Encrypted, write-only. |
| **TikTok visibility** | One of `SELF_ONLY`, `FOLLOWER_OF_CREATOR`, `MUTUAL_FOLLOW_FRIENDS`, `PUBLIC_TO_EVERYONE`. Required for TikTok: with none chosen a TikTok publish is refused, never defaulted to public. |
| **Webhook secret** | The `whsec_...` secret of the SocialReins team webhook. |

Set the SocialReins team webhook URL to `https://<cm host>/socialreins/webhook/<workspace id>`
(Settings > SocialReins shows it). Without a webhook, `socialreins:reconcile` (every five
minutes) reads `GET /posts?group_id=` and reaches the same states.

The post-type matrix (which platforms are on, off or ask per post type) is still read from the
workspace's PostSyncer post-type settings, or the Script Studio defaults when there are none.

## PostSyncer off

**PostSyncer** on the same page (`settings.postsyncer_enabled`, on by default) switches PostSyncer
off for the workspace. Changing it is blocked while a publish is queued or running.

- Every new post and video goes through SocialReins, whatever the driver and routed languages
  say. A (language, platform) pair the language's set does not cover (TikTok, Bangla X) is left
  out and published nowhere. The item keeps the pairs as `publish_progress.left_out`
  (`language:platform`) and its page says "Left out, not posted anywhere".
- An item where every pair is left out is refused with "Nothing to publish: SocialReins does not
  cover ..., and PostSyncer is off."
- An item still on PostSyncer is refused, pointing at the move command below.
- `postsyncer:sync-scheduled` and `postsyncer:dispatch-pending-publishes` skip the workspace, the post
  preview shows stored handles only, and the PostSyncer settings page does not load accounts.
  Run `postsyncer:sync-scheduled` once by hand before switching off, so items PostSyncer
  already published are marked posted.
- Telegram publishes through the same path, so it follows these rules and never calls PostSyncer
  itself.

### Moving scheduled items off PostSyncer

Run it BEFORE cancelling the PostSyncer subscription (it deletes with the PostSyncer key), and run
`postsyncer:sync-scheduled` first.

`php artisan socialreins:move-off-postsyncer` lists every scheduled post and video with a PostSyncer
part (id, time, PostSyncer pairs, what goes to SocialReins, what is left out). Nothing changes
without `--apply`, and `--apply` only acts on workspaces with PostSyncer off. A move not started
yet is skipped when due within 15 minutes (`--min-minutes`), already published on PostSyncer, with
a publish in flight, or with PostSyncer posts at different times.

Per item, with `--apply`:

1. The plan is stored as `publish_progress.move_off_postsyncer` (stage `moving`) under the row
   lock, only if no other run stored one. The item page now says it is being moved, and every
   later run resumes it whatever its time.
2. Each PostSyncer post is read and deleted only while still scheduled or a draft. A 404 counts
   as gone only once the same run has seen the key work (a read, or `GET /workspaces`). If nothing
   was deleted and something failed, the plan is removed and nothing changed.
3. The covered pairs of every deleted post go to SocialReins at the same time. A platform still on
   PostSyncer in any language waits, so nothing goes out twice; the item names what is not moved
   yet, and the next run continues. Stage `done` once nothing is left on PostSyncer.

A failed hand-over is sent again by the next `--apply` run (the SocialReins publish is
idempotent). A run that finds another run's hand-over in place does nothing. A PostSyncer run
that never got a post id moves its covered platforms with nothing to delete, unless its create
may have gone out (an uncertain create or a completed group): that item is listed to check by hand.

With PostSyncer off, a language with no saved platform list covers nothing. Reschedule and the
video reset refuse an item that still has a PostSyncer post, and a SocialReins publish of such an
item is refused too; reschedule of an item with no PostSyncer post left only moves its SocialReins
posts.

## How a publish maps

`PostPublishPlanner` and `VideoPublishPlanner` are unchanged. Their `PublishGroup`s of one
language become **one** `POST /v1/post-groups`: the language's set, the union of the
groups' platforms, and one override per platform with its caption, media, thread parts,
first comment, cover and TikTok settings. CM `twitter` is brain `x`.

- LinkedIn gets the carousel PDF the planner picked; the others get images.
- A thread is the caption plus parts; each part takes its slice of the images as before.
- A video is the first media item, the cover goes only to Instagram, Facebook and YouTube.
- Drive links are passed as the planner resolves them. That is the same
  `drive.usercontent.google.com/download?...&confirm=t` URL brain builds from a share link.
- Publish now sends `scheduled_at` = now (brain treats a past time as now and its tick
  publishes within a minute). There is no atomic "publish now" for a group.

## Series lists and playlists

A video that belongs to a series (assigned, with a part number, and declared in its script, as
the series page shows it) is put in a SocialReins list for that series when it is published
through this driver. SocialReins turns a list into a playlist on each YouTube channel its posts
publish to: the playlist is made once, when the first video of the list publishes there, and
every later video of the list is added to it. The other networks have no playlists; the list
only orders the posts there. Nothing has to be switched on.

- **One list per series and set.** The list is made with the language's set-limited token, so
  it belongs to that language's set and holds only that set's posts. A series published in
  English and in Bangla has two lists (and two playlists, one per channel). Two languages that
  share a set share the list. The ids are kept on the series
  (`video_series.socialreins_lists`, keyed by set id).
- **Made once, reused after.** The list name is the series title (cut to 60 characters,
  without `<` and `>`), with SocialReins' defaults: no description, **public**. `POST /lists`
  carries `cm:ws<workspace>:series:<series id>:list:<set id>:<generation>`, so two publishes
  at the same time, or a create whose answer was lost, end with the same list. Renaming the
  series later does not rename the list; rename it in SocialReins.
- **Checked before each use.** `GET /lists/{id}` is read before a video is sent. SocialReins'
  own `404 not_found` means the list was deleted: a new one is made under the next generation
  and replaces the stored id. Any other answer (a timeout, a 5xx) keeps the stored list.
- **Position.** `position` is not the part number: SocialReins counts positions over the posts
  already in the list, and parts published before this feature are not in it. CM reads the
  list and sends the position of the first post that belongs to a later part of the series;
  with none (the usual case, parts published in order) it sends no position and the video is
  appended. So part 7 lands after part 6 even when parts 1 to 5 are missing, and a part
  handed over late still lands before the later parts already there.
- **Only new videos.** A video is added when its post group is created. Videos published
  earlier are never added by CM; add them in SocialReins if wanted.
- **The list never stops a video.** If the list cannot be read or made, the video is sent
  without `list_id`, the reason is kept on the series and logged, and the next video of the
  series tries again. If SocialReins refuses a post group over its list (`404 not_found`,
  `422 invalid_set`, `invalid_position` or `invalid_post`), the same request is sent once more
  without the list under the next sequence.

The series page (`/series/<slug>`) says per language whether the series is linked to a list,
with the last problem if there was one. PostSyncer publishes are not changed.

## Idempotency

Every write carries an `Idempotency-Key`: `cm:ws<workspace>:<post|video>:<id>:<language>:<sequence>`.
The JSON body is frozen in `socialreins_groups.request` before the first call.

- No answer (timeout, 5xx, 429): the row stays `pending`. The next run asks `GET /idempotency/{key}`
  what the key made: a stored 201 becomes the group (nothing is sent again), a stored 4xx closes
  the row, "still processing" waits. Only when brain has nothing under the key (404) is the frozen
  body resent, byte for byte under the same key, even days later.
- Refused (4xx): brain stored the refusal and nothing was created. The row is `rejected` and
  the next attempt is sequence + 1, a new key. `422 tiktok_settings_required` is reported as a
  workspace settings problem (choose a TikTok visibility).
- 422 `idempotency_key_reused` is resolved with the same lookup; the key is never changed
  automatically.
- Failed targets: a retry never creates a new group. It calls `POST /post-groups/{id}/retry` on the
  same group (key `cm:ws<ws>:retry:<group id>:<attempt>`, a new attempt number after every answer).
  Brain re-queues only failed targets that are not ambiguous and continues half-sent threads after
  the parts already out. Targets it lists as `outcome_unknown` (409, or `skipped_targets`) are
  shown as "Check the platform" and are not retried again: look at the account first.

Take down (`POST /api/v1/posts|videos/{human_id}/take-down`) calls `DELETE /posts/{id}` per
SocialReins post with its own key, and moves to the next key after a refusal so a retry
really tries again. It never reports success while something may be live: a request that got
no answer that `GET /idempotency/{key}` cannot resolve ("status unknown"; once it resolves the
group is taken down like any other), a post still publishing and a partly
published failed post (brain cannot delete a failed post) are reported; a post that failed with
nothing live is skipped. Brain cannot delete on TikTok; that platform is reported as a problem.

A split post or video (PostSyncer half plus SocialReins half: a new subject whose platforms the
set covers only in part, see the per-language platform list) is handled whole. PostSyncer
publishes its platforms first, then the rest go to SocialReins. A Telegram publish splits too: its
request stays approved through the PostSyncer half and closes when the SocialReins half settles.
A platform goes to SocialReins only if every language the subject uses covers it.

- Take down also deletes each still-scheduled PostSyncer group (`DELETE /posts/{id}` on
  PostSyncer, recorded at once as `DELETED`). A PostSyncer group that is already published is
  reported, because PostSyncer does not say its delete removes a live post: remove it on the
  platform and in PostSyncer, then take down again. The post resets only when both halves are
  down, and its PostSyncer groups move to `postsyncer.cleared_groups`.
- Reschedule (`POST /api/v1/posts|videos/{human_id}/reschedule`) first reads every SocialReins post and
  refuses, changing nothing, unless each is still `scheduled`. Then the PostSyncer groups move
  (the normal PostSyncer reschedule), then each SocialReins post with `PUT /posts/{id}` and the
  new `scheduled_at`, recorded on its stored result. An error names the half that failed;
  retrying with the same time finishes, since a post already at that time is skipped.
- Reschedule needs the PostSyncer half's verified payloads, which the split keeps from this
  change on (`publish_progress.split.completed_groups`). A split post published earlier cannot
  be rescheduled from CM.

## Status

`post.target.published|failed|deleted` webhooks (HMAC-SHA256 over `<t>.<raw body>`,
`SocialReins-Signature: t=..,v1=..`, five minute window) update the per-post results; the
post or video becomes `posted` when every platform published, stays `scheduled` while any is
in flight and is `failed` (naming the platforms) once nothing is in flight and one failed.
An event names one target only, so after each one CM reads `GET /post-groups/{id}` (all accounts,
the post's own status, `expected_targets`); a group counts as settled only when that many targets
have reported, and reconcile keeps checking groups until it does. Results are merged under a row lock
and never move a target backwards, so an older snapshot cannot overwrite a newer webhook.
An event for a group CM does not know answers 404 so brain retries it.
The API returns these results as `socialreins` on a post or video ([api.md](api.md)).

Not supported through this driver: PostSyncer-style reconcile commands (not needed, the key
replay covers them). Videos have no Telegram publish requests on either driver.
