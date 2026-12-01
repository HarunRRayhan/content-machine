<?php

namespace App\Support\Socialreins;

use App\Contracts\SocialreinsClientContract;
use App\Data\Observability\PublishEventData;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PublishWaitException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * SocialReins (brain) API v1 for one language: its set-limited token.
 * Every write carries an Idempotency-Key, except updatePost() (see there).
 */
class SocialreinsClient implements SocialreinsClientContract
{
    /** Set by send() before each call builds its URL. */
    private string $resolved = '';

    /**
     * PUB-03: the same 36/24 reserved split as PostSyncer, global per provider
     * behind this client's existing contract (D-13/D-15). Kept local to each
     * client deliberately — a shared limiter class would be a new seam.
     */
    private const BUCKET_WINDOW_SECONDS = 60;

    public const PUBLISH_BUCKET_LIMIT = 36;

    public const SYNC_BUCKET_LIMIT = 24;

    private const PUBLISH_BUCKET_KEY = 'socialreins:publish';

    private const SYNC_BUCKET_KEY = 'socialreins:sync';

    public function __construct(
        private readonly SocialreinsConfig $config,
        private readonly string $language,
        // Provider HTTP outcomes (timeouts, 5xx) become first-class publish
        // events (D-04). Both params are optional with a nullsafe guard so
        // every existing construction site compiles and behaves unchanged;
        // the publish Actions pass their recorder + workspace id.
        private readonly ?PublishEventRecorder $recorder = null,
        private readonly ?int $workspaceId = null,
        // Existing job-class discriminator: zero selects the sync/reconcile
        // bucket, null or positive the reserved publish bucket. Optional and
        // last so direct new(...) sites and the container stay source-compatible.
        protected readonly ?int $rateLimitWaitSeconds = null,
    ) {}

    /**
     * Derive a client for exactly $language, keeping the caller's recorder and
     * workspace id so provider HTTP outcomes stay correlated (D-11). Tokens are
     * set-limited, so the requested token must never be replaced by a default.
     */
    public function forLanguage(
        SocialreinsConfig $config,
        string $language,
        ?PublishEventRecorder $recorder = null,
        ?int $workspaceId = null,
    ): SocialreinsClientContract {
        // Carry the caller's job-class discriminator forward so a sync client
        // stays in the sync bucket after derivation (D-15).
        return new self($config, $language, $recorder, $workspaceId, $this->rateLimitWaitSeconds);
    }

    /**
     * Reserve one slot from this client's global provider bucket. Only the
     * provider and the job-class discriminator select the key — never a
     * workspace, set token or language (D-15, T-3-07). The counter lives in the
     * app cache with a short lock around check-and-increment (T-3-03).
     */
    public function reserveBucketSlot(): bool
    {
        $sync = $this->rateLimitWaitSeconds === 0;
        $key = $sync ? self::SYNC_BUCKET_KEY : self::PUBLISH_BUCKET_KEY;
        $limit = $sync ? self::SYNC_BUCKET_LIMIT : self::PUBLISH_BUCKET_LIMIT;
        $window = $this->bucketWindow();

        return (bool) Cache::lock($key.':lock', 5)->block(5, function () use ($key, $limit, $window): bool {
            $state = Cache::get($key);

            if (! is_array($state) || ($state['window'] ?? null) !== $window) {
                $state = ['window' => $window, 'count' => 0];
            }

            if ($state['count'] >= $limit) {
                return false;
            }

            $state['count']++;
            Cache::put($key, $state, now()->addSeconds(self::BUCKET_WINDOW_SECONDS));

            return true;
        });
    }

    /** Same whole-second floor as the PostSyncer client (D-14). */
    public function retryDelaySecondsFor(?int $retryAfter): int
    {
        return max(1, (int) $retryAfter);
    }

    /** The fixed 60-second window this reservation belongs to, clock-safe for frozen tests. */
    private function bucketWindow(): int
    {
        $timestamp = now()->getTimestamp();

        return $timestamp - ($timestamp % self::BUCKET_WINDOW_SECONDS);
    }

    /** Seconds left in the current window, floored at one, for a local bucket wait. */
    private function bucketRetryAfterSeconds(): int
    {
        $timestamp = now()->getTimestamp();

        return $this->retryDelaySecondsFor(
            self::BUCKET_WINDOW_SECONDS - ($timestamp % self::BUCKET_WINDOW_SECONDS),
        );
    }

