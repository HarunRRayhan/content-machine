<?php

namespace Tests\Feature\Videos;

use App\Actions\Videos\SaveVideoSeriesAction;
use App\Data\Videos\SaveVideoSeriesData;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoSeries;
use App\Models\Workspace;
use App\Support\Socialreins\SocialreinsConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VideoSeriesControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_series_pages_and_video_detail_show_ordered_parts(): void
    {
        $workspace = $this->actingAsWorkspaceMember();
        Video::factory()->for($workspace)->declaresSeries()->create(['human_id' => 'V-85', 'title' => 'VPN intro']);
        Video::factory()->for($workspace)->declaresSeries()->create(['human_id' => 'V-86', 'title' => 'VPN tunnel']);
        (new SaveVideoSeriesAction)->handle($workspace, new SaveVideoSeriesData('vpn', 'VPN', ['V-85', 'V-86']));

        $this->get('/series')->assertInertia(fn (Assert $page) => $page
            ->component('videos/series/index')
            ->has('series', 1)
            ->where('series.0.title', 'VPN')
            ->where('series.0.videos_count', 2)
            ->where('series.0.preview.0.part', 1)
            ->where('series.0.preview.0.title', 'VPN intro')
            ->where('series.0.preview.1.part', 2)
            ->where('series.0.preview.1.title', 'VPN tunnel'));

        $this->get('/series/vpn')->assertInertia(fn (Assert $page) => $page
            ->component('videos/series/show')
            ->where('series.videos.0.human_id', 'V-85')
            ->where('series.videos.1.part', 2));

        $this->get('/videos/V-86')->assertInertia(fn (Assert $page) => $page
            ->component('videos/show')
            ->where('video.series.slug', 'vpn')
            ->where('video.series.part', 2));
    }

    public function test_series_pages_hide_other_workspaces(): void
    {
        $mine = $this->actingAsWorkspaceMember();
        $other = Workspace::factory()->create();
        Video::factory()->for($other)->declaresSeries()->create(['human_id' => 'V-85']);
        (new SaveVideoSeriesAction)->handle($other, new SaveVideoSeriesData('vpn', 'VPN', ['V-85']));

        $this->get('/series')->assertInertia(fn (Assert $page) => $page
            ->component('videos/series/index')
            ->has('series', 0));
        $this->get('/series/vpn')->assertNotFound();
        $this->assertNotNull($mine);
    }

    public function test_a_script_without_a_series_is_left_out_of_the_series(): void
    {
        $workspace = $this->actingAsWorkspaceMember();
        Video::factory()->for($workspace)->declaresSeries()->create(['human_id' => 'V-85', 'title' => 'VPN intro']);
        $standalone = Video::factory()->for($workspace)->create([
            'human_id' => 'V-90',
            'title' => 'Polling',
            'script_markdown' => "**Format:** Standalone beginner explainer\n",
        ]);
        (new SaveVideoSeriesAction)->handle($workspace, new SaveVideoSeriesData('vpn', 'VPN', ['V-85']));
        $standalone->forceFill([
            'series_id' => VideoSeries::query()->where('slug', 'vpn')->value('id'),
            'series_part' => 2,
        ])->save();

        $this->get('/series')->assertInertia(fn (Assert $page) => $page
            ->where('series.0.videos_count', 1)
            ->where('series.0.preview.0.title', 'VPN intro'));
        $this->get('/series/vpn')->assertInertia(fn (Assert $page) => $page
            ->has('series.videos', 1)
            ->where('series.videos.0.human_id', 'V-85'));
        $this->get('/videos/V-90')->assertInertia(fn (Assert $page) => $page
            ->where('video.series', null));
        $this->get('/videos/V-85')->assertInertia(fn (Assert $page) => $page
            ->where('video.series.slug', 'vpn')
            ->has('video.series.videos', 1));
    }

    private function actingAsWorkspaceMember(): Workspace
    {
        $workspace = Workspace::factory()->create();
        $team = $workspace->team;
        $user = User::factory()->create(['current_team_id' => $team->id]);
        $team->members()->attach($user->id, ['role' => 'owner']);
        $this->actingAs($user);

        return $workspace;
    }

    public function test_series_page_says_whether_the_series_has_a_socialreins_list(): void
    {
        $workspace = $this->actingAsWorkspaceMember();
        Video::factory()->for($workspace)->declaresSeries()->create(['human_id' => 'V-85']);
        $series = (new SaveVideoSeriesAction)->handle($workspace, new SaveVideoSeriesData('vpn', 'VPN', ['V-85']));

        $this->get('/series/vpn')->assertInertia(fn (Assert $page) => $page->where('series.socialreins_lists', []));

        SocialreinsConfig::write($workspace, [
            'publish_driver' => 'socialreins',
            'languages' => ['english' => ['set_id' => '11111111-1111-4111-8111-111111111111', 'token' => 't']],
        ]);
        $series->forceFill(['socialreins_lists' => ['11111111-1111-4111-8111-111111111111' => ['list_id' => 'list-en']]])->save();

        $this->get('/series/vpn')->assertInertia(fn (Assert $page) => $page
            ->has('series.socialreins_lists', 1)
            ->where('series.socialreins_lists.0.language', 'english')
            ->where('series.socialreins_lists.0.linked', true)
            ->where('series.socialreins_lists.0.error', null));
    }
}
