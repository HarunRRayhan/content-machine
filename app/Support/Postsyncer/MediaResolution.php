<?php

namespace App\Support\Postsyncer;

use App\Models\Post;
use App\Models\Video;
use Carbon\CarbonImmutable;

/**
 * Orchestrator-facing media-resolution collaborator (D-13). It relocates the
 * media URL handling that was inline in both publish Actions — the canonical
 * signed-URL form used for checkpoint/reconciliation comparison — and delegates
 * the actual Drive/attachment URL resolution to the existing MediaUrlResolver.
 * Nothing is reimplemented here and no automatic uncertain-outcome resolution
 * is added: uncertain publishes still wait for the operator reconcile commands.
 *
 * Concrete final class under app/Support/Postsyncer following LegacyPublishProgress;
 * like PublishState and PlanReconciler it is an internal collaborator, not a
 * contract and not container-bound (D-01/D-08).
 */
final class MediaResolution
{
    public function __construct(
        private readonly MediaUrlResolver $resolver = new MediaUrlResolver,
    ) {}

    /**
     * Signed URLs for a post, identical to the pre-extraction inline resolver.
     *
     * @return list<string>
     */
    public function forPost(Post $post): array
    {
        return $this->resolver->forPost($post);
    }

    /**
     * Signed video + cover URLs, identical to the pre-extraction resolver.
     *
     * @return array{video: string, cover: ?string}
     */
    public function forVideo(Video $video): array
    {
        return $this->resolver->forVideo($video);
    }

    /**
     * Sign links that stay valid past a scheduled publish time. Delegated so
     * callers keep the exact MediaUrlResolver TTL semantics.
     */
    public function publishingAt(?CarbonImmutable $when): void
    {
        $this->resolver->publishingAt($when);
    }

    /**
     * The canonical form of media URLs used when comparing a stored checkpoint
     * against a freshly planned group. Moved verbatim from both Actions: the
     * per-URL stable form still comes from the relocated PlanReconciler helper
     * (itself moved byte-identically from the Actions' stableMediaUrl), so a
     * refreshed signed URL cannot invalidate a resumed run.
     *
     * @param  array<mixed>  $urls
     * @return list<string>
     */
    public static function canonicalUrls(array $urls): array
    {
        $canonical = [];

        foreach ($urls as $url) {
            $canonical[] = PlanReconciler::stableMediaUrl((string) $url);
        }

        return $canonical;
    }
}
