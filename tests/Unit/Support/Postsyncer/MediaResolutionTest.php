<?php

namespace Tests\Unit\Support\Postsyncer;

use App\Models\Post;
use App\Models\Video;
use App\Support\Postsyncer\MediaResolution;
use App\Support\Postsyncer\MediaUrlResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The orchestrator-facing media collaborator must produce the same signed URLs
 * and failure behavior as the pre-extraction inline code and MediaUrlResolver.
 * No automatic uncertain-outcome resolution is permitted (operator commands
 * remain the only path), which the final test pins explicitly.
 */
class MediaResolutionTest extends TestCase
{
    use RefreshDatabase;

    private MediaUrlResolver $resolver;

    private MediaResolution $resolution;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new MediaUrlResolver;
        $this->resolution = new MediaResolution($this->resolver);
    }

    public function test_for_post_produces_the_same_signed_urls_as_the_resolver(): void
    {
        $post = Post::factory()->create([
            'image_drive_urls' => [
                'https://drive.google.com/file/d/abc/view',
                'https://drive.google.com/file/d/def/view',
            ],
        ]);

        $this->assertSame($this->resolver->forPost($post), $this->resolution->forPost($post));
        $this->assertSame([
            'https://drive.usercontent.google.com/download?id=abc&export=download&confirm=t',
            'https://drive.usercontent.google.com/download?id=def&export=download&confirm=t',
        ], $this->resolution->forPost($post));
    }

    public function test_for_video_produces_the_same_signed_urls_as_the_resolver(): void
    {
        $video = Video::factory()->create([
            'video_drive_url' => 'https://drive.google.com/file/d/video/view',
            'cover_drive_url' => 'https://drive.google.com/file/d/cover/view',
        ]);

        $this->assertSame($this->resolver->forVideo($video), $this->resolution->forVideo($video));
        $this->assertSame([
            'video' => 'https://drive.usercontent.google.com/download?id=video&export=download&confirm=t',
            'cover' => 'https://drive.usercontent.google.com/download?id=cover&export=download&confirm=t',
        ], $this->resolution->forVideo($video));
    }

    public function test_for_video_keeps_the_resolver_failure_behavior(): void
    {
        $video = Video::factory()->create(['video_drive_url' => null]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('video_drive_url');

        $this->resolution->forVideo($video);
    }

    public function test_canonical_urls_strips_transient_signed_parameters_and_preserves_order(): void
    {
        $urls = [
            'https://cdn.example.com/a.jpg?X-Amz-Signature=abc&X-Amz-Expires=60&version=2',
            'https://cdn.example.com/b.jpg?signature=xyz&expires=99&name=b',
            'https://cdn.example.com/plain.jpg',
        ];

        $this->assertSame([
            'https://cdn.example.com/a.jpg?version=2',
            'https://cdn.example.com/b.jpg?name=b',
            'https://cdn.example.com/plain.jpg',
        ], MediaResolution::canonicalUrls($urls));
    }

    public function test_canonical_urls_treats_refreshed_signatures_as_the_same_url(): void
    {
        $first = MediaResolution::canonicalUrls([
            'https://cdn.example.com/a.jpg?X-Amz-Signature=old&X-Amz-Date=20260101&id=7',
        ]);
        $refreshed = MediaResolution::canonicalUrls([
            'https://cdn.example.com/a.jpg?X-Amz-Signature=new&X-Amz-Date=20260102&id=7',
        ]);

        $this->assertSame($first, $refreshed);
        $this->assertSame(['https://cdn.example.com/a.jpg?id=7'], $first);
    }

    public function test_canonical_urls_does_not_auto_resolve_an_uncertain_publish(): void
    {
        $progress = [
            'version' => 1,
            'operation_id' => 'op-1',
            'run_token' => 'tok-1',
            'options' => [],
            'plan_hash' => 'hash-1',
            'planned_groups' => [],
            'completed_groups' => [],
            'current' => null,
            'state' => 'uncertain',
        ];
        $post = Post::factory()->create([
            'publish_state' => 'failed',
            'publish_progress' => $progress,
        ]);

        MediaResolution::canonicalUrls(['https://cdn.example.com/a.jpg?signature=abc']);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('uncertain', $post->publish_progress['state']);
    }
}
