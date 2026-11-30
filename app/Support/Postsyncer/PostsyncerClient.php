<?php

namespace App\Support\Postsyncer;

use App\Contracts\PostsyncerClientContract;
use App\Data\Observability\PublishEventData;
use App\Support\LinkResolution\PublicUrlGuard;
use App\Support\Observability\PublishEventRecorder;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

class PostsyncerClient implements PostsyncerClientContract
{
    /** PostSyncer's documented limit for POST /media/upload/file. */
    public const MAX_FILE_UPLOAD_BYTES = 500 * 1024 * 1024;

    private const MAX_DOWNLOAD_REDIRECTS = 5;

    /**
     * Publish job-class discriminator for the bucket (D-12/D-15). The bounded
     * wait itself is no longer slept here: the job re-releases with the
     * provider delay so the worker is free between polls (D-14).
     */
    public const PUBLISH_RATE_LIMIT_WAIT_SECONDS = 120;

    /**
     * PUB-03: two global, cache-backed buckets per provider, one for publishes
     * and one for scheduled sync. Their 36/24 split adds up to PostSyncer's
     * documented 60 requests per minute, and sync can never spend the reserved
     * publish share (D-12/D-15). The counters live here, behind the existing
     * contract, so no new limiter seam or Action change is needed (D-13).
     */
    private const BUCKET_WINDOW_SECONDS = 60;

    public const PUBLISH_BUCKET_LIMIT = 36;

    public const SYNC_BUCKET_LIMIT = 24;

    private const PUBLISH_BUCKET_KEY = 'postsyncer:publish';

    private const SYNC_BUCKET_KEY = 'postsyncer:sync';

    private ?int $rateLimitRemaining = null;

    /**
     * @param  int  $rateLimitWaitSeconds  Bucket discriminator: zero is the sync job class,
     *                                     positive is publish. The wait itself is never slept
     *                                     here; it is surfaced and re-released by the job (D-14).
     */
    public function __construct(
        private readonly PostsyncerConfig $config,
        private readonly ?PublicUrlGuard $urlGuard = null,
        private int $rateLimitWaitSeconds = 0,
        // Provider HTTP outcomes (429 waits, timeouts, 5xx) become first-class
        // publish events (D-04). Both params are optional with a nullsafe
        // guard so every existing construction site compiles and behaves
        // unchanged; the publish Actions pass their recorder + workspace id.
        private readonly ?PublishEventRecorder $recorder = null,
        private readonly ?int $workspaceId = null,
    ) {}

    /**
     * Derive a client bound to exactly the passed config. The seam is stateless:
     * no workspace is resolved here, so it is safe on a queue worker.
     */
    public function forConfig(
        PostsyncerConfig $config,
        int $rateLimitWaitSeconds,
        ?PublishEventRecorder $recorder = null,
        ?int $workspaceId = null,
    ): PostsyncerClientContract {
        return new self(
            $config,
            rateLimitWaitSeconds: $rateLimitWaitSeconds,
            recorder: $recorder,
            workspaceId: $workspaceId,
        );
    }

    /** X-RateLimit-Remaining from the latest response, or null when PostSyncer did not send it. */
    public function rateLimitRemaining(): ?int
    {
        return $this->rateLimitRemaining;
    }

    /**
     * Reserve one slot from this client's global provider bucket. The key is
     * derived only from the provider and the existing job-class discriminator
     * (rateLimitWaitSeconds: zero is sync, positive is publish) — never from a
     * workspace, config object or language token (D-15, T-3-07). The cached
     * counter is shared by every worker through the app's cache store, and a
     * short lock makes the check-and-increment atomic (T-3-03).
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
                // A new fixed window starts empty; a stale state rolls over.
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

    /** A provider Retry-After is a whole-second delay floored at one (D-14). */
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
     * PostSyncer workspaces from GET /workspaces, including the display name.
     *
     * @return list<array{id: string, name: string, accounts: list<array{id: string, platform: string, handle: string}>}>
     */
    public function listWorkspaces(): array
    {
        $response = $this->request('get', '/workspaces');
        $data = $this->decodeResponse($response);
        $rows = $data['data'] ?? $data;

        if (! is_array($rows)) {
            return [];
        }

        $workspaces = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = $row['id'] ?? null;

            if ($id === null || $id === '') {
                continue;
            }

            $id = (string) $id;
            $accounts = is_array($row['accounts'] ?? null) ? $row['accounts'] : [];
            $workspaces[] = [
                'id' => $id,
                'name' => $this->workspaceName($row, $id),
                'accounts' => MapPostsyncerAccounts::present($accounts, $id),
            ];
        }

