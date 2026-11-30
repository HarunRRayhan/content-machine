<?php

namespace App\Support\Postsyncer;

use Exception;
use Throwable;

/**
 * A narrow retryable wait signal from the provider client (D-08/D-14). It is
 * deliberately NOT a PostsyncerException: a wait is not a publish outcome, so
 * the orchestrator's existing failure/uncertain handling stays untouched.
 *
 * The client makes a short bounded call and surfaces this exception with the
 * whole-second release delay; the SAME queue job re-releases itself with that
 * delay (D-10). No worker sleeps in the client and no dedicated wait job is
 * introduced. The authoritative poll counter lives on the publish_groups row,
 * not in this exception or the re-pushed job payload.
 */
class PublishWaitException extends Exception
{
    public function __construct(
        string $message = 'PostSyncer asked this publish to wait.',
        public readonly int $delaySeconds = 1,
        public readonly ?int $slot = null,
        public readonly ?string $reason = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
