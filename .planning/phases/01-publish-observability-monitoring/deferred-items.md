## Deferred Items

- Local Windows environment: 3 pre-existing test failures unrelated to Phase 01 work
  status: open
  **What:** `CleanupOrphanMediaActionTest::test_it_refuses_a_symlinked_scratchpad_root` and
  `CleanupOrphanMediaCommandTest` (symlink(): Permission denied — Windows requires
  Developer Mode for symlinks) and `PostsyncerClientTest::test_download_cap_progress_callback_really_aborts_a_curl_transfer`
  (proc_open(/dev/null) — no /dev/null for proc_open on Windows). All three fail for
  platform reasons on this machine regardless of Phase 01 changes; CI (Linux) covers them.
- Native postgresql-x64-18 service on 127.0.0.1:5432 is unreachable with project .env
  credentials (auth fails for user "root") — tests therefore run against a disposable
  postgres:17 container (gsd-testing-pg, port 5544, CI-equivalent credentials).
  status: open
- Windows full-suite runs at the default memory limit die mid-suite with "Premature end of
  PHP process" inside stream/proc-heavy tests (PostsyncerClientTest upload/download,
  HttpTelegramClientTest download, PostsApiTest motion upload). 01-02 verified the crash
  reproduces at HEAD without plan 01-02 changes (control run) and completes green with
  `php -d memory_limit=4G ./vendor/bin/pest` (1603/1606 — only the 3 platform failures
  above). Run long suites on this machine with a raised memory limit.
  status: open
- Sentry end-to-end delivery — SENTRY_LARAVEL_DSN deferred at the plan 01-04 Task 3
  checkpoint (2026-11-23), provisioned locally 2026-11-30. Verified in the real Sentry
  project: sentry:test event + publish-context probe with workspace_id/publish_stage
  tags and publish context (content/job/operation/run ids). Local PHP CLI needed
  curl.cainfo + openssl.cafile pointing at Git's ca-bundle.crt (Windows TLS trust).
  Railway production env provisioning remains a follow-up (01-USER-SETUP.md).
  status: resolved locally; Railway prod env open
