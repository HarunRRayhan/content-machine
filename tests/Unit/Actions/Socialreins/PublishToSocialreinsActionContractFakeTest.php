<?php

namespace Tests\Unit\Actions\Socialreins;

use App\Actions\Socialreins\PublishToSocialreinsAction;
use App\Actions\Socialreins\ReconcileSocialreinsGroupsAction;
use App\Actions\Socialreins\ResolveSocialreinsGroupAction;
use App\Actions\Socialreins\SettleSocialreinsSubjectAction;
use App\Contracts\SocialreinsClientContract;
use App\Models\Post;
use App\Models\SocialreinsGroup;
use App\Models\Workspace;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Socialreins\SocialreinsConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * ARCH-03 precision edge (D-11 / Pitfall 9): the per-language fake proves the
 * injected contract receives the EXACT language token of the run and that the
 * group publish lands on the derived client, not on the injected base client.
 * Layered alongside the existing Http::fake SocialReins suites (D-19).
 */
class PublishToSocialreinsActionContractFakeTest extends TestCase
{
    use RefreshDatabase;

    private const EN_SET = '11111111-1111-4111-8111-111111111111';

    private function workspace(): Workspace
    {
        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, ['post_types' => [
            'platforms' => [
                'facebook' => ['text' => 'on', 'photo' => 'on'],
            ],
        ]]);
        SocialreinsConfig::write($workspace, [
            'publish_driver' => 'socialreins',
            'base_url' => 'https://brain.test/v1',
            'webhook_secret' => 'whsec_test',
            'default_language' => 'english',
            'languages' => [
                'english' => ['set_id' => self::EN_SET, 'token' => 'sr_set_live_english'],
            ],
        ]);

        return $workspace->fresh();
    }

    private function makePost(Workspace $workspace): Post
    {
        return Post::factory()->for($workspace)->create([
            'publish_state' => 'queued',
            'language' => 'en',
            'platforms' => ['facebook'],
            'captions' => ['English' => ['facebook' => ['caption' => 'Contract fake caption']]],
        ]);
    }

    public function test_for_language_receives_the_exact_run_token_and_drives_the_group_publish(): void
    {
        Http::fake();

        $workspace = $this->workspace();
        $post = $this->makePost($workspace);

        $derived = Mockery::mock(SocialreinsClientContract::class);
        $derived->shouldReceive('createGroup')
            ->once()
            ->andReturn([
                'group_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
                'posts' => [[
                    'id' => 'bbbbbbbb-0000-4000-8000-000000000000',
                    'platform' => 'facebook',
                    'status' => 'scheduled',
                    'error' => null,
                    'targets' => [],
                ]],
                'expected_targets' => 1,
                'skipped' => [],
            ]);

        $injected = Mockery::mock(SocialreinsClientContract::class);
        $injected->shouldReceive('forLanguage')
            ->once()
            ->with(
                Mockery::type(SocialreinsConfig::class),
                'english',
                Mockery::any(),
                $workspace->id,
            )
            ->andReturn($derived);

        // The resolve collaborator is faked too so the run stays HTTP-free;
        // markCreated is the row transition send() performs after createGroup.
        $resolve = Mockery::mock(ResolveSocialreinsGroupAction::class);
        $resolve->shouldReceive('markCreated')->once();

        $settle = Mockery::mock(SettleSocialreinsSubjectAction::class);
        $settle->shouldReceive('handle')->once();

        $action = new PublishToSocialreinsAction(
            settle: $settle,
            reconcile: Mockery::mock(ReconcileSocialreinsGroupsAction::class),
            resolve: $resolve,
            socialreinsClient: $injected,
        );

        $action->handle($post, [], 'job-sr-contract-fake');

        $group = SocialreinsGroup::query()->sole();
        $this->assertSame('english', $group->language);

        // The whole group send went through the injected fake — no provider HTTP.
        Http::assertNothingSent();
    }
}
