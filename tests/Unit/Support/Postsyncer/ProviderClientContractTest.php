<?php

namespace Tests\Unit\Support\Postsyncer;

use App\Contracts\PostsyncerClientContract;
use App\Contracts\SocialreinsClientContract;
use App\Models\Workspace;
use App\Support\CurrentWorkspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerClientFactory;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Socialreins\SocialreinsClient;
use App\Support\Socialreins\SocialreinsClientFactory;
use App\Support\Socialreins\SocialreinsConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use Tests\TestCase;

/**
 * The two narrow client contracts (D-09/D-12) and their factory methods: the
 * concrete clients must satisfy them without changing any provider behavior.
 * Container bindings are added in the companion plan step.
 */
class ProviderClientContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_postsyncer_client_implements_its_contract(): void
    {
        $client = new PostsyncerClient(PostsyncerConfig::fromArray([]));

        $this->assertInstanceOf(PostsyncerClientContract::class, $client);
    }

    public function test_socialreins_client_implements_its_contract(): void
    {
        $workspace = Workspace::factory()->create();
        $client = new SocialreinsClient(SocialreinsConfig::fromWorkspace($workspace), 'english');

        $this->assertInstanceOf(SocialreinsClientContract::class, $client);
    }

    public function test_for_config_returns_a_contract_typed_client_carrying_the_exact_arguments(): void
    {
        $config = PostsyncerConfig::fromArray(['api_key' => 'not-read-by-the-client-constructor']);
        $recorder = new PublishEventRecorder;
        $base = new PostsyncerClient($config);

        $client = $base->forConfig($config, 120, $recorder, 77);

        $this->assertInstanceOf(PostsyncerClientContract::class, $client);
        $this->assertNotSame($base, $client);
        $this->assertSame($config, $this->privateValue($client, 'config'));
        $this->assertSame(120, $this->privateValue($client, 'rateLimitWaitSeconds'));
        $this->assertSame($recorder, $this->privateValue($client, 'recorder'));
        $this->assertSame(77, $this->privateValue($client, 'workspaceId'));
    }

    public function test_for_language_returns_a_contract_typed_client_with_the_exact_language_and_context(): void
    {
        $workspace = Workspace::factory()->create();
        $config = SocialreinsConfig::fromWorkspace($workspace);
        $recorder = new PublishEventRecorder;
        $base = new SocialreinsClient($config, 'english');

        $bangla = $base->forLanguage($config, 'bangla', $recorder, 88);
        $english = $base->forLanguage($config, 'english');

        $this->assertInstanceOf(SocialreinsClientContract::class, $bangla);
        $this->assertNotSame($base, $bangla);
        $this->assertSame('bangla', $this->privateValue($bangla, 'language'));
        $this->assertSame($recorder, $this->privateValue($bangla, 'recorder'));
        $this->assertSame(88, $this->privateValue($bangla, 'workspaceId'));
        // A second derivation keeps its own token: neither call falls back to
        // the base client's language or to a shared mutable instance.
        $this->assertSame('english', $this->privateValue($english, 'language'));
        $this->assertNotSame($bangla, $english);
    }

    public function test_both_client_contracts_resolve_on_a_worker_with_no_current_workspace(): void
    {
        // A queue worker has no request-scoped workspace. Forget any instance
        // the harness may have resolved, then prove neither binding needs it.
        $this->app->forgetInstance(CurrentWorkspace::class);
        $this->assertNull($this->app->make(CurrentWorkspace::class)->get());

        $postsyncer = $this->app->make(PostsyncerClientContract::class);
        $socialreins = $this->app->make(SocialreinsClientContract::class);

        $this->assertInstanceOf(PostsyncerClientFactory::class, $postsyncer);
        $this->assertInstanceOf(SocialreinsClientFactory::class, $socialreins);
        $this->assertInstanceOf(PostsyncerClientContract::class, $postsyncer);
        $this->assertInstanceOf(SocialreinsClientContract::class, $socialreins);
        $this->assertNull($this->app->make(CurrentWorkspace::class)->get());

        // The resolved factories can still derive working clients entirely from
        // the caller's arguments — no request singleton is consulted.
        $workspace = Workspace::factory()->create();
        $recorder = new PublishEventRecorder;
        $this->assertInstanceOf(
            PostsyncerClientContract::class,
            $postsyncer->forConfig(PostsyncerConfig::fromWorkspace($workspace), 120, $recorder, $workspace->id),
        );
        $client = $socialreins->forLanguage(
            SocialreinsConfig::fromWorkspace($workspace),
            'bangla',
            $recorder,
            $workspace->id,
        );
        $this->assertInstanceOf(SocialreinsClientContract::class, $client);
        $this->assertSame('bangla', $this->privateValue($client, 'language'));
    }

    private function privateValue(object $object, string $property): mixed
    {
        return (new ReflectionProperty($object::class, $property))->getValue($object);
    }
}
