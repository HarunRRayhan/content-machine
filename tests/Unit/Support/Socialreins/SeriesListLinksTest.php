<?php

namespace Tests\Unit\Support\Socialreins;

use App\Models\Video;
use App\Models\VideoSeries;
use App\Models\Workspace;
use App\Support\Socialreins\SeriesListLinks;
use App\Support\Socialreins\SocialreinsConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeriesListLinksTest extends TestCase
{
    use RefreshDatabase;

    private const EN_SET = '11111111-1111-4111-8111-111111111111';

    private const BN_SET = '22222222-2222-4222-8222-222222222222';

    private function workspace(string $driver = 'socialreins'): Workspace
    {
        $workspace = Workspace::factory()->create();
        SocialreinsConfig::write($workspace, [
            'publish_driver' => $driver,
            'languages' => [
                'english' => ['set_id' => self::EN_SET, 'token' => 't'],
                'bangla' => ['set_id' => self::BN_SET, 'token' => 't'],
            ],
        ]);

        return $workspace->fresh();
    }

    private function series(Workspace $workspace): VideoSeries
    {
        return VideoSeries::query()->create(['workspace_id' => $workspace->id, 'slug' => 'vpn', 'title' => 'VPN']);
    }

    public function test_list_name_follows_brains_rules(): void
    {
        $this->assertSame('VPN basics', SeriesListLinks::listName("  VPN\t<basics>\n"));
        $this->assertSame(60, mb_strlen((string) SeriesListLinks::listName(str_repeat('ভ', 80))));
        $this->assertNull(SeriesListLinks::listName(' <> '));
    }

    public function test_a_video_counts_as_in_a_series_only_when_assigned_numbered_and_declared(): void
    {
        $workspace = $this->workspace();
        $series = $this->series($workspace);
        $in = Video::factory()->for($workspace)->declaresSeries()->create(['series_id' => $series->id, 'series_part' => 1]);
        $undeclared = Video::factory()->for($workspace)->create(['series_id' => $series->id, 'series_part' => 2]);
        $unassigned = Video::factory()->for($workspace)->declaresSeries()->create();

        $this->assertSame($series->id, SeriesListLinks::seriesOf($in)?->id);
        $this->assertNull(SeriesListLinks::seriesOf($undeclared));
        $this->assertNull(SeriesListLinks::seriesOf($unassigned));
    }

    public function test_entries_are_kept_per_set_and_a_problem_keeps_the_list(): void
    {
        $series = $this->series($this->workspace());

        SeriesListLinks::locked($series, self::EN_SET, function (array $entry, \Closure $save): void {
            $save([...$entry, 'list_id' => 'list-en']);
        });
        SeriesListLinks::recordProblem($series, self::EN_SET, 'Refused once.');
        SeriesListLinks::recordProblem($series, self::BN_SET, 'No answer.');

        $series->refresh();
        $this->assertSame('list-en', SeriesListLinks::entry($series, self::EN_SET)['list_id']);
        $this->assertSame('Refused once.', SeriesListLinks::entry($series, self::EN_SET)['error']);
        $this->assertNull(SeriesListLinks::entry($series, self::BN_SET)['list_id']);
        $this->assertSame(1, SeriesListLinks::entry($series, self::BN_SET)['generation']);
        $this->assertStringEndsWith(':series:'.$series->id.':list:'.self::BN_SET.':3', SeriesListLinks::idempotencyKey($series, self::BN_SET, 3));
    }

    public function test_summary_lists_each_language_with_a_set_and_is_empty_on_postsyncer(): void
    {
        $workspace = $this->workspace();
        $series = $this->series($workspace);
        $series->forceFill(['socialreins_lists' => [
            self::EN_SET => ['list_id' => 'list-en', 'generation' => 1],
            self::BN_SET => ['list_id' => null, 'generation' => 2, 'error' => 'SocialReins answered 422 invalid_set.'],
        ]])->save();

        $this->assertSame([
            ['language' => 'english', 'linked' => true, 'error' => null],
            ['language' => 'bangla', 'linked' => false, 'error' => 'SocialReins answered 422 invalid_set.'],
        ], SeriesListLinks::summary($series, $workspace));

        $this->assertSame([], SeriesListLinks::summary($series, $this->workspace('postsyncer')));
    }

    public function test_position_appends_when_the_list_is_empty_or_holds_no_later_part(): void
    {
        $workspace = $this->workspace();
        $series = $this->series($workspace);
        $video = Video::factory()->for($workspace)->declaresSeries()->create(['series_id' => $series->id, 'series_part' => 7]);

        $this->assertNull(SeriesListLinks::position($video, []));
        $this->assertNull(SeriesListLinks::position($video, [['post_id' => 'unknown', 'position' => 1]]));
    }
}
