<?php

namespace Tests\Unit\Actions\Postsyncer;

use App\Actions\Postsyncer\PublishPostAction;
use App\Actions\Postsyncer\PublishVideoAction;
use App\Models\Post;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\LinkResolution\PublicUrlGuard;
use App\Support\Postsyncer\LegacyPublishProgress;
use App\Support\Postsyncer\MediaUrlResolver;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\VideoPublishPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

/**
 * Permanent characterization baseline (D-17/D-20): pins the observable
 * publish behavior of the current monolithic orchestrators before any
 * extraction. Every later extraction PR re-runs this file UNCHANGED.
 *
 * Assertions never touch internal methods — only DB columns, provider HTTP
 * call sequences, and publish-event stages emitted through the recorder.
 */
class PublishPathGoldenTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    private PublishPostAction $postAction;

    private PublishVideoAction $videoAction;

    protected function setUp(): void
    {
        parent::setUp();

        // Construction mirrors the existing suites exactly; the extracted
        // collaborators must keep these direct-new call sites working (D-20).
        $this->postAction = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
        $this->videoAction = new PublishVideoAction(new VideoPublishPlanner(new MediaUrlResolver));

        // Video media is downloaded from Drive before the file upload.
        $this->app->instance(
            PublicUrlGuard::class,
            new PublicUrlGuard(fn (): array => [['ip' => '142.250.0.1']]),
        );

        $this->fakePublishChannel();
    }

    /**
     * @return array<string, mixed>
     */
    private function postTypes(): array
    {
        return [
            'platforms' => [
                'facebook' => ['text' => 'on', 'photo' => 'on'],
            ],
            'overrides' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function videoPostTypes(): array
    {
        return [
            'platforms' => [
                'facebook' => ['reel' => 'on'],
                'instagram' => ['reel' => 'on'],
            ],
            'overrides' => [],
        ];
    }

    private function configurePostWorkspace(Workspace $workspace): void
    {
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'publish_enabled' => true,
            'languages' => [
                'bangla' => [
                    'workspace_id' => '15211',
                    'platforms' => [
                        'facebook' => ['account_id' => 100, 'handle' => '@harun'],
                    ],
                ],
            ],
            'post_types' => $this->postTypes(),
        ]);
    }

    private function configureVideoWorkspace(Workspace $workspace): void
    {
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'publish_enabled' => true,
            'video_publish_enabled' => true,
            'languages' => [
                'bangla' => [
                    'workspace_id' => '15211',
                    'platforms' => [
                        'facebook' => ['account_id' => 100, 'handle' => '@harun'],
                        'instagram' => ['account_id' => 101, 'handle' => '@harun.ig'],
                    ],
                ],
            ],
            'post_types' => $this->videoPostTypes(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePost(Workspace $workspace, array $overrides = []): Post
    {
        return Post::factory()->for($workspace)->create(array_merge([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Golden caption'],
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeVideo(Workspace $workspace, array $overrides = []): Video
    {
        return Video::factory()->for($workspace)->create(array_merge([
            'status' => 'recorded',
            'publish_state' => 'queued',
            'language' => 'bn',
            'video_drive_url' => 'https://drive.google.com/file/d/video/view',
            'cover_drive_url' => 'https://drive.google.com/file/d/cover/view',
            'captions' => [
                'main' => [
                    'facebook' => ['caption' => 'FB reel caption'],
                    'instagram' => ['caption' => 'IG reel caption'],
                ],
            ],
        ], $overrides));
    }

    private function fakeHappyPostProvider(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['id' => 42, 'status' => 'published'], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Golden caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Golden caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);
    }

    private function fakeHappyVideoProvider(): void
    {
        Http::fake([
            'drive.usercontent.google.com/*' => fn () => Http::response('fake-media-bytes', 200),
            'upload.postsyncer.com/api/v1/media/upload/file' => Http::sequence()
                ->push(['media' => ['id' => 915]], 201)
                ->push(['media' => ['id' => 916]], 201),
            'postsyncer.com/api/v1/posts' => Http::response(['id' => 42, 'status' => 'published'], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [[
                    'text' => 'FB reel caption',
                    'media' => [['id' => 915]],
                    'cover_image' => ['thumbnail' => ['id' => 916]],
                ]],
                'platforms' => [
                    ['platform' => 'facebook', 'settings' => ['post_type' => 'REELS']],
                    ['platform' => 'instagram', 'settings' => ['post_type' => 'REELS', 'caption' => 'IG reel caption']],
                ],
                'status' => 'PUBLISHED',
            ], 200),
            'postsyncer.com/api/v1/analytics/posts/42' => Http::response([
                'accounts' => [
                    ['platform' => 'facebook', 'account_id' => 100],
                    ['platform' => 'instagram', 'account_id' => 101],
                ],
            ], 200),
        ]);
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private function assertRunStartProgressKeys(array $progress, string $runToken): void
    {
        // Key order is part of the persisted JSON shape after finalize; pin it
        // verbatim so an extraction cannot silently reorder the payload.
        $this->assertSame([
            'state', 'current', 'options', 'version', 'plan_hash',
            'run_token', 'operation_id', 'planned_groups', 'completed_groups',
        ], array_keys($progress));
        $this->assertSame(1, $progress['version']);
        $this->assertIsString($progress['operation_id']);
        $this->assertNotSame('', $progress['operation_id']);
        $this->assertSame($runToken, $progress['run_token']);
        $this->assertIsString($progress['plan_hash']);
        $this->assertNotSame('', $progress['plan_hash']);
        $this->assertIsArray($progress['planned_groups']);
        $this->assertNotSame([], $progress['planned_groups']);
        $this->assertIsArray($progress['completed_groups']);
        $this->assertArrayHasKey('current', $progress);
        $this->assertSame('succeeded', $progress['state']);
    }

    /**
     * @return list<string>
     */
    private function recordedProviderUrls(): array
    {
        return Http::recorded()
            ->map(static fn (array $record): string => $record[0]->url())
            ->all();
    }

    public function test_golden_post_publish_now_is_behavior_identical_after_extraction(): void
    {
        $this->fakeHappyPostProvider();

        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        $post = $this->makePost($workspace);

        $this->postAction->handle(
            $post,
            ['confirm_ask' => false],
            runToken: 'golden-post',
            jobId: 'golden-job-post',
            attempt: 1,
        );

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertNull($post->publish_error);
        $this->assertSame('posted', $post->status);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
        $this->assertIsArray($post->publish_progress);
        $this->assertRunStartProgressKeys($post->publish_progress, 'golden-post');

        $this->assertSame([
            'https://postsyncer.com/api/v1/posts',
            'https://postsyncer.com/api/v1/posts/42',
        ], $this->recordedProviderUrls());

        $this->assertSame(
            ['claim', 'checkpoint', 'checkpoint', 'checkpoint', 'finalize'],
            $this->publishEventStages(),
        );
    }

    public function test_golden_video_publish_now_is_behavior_identical_after_extraction(): void
    {
        $this->fakeHappyVideoProvider();

        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        $video = $this->makeVideo($workspace);

        // Video has no lease columns (D-06 / Pitfall 1): no lease args here.
        $this->videoAction->handle(
            $video,
            ['platforms' => ['facebook', 'instagram'], 'confirm_ask' => false],
            runToken: 'golden-video',
            jobId: 'golden-job-video',
            attempt: 1,
        );

        $video->refresh();
        $this->assertSame('succeeded', $video->publish_state, (string) $video->publish_error);
        $this->assertNull($video->publish_error);
        $this->assertSame('posted', $video->status);
        $this->assertSame('42', $video->postsyncer['groups'][0]['post_id']);
        $this->assertIsArray($video->publish_progress);
        $this->assertRunStartProgressKeys($video->publish_progress, 'golden-video');

        $this->assertSame(7, count($this->recordedProviderUrls()));
        $this->assertSame([
            'https://drive.usercontent.google.com/download?id=video&export=download&confirm=t',
            'https://drive.usercontent.google.com/download?id=cover&export=download&confirm=t',
            'https://upload.postsyncer.com/api/v1/media/upload/file',
            'https://upload.postsyncer.com/api/v1/media/upload/file',
            'https://postsyncer.com/api/v1/posts',
            'https://postsyncer.com/api/v1/posts/42',
            'https://postsyncer.com/api/v1/analytics/posts/42',
        ], $this->recordedProviderUrls());

        $this->assertSame(
            ['claim', 'checkpoint', 'checkpoint', 'checkpoint', 'checkpoint', 'finalize'],
            $this->publishEventStages(),
        );
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private function assertProgressSnapshot(array $progress, string $state, int $completedCount, bool $currentIsNull): void
    {
        $this->assertSame(1, $progress['version']);
        $this->assertSame($state, $progress['state']);
        $this->assertCount($completedCount, $progress['completed_groups']);
        $this->assertSame($currentIsNull, $progress['current'] === null);
        $this->assertIsString($progress['operation_id']);
        $this->assertIsString($progress['plan_hash']);
        $this->assertIsArray($progress['planned_groups']);
        $this->assertNotSame([], $progress['planned_groups']);
    }

    /**
     * @return array{claim: int, checkpoint: int, retry: int, finalize: int}
     */
    private function stageCounts(): array
    {
        $counts = ['claim' => 0, 'checkpoint' => 0, 'retry' => 0, 'finalize' => 0];

        foreach ($this->publishEventStages() as $stage) {
            $this->assertArrayHasKey($stage, $counts);
            $counts[$stage]++;
        }

        return $counts;
    }

    private function assertStandardStageOrder(): void
    {
        $stages = $this->publishEventStages();
        $this->assertSame('claim', $stages[0]);
        $this->assertSame('finalize', $stages[count($stages) - 1]);
        $counts = $this->stageCounts();
        $this->assertGreaterThan(0, $counts['checkpoint']);
        $this->assertSame(0, $counts['retry']);
    }

    private function assertFailureStageOrder(): void
    {
        $stages = $this->publishEventStages();
        $this->assertSame('claim', $stages[0]);
        $this->assertSame('finalize', $stages[count($stages) - 1]);
        $this->assertSame(0, $this->stageCounts()['retry']);
    }

    public function test_golden_post_poll_then_checkpoint_pins_provider_sequence(): void
    {
        $lookups = 0;
        Http::fake(function ($request) use (&$lookups) {
            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                return Http::response(['id' => 42, 'status' => 'queued'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                $lookups++;

                return $lookups === 1
                    ? Http::response(['id' => 42, 'status' => 'PENDING'], 200)
                    : Http::response(['data' => [
                        'id' => 42,
                        'workspace_id' => 15211,
                        'content' => [['text' => 'Golden caption', 'media' => []]],
                        'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                            'post_type' => 'POST', 'caption' => 'Golden caption',
                        ]]],
                        'status' => 'PUBLISHED',
                    ]], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        $post = $this->makePost($workspace);

        $this->postAction->handle(
            $post,
            ['confirm_ask' => false],
            runToken: 'golden-poll-post',
            jobId: 'golden-poll-post-job',
            attempt: 1,
        );

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertNull($post->publish_error);
        $this->assertSame(2, $lookups);
        $this->assertProgressSnapshot($post->publish_progress, 'succeeded', 1, true);
        $this->assertSame([
            'https://postsyncer.com/api/v1/posts',
            'https://postsyncer.com/api/v1/posts/42',
            'https://postsyncer.com/api/v1/posts/42',
        ], $this->recordedProviderUrls());
        $this->assertStandardStageOrder();
    }

    public function test_golden_video_poll_then_checkpoint_pins_provider_sequence(): void
    {
        $lookups = 0;
        Http::fake(function ($request) use (&$lookups) {
            if (str_contains($request->url(), 'drive.usercontent.google.com')) {
                return Http::response('fake-media-bytes', 200);
            }

            if ($request->url() === 'https://upload.postsyncer.com/api/v1/media/upload/file') {
                return Http::response(['media' => ['id' => 915]], 200);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                return Http::response(['id' => 42, 'status' => 'queued'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                $lookups++;

                if ($lookups === 1) {
                    return Http::response(['id' => 42, 'status' => 'PENDING'], 200);
                }

                return Http::response(['data' => [
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'FB reel caption', 'media' => [['id' => 915]]]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'REELS', 'caption' => 'FB reel caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ]], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        $video = $this->makeVideo($workspace, [
            'cover_drive_url' => null,
            'captions' => ['facebook' => 'FB reel caption'],
        ]);

        $this->videoAction->handle(
            $video,
            ['platforms' => ['facebook'], 'confirm_ask' => false],
            runToken: 'golden-poll-video',
            jobId: 'golden-poll-video-job',
            attempt: 1,
        );

        $video->refresh();
        $this->assertSame('succeeded', $video->publish_state, (string) $video->publish_error);
        $this->assertNull($video->publish_error);
        $this->assertSame(2, $lookups);
        $this->assertProgressSnapshot($video->publish_progress, 'succeeded', 1, true);
        $this->assertSame([
            'https://drive.usercontent.google.com/download?id=video&export=download&confirm=t',
            'https://upload.postsyncer.com/api/v1/media/upload/file',
            'https://postsyncer.com/api/v1/posts',
            'https://postsyncer.com/api/v1/posts/42',
            'https://postsyncer.com/api/v1/posts/42',
        ], $this->recordedProviderUrls());
        $this->assertStandardStageOrder();
    }

    public function test_golden_post_null_progress_starts_a_fresh_run(): void
    {
        $this->fakeHappyPostProvider();

        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        $post = $this->makePost($workspace, [
            'publish_state' => 'running',
            'publish_progress' => null,
        ]);

        $this->postAction->handle(
            $post,
            ['confirm_ask' => false],
            runToken: 'golden-null-post',
            jobId: 'golden-null-post-job',
            attempt: 1,
        );

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertNull($post->publish_error);
        $this->assertRunStartProgressKeys($post->publish_progress, 'golden-null-post');
        $this->assertSame([
            'https://postsyncer.com/api/v1/posts',
            'https://postsyncer.com/api/v1/posts/42',
        ], $this->recordedProviderUrls());
        $this->assertStandardStageOrder();
    }

    public function test_golden_video_null_progress_starts_a_fresh_run(): void
    {
        $this->fakeHappyVideoProvider();

        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        $video = $this->makeVideo($workspace, [
            'publish_state' => 'running',
            'publish_progress' => null,
        ]);

        $this->videoAction->handle(
            $video,
            ['platforms' => ['facebook', 'instagram'], 'confirm_ask' => false],
            runToken: 'golden-null-video',
            jobId: 'golden-null-video-job',
            attempt: 1,
        );

        $video->refresh();
        $this->assertSame('succeeded', $video->publish_state, (string) $video->publish_error);
        $this->assertNull($video->publish_error);
        $this->assertRunStartProgressKeys($video->publish_progress, 'golden-null-video');
        $this->assertSame(7, count($this->recordedProviderUrls()));
        $this->assertStandardStageOrder();
    }

    public function test_golden_post_empty_progress_array_fails_closed(): void
    {
        Http::fake();

        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        $post = $this->makePost($workspace, [
            'publish_state' => 'running',
            'publish_progress' => [],
        ]);

        $this->postAction->handle(
            $post,
            ['confirm_ask' => false],
            runToken: 'golden-empty-post',
            jobId: 'golden-empty-post-job',
            attempt: 1,
        );

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('PostSyncer publish progress is invalid', (string) $post->publish_error);
        $this->assertSame('failed', $post->publish_progress['state']);
        Http::assertNothingSent();
        $this->assertFailureStageOrder();
    }

    public function test_golden_video_empty_progress_array_fails_closed(): void
    {
        Http::fake();

        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        $video = $this->makeVideo($workspace, [
            'publish_state' => 'running',
            'publish_progress' => [],
        ]);

        $this->videoAction->handle(
            $video,
            ['platforms' => ['facebook'], 'confirm_ask' => false],
            runToken: 'golden-empty-video',
            jobId: 'golden-empty-video-job',
            attempt: 1,
        );

        $video->refresh();
        $this->assertSame('failed', $video->publish_state);
        $this->assertStringContainsString('PostSyncer publish progress is invalid', (string) $video->publish_error);
        $this->assertSame('failed', $video->publish_progress['state']);
        Http::assertNothingSent();
        $this->assertFailureStageOrder();
    }

    public function test_golden_post_plan_drift_recovers_from_stored_payload_snapshot(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        $post = $this->makePost($workspace, ['captions' => ['facebook' => 'Original caption']]);
        $changed = false;

        Http::fake(function ($request) use ($post, &$changed) {
            if ($request->url() === 'https://postsyncer.com/api/v1/posts' && ! $changed) {
                Post::query()->whereKey($post->id)->update([
                    'captions' => ['facebook' => 'Changed caption'],
                ]);
                $changed = true;

                return Http::response(['id' => 42, 'status' => 'published'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                return Http::response([
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Original caption', 'media' => []]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'Original caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $this->postAction->handle($post, ['confirm_ask' => false]);
        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('changed while', (string) $post->publish_error);
        $this->assertNull($post->postsyncer);
        $this->assertProgressSnapshot($post->publish_progress, 'failed', 1, true);

        $this->postAction->recoverPlanDrift($post);
        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('posted', $post->status);
        $this->assertNull($post->publish_error);
        $this->assertTrue($post->publish_progress['plan_drift_recovered']);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
        $this->assertSame([
            'https://postsyncer.com/api/v1/posts',
            'https://postsyncer.com/api/v1/posts/42',
            'https://postsyncer.com/api/v1/posts/42',
        ], $this->recordedProviderUrls());
        $this->assertStandardStageOrder();
    }

    public function test_golden_video_plan_drift_recovers_from_stored_payload_snapshot(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        $video = $this->makeVideo($workspace, [
            'cover_drive_url' => null,
            'captions' => ['facebook' => 'Original caption'],
        ]);
        $changed = false;

        Http::fake(function ($request) use ($video, &$changed) {
            if (str_contains($request->url(), 'drive.usercontent.google.com')) {
                return Http::response('fake-media-bytes', 200);
            }

            if ($request->url() === 'https://upload.postsyncer.com/api/v1/media/upload/file') {
                return Http::response(['media' => ['id' => 915]], 200);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts' && ! $changed) {
                Video::query()->whereKey($video->id)->update([
                    'captions' => ['facebook' => 'Changed caption'],
                ]);
                $changed = true;

                return Http::response(['id' => 42, 'status' => 'published'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                return Http::response([
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Original caption', 'media' => [['id' => 915]]]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'REELS', 'caption' => 'Original caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $this->videoAction->handle($video, ['platforms' => ['facebook'], 'confirm_ask' => false]);
        $video->refresh();
        $this->assertSame('failed', $video->publish_state);
        $this->assertStringContainsString('changed while', (string) $video->publish_error);
        $this->assertNull($video->postsyncer);
        $this->assertProgressSnapshot($video->publish_progress, 'failed', 1, true);

        $this->videoAction->recoverPlanDrift($video);
        $video->refresh();
        $this->assertSame('succeeded', $video->publish_state);
        $this->assertSame('posted', $video->status);
        $this->assertNull($video->publish_error);
        $this->assertTrue($video->publish_progress['plan_drift_recovered']);
        $this->assertSame('42', $video->postsyncer['groups'][0]['post_id']);
        $this->assertSame([
            'https://drive.usercontent.google.com/download?id=video&export=download&confirm=t',
            'https://upload.postsyncer.com/api/v1/media/upload/file',
            'https://postsyncer.com/api/v1/posts',
            'https://postsyncer.com/api/v1/posts/42',
            'https://postsyncer.com/api/v1/posts/42',
        ], $this->recordedProviderUrls());
        $this->assertStandardStageOrder();
    }

    public function test_golden_post_uncertain_create_reconciliation_does_not_replay_create(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'gateway timeout'], 500),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        $post = $this->makePost($workspace, ['captions' => ['facebook' => 'Scheduled caption']]);
        $options = [
            'when' => '2026-08-26T09:12:00+06:00',
            'confirm_ask' => false,
        ];

        $this->postAction->handle($post, $options);
        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertNotNull($post->publish_progress['current']);
        $this->assertSame([
            'https://postsyncer.com/api/v1/posts',
        ], $this->recordedProviderUrls());

        Http::fake([
            'postsyncer.com/api/v1/posts/99' => Http::response([
                'id' => 99,
                'workspace_id' => 15211,
                'content' => [['text' => 'Scheduled caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Scheduled caption',
                ]]],
                'status' => 'SCHEDULED',
                'scheduled_at' => '2026-08-26T09:12:00+06:00',
            ], 200),
        ]);

        $this->postAction->reconcile($post, 99);
        $post->refresh();
        $this->assertNull($post->publish_progress['current']);
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertSame('99', $post->publish_progress['completed_groups'][0]['post_id']);
        $this->assertSame(['https://postsyncer.com/api/v1/posts/99'], $this->recordedProviderUrls());

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'must not create again'], 500),
        ]);

        $this->postAction->handle($post, $options);
        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('scheduled', $post->status);
        $this->assertNull($post->publish_error);
        $this->assertProgressSnapshot($post->publish_progress, 'succeeded', 1, true);
        Http::assertNothingSent();
    }

    public function test_golden_post_legacy_missing_account_checkpoint_reuses_registered_media(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [['id' => 999]],
                'count_stored' => 1,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::response(['id' => 42, 'status' => 'published'], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Golden caption', 'media' => [['id' => 915]]]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Golden caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        PostsyncerConfig::write($workspace, [
            'languages' => ['bangla' => ['platforms' => ['facebook' => ['account_id' => null]]]],
        ]);
        $post = $this->makePost($workspace, [
            'image_drive_urls' => ['https://drive.google.com/file/d/image/view'],
        ]);

        // Public freezePlan() supplies the group key for the legacy fixture —
        // no reflection on private Action internals in this permanent suite.
        $frozen = $this->postAction->freezePlan(
            $post,
            PostsyncerConfig::fromWorkspace($workspace),
            ['confirm_ask' => false],
        );
        $legacyKey = $frozen['groups'][0]['group_key'];
        $mediaUrls = (new PostPublishPlanner(new MediaUrlResolver))
            ->plan($post, PostsyncerConfig::fromWorkspace($workspace), ['confirm_ask' => false])[0]->mediaUrls;

        PostsyncerConfig::write($workspace, [
            'languages' => ['bangla' => ['platforms' => ['facebook' => ['account_id' => 100]]]],
        ]);
        $post->forceFill([
            'publish_state' => 'failed',
            'publish_error' => 'PostSyncer create outcome is uncertain. Reconcile PostSyncer before retrying. No account id mapped for platform facebook.',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-1',
                'run_token' => 'run-1',
                'options' => ['when' => null, 'confirm_ask' => false],
                'plan_hash' => 'legacy-plan',
                'planned_groups' => [['index' => 0, 'group_key' => $legacyKey]],
                'completed_groups' => [],
                'current' => [
                    'index' => 0,
                    'group_key' => $legacyKey,
                    'phase' => 'creating',
                    'idempotency_key' => 'legacy-request',
                    'media_ids' => [915],
                    'media_urls' => $mediaUrls,
                ],
                'state' => 'uncertain',
            ],
        ])->save();
        $this->assertTrue(LegacyPublishProgress::isMissingAccountFailure(
            $post->publish_error,
            $post->publish_progress,
        ));

        $this->postAction->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertNull($post->publish_error);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
        $this->assertProgressSnapshot($post->publish_progress, 'succeeded', 1, true);
        $this->assertSame([
            'https://postsyncer.com/api/v1/posts',
            'https://postsyncer.com/api/v1/posts/42',
        ], $this->recordedProviderUrls());
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/media/upload/url'));
        $this->assertStandardStageOrder();
    }

    public function test_golden_video_legacy_missing_account_repair_retries_after_mapping_fix(): void
    {
        $ready = false;
        Http::fake(function ($request) use (&$ready) {
            if (! $ready) {
                return Http::response(['message' => 'Unexpected request'], 500);
            }

            if (str_contains($request->url(), 'drive.usercontent.google.com')) {
                return Http::response('fake-media-bytes', 200);
            }

            if ($request->url() === 'https://upload.postsyncer.com/api/v1/media/upload/file') {
                return Http::response(['media' => ['id' => 915]], 200);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                return Http::response(['id' => 42, 'status' => 'published'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                return Http::response([
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'FB reel caption', 'media' => [['id' => 915]]]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'REELS', 'caption' => 'FB reel caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        PostsyncerConfig::write($workspace, [
            'languages' => ['bangla' => ['platforms' => ['facebook' => ['account_id' => null]]]],
        ]);
        $video = $this->makeVideo($workspace, [
            'cover_drive_url' => null,
            'captions' => ['facebook' => 'FB reel caption'],
        ]);
        $options = ['platforms' => ['facebook'], 'confirm_ask' => false];

        $this->videoAction->handle($video, $options);
        $video->refresh();
        $this->assertSame('failed', $video->publish_state);
        $this->assertStringContainsString('No account id mapped', (string) $video->publish_error);
        $this->assertSame('failed', $video->publish_progress['state']);
        $this->assertNull($video->publish_progress['current']);
        $this->assertTrue($video->canRetryPublish());
        // No media was registered before the mapping failure, so current is
        // null and the legacy checkpoint repair helper does not claim it;
        // the ordinary retryable-failure path drives the successful re-run.
        $this->assertFalse(LegacyPublishProgress::isMissingAccountFailure(
            $video->publish_error,
            $video->publish_progress,
        ));
        Http::assertNothingSent();

        PostsyncerConfig::write($workspace, [
            'languages' => ['bangla' => ['platforms' => ['facebook' => ['account_id' => 100]]]],
        ]);
        $ready = true;

        $this->videoAction->handle($video, $options);
        $video->refresh();
        $this->assertSame('succeeded', $video->publish_state);
        $this->assertNull($video->publish_error);
        $this->assertSame('42', $video->postsyncer['groups'][0]['post_id']);
        $this->assertProgressSnapshot($video->publish_progress, 'succeeded', 1, true);
        $this->assertSame([
            'https://drive.usercontent.google.com/download?id=video&export=download&confirm=t',
            'https://upload.postsyncer.com/api/v1/media/upload/file',
            'https://postsyncer.com/api/v1/posts',
            'https://postsyncer.com/api/v1/posts/42',
        ], $this->recordedProviderUrls());
        $this->assertStandardStageOrder();
    }
}
