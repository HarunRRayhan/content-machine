<?php

namespace Tests\Unit\Actions\Postsyncer;

use App\Actions\Postsyncer\PublishPostAction;
use App\Contracts\PostsyncerClientContract;
use App\Contracts\SocialreinsClientContract;
use App\Models\Post;
use App\Models\Workspace;
use App\Support\CurrentWorkspace;
use App\Support\Postsyncer\MediaUrlResolver;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerClientFactory;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Socialreins\SocialreinsClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * ARCH-03 interface-fake layer for the post publish path (D-19).
 *
 * These tests are added ALONGSIDE the existing Http::fake suites — they never
 * replace them. The first drives a real PublishPostAction::handle() run with a
 * Mockery fake of PostsyncerClientContract; the second proves both contracts
 * resolve on a queue worker where no request-scoped workspace exists.
 */
class PublishPostActionContractFakeTest extends TestCase
{
    use RefreshDatabase;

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

    private function configureWorkspace(Workspace $workspace): void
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

    /**
     * @return array<string, mixed>
     */
    private function verifiedRemote(): array
    {
        // Mirrors the canonical payload fakeHappyPostProvider() uses in the
        // permanent golden suite: one PUBLISHED group with one facebook target.
        return [
            'id' => 42,
            'workspace_id' => 15211,
            'content' => [['text' => 'Contract fake caption', 'media' => []]],
            'platforms' => [[
                'platform' => 'facebook',
                'account_id' => 100,
                'settings' => ['post_type' => 'POST', 'caption' => 'Contract fake caption'],
            ]],
            'status' => 'PUBLISHED',
        ];
    }

    public function test_an_interface_faked_client_drives_a_full_publish_run(): void
    {
        // Any HTTP at all would be a leak of the client seam; assertion below.
        Http::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Contract fake caption'],
        ]);

        $derived = Mockery::mock(PostsyncerClientContract::class);
        $derived->shouldReceive('createPost')
            ->once()
            ->andReturn(['id' => 42, 'status' => 'published']);
        $derived->shouldReceive('getPostWithAccountDetails')
            ->once()
            ->with('42')
            ->andReturn($this->verifiedRemote());

        $injected = Mockery::mock(PostsyncerClientContract::class);
        $injected->shouldReceive('forConfig')
            ->once()
            ->with(
                Mockery::type(PostsyncerConfig::class),
                PostsyncerClient::PUBLISH_RATE_LIMIT_WAIT_SECONDS,
                Mockery::any(),
                $workspace->id,
            )
            ->andReturn($derived);

        $action = new PublishPostAction(
            new PostPublishPlanner(new MediaUrlResolver),
            postsyncerClient: $injected,
        );

        $action->handle(
            $post,
            ['confirm_ask' => false],
            runToken: 'contract-fake-run',
            jobId: 'contract-fake-job',
            attempt: 1,
        );

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertNull($post->publish_error);
        $this->assertSame('posted', $post->status);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
        $this->assertSame('PUBLISHED', $post->postsyncer['groups'][0]['status']);
        $this->assertSame('contract-fake-run', $post->publish_progress['run_token']);
        $this->assertSame('succeeded', $post->publish_progress['state']);

        // The whole publish proceeded through the fake — no provider HTTP.
        Http::assertNothingSent();
    }

    public function test_both_contracts_resolve_in_queue_context_without_current_workspace(): void
    {
        // A queue worker has no request-scoped workspace singleton.
        $this->app->forgetInstance(CurrentWorkspace::class);
        $this->assertNull($this->app->make(CurrentWorkspace::class)->get());

        $postsyncer = $this->app->make(PostsyncerClientContract::class);
        $socialreins = $this->app->make(SocialreinsClientContract::class);

        $this->assertInstanceOf(PostsyncerClientFactory::class, $postsyncer);
        $this->assertInstanceOf(SocialreinsClientFactory::class, $socialreins);
        $this->assertInstanceOf(PostsyncerClientContract::class, $postsyncer);
        $this->assertInstanceOf(SocialreinsClientContract::class, $socialreins);
        $this->assertNull($this->app->make(CurrentWorkspace::class)->get());

        // The publish Actions themselves construct with those bindings and no
        // request scope — the injected seam is worker-safe end to end.
        $this->assertInstanceOf(PublishPostAction::class, $this->app->make(PublishPostAction::class));
    }
}
