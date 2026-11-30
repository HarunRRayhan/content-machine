<?php

namespace App\Contracts;

use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerConfig;

/**
 * The narrow PostSyncer surface the publish Actions call today (D-09/D-12).
 *
 * Deliberately not a driver-agnostic publish contract: PostSyncer and SocialReins
 * have different request shapes. forConfig() is the seam that lets a caller
 * derive a config-bearing client from an injected instance instead of calling
 * `new PostsyncerClient(...)` at each publish site — no request-scoped state is
 * needed to build one, so queue workers can resolve it safely.
 */
interface PostsyncerClientContract
{
    /**
     * A client bound to exactly $config, carrying the caller's rate-limit budget
     * and optional publish-event correlation context.
     */
    public function forConfig(
        PostsyncerConfig $config,
        int $rateLimitWaitSeconds,
        ?PublishEventRecorder $recorder = null,
        ?int $workspaceId = null,
    ): PostsyncerClientContract;

    /**
     * Import media by URL for one PostSyncer workspace.
     *
     * @param  list<string>  $urls
     * @param  string|null  $idempotencyKey  Stable per-operation/group key for providers that support replay deduplication.
     * @return list<int|string>
     */
    public function uploadFromUrls(int|string $workspaceId, array $urls, ?string $idempotencyKey = null): array;

    /**
     * Import media through the multipart file endpoint (URL import stores no videos).
     *
     * @param  list<string>  $urls
     * @param  string|null  $idempotencyKey  Stable per-operation/group key; each file gets its own suffix.
     * @return list<int|string> Media ids in the same order as $urls.
     */
    public function uploadFilesFromUrls(int|string $workspaceId, array $urls, ?string $idempotencyKey = null): array;

    /**
     * Create one PostSyncer post.
     *
     * @param  array<string, mixed>  $body
     * @param  string|null  $idempotencyKey  Stable per-operation/group key for providers that support replay deduplication.
     * @return array<string, mixed>
     */
    public function createPost(array $body, ?string $idempotencyKey = null): array;

    /**
     * A post's plain status resource, used by the scheduled-post status sync.
     *
     * @return array<string, mixed>
     */
    public function getPost(int|string $id): array;

    /**
     * A post with its per-platform account ids, needed to verify a create or
     * reconcile an uncertain one (PostSyncer's post resource omits them).
     *
     * @return array<string, mixed>
     */
    public function getPostWithAccountDetails(int|string $id): array;

    /**
     * Remaining requests in the provider's current window, when it reports one.
     * The status sync uses this to back off without consuming the publish budget.
     */
    public function rateLimitRemaining(): ?int;

    /**
     * The mapped accounts of one PostSyncer workspace.
     *
     * @return list<array<string, mixed>>
     */
    public function listAccounts(int|string $workspaceId): array;
}