    /**
     * POST /post-groups with the exact JSON body that was frozen for this key. `skipped`
     * lists the platforms brain left out as invalid (`on_invalid: skip`).
     *
     * @return array{group_id: string, posts: array<mixed>, expected_targets: int, skipped: array<mixed>}
     */
    public function createGroup(string $key, string $json): array
    {
        $response = $this->send('/post-groups', fn (PendingRequest $http) => $http
            ->withHeaders(['Idempotency-Key' => $key])
            ->withBody($json, 'application/json')
            ->post($this->url('/post-groups')));

        return [...$this->groupBody($response), 'skipped' => (array) $response->json('skipped', [])];
    }

    /**
     * GET /post-groups/{id}: the group's posts with their targets and `expected_targets`.
     *
     * @return array{group_id: string, posts: array<mixed>, expected_targets: int}
     */
    public function group(string $groupId): array
    {
        $response = $this->send('/post-groups/'.rawurlencode($groupId), fn (PendingRequest $http) => $http
            ->get($this->url('/post-groups/'.rawurlencode($groupId))));

        return $this->groupBody($response);
    }

    /**
     * POST /post-groups/{id}/retry: re-queues the group's failed targets that are not
     * ambiguous. An empty body, so every attempt needs its own key.
     *
     * @return array{group_id: string, posts: array<mixed>, expected_targets: int, skipped_targets: array<mixed>}
     */
    public function retryGroup(string $groupId, string $key): array
    {
        $response = $this->send('/post-groups/'.rawurlencode($groupId).'/retry', fn (PendingRequest $http) => $http
            ->withHeaders(['Idempotency-Key' => $key])
            ->post($this->url('/post-groups/'.rawurlencode($groupId).'/retry')));

        return [...$this->groupBody($response), 'skipped_targets' => (array) $response->json('skipped_targets', [])];
    }

    /**
     * GET /idempotency/{key}: what a key made, for a request whose answer was lost.
     *
     * @return array<string, mixed>|null null when brain has nothing stored under it (the first
     *                                   request answered 5xx or 429, or never arrived)
     */
    public function lookupKey(string $key): ?array
    {
        try {
            return $this->decode($this->send('/idempotency/'.rawurlencode($key), fn (PendingRequest $http) => $http
                ->get($this->url('/idempotency/'.rawurlencode($key)))));
        } catch (SocialreinsException $exception) {
            if ($exception->status === 404) {
                return null;
            }

            throw $exception;
        }
    }

    /** @return array{group_id: string, posts: array<mixed>, expected_targets: int} */
    private function groupBody(Response $response): array
    {
        $body = $this->decode($response);
        if (! is_string($body['group_id'] ?? null) || ! is_array($body['posts'] ?? null)) {
            throw new SocialreinsException('SocialReins answered without a group.', $response->status());
        }

        return [
            'group_id' => $body['group_id'],
            'posts' => $body['posts'],
            'expected_targets' => (int) ($body['expected_targets'] ?? 0),
        ];
    }

    /**
     * DELETE /posts/{id}: takes a published post down from every account.
     *
     * @return array<string, mixed>
     */
    public function deletePost(string $postId, string $key): array
    {
        $response = $this->send('/posts/'.rawurlencode($postId), fn (PendingRequest $http) => $http
            ->withHeaders(['Idempotency-Key' => $key])
            ->delete($this->url('/posts/'.rawurlencode($postId))));

        return $response->status() === 204 ? [] : $this->decode($response);
    }

    /**
     * GET /posts/{id}: one brain post with its status and scheduled_at.
     *
     * @return array<string, mixed>
     */
    public function post(string $postId): array
    {
        return $this->decode($this->send('/posts/'.rawurlencode($postId), fn (PendingRequest $http) => $http
            ->get($this->url('/posts/'.rawurlencode($postId)))));
    }

