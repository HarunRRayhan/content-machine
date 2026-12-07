<?php

namespace Tests\Unit\Actions\Postsyncer;

use App\Actions\Postsyncer\EnqueueVideoPublishAction;
use App\Actions\Postsyncer\PublishPostAction;
use App\Actions\Postsyncer\PublishVideoAction;
use App\Data\Postsyncer\PublishGroupData;
use App\Jobs\PublishPostGroupJob;
use App\Jobs\PublishVideoAggregateJob;
use App\Jobs\PublishVideoGroupJob;
use App\Jobs\PublishVideoJob;
use App\Models\PublishEvent;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\LinkResolution\PublicUrlGuard;
use App\Support\Postsyncer\MediaUrlResolver;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\VideoPublishPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ReflectionMethod;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

/**
 * PUB-04 video tracer: one parent, one child, one row, one final write (D-16/D-17).
 */
class PublishVideoFanoutTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    private PublishVideoAction $action;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(PublicUrlGuard::class, new PublicUrlGuard(fn (): array => [['ip' => '142.250.0.1']]));
        Http::fake(['drive.usercontent.google.com/*' => fn () => Http::response('fake-media-bytes', 200)]);

        // Direct construction is a locked compatibility contract (D-20).
        $this->action = new PublishVideoAction(new VideoPublishPlanner(new MediaUrlResolver));
        $this->fakePublishChannel();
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
                    ],
                ],
            ],
            'post_types' => [
                'platforms' => ['facebook' => ['reel' => 'on']],
                'overrides' => [],
            ],
        ]);
    }

    /**
     * Mirror the shape EnqueueVideoPublishAction writes before dispatching.
     */
    private function makeVideo(Workspace $workspace, string $runToken): Video
    {
        return Video::factory()->for($workspace)->create([
            'status' => 'recorded',
            'publish_state' => 'queued',
            'language' => 'bn',
            'video_drive_url' => 'https://drive.google.com/file/d/video/view',
            'cover_drive_url' => 'https://drive.google.com/file/d/cover/view',
            'captions' => [
                'main' => ['facebook' => ['caption' => 'FB reel caption']],
            ],
            'postsyncer' => ['last_error' => 'older-run'],
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'video-fanout-op-1',
                'run_token' => $runToken,
                'options' => ['confirm_ask' => false, 'platforms' => ['facebook']],
                'plan_hash' => null,
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'queued',
            ],
        ]);
    }

    private function fakeHappyVideoProvider(): void
    {
        Http::fake([
            'drive.usercontent.google.com/*' => fn () => Http::response('fake-media-bytes', 200),
            'upload.postsyncer.com/api/v1/media/upload/file' => Http::sequence()
                ->push(['media' => ['id' => 915]], 201)
                ->push(['media' => ['id' => 916]], 201),
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'published',
            ], 201),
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
                ],
                'status' => 'PUBLISHED',
            ], 200),
            'postsyncer.com/api/v1/analytics/posts/42' => Http::response([
                'accounts' => [
                    ['platform' => 'facebook', 'account_id' => 100],
                ],
            ], 200),
        ]);
    }

    public function test_video_one_group_fans_out_and_parent_finalizes_once(): void
    {
        $this->fakeHappyVideoProvider();
        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        $runToken = 'video-fanout-run-1';
        $video = $this->makeVideo($workspace, $runToken);
        $options = ['platforms' => ['facebook'], 'confirm_ask' => false];

        Queue::fake();

        $this->action->fanOut($video, $options, $runToken, 'parent-job-1', 1);

        Queue::assertPushed(PublishVideoGroupJob::class, 1);
        $pushed = collect(Queue::pushed(PublishVideoGroupJob::class))->first();
        $data = $pushed->group;

        $this->assertInstanceOf(PublishGroupData::class, $data);
        $this->assertSame('video', $data->subjectType);
        $this->assertSame((int) $video->getKey(), $data->subjectId);
        $this->assertSame(0, $data->slot);
        $this->assertSame(1, $data->sequence);
        $this->assertSame('postsyncer', $data->provider);
        $this->assertSame($runToken, $data->runToken);
        $this->assertIsString($data->leaseToken);
        $this->assertSame('video-fanout-op-1', $data->operationId);
        $this->assertSame($data->toArray(), PublishGroupData::fromArray($data->toArray())->toArray());

        // Exactly one video group row with its own run/lease tokens.
        $this->assertSame(1, DB::table('publish_groups')
            ->where('subject_type', 'video')
            ->where('subject_id', $video->getKey())
            ->count());
        $row = DB::table('publish_groups')->first();
        $this->assertSame('video', $row->subject_type);
        $this->assertSame(0, (int) $row->slot);
        $this->assertSame(1, (int) $row->sequence);
        $this->assertSame('postsyncer', $row->provider);
        $this->assertSame($runToken, $row->run_token);
        $this->assertSame($data->leaseToken, $row->lease_token);
        $this->assertSame('running', $row->state);

        // Child settles only its row; the parent writes the final transition.
        $this->action->handleGroup($pushed->video->fresh(), $data, 'child-job-1', 1);

        $this->assertSame('succeeded', DB::table('publish_groups')->first()->state);

        $fresh = $video->fresh();
        $this->action->aggregate(
            $fresh,
            $fresh->publish_progress,
            $options,
            $runToken,
            'video-fanout-op-1',
            'parent-job-1',
            1,
        );

        $fresh->refresh();
        $this->assertSame('succeeded', $fresh->publish_state);
        $this->assertSame('42', $fresh->postsyncer['groups'][0]['post_id']);
        // Video finalization merges into the existing postsyncer attribute.
        $this->assertSame('older-run', $fresh->postsyncer['last_error']);
        $this->assertSame(1, PublishEvent::query()
            ->where('publishable_type', Video::class)
            ->where('publishable_id', $fresh->getKey())
            ->where('stage', 'finalize')
            ->count());
        $this->assertSame('succeeded', PublishEvent::query()
            ->where('stage', 'finalize')
            ->first()->payload['outcome']);
    }

    public function test_video_fan_out_dispatches_the_aggregate_continuation(): void
    {
        $this->fakeHappyVideoProvider();
        $workspace = Workspace::factory()->create();
        $this->configureVideoWorkspace($workspace);
        $runToken = 'video-aggregate-run-1';
        $video = $this->makeVideo($workspace, $runToken);
        $options = ['platforms' => ['facebook'], 'confirm_ask' => false];

        Queue::fake();

        $this->action->fanOut($video, $options, $runToken, 'parent-job-1', 1);

        // The parent continuation is dispatched after the children...
        Queue::assertPushed(PublishVideoAggregateJob::class, 1);
        $this->assertSame('running', $video->fresh()->publish_state);

        // ...and every settled child pokes it again (unique per subject+run).
        // In production the continuation's lock is released when it runs;
        // release it here so the child's poke is observable.
        Queue::releaseUniqueJobLocks();
        $data = collect(Queue::pushed(PublishVideoGroupJob::class))->first()->group;
        $this->action->handleGroup($video->fresh(), $data, 'child-job-1', 1);

        Queue::assertPushed(PublishVideoAggregateJob::class, 2);

        // Delivered twice, the continuation finalizes exactly once.
        $continuation = collect(Queue::pushed(PublishVideoAggregateJob::class))->last();
        $continuation->handle($this->action);
        $continuation->handle($this->action);

        $fresh = $video->fresh();
        $this->assertSame('succeeded', $fresh->publish_state);
        $this->assertSame('42', $fresh->postsyncer['groups'][0]['post_id']);
        $this->assertSame(1, PublishEvent::query()
            ->where('publishable_type', Video::class)
            ->where('publishable_id', $fresh->getKey())
            ->where('stage', 'finalize')
            ->count());
    }

    public function test_video_child_does_not_write_lease_columns(): void
    {
        $source = (string) file_get_contents(base_path('app/Jobs/PublishVideoGroupJob.php'));

        $this->assertStringNotContainsString('finalizeSuccess', $source);
        $this->assertStringNotContainsString('publish_lease_id', $source);
        $this->assertStringNotContainsString('publish_claimed_at', $source);
        $this->assertStringContainsString('handleGroup', $source);
        $this->assertStringContainsString("':group:'", $source);
        $this->assertStringContainsString("':run:'", $source);
        $this->assertFalse(Schema::hasColumn('videos', 'publish_lease_id'));
        $this->assertFalse(Schema::hasColumn('videos', 'publish_claimed_at'));
    }

    public function test_legacy_video_job_keeps_the_synchronous_path(): void
    {
        $video = Video::factory()->create();
        $job = new PublishVideoJob($video, ['confirm_ask' => false]);

        $this->assertFalse($job->fanOut);

        $legacy = unserialize(serialize(new PublishVideoJob($video, [], 'legacy-run')));
        $this->assertInstanceOf(PublishVideoJob::class, $legacy);
        $this->assertFalse($legacy->fanOut);
        $this->assertSame('video:'.$video->getKey().':run:legacy-run', $legacy->uniqueId());
    }

    public function test_handle_signature_and_direct_constructor_are_unchanged(): void
    {
        $handle = new ReflectionMethod(PublishVideoAction::class, 'handle');
        $this->assertSame(
            ['video', 'options', 'runToken', 'jobId', 'attempt'],
            array_map(static fn ($parameter): string => $parameter->getName(), $handle->getParameters()),
        );

        $constructor = new ReflectionMethod(PublishVideoAction::class, '__construct');
        $this->assertSame(
            ['planner', 'recorder', 'postsyncerClient'],
            array_map(static fn ($parameter): string => $parameter->getName(), $constructor->getParameters()),
        );
    }

    public function test_new_video_enqueue_dispatches_fanout_job(): void
    {
        Queue::fake();

        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, [
            'publish_enabled' => true,
            'video_publish_enabled' => true,
            'api_key' => 'test-api-key',
            'default_language' => 'bangla',
            'languages' => [
                'bangla' => ['workspace_id' => '15211', 'platforms' => []],
            ],
        ]);
        $video = Video::factory()->for($workspace)->create([
            'status' => 'recorded',
        ]);

        (new EnqueueVideoPublishAction)->handle($video, $workspace, [
            'platforms' => ['facebook'],
            'confirm_ask' => false,
        ]);

        Queue::assertPushed(PublishVideoJob::class, function (PublishVideoJob $job): bool {
            return $job->fanOut === true && $job->runToken !== null;
        });
    }

    public function test_video_fanout_matches_post_shape(): void
    {
        // Both paths hand the same typed DTO to a child that never finalizes
        // the subject; only the parent writes publish_state (D-16/D-17).
        foreach ([
            [PublishVideoGroupJob::class, 'app/Jobs/PublishVideoGroupJob.php'],
            [PublishPostGroupJob::class, 'app/Jobs/PublishPostGroupJob.php'],
        ] as [$childClass, $path]) {
            $constructor = new ReflectionMethod($childClass, '__construct');
            $groupParams = array_values(array_filter(
                $constructor->getParameters(),
                static fn ($parameter): bool => $parameter->getName() === 'group',
            ));
            $this->assertCount(1, $groupParams);
            $this->assertSame(PublishGroupData::class, (string) $groupParams[0]->getType());

            $source = (string) file_get_contents(base_path($path));
            $this->assertStringNotContainsString('finalizeSuccess', $source);
            $this->assertStringContainsString('handleGroup', $source);
        }

        // Both parents expose the same trio and share the same order-
        // independent aggregation predicate over completed group rows.
        foreach ([PublishVideoAction::class, PublishPostAction::class] as $actionClass) {
            $methods = array_map(
                static fn ($method): string => $method->getName(),
                (new ReflectionClass($actionClass))->getMethods(ReflectionMethod::IS_PUBLIC),
            );
            foreach (['fanOut', 'handleGroup', 'aggregate'] as $method) {
                $this->assertContains($method, $methods);
            }

            $instance = $actionClass === PublishVideoAction::class
                ? $this->action
                : (new ReflectionClass($actionClass))->newInstanceWithoutConstructor();

            $predicate = new ReflectionMethod($actionClass, 'allPlannedGroupsCompleted');
            $pending = [
                'planned_groups' => [
                    ['index' => 0, 'group_key' => 'slot-0'],
                    ['index' => 1, 'group_key' => 'slot-1'],
                ],
                'completed_groups' => [
                    ['index' => 1, 'group_key' => 'slot-1', 'post_id' => '2'],
                ],
                'current' => null,
            ];
            $settled = $pending;
            $settled['completed_groups'][] = ['index' => 0, 'group_key' => 'slot-0', 'post_id' => '1'];

            $this->assertFalse($predicate->invoke($instance, $pending));
            $this->assertTrue($predicate->invoke($instance, $settled));
        }
    }
}
