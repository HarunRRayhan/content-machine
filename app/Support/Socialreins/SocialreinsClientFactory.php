<?php

namespace App\Support\Socialreins;

use App\Contracts\SocialreinsClientContract;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;

/**
 * Stateless container binding for SocialreinsClientContract (D-10/D-11).
 *
 * It extends the client so the contract's whole publish call surface is
 * satisfied without holding workspace state; the blank config exists only so
 * the container can build it on a queue worker (no CurrentWorkspace lookup).
 * Callers derive the exact requested language's client through forLanguage().
 */
final class SocialreinsClientFactory extends SocialreinsClient implements SocialreinsClientContract
{
    public function __construct(?int $rateLimitWaitSeconds = null)
    {
        parent::__construct(
            SocialreinsConfig::fromWorkspace(new Workspace),
            '',
            rateLimitWaitSeconds: $rateLimitWaitSeconds,
        );
    }

    /**
     * Build the exact requested language's client, preserving the recorder and
     * workspace id that phase 1 added for provider HTTP events.
     */
    public function forLanguage(
        SocialreinsConfig $config,
        string $language,
        ?PublishEventRecorder $recorder = null,
        ?int $workspaceId = null,
    ): SocialreinsClientContract {
        return new SocialreinsClient(
            $config,
            $language,
            $recorder,
            $workspaceId,
            $this->rateLimitWaitSeconds,
        );
    }
}
