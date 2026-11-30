<?php

namespace Tests\Unit\Actions\Postsyncer;

use App\Actions\Postsyncer\PublishPostAction;
use App\Actions\Postsyncer\PublishVideoAction;
use App\Models\Post;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\LinkResolution\PublicUrlGuard;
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
}