        return $workspaces;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAccounts(int|string $workspaceId): array
    {
        return array_values(array_filter(
            $this->allAccounts(),
            fn (array $account): bool => (string) ($account['workspace_id'] ?? '') === (string) $workspaceId,
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAllAccounts(): array
    {
        return $this->allAccounts();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function allAccounts(): array
    {
        $response = $this->request('get', '/accounts');
        $data = $this->decodeResponse($response);

        $accounts = $data['data'] ?? $data;

        if (! is_array($accounts)) {
            return [];
        }

        return array_values(array_filter($accounts, 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $workspace
     */
    private function workspaceName(array $workspace, string $fallbackId): string
    {
        foreach (['name', 'slug'] as $key) {
            $value = $workspace[$key] ?? null;

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $fallbackId;
    }

    /**
     * @param  list<string>  $urls
     * @param  string|null  $idempotencyKey  Stable per-operation/group key for providers that support replay deduplication.
     * @return list<int|string>
     */
    public function uploadFromUrls(int|string $workspaceId, array $urls, ?string $idempotencyKey = null): array
    {
        $headers = $idempotencyKey === null || trim($idempotencyKey) === ''
            ? []
            : ['Idempotency-Key' => $idempotencyKey];
        $response = $this->request('post', '/media/upload/url', [
            'workspace_id' => $workspaceId,
            'urls' => $urls,
        ], $headers);
        $data = $this->decodeResponse($response);

        $media = $data['media'] ?? null;
        $countStored = $data['count_stored'] ?? null;

        if (! is_array($media)
            || ! is_int($countStored)
            || $countStored !== count($media)) {
            throw new PostsyncerException(
                'PostSyncer returned an incomplete media upload response. '
                .'Refusing to publish with missing media.'
            );
        }

        if ($media === [] && $urls === []) {
            return [];
        }

        // A successful response that stored nothing is a definitive upload
        // rejection. Unlike a timeout or a partial response, it is safe to
        // retry because PostSyncer returned no media ids at all.
        if ($countStored === 0) {
            throw new PostsyncerException(
                'PostSyncer returned an incomplete media upload response. '
                .'Refusing to publish with missing media.',
                safeToRetry: true,
                responseReceived: true,
            );
        }

        if ($countStored < count($urls)) {
            throw new PostsyncerException(
                'PostSyncer returned an incomplete media upload response. '
                .'Refusing to publish with missing media.'
            );
        }

        $ids = [];

        foreach ($media as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;

            if (! $this->hasMediaId($id)) {
                throw new PostsyncerException(
                    'PostSyncer returned a media item without a valid id. '
                    .'Refusing to publish with invalid media.'
                );
            }

            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * Upload media through PostSyncer's multipart file endpoint, one request
     * per file, because its URL import stores no videos (2026-10-26). Every
     * URL is downloaded first, so a download failure happens before anything
     * reaches PostSyncer.
     *
     * @param  list<string>  $urls
     * @param  string|null  $idempotencyKey  Stable per-operation/group key; each file gets its own suffix.
     * @return list<int|string> Media ids in the same order as $urls.
     */
    public function uploadFilesFromUrls(int|string $workspaceId, array $urls, ?string $idempotencyKey = null): array
    {
        $paths = [];

        try {
            foreach ($urls as $url) {
                $path = tempnam(sys_get_temp_dir(), 'cm-media-');
                if ($path === false) {
                    throw $this->safeUploadFailure('Could not create a temporary file for the media download.');
                }
                $paths[] = $path;
                $this->downloadMedia($url, $path);
            }

            $ids = [];

            foreach ($paths as $index => $path) {
                $headers = $idempotencyKey === null || trim($idempotencyKey) === ''
                    ? []
                    : ['Idempotency-Key' => $idempotencyKey.':'.$index];

                try {
                    $response = $this->request('post', '/media/upload/file', [
                        'workspace_id' => $workspaceId,
                    ], $headers, $path);
                } catch (PostsyncerException $exception) {
                    // A definitive rejection before any file was stored left
                    // nothing behind in PostSyncer, so a retry cannot duplicate.
                    if ($ids === [] && $exception->responseReceived && ! $exception->outcomeUnknown) {
                        throw new PostsyncerException(
                            $exception->getMessage(),
                            $exception->getCode(),
                            $exception,
                            responseReceived: true,
                            safeToRetry: true,
                        );
                    }

                    if ($ids !== []) {
                        // Name the orphaned media so reconciliation can find it.
                        throw new PostsyncerException(
                            $exception->getMessage().' Already stored PostSyncer media ids: '.implode(', ', $ids).'.',
                            $exception->getCode(),
                            $exception,
                            $exception->retryable,
                            $exception->outcomeUnknown,
                            $exception->responseReceived,
                            // Media is already stored, so a blind retry would duplicate it.
                            false,
                        );
                    }

                    throw $exception;
                }

                $id = $this->decodeResponse($response)['media']['id'] ?? null;

                if (! $this->hasMediaId($id)) {
                    throw new PostsyncerException(
                        'PostSyncer returned a media item without a valid id. '
                        .'Refusing to publish with invalid media.'
                    );
                }

                $ids[] = $id;
            }

            return $ids;
        } finally {
            foreach ($paths as $path) {
                @unlink($path);
            }
        }
    }

    private function downloadMedia(string $url, string $path): void
    {
        $guard = $this->urlGuard ?? app(PublicUrlGuard::class);
        $overCap = false;
        $progress = $this->downloadCapProgress($overCap);

        for ($hop = 0; ; $hop++) {
            $curlOptions = $this->isDriveDownloadUrl($url) && $guard->isSafe($url)
                ? $guard->curlResolveOptions($url)
                : null;

            if ($curlOptions === null) {
                throw $this->safeUploadFailure('Refusing to download media from a URL that is not a public Google Drive download.');
            }

            try {
                $response = Http::timeout(60)
                    ->sink($path)
                    ->withOptions([
                        'allow_redirects' => false,
                        'progress' => $progress,
                        ...$curlOptions,
                    ])
                    ->get($url);
            } catch (Throwable $exception) {
                throw $overCap
                    ? $this->oversizeFailure()
                    : $this->safeUploadFailure('Could not download media before uploading it to PostSyncer: '
                        .$exception->getMessage(), $exception);
            }

            if (! $response->redirect()) {
                break;
            }

            $location = $response->header('Location');
            if ($location === '' || $hop >= self::MAX_DOWNLOAD_REDIRECTS) {
                throw $this->safeUploadFailure('Could not download media before uploading it to PostSyncer: too many redirects.');
            }

            $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));
        }

        if (! $response->successful()) {
            throw $this->safeUploadFailure('Could not download media before uploading it to PostSyncer: HTTP '
                .$response->status().'.');
        }

        $length = $response->header('Content-Length');
        if ($length !== '' && (int) $length > static::MAX_FILE_UPLOAD_BYTES) {
            throw $this->oversizeFailure();
        }

        clearstatcache(true, $path);
        $size = (int) filesize($path);

        if ($size === 0) {
            throw $this->safeUploadFailure('The downloaded media file is empty. Refusing to upload it to PostSyncer.');
        }

        if ($size > static::MAX_FILE_UPLOAD_BYTES) {
            throw $this->oversizeFailure();
        }

        // Drive serves an HTML page instead of the file when sharing is off.
        if (str_starts_with((string) MimeTypes::getDefault()->guessMimeType($path), 'text/html')) {
            throw $this->safeUploadFailure('The media URL returned an HTML page instead of a file. '
                .'Check that the Drive file is shared publicly.');
        }
    }

    /**
     * Guzzle's progress option: a truthy return makes its cURL handler abort
     * the transfer (Guzzle 8 rejects raw CURLOPT_PROGRESSFUNCTION), as soon
     * as Content-Length or the received bytes pass the cap.
     */
    private function downloadCapProgress(bool &$overCap): \Closure
    {
        return function (int $expected, int $downloaded) use (&$overCap): bool {
            $overCap = $expected > static::MAX_FILE_UPLOAD_BYTES || $downloaded > static::MAX_FILE_UPLOAD_BYTES;

            return $overCap;
        };
    }

    private function isDriveDownloadUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && (in_array($host, ['drive.usercontent.google.com', 'drive.google.com'], true)
                || str_ends_with($host, '.googleusercontent.com'));
    }

    private function oversizeFailure(): PostsyncerException
    {
        return $this->safeUploadFailure(sprintf(
            'The media file is over PostSyncer\'s %d MB upload limit.',
            static::MAX_FILE_UPLOAD_BYTES / 1024 / 1024,
        ));
    }

    /**
     * Nothing was sent to PostSyncer, so retrying cannot duplicate media.
     */
    private function safeUploadFailure(string $message, ?Throwable $previous = null): PostsyncerException
    {
        return new PostsyncerException($message, 0, $previous, responseReceived: true, safeToRetry: true);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  string|null  $idempotencyKey  Stable per-operation/group key for providers that support replay deduplication.
     * @return array<string, mixed>
     */
    public function createPost(array $body, ?string $idempotencyKey = null): array
    {
        $headers = $idempotencyKey === null || trim($idempotencyKey) === ''
            ? []
            : ['Idempotency-Key' => $idempotencyKey];
        $response = $this->request('post', '/posts', $body, $headers, create: true);

        return $this->decodeResponse($response);
    }

    /**
     * Update an existing, not-yet-published PostSyncer post.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function updatePost(int|string $id, array $body): array
    {
        return $this->decodeResponse(
            $this->request('put', '/posts/'.rawurlencode((string) $id), $body),
        );
    }

    /**
     * DELETE /posts/{id}: removes the post from PostSyncer and cancels its scheduled publishing.
     * Only for posts not yet published: PostSyncer does not say it removes a live post.
     */
    public function deletePost(int|string $id): void
    {
        $this->request('delete', '/posts/'.rawurlencode((string) $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function getPost(int|string $id): array
    {
        return $this->decodeResponse($this->request('get', '/posts/'.rawurlencode((string) $id)));
    }

    /**
     * PostSyncer's post resource omits account ids. Its analytics resource
     * includes one account row per platform, which is needed when verifying a
     * create response or reconciling an uncertain create.
     *
     * @return array<string, mixed>
     */
    public function getPostWithAccountDetails(int|string $id): array
    {
        $post = $this->unwrapData($this->getPost($id));
        $platforms = $post['platforms'] ?? null;

        if (! is_array($platforms) || ! $this->needsAccountDetails($platforms)) {
            return $post;
        }

        $analytics = $this->unwrapData($this->getPostAnalytics($id));
        $accountRows = $analytics['accounts'] ?? null;
        if (! is_array($accountRows)) {
            return $post;
        }

        $byPlatform = [];
        foreach ($accountRows as $row) {
            if (! is_array($row) || ! is_string($row['platform'] ?? null)) {
                continue;
            }

            $accountId = $row['account_id'] ?? data_get($row, 'account.id');
            if ($accountId === null || $accountId === '') {
                continue;
            }

            $byPlatform[strtolower($row['platform'])][] = $row;
        }

        foreach ($platforms as $index => $platform) {
            if (! is_array($platform)) {
                continue;
            }

            $existingAccountId = $platform['account_id'] ?? data_get($platform, 'account.id');
            if ($existingAccountId !== null && $existingAccountId !== '') {
                continue;
            }

            $name = strtolower((string) ($platform['platform'] ?? ''));
            $row = $byPlatform[$name][0] ?? null;
            if (! is_array($row)) {
                continue;
            }

            $platform['account_id'] = $row['account_id'] ?? data_get($row, 'account.id');
            if (is_array($row['account'] ?? null)) {
                $platform['account'] = $row['account'];
            }
            $platforms[$index] = $platform;
        }

        $post['platforms'] = $platforms;

        return $post;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPostAnalytics(int|string $id): array
    {
        return $this->decodeResponse(
            $this->request('get', '/analytics/posts/'.rawurlencode((string) $id)),
        );
    }

    /**
     * D-08/D-14: one short bounded call. A throttle 429 is surfaced to the
     * queue job as a narrow retryable wait instead of sleeping here; the job
     * re-releases itself with the provider delay and frees the worker between
     * polls. A 429 without the throttle's signature stays an outcome-unknown
     * PostsyncerException (see PostsyncerException::fromResponse).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function request(
        string $method,
        string $path,
        array $body = [],
        array $headers = [],
        ?string $filePath = null,
        bool $create = false,
    ): Response {
        try {
            return $this->send($method, $path, $body, $headers, $filePath, $create);
        } catch (PostsyncerException $exception) {
            // The sync job class (zero wait budget) keeps its zero-wait
            // contract: SyncScheduledPostsAction catches this exception and
            // stops the run. Only a publish client re-releases on a wait.
            if ($exception->getCode() !== 429
                || ! $exception->safeToRetry
                || $this->rateLimitWaitSeconds === 0) {
                throw $exception;
            }

            $delay = $this->retryDelaySecondsFor($exception->retryAfter);
            // D-04/T-3-08: raw 429 outcome was recorded in send(); the surfaced
            // wait is a second, first-class event emitted before the throw.
            $this->recordProviderHttp($path, 429, $delay);

            throw new PublishWaitException(
                'PostSyncer asked this publish to wait.',
                delaySeconds: $delay,
                reason: 'provider_throttle',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function send(
        string $method,
        string $path,
        array $body,
        array $headers,
        ?string $filePath,
        bool $create = false,
    ): Response {
        $apiKey = $this->config->apiKey();

        if (! is_string($apiKey) || $apiKey === '') {
            throw new PostsyncerException('PostSyncer API key is not configured.');
        }

        // D-12/D-14: a spent bucket is a narrow retryable wait, not a sleep.
        // No request reached the provider, so nothing was stored; the queue job
        // re-releases the SAME job with this delay. The wait is observable
        // through the one provider_http event seam (T-3-08).
        if (! $this->reserveBucketSlot()) {
            $delay = $this->bucketRetryAfterSeconds();
            $this->recordProviderHttp($path, 429, $delay);

            // Sync stays zero-wait with its existing retryable exception; only
            // publish re-releases the same job with the surfaced delay (D-14).
            if ($this->rateLimitWaitSeconds === 0) {
                throw new PostsyncerException(
                    'PostSyncer rate limit reached for this job class. Retry after '.$delay.' seconds.',
                    429,
                    retryable: true,
                    retryAfter: $delay,
                );
            }

            throw new PublishWaitException(
                'PostSyncer rate limit reached for this job class.',
                delaySeconds: $delay,
                reason: 'bucket_exhausted',
            );
        }

        // File uploads must go to the dedicated upload host, never the API host.
        $base = $filePath === null ? $this->config->apiBase() : $this->config->uploadBase();
        $url = rtrim($base, '/').$path;

        $pending = Http::withToken($apiKey)
            // D-08/D-14: short bounded call. A long provider wait is surfaced
            // as a PublishWaitException and the job re-releases with the delay;
            // the worker is free between polls and the call stays far below
            // the 900-second job timeout.
            ->timeout(30)
            ->acceptJson()
            ->withOptions(['allow_redirects' => false])
            ->withHeaders($headers);

        if ($filePath !== null) {
            // Guzzle closes this stream when the request is released.
            $stream = fopen($filePath, 'r');
            if ($stream === false) {
                throw new PostsyncerException(
                    'Could not open the downloaded media file for upload.',
                    responseReceived: true,
                    safeToRetry: true,
                );
            }
            $mime = MimeTypes::getDefault()->guessMimeType($filePath) ?? 'application/octet-stream';
            $extension = MimeTypes::getDefault()->getExtensions($mime)[0] ?? 'bin';
            $pending = $pending->attach('file', $stream, 'media.'.$extension, ['Content-Type' => $mime]);
        }

        try {
            $response = match ($method) {
                'get' => $pending->get($url),
                'post' => $pending->post($url, $body),
                'put' => $pending->put($url, $body),
                'delete' => $pending->delete($url),
                default => throw new \InvalidArgumentException("Unsupported HTTP method: {$method}"),
            };
        } catch (Throwable $exception) {
            // A connection timeout may happen after PostSyncer accepted a
            // create. Keep it in the unknown-outcome path so retries cannot
            // silently issue a second create without reconciliation.
            // D-04: connection failures are first-class events (status 0).
            $this->recordProviderHttp($path, 0, null);
            throw new PostsyncerException(
                'Could not reach PostSyncer: '.$exception->getMessage(),
                0,
                $exception,
                true,
                true,
                false,
            );
        }

        $remaining = $response->header('X-RateLimit-Remaining');
        $this->rateLimitRemaining = ctype_digit($remaining) ? (int) $remaining : null;

        if (! $response->successful()) {
            // D-04: every non-2xx HTTP outcome (5xx, raw 429, 4xx) is a
            // first-class event; the 429 wait twin carries the waited seconds.
            $this->recordProviderHttp($path, $response->status(), null);
            throw PostsyncerException::fromResponse($response, $create);
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeResponse(Response $response): array
    {
        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    /**
     * PostSyncer has returned both resource-shaped and {data: resource}
     * responses across API versions. Keep account enrichment independent of
     * that envelope; callers that need the raw response can still use the
     * existing getPost/getPostAnalytics methods.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function unwrapData(array $response): array
    {
        return is_array($response['data'] ?? null)
            ? $response['data']
            : $response;
    }

    /**
     * @param  array<mixed>  $platforms
     */
    private function needsAccountDetails(array $platforms): bool
    {
        foreach ($platforms as $platform) {
            if (! is_array($platform)) {
                continue;
            }

            $accountId = $platform['account_id'] ?? data_get($platform, 'account.id');
            if ($accountId === null || $accountId === '') {
                return true;
            }
        }

        return false;
    }

    private function hasMediaId(mixed $id): bool
    {
        return is_int($id)
            ? $id > 0
            : is_string($id) && ctype_digit($id) && (int) $id > 0;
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
            provider: 'postsyncer',
            status: $status,
            waitedSeconds: $waitedSeconds,
            path: $path,
        ));
    }
}
