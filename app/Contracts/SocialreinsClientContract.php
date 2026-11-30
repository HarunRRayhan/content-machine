<?php

namespace App\Contracts;

use App\Support\Observability\PublishEventRecorder;
use App\Support\Socialreins\SocialreinsConfig;

/**
 * The narrow SocialReins surface the publish Actions call today (D-09/D-12).
 *
 * forLanguage() is the seam that derives a per-language client from an injected
 * instance: SocialReins tokens are set-limited, so a worker must be able to get
 * the client for the exact requested language without constructing one itself.
 * The recorder and workspace id travel with it so provider HTTP outcomes keep
 * their publish-event correlation context (D-11, Pitfall 9).
 */
interface SocialreinsClientContract
{
    /**
     * A client bound to exactly $language, preserving the recorder and
     * workspace id passed by the caller.
     */
    public function forLanguage(
        SocialreinsConfig $config,
        string $language,
        ?PublishEventRecorder $recorder = null,
        ?int $workspaceId = null,
    ): SocialreinsClientContract;

    /**
     * POST /post-groups with the frozen JSON body for one idempotency key.
     *
     * @return array{group_id: string, posts: array<mixed>, expected_targets: int, skipped: array<mixed>}
     */
    public function createGroup(string $key, string $json): array;

    /**
     * POST /post-groups/{id}/retry to re-queue the group's failed targets.
     * An empty body, so every attempt needs its own key.
     *
     * @return array{group_id: string, posts: array<mixed>, expected_targets: int, skipped_targets: array<mixed>}
     */
    public function retryGroup(string $groupId, string $key): array;
}
