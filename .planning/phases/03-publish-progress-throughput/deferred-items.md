# Deferred items — Phase 3: Publish Progress & Throughput

Out-of-scope discoveries from plan 03-01 execution. These are pre-existing and were NOT
fixed by this plan (scope boundary: only auto-fix issues directly caused by the current
task's changes).

| Category | Item | Status | Discovered | Reason deferred |
|----------|------|--------|------------|-----------------|
| Environment (pre-existing) | `CleanupOrphanMediaActionTest::test_it_refuses_a_symlinked_scratchpad_root` and `CleanupOrphanMediaCommandTest::test_it_skips_symlinked_files_and_never_traverses_outside_the_disk_root` fail with `symlink(): Permission denied` | Open | Accidental full-suite run during 03-01 | Windows OS limitation; unrelated to publish groups; the task-local and golden suites are green |
| Environment (pre-existing) | `PostsyncerClientTest::test_download_cap_progress_callback_really_aborts_a_curl_transfer` fails with `proc_open(/dev/null): No such file or directory` | Open | Accidental full-suite run during 03-01 | POSIX path dependency on Windows; unrelated to publish groups |