    /**
     * PUT /posts/{id}: replaces a draft or scheduled post (409 not_editable otherwise). No
     * Idempotency-Key: the same body twice leaves the same post, and a caller re-reads first.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function updatePost(string $postId, array $body): array
    {
        return $this->decode($this->send('/posts/'.rawurlencode($postId), fn (PendingRequest $http) => $http
            ->put($this->url('/posts/'.rawurlencode($postId)), $body)));
    }

    /**
     * @param  string  $path  Endpoint path of the call, for the provider HTTP event.
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(string $path, callable $call): Response
    {
        $token = $this->config->token($this->language);
        if ($token === null) {
            throw new SocialreinsException("No SocialReins token is set for {$this->language}.");
        }

        // D-12/D-14: a spent bucket is a retryable wait with a typed delay,
        // never a worker sleep and never a direct results assignment. Nothing
        // reached brain, so the row stays untouched for the next attempt and
        // the wait is observable through the narrow provider_http event seam.
        if (! $this->reserveBucketSlot()) {
            $delay = $this->bucketRetryAfterSeconds();
            $this->recordProviderHttp($path, 429, $delay);

            // The sync class (zero wait budget) keeps its retryable exception
            // contract; only a publish client surfaces the narrow wait that the
            // SAME job re-releases with this delay (D-14/T-3-11).
            if ($this->rateLimitWaitSeconds === 0) {
                throw new SocialreinsException(
                    'SocialReins rate limit reached for this job class. Retry after '.$delay.' seconds.',
                    429,
                    'rate_limit_bucket_exhausted',
                    retryAfter: $delay,
                );
            }

            throw new PublishWaitException(
                'SocialReins rate limit reached for this job class.',
                delaySeconds: $delay,
                reason: 'bucket_exhausted',
            );
        }

        try {
            // The token only ever goes to a public HTTPS host, on the addresses just
            // checked, and never follows a redirect (which would send the token elsewhere).
            $base = (new SocialreinsBaseUrl)->resolve($this->config->baseUrl());
            $this->resolved = $base['url'];
            $response = $call(Http::withToken($token)->acceptJson()->timeout(30)
                ->withoutRedirecting()->withOptions($base['options']));
        } catch (\InvalidArgumentException $exception) {
            throw new SocialreinsException($exception->getMessage());
        } catch (ConnectionException $exception) {
            // D-04: connection failures are first-class events (status 0).
            $this->recordProviderHttp($path, 0, null);
            throw new SocialreinsException('SocialReins could not be reached: '.$exception->getMessage());
        }

        if ($response->successful()) {
            return $response;
        }

        // D-04: every non-2xx HTTP outcome (5xx, 429, 4xx) is a first-class event.
        $this->recordProviderHttp($path, $response->status(), null);

        // D-08/D-14: a publish 429 is a narrow wait, not a publish outcome. The
        // SAME job re-releases with the provider delay; the sync class stays
        // zero-wait. No worker sleeps in the client and no results are assigned.
        if ($response->status() === 429 && $this->rateLimitWaitSeconds !== 0) {
            $header = $response->header('Retry-After');
            $delay = $this->retryDelaySecondsFor(is_numeric($header) ? (int) $header : null);

            throw new PublishWaitException(
                'SocialReins asked this publish to wait.',
                delaySeconds: $delay,
                reason: 'provider_throttle',
            );
        }

        $code = $response->json('error');
        $detail = $response->json('message');
        $platform = $response->json('platform');

        if ($code === 'tiktok_settings_required') {
            throw new SocialreinsException(
                'SocialReins refused the TikTok post: no TikTok visibility was sent. Choose one in Settings > SocialReins '
                .'(TikTok has no default and is never made public for you).',
                $response->status(),
                $code,
            );
        }

        throw new SocialreinsException(
            'SocialReins answered '.$response->status()
                .(is_string($code) ? " {$code}" : '')
                .(is_string($platform) ? " (platform {$platform})" : '')
                .(is_string($detail) ? ": {$detail}" : '')
                // Brain's 422s say what exactly is wrong (which part, the limit, the actual size).
                .(is_string($why = $response->json('detail')) && $why !== '' && $why !== $detail ? " ({$why})" : '').'.',
            $response->status(),
            is_string($code) ? $code : null,
            (array) $response->json(),
        );
    }

    /** @return array<mixed> */
    private function decode(Response $response): array
    {
        $body = $response->json();

        if (! is_array($body)) {
            throw new SocialreinsException('SocialReins answered with a body that is not JSON.', $response->status());
        }

        return $body;
    }

    private function url(string $path): string
    {
        return $this->resolved.$path;
    }

    /**
     * One provider HTTP outcome as a first-class event (D-04). No-op unless
     * the publish path wired both the recorder and its workspace id — an
     * event without a workspace cannot persist (workspace_id is NOT NULL)
     * and would never match a workspace-scoped query.
     */
    private function recordProviderHttp(string $path, int $status, ?int $waitedSeconds): void
    {
        if ($this->recorder === null || $this->workspaceId === null) {
            return;
        }

        $this->recorder->record(PublishEventData::providerHttp(
            workspaceId: $this->workspaceId,
            provider: 'socialreins',
            status: $status,
            waitedSeconds: $waitedSeconds,
            path: $path,
        ));
    }
}
