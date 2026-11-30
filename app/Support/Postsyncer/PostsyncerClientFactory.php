<?php

namespace App\Support\Postsyncer;

use App\Contracts\PostsyncerClientContract;
use App\Support\Observability\PublishEventRecorder;

/**
 * Stateless container binding for PostsyncerClientContract (D-10, Pitfall 3).
 *
 * It extends the client so the contract's whole publish call surface is
 * satisfied without holding workspace state; the blank config exists only so
 * the container can build it on a queue worker (no CurrentWorkspace lookup).
 * Callers derive a real, configured client through forConfig() — this factory
 * instance is never used to make provider calls itself.
 */
final class PostsyncerClientFactory extends PostsyncerClient implements PostsyncerClientContract
{
    public function __construct()
    {
        parent::__construct(PostsyncerConfig::fromArray([]));
    }

    /**
     * Build a config-bearing client from exactly the caller's arguments.
     */
    public function forConfig(
        PostsyncerConfig $config,
        int $rateLimitWaitSeconds,
        ?PublishEventRecorder $recorder = null,
        ?int $workspaceId = null,
    ): PostsyncerClientContract {
        return new PostsyncerClient(
            $config,
            rateLimitWaitSeconds: $rateLimitWaitSeconds,
            recorder: $recorder,
            workspaceId: $workspaceId,
        );
    }
}
