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
 * The exactly two ARCH-04 invariants (D-18): duplicate delivery after
 * success, and fail-closed plan-hash drift. Both are pinned on post and video
 * paths; Plans 02-03 re-run these names unchanged after each extraction.
 * No lease-expiry / run-token / idempotency-key suites belong here.
 */
class PublishInvariantsTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    private const POST_DRIFT_MESSAGE = 'The post changed while the PostSyncer publish was running. Retry requires a new publish plan.';

    private const VIDEO_DRIFT_MESSAGE = 'The video changed while the PostSyncer publish was running. Retry requires a new publish plan.';

    private PublishPostAction $postAction;

    private PublishVideoAction $videoAction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->postAction = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
        $this->videoAction = new PublishVideoAction(new VideoPublishPlanner(new MediaUrlResolver));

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
            'captions' => ['facebook' => 'Publish once'],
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
                'content' => [['text' => 'Publish once', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Publish once',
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

    public function test_duplicate_delivery_after_success_does_not_publish_again_or_mark_failure(): void
    {
        $this->fakeHappyPostProvider();

        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        $post = $this->makePost($workspace);

        $this->postAction->handle($post, ['confirm_ask' => false]);
        $this->assertSame('succeeded', $post->refresh()->publish_state);

        // A replayed delivery must never reach a provider: a 500 here would
        // flip a successful publish to failed if the guard were missing.
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'must not publish'], 500),
        ]);
        $this->postAction->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('posted', $post->status);
        $this->assertNull($post->publish_error);
        $this->assertCount(1, $post->postsyncer['groups']);
        Http::assertNothingSent();
    }

    public function test_duplicate_delivery_after_success_does_not_publish_again_or_mark_failure_on_video(): void
    {
        $this->fakeHappyVideoProvider();

        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        $video = $this->makeVideo($workspace);

        $this->videoAction->handle($video, ['platforms' => ['facebook', 'instagram'], 'confirm_ask' => false]);
        $this->assertSame('succeeded', $video->refresh()->publish_state);

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'must not publish'], 500),
        ]);
        $this->videoAction->handle($video, ['platforms' => ['facebook', 'instagram'], 'confirm_ask' => false]);

        $video->refresh();
        $this->assertSame('succeeded', $video->publish_state);
        $this->assertSame('posted', $video->status);
        $this->assertCount(1, $video->postsyncer['groups']);
        Http::assertNothingSent();
    }

    public function test_duplicate_delivery_after_success_with_no_groups_stays_a_no_op(): void
    {
        Http::fake();

        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        // Absent postsyncer data: the top-level guard's group check is false,
        // but claimPost() still refuses a terminal succeeded row.
        $post = $this->makePost($workspace, [
            'status' => 'posted',
            'publish_state' => 'succeeded',
        ]);

        $this->postAction->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('posted', $post->status);
        $this->assertNull($post->postsyncer);
        Http::assertNothingSent();
    }

    public function test_duplicate_delivery_after_success_with_empty_groups_stays_a_no_op_on_video(): void
    {
        Http::fake();

        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        $video = $this->makeVideo($workspace, [
            'status' => 'posted',
            'publish_state' => 'succeeded',
            'postsyncer' => ['groups' => []],
        ]);

        $this->videoAction->handle($video, ['platforms' => ['facebook'], 'confirm_ask' => false]);

        $video->refresh();
        $this->assertSame('succeeded', $video->publish_state);
        $this->assertSame('posted', $video->status);
        $this->assertSame(['groups' => []], $video->postsyncer);
        Http::assertNothingSent();
    }

    public function test_plan_drift_fails_closed_before_progress_write(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        $post = $this->makePost($workspace, ['captions' => ['facebook' => 'Original caption']]);
        $mutated = false;

        // Mutate between plan creation and assertPlanUnchanged(), at the
        // run-start progress write. Mutating during create instead reaches a
        // different fail-closed site ("external groups were not finalized")
        // and would not pin the named plan-hash message.
        Post::saved(function (Post $model) use ($post, &$mutated): void {
            if (! $mutated
                && $model->getKey() === $post->getKey()
                && is_array($model->publish_progress)
                && is_string($model->publish_progress['plan_hash'] ?? null)) {
                $mutated = true;
                $model->forceFill(['captions' => ['facebook' => 'Changed caption']])->save();
            }
        });

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'must not publish'], 500),
        ]);

        $this->postAction->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertTrue($mutated);
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame(self::POST_DRIFT_MESSAGE, $post->publish_error);
        $this->assertNull($post->postsyncer);
        // The hash check runs before any provider create or group checkpoint:
        // the run-start progress stands, with no completed group or recovery.
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertSame([], $post->publish_progress['completed_groups']);
        $this->assertNull($post->publish_progress['current']);
        $this->assertArrayNotHasKey('plan_drift_recovered', $post->publish_progress);
        Http::assertNothingSent();
    }

    public function test_plan_drift_fails_closed_before_progress_write_on_video(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        $video = $this->makeVideo($workspace, ['captions' => ['facebook' => 'Original caption']]);
        $mutated = false;

        Video::saved(function (Video $model) use ($video, &$mutated): void {
            if (! $mutated
                && $model->getKey() === $video->getKey()
                && is_array($model->publish_progress)
                && is_string($model->publish_progress['plan_hash'] ?? null)) {
                $mutated = true;
                $model->forceFill(['captions' => ['facebook' => 'Changed caption']])->save();
            }
        });

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'must not publish'], 500),
        ]);

        $this->videoAction->handle($video, ['platforms' => ['facebook'], 'confirm_ask' => false]);

        $video->refresh();
        $this->assertTrue($mutated);
        $this->assertSame('failed', $video->publish_state);
        $this->assertSame(self::VIDEO_DRIFT_MESSAGE, $video->publish_error);
        $this->assertNull($video->postsyncer);
        $this->assertSame('failed', $video->publish_progress['state']);
        $this->assertSame([], $video->publish_progress['completed_groups']);
        $this->assertNull($video->publish_progress['current']);
        $this->assertArrayNotHasKey('plan_drift_recovered', $video->publish_progress);
        Http::assertNothingSent();
    }
}
