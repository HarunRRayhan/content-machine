<?php

namespace Tests\Unit\Actions\Socialreins;

use App\Actions\Socialreins\EnsureSeriesListAction;
use App\Data\Socialreins\SeriesListData;
use App\Models\SocialreinsGroup;
use App\Models\Video;
use App\Models\VideoSeries;
use App\Models\Workspace;
use App\Support\Socialreins\SocialreinsConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakesPublicDns;
use Tests\TestCase;

class EnsureSeriesListActionTest extends TestCase
{
    use FakesPublicDns, RefreshDatabase;

    private const EN_SET = '11111111-1111-4111-8111-111111111111';

    private const BN_SET = '22222222-2222-4222-8222-222222222222';

    private const LIST = 'cccccccc-0000-4000-8000-000000000001';

    private const NEW_LIST = 'cccccccc-0000-4000-8000-000000000002';

    private Workspace $workspace;

    private VideoSeries $series;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolveHostsTo();

        $workspace = Workspace::factory()->create();
        SocialreinsConfig::write($workspace, [
            'publish_driver' => 'socialreins',
            'base_url' => 'https://brain.test/v1',
            'languages' => [
                'english' => ['set_id' => self::EN_SET, 'token' => 'sr_set_live_english'],
                'bangla' => ['set_id' => self::BN_SET, 'token' => 'sr_set_live_bangla'],
            ],
        ]);
        $this->workspace = $workspace->fresh();
        $this->series = VideoSeries::query()->create(['workspace_id' => $workspace->id, 'slug' => 'vpn', 'title' => 'VPN basics']);
    }

    private function video(int $part, array $attributes = []): Video
    {
        return Video::factory()->for($this->workspace)->declaresSeries()->create([
            'language' => 'en',
            'series_id' => $this->series->id,
            'series_part' => $part,
            ...$attributes,
        ]);
    }

    private function ensure(Video $video, string $language = 'english'): ?SeriesListData
    {
        return app(EnsureSeriesListAction::class)->handle($video, $language, SocialreinsConfig::fromWorkspace($this->workspace));
    }

    /** @param  list<array{post_id: string, position: int}>  $items */
    private function listBody(string $id = self::LIST, array $items = [], string $set = self::EN_SET): array
    {
        return ['id' => $id, 'number' => 7, 'social_set_id' => $set, 'name' => 'VPN basics', 'items' => $items, 'playlists' => []];
    }

    /** @return list<Request> */
    private function sent(string $method): array
    {
        return Http::recorded()->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $r): bool => $r->method() === $method)->values()->all();
    }

    private function entry(string $set = self::EN_SET): array
    {
        return $this->series->fresh()->socialreins_lists[$set] ?? [];
    }

    public function test_a_video_without_a_series_asks_nothing(): void
    {
        $this->fakeHttp([]);

        $plain = Video::factory()->for($this->workspace)->create(['language' => 'en']);
        $undeclared = Video::factory()->for($this->workspace)->create([
            'language' => 'en', 'series_id' => $this->series->id, 'series_part' => 1,
        ]);

        $this->assertNull($this->ensure($plain));
        $this->assertNull($this->ensure($undeclared));
        Http::assertNothingSent();
        $this->assertNull($this->series->fresh()->socialreins_lists);
    }

    public function test_the_list_is_created_once_with_the_series_title_and_reused_after(): void
    {
        $this->fakeHttp([
            'brain.test/v1/lists' => Http::response($this->listBody(), 201),
            'brain.test/v1/lists/'.self::LIST => Http::response($this->listBody()),
        ]);

        $first = $this->ensure($this->video(1));

        $this->assertSame(self::LIST, $first?->listId);
        $this->assertNull($first->position);
        $create = $this->sent('POST')[0];
        $this->assertSame('https://brain.test/v1/lists', $create->url());
        $this->assertSame(['name' => 'VPN basics', 'social_set_id' => self::EN_SET], $create->data());
        $this->assertSame("cm:ws{$this->workspace->id}:series:{$this->series->id}:list:".self::EN_SET.':1', $create->header('Idempotency-Key')[0]);
        $this->assertSame('Bearer sr_set_live_english', $create->header('Authorization')[0]);
        $this->assertSame(self::LIST, $this->entry()['list_id']);
        $this->assertNotNull($this->entry()['linked_at']);

        $second = $this->ensure($this->video(2));

        $this->assertSame(self::LIST, $second?->listId);
        $this->assertCount(1, $this->sent('POST'));
        $this->assertSame('https://brain.test/v1/lists/'.self::LIST, $this->sent('GET')[0]->url());
    }

    public function test_each_language_set_gets_its_own_list_with_its_own_token(): void
    {
        $this->fakeHttp(['brain.test/v1/lists' => fn (Request $r) => Http::response(
            str_contains($r->header('Authorization')[0], 'bangla') ? $this->listBody(self::NEW_LIST, [], self::BN_SET) : $this->listBody(),
            201,
        )]);

        $this->ensure($this->video(1));
        $bangla = $this->ensure($this->video(2, ['language' => 'bn']), 'bangla');

        $this->assertSame(self::NEW_LIST, $bangla?->listId);
        $this->assertSame(self::LIST, $this->entry(self::EN_SET)['list_id']);
        $this->assertSame(self::NEW_LIST, $this->entry(self::BN_SET)['list_id']);
        $this->assertSame(self::BN_SET, $this->sent('POST')[1]['social_set_id']);
        $this->assertStringEndsWith(':list:'.self::BN_SET.':1', $this->sent('POST')[1]->header('Idempotency-Key')[0]);
    }

    public function test_a_list_brain_no_longer_has_is_made_again_under_a_new_key_and_replaces_the_stored_id(): void
    {
        $this->series->forceFill(['socialreins_lists' => [self::EN_SET => ['list_id' => self::LIST, 'generation' => 1]]])->save();
        $this->fakeHttp([
            'brain.test/v1/lists/'.self::LIST => Http::response(['error' => 'not_found'], 404),
            'brain.test/v1/lists' => Http::response($this->listBody(self::NEW_LIST), 201),
        ]);

        $list = $this->ensure($this->video(3));

        $this->assertSame(self::NEW_LIST, $list?->listId);
        $this->assertSame(self::NEW_LIST, $this->entry()['list_id']);
        $this->assertSame(2, $this->entry()['generation']);
        $this->assertStringEndsWith(':2', $this->sent('POST')[0]->header('Idempotency-Key')[0]);
    }

    public function test_a_read_that_brain_did_not_answer_keeps_the_stored_list_and_makes_no_second_one(): void
    {
        $this->series->forceFill(['socialreins_lists' => [self::EN_SET => ['list_id' => self::LIST, 'generation' => 1]]])->save();
        $this->fakeHttp(['brain.test/v1/lists/'.self::LIST => Http::sequence()
            ->push(['error' => 'internal'], 500)
            // A 404 that is not brain's own (a proxy page) does not say the list is gone.
            ->push('Not Found', 404)]);

        $this->assertSame(self::LIST, $this->ensure($this->video(2))?->listId);
        $this->assertSame(self::LIST, $this->ensure($this->video(3))?->listId);
        $this->assertSame([], $this->sent('POST'));
        $this->assertSame(1, $this->entry()['generation']);
    }

    public function test_a_create_that_got_no_answer_returns_nothing_and_the_next_video_tries_the_same_key(): void
    {
        $this->fakeHttp(['brain.test/v1/lists' => Http::sequence()
            ->push(['error' => 'internal'], 500)
            ->push($this->listBody(), 201)]);

        $this->assertNull($this->ensure($this->video(1)));
        $this->assertNull($this->entry()['list_id']);
        $this->assertStringContainsString('500', $this->entry()['error']);
        $this->assertSame(1, $this->entry()['generation']);

        $this->assertSame(self::LIST, $this->ensure($this->video(2))?->listId);
        $keys = array_map(fn (Request $r): string => $r->header('Idempotency-Key')[0], $this->sent('POST'));
        $this->assertSame($keys[0], $keys[1]);
        $this->assertNull($this->entry()['error']);
    }

    public function test_a_refused_create_returns_nothing_and_the_next_try_uses_a_new_key(): void
    {
        $this->fakeHttp(['brain.test/v1/lists' => Http::response(['error' => 'invalid_set'], 422)]);

        $this->assertNull($this->ensure($this->video(1)));

        $this->assertNull($this->entry()['list_id']);
        $this->assertStringContainsString('invalid_set', $this->entry()['error']);
        $this->assertSame(2, $this->entry()['generation']);
    }

    public function test_a_key_already_used_for_another_title_takes_the_list_that_key_made(): void
    {
        $key = "cm:ws{$this->workspace->id}:series:{$this->series->id}:list:".self::EN_SET.':1';
        $this->fakeHttp([
            'brain.test/v1/lists' => Http::response(['error' => 'idempotency_key_reused'], 422),
            'brain.test/v1/idempotency/*' => Http::response([
                'status' => 'done', 'response_status' => 201, 'response_body' => $this->listBody(),
            ]),
        ]);

        $this->assertSame(self::LIST, $this->ensure($this->video(1))?->listId);
        $this->assertSame(self::LIST, $this->entry()['list_id']);
        $this->assertSame(1, $this->entry()['generation']);
        $this->assertSame('https://brain.test/v1/idempotency/'.rawurlencode($key), $this->sent('GET')[0]->url());
    }

    public function test_a_title_brain_would_refuse_is_cleaned_and_cut_to_sixty_characters(): void
    {
        $this->series->forceFill(['title' => '  <VPN> '.str_repeat('long ', 20)])->save();
        $this->fakeHttp(['brain.test/v1/lists' => Http::response($this->listBody(), 201)]);

        $this->ensure($this->video(1));

        $name = $this->sent('POST')[0]['name'];
        $this->assertLessThanOrEqual(60, mb_strlen($name));
        $this->assertStringStartsWith('VPN long long', $name);
        $this->assertStringEndsWith('…', $name);
    }

    public function test_a_part_published_before_a_later_part_already_in_the_list_takes_that_parts_place(): void
    {
        $this->series->forceFill(['socialreins_lists' => [self::EN_SET => ['list_id' => self::LIST, 'generation' => 1]]])->save();
        $part5 = $this->video(5);
        $part9 = $this->video(9);
        foreach ([[$part5, 'p5'], [$part9, 'p9']] as [$video, $post]) {
            SocialreinsGroup::query()->create([
                'workspace_id' => $this->workspace->id, 'subject_type' => 'video', 'subject_id' => $video->id,
                'language' => 'english', 'sequence' => 1, 'idempotency_key' => "k-{$post}", 'state' => SocialreinsGroup::CREATED,
                'request' => '{}', 'results' => ["{$post}-youtube" => ['platform' => 'youtube'], "{$post}-facebook" => ['platform' => 'facebook']],
            ]);
        }
        $this->fakeHttp(['brain.test/v1/lists/'.self::LIST => Http::response($this->listBody(items: [
            ['post_id' => 'someone-elses-post', 'position' => 1],
            ['post_id' => 'p5-youtube', 'position' => 2],
            ['post_id' => 'p5-facebook', 'position' => 3],
            ['post_id' => 'p9-youtube', 'position' => 4],
            ['post_id' => 'p9-facebook', 'position' => 5],
        ]))]);

        // Part 7 goes before part 9's first post; parts 1 to 4 and 6 are not in the list at all.
        $this->assertSame(4, $this->ensure($this->video(7))?->position);
        // Nothing later is in the list: append, whatever the part number.
        $this->assertNull($this->ensure($this->video(12))?->position);
        $this->assertSame(2, $this->ensure($this->video(2))?->position);
    }

    public function test_an_unexpected_error_is_noted_on_the_series_and_never_thrown(): void
    {
        $this->fakeHttp(['brain.test/v1/lists' => fn () => throw new \LogicException('boom')]);

        $this->assertNull($this->ensure($this->video(1)));
        $this->assertStringContainsString('could not be prepared', $this->entry()['error']);
    }
}
