<?php

namespace Tests\Feature\Socialreins;

use App\Actions\Postsyncer\PublishVideoAction;
use App\Actions\Socialreins\EnqueueSocialreinsPublishAction;
use App\Actions\Socialreins\PublishToSocialreinsAction;
use App\Models\SocialreinsGroup;
use App\Models\Video;
use App\Models\VideoSeries;
use App\Models\Workspace;
use App\Support\Postsyncer\MediaUrlResolver;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\VideoPublishPlanner;
use App\Support\Socialreins\SocialreinsConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakesPublicDns;
use Tests\TestCase;

/** A video of a series goes in the series' SocialReins list; the list never stops the video. */
class SocialreinsSeriesListTest extends TestCase
{
    use FakesPublicDns, RefreshDatabase;

    private const GROUPS = 'brain.test/v1/post-groups';

    private const LISTS = 'brain.test/v1/lists';

    private const EN_SET = '11111111-1111-4111-8111-111111111111';

    private const LIST = 'cccccccc-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolveHostsTo();
    }

    private function workspace(bool $socialreins = true): Workspace
    {
        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'publish_enabled' => true,
            'video_publish_enabled' => true,
            'languages' => ['english' => ['workspace_id' => '15211', 'platforms' => [
                'facebook' => ['account_id' => 100, 'handle' => '@harun'],
                'youtube' => ['account_id' => 101, 'handle' => '@harun.yt'],
            ]]],
            'post_types' => ['platforms' => ['facebook' => ['reel' => 'on'], 'youtube' => ['reel' => 'on']]],
        ]);
        SocialreinsConfig::write($workspace, [
            'publish_driver' => $socialreins ? 'socialreins' : 'postsyncer',
            'base_url' => 'https://brain.test/v1',
            'default_language' => 'english',
            'languages' => ['english' => ['set_id' => self::EN_SET, 'token' => 'sr_set_live_english']],
        ]);

        return $workspace->fresh();
    }

    private function series(Workspace $workspace, ?string $listId = null): VideoSeries
    {
        $series = VideoSeries::query()->create(['workspace_id' => $workspace->id, 'slug' => 'vpn', 'title' => 'VPN basics']);

        if ($listId !== null) {
            $series->forceFill(['socialreins_lists' => [self::EN_SET => ['list_id' => $listId, 'generation' => 1]]])->save();
        }

        return $series;
    }

    private function video(Workspace $workspace, ?VideoSeries $series = null, ?int $part = null): Video
    {
        return Video::factory()->for($workspace)->declaresSeries()->create([
            'language' => 'en',
            'captions' => ['facebook' => 'Reel', 'youtube' => "Title\nAbout"],
            'video_drive_url' => 'https://drive.google.com/file/d/vid/view',
            'series_id' => $series?->id,
            'series_part' => $part,
        ]);
    }

    private function groupResponse(string $groupId = 'aaaaaaaa-0000-4000-8000-000000000001'): array
    {
        return [
            'group_id' => $groupId,
            'expected_targets' => 2,
            'posts' => array_map(fn (string $platform, int $i): array => [
                'id' => "{$groupId}-post-{$i}", 'platform' => $platform, 'status' => 'scheduled', 'error' => null, 'targets' => [],
            ], ['facebook', 'youtube'], [0, 1]),
        ];
    }

    private function listBody(array $items = []): array
    {
        return ['id' => self::LIST, 'social_set_id' => self::EN_SET, 'name' => 'VPN basics', 'items' => $items, 'playlists' => []];
    }

    private function publish(Video $video): Video
    {
        Queue::fake();
        app(EnqueueSocialreinsPublishAction::class)->handle($video, $video->workspace, ['platforms' => ['facebook', 'youtube']]);
        app(PublishToSocialreinsAction::class)->handle($video, ['platforms' => ['facebook', 'youtube']]);

        return $video->fresh();
    }

    /** @return list<Request> */
    private function posted(string $path): array
    {
        return Http::recorded()->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), $path))->values()->all();
    }

    public function test_the_first_video_of_a_series_makes_the_list_and_later_ones_reuse_it(): void
    {
        $this->fakeHttp([
            self::LISTS => Http::response($this->listBody(), 201),
            self::LISTS.'/'.self::LIST => Http::response($this->listBody([
                ['post_id' => 'aaaaaaaa-0000-4000-8000-000000000001-post-0', 'position' => 1],
                ['post_id' => 'aaaaaaaa-0000-4000-8000-000000000001-post-1', 'position' => 2],
            ])),
            self::GROUPS => Http::sequence()
                ->push($this->groupResponse(), 201)
                ->push($this->groupResponse('aaaaaaaa-0000-4000-8000-000000000002'), 201),
            self::GROUPS.'/*' => Http::response(['error' => 'not_found'], 404),
        ]);
        $workspace = $this->workspace();
        $series = $this->series($workspace);

        // Part 4 is the first one published since lists: parts 1 to 3 are not added.
        $first = $this->publish($this->video($workspace, $series, 4));
        $second = $this->publish($this->video($workspace, $series, 5));

        $this->assertSame('scheduled', $first->status);
        $this->assertSame('scheduled', $second->status);
        $this->assertCount(1, $this->posted('/lists'));
        [$one, $two] = $this->posted('/post-groups');
        $this->assertSame(self::LIST, $one['list_id']);
        $this->assertArrayNotHasKey('position', $one->data());
        $this->assertSame(self::LIST, $two['list_id']);
        // Part 5 follows part 4, the only part in the list: appended, not sent to position 5.
        $this->assertArrayNotHasKey('position', $two->data());
        $this->assertSame(self::LIST, $series->fresh()->socialreins_lists[self::EN_SET]['list_id']);
    }

    public function test_a_video_without_a_series_never_touches_lists(): void
    {
        $this->fakeHttp([self::GROUPS => Http::response($this->groupResponse(), 201)]);
        $workspace = $this->workspace();

        $this->publish($this->video($workspace));

        $this->assertSame([], $this->posted('/lists'));
        $this->assertArrayNotHasKey('list_id', $this->posted('/post-groups')[0]->data());
    }

    public function test_a_list_that_cannot_be_made_does_not_stop_the_video_and_the_next_video_tries_again(): void
    {
        $this->fakeHttp([
            self::LISTS => Http::sequence()->push(['error' => 'internal'], 500)->push($this->listBody(), 201),
            self::GROUPS => Http::sequence()
                ->push($this->groupResponse(), 201)
                ->push($this->groupResponse('aaaaaaaa-0000-4000-8000-000000000002'), 201),
        ]);
        $workspace = $this->workspace();
        $series = $this->series($workspace);

        $first = $this->publish($this->video($workspace, $series, 1));

        $this->assertSame('scheduled', $first->status);
        $this->assertNull($first->publish_error);
        $this->assertArrayNotHasKey('list_id', $this->posted('/post-groups')[0]->data());
        $this->assertStringContainsString('500', $series->fresh()->socialreins_lists[self::EN_SET]['error']);

        $this->publish($this->video($workspace, $series, 2));

        $this->assertSame(self::LIST, $this->posted('/post-groups')[1]['list_id']);
        $this->assertNull($series->fresh()->socialreins_lists[self::EN_SET]['error']);
    }

    public function test_a_group_brain_refuses_over_its_list_is_sent_again_without_the_list_under_a_new_key(): void
    {
        $this->fakeHttp([
            // Brain could not be asked about the stored list, so the group names it.
            self::LISTS.'/'.self::LIST => Http::response(['error' => 'internal'], 500),
            self::GROUPS => Http::sequence()
                ->push(['error' => 'not_found'], 404)
                ->push($this->groupResponse(), 201),
        ]);
        $workspace = $this->workspace();
        $series = $this->series($workspace, self::LIST);
        $video = $this->video($workspace, $series, 3);

        $published = $this->publish($video);

        $this->assertSame('scheduled', $published->status);
        [$withList, $without] = $this->posted('/post-groups');
        $this->assertSame(self::LIST, $withList['list_id']);
        $this->assertArrayNotHasKey('list_id', $without->data());
        $this->assertArrayNotHasKey('position', $without->data());
        $this->assertSame(array_diff_key($withList->data(), ['list_id' => true]), $without->data());
        $this->assertStringEndsWith(':english:1', $withList->header('Idempotency-Key')[0]);
        $this->assertStringEndsWith(':english:2', $without->header('Idempotency-Key')[0]);
        $this->assertSame(
            [SocialreinsGroup::REJECTED, SocialreinsGroup::CREATED],
            SocialreinsGroup::query()->orderBy('sequence')->pluck('state')->all(),
        );
        $this->assertStringContainsString($video->human_id, $series->fresh()->socialreins_lists[self::EN_SET]['error']);
        $this->assertSame([], $this->posted('/lists'));
    }

    public function test_a_refusal_that_is_not_about_the_list_is_not_sent_again(): void
    {
        $this->fakeHttp([
            self::LISTS.'/'.self::LIST => Http::response($this->listBody()),
            self::GROUPS => Http::response(['error' => 'no_accounts'], 422),
        ]);
        $workspace = $this->workspace();

        $failed = $this->publish($this->video($workspace, $this->series($workspace, self::LIST), 1));

        $this->assertSame('failed', $failed->publish_state);
        $this->assertCount(1, $this->posted('/post-groups'));
    }

    public function test_a_lost_answer_that_turns_out_refused_is_sent_once_more_without_the_list(): void
    {
        $workspace = $this->workspace();
        $video = $this->video($workspace, $this->series($workspace, self::LIST), 2);
        $key = "cm:ws{$workspace->id}:video:{$video->id}:english:1";
        $this->fakeHttp([
            self::LISTS.'/'.self::LIST => Http::response($this->listBody()),
            self::GROUPS => Http::sequence()->push(['error' => 'internal'], 500)->push($this->groupResponse(), 201),
            'brain.test/v1/idempotency/*' => Http::response([
                'status' => 'done', 'response_status' => 404, 'response_body' => ['error' => 'not_found'],
            ]),
        ]);

        $this->assertSame('failed', $this->publish($video)->publish_state);
        $again = $this->publish($video->fresh());

        $this->assertSame('scheduled', $again->status);
        $this->assertArrayNotHasKey('list_id', $this->posted('/post-groups')[1]->data());
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://brain.test/v1/idempotency/'.rawurlencode($key));
    }

    public function test_postsyncer_sends_the_same_video_payload_with_or_without_a_series_and_never_asks_socialreins(): void
    {
        $bodies = [];
        Http::fake([
            'drive.usercontent.google.com/*' => fn () => Http::response('fake-media-bytes', 200),
            'upload.postsyncer.com/api/v1/media/upload/file' => Http::response(['media' => ['id' => 915]], 201),
            'postsyncer.com/api/v1/posts' => function (Request $request) use (&$bodies) {
                $bodies[] = $request->data();

                return Http::response(['id' => 42, 'status' => 'published'], 201);
            },
            '*' => Http::response(['error' => 'not_stubbed'], 404),
        ]);
        Http::preventStrayRequests();
        $workspace = $this->workspace(socialreins: false);
        $series = $this->series($workspace);
        $action = new PublishVideoAction(new VideoPublishPlanner(new MediaUrlResolver));

        foreach ([$this->video($workspace), $this->video($workspace, $series, 1)] as $video) {
            $video->forceFill(['status' => 'recorded', 'publish_state' => 'queued'])->save();
            $action->handle($video, ['platforms' => ['facebook'], 'confirm_ask' => false]);
        }

        $this->assertCount(2, $bodies);
        $this->assertSame($bodies[0], $bodies[1]);
        $this->assertArrayNotHasKey('list_id', $bodies[1]);
        $this->assertSame([], Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'brain.test'))->all());
        $this->assertNull($series->fresh()->socialreins_lists);
    }
}
