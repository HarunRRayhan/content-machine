<?php

namespace Tests\Unit\Actions\Postsyncer;

use App\Actions\Postsyncer\PublishPostAction;
use App\Data\Postsyncer\RepairPostAccountMappingData;
use App\Models\Attachment;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\TelegramBotConfig;
use App\Models\TelegramPostRequest;
use App\Models\Workspace;
use App\Support\Postsyncer\MediaUrlResolver;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PostsyncerException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class PublishPostActionTest extends TestCase
{
    use RefreshDatabase;

    private PublishPostAction $action;

    /**
     * @return array<string, mixed>
     */
    private function samplePostTypes(): array
    {
        return [
            'platforms' => [
                'facebook' => ['text' => 'on', 'photo' => 'on'],
                'instagram' => ['photo' => 'on'],
                'linkedin' => ['text' => 'on', 'photo' => 'on'],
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
                        'instagram' => ['account_id' => 101, 'handle' => '@harun.ig'],
                        'linkedin' => ['account_id' => 102, 'handle' => '@harun.li'],
                    ],
                ],
            ],
            'post_types' => $this->samplePostTypes(),
        ]);
    }

    /**
     * @return array{key: string, media_urls: list<string>}
     */
    private function legacyGroup(Post $post, Workspace $workspace): array
    {
        $config = PostsyncerConfig::fromWorkspace($workspace);
        $groups = (new PostPublishPlanner(new MediaUrlResolver))->plan(
            $post,
            $config,
            ['confirm_ask' => false],
        );
        $key = (string) (new \ReflectionMethod(PublishPostAction::class, 'groupKey'))
            ->invoke($this->action, $config, $groups[0]);

        return [
            'key' => $key,
            'media_urls' => $groups[0]->mediaUrls,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
    }

    public function test_publish_now_sets_succeeded_status_posted_and_groups(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [['id' => 915]],
                'count_stored' => 1,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'published',
            ], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [[
                    'text' => 'FB caption',
                    'media' => [['id' => 915]],
                ]],
                'platforms' => [
                    ['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'FB caption',
                    ]],
                    ['platform' => 'instagram', 'account_id' => 101, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'IG caption',
                    ]],
                ],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'draft',
            'publish_state' => 'queued',
            'language' => 'bn',
            'platforms' => ['facebook', 'instagram'],
            'captions' => [
                'main' => [
                    'facebook' => ['caption' => 'FB caption'],
                    'instagram' => ['caption' => 'IG caption'],
                ],
            ],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);
        $config = TelegramBotConfig::factory()->for($workspace)->create();
        $request = TelegramPostRequest::factory()->for($workspace)->create([
            'telegram_bot_config_id' => $config->id,
            'post_id' => $post->id,
            'state' => TelegramPostRequest::APPROVED,
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertNull($post->publish_error);
        $this->assertSame('posted', $post->status);
        $group = $post->postsyncer['groups'][0];
        $this->assertSame('42', $group['post_id']);
        $this->assertSame('PUBLISHED', $group['status']);
        $this->assertNull($group['scheduled_at']);
        $this->assertSame(['facebook', 'instagram'], $group['platforms']);
        $this->assertSame('bangla', $group['language']);
        $progress = $post->publish_progress;
        $this->assertIsArray($progress);
        $this->assertSame('succeeded', $progress['state']);
        $this->assertCount(1, $progress['completed_groups']);
        $this->assertIsString($progress['completed_groups'][0]['group_key']);

        Http::assertSentCount(3);
        $mediaRequest = Http::recorded(
            fn ($request): bool => $request->url() === 'https://postsyncer.com/api/v1/media/upload/url',
        )->first();
        $postRequest = Http::recorded(
            fn ($request): bool => $request->url() === 'https://postsyncer.com/api/v1/posts',
        )->first();
        $mediaKey = $mediaRequest[0]->header('Idempotency-Key')[0] ?? null;
        $postKey = $postRequest[0]->header('Idempotency-Key')[0] ?? null;
        $this->assertIsString($mediaKey);
        $this->assertIsString($postKey);
        $this->assertStringEndsWith(':media', $mediaKey);
        $this->assertStringEndsWith(':post', $postKey);
        $this->assertNotSame($mediaKey, $postKey);
    }

    public function test_canonical_facebook_post_may_omit_redundant_caption_setting(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [['id' => 915]],
                'count_stored' => 1,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'published',
            ], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [[
                    'text' => 'FB caption',
                    'media' => [['id' => 915]],
                ]],
                'platforms' => [[
                    'platform' => 'facebook',
                    'account_id' => 100,
                    'settings' => ['post_type' => 'POST'],
                ]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'FB caption'],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $this->assertSame('succeeded', $post->refresh()->publish_state);
    }

    public function test_publish_updates_only_the_selected_telegram_request(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'published',
            ], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Isolated publish', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Isolated publish',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Isolated publish'],
        ]);
        $config = TelegramBotConfig::factory()->for($workspace)->connected()->create();
        $selected = TelegramPostRequest::factory()->for($workspace)->create([
            'telegram_bot_config_id' => $config->id,
            'post_id' => $post->id,
            'state' => TelegramPostRequest::APPROVED,
        ]);
        $other = TelegramPostRequest::factory()->for($workspace)->create([
            'telegram_bot_config_id' => $config->id,
            'post_id' => $post->id,
            'state' => TelegramPostRequest::APPROVED,
        ]);

        $this->action->handle($post, [
            'confirm_ask' => false,
            'telegram_request_id' => $selected->id,
        ]);

        $this->assertSame(TelegramPostRequest::PUBLISHED, $selected->refresh()->state);
        $this->assertSame(TelegramPostRequest::APPROVED, $other->refresh()->state);
    }

    public function test_create_polls_an_async_canonical_response_before_checkpointing(): void
    {
        $lookups = 0;
        Http::fake(function ($request) use (&$lookups) {
            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                return Http::response(['id' => 42, 'status' => 'queued'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                $lookups++;

                if ($lookups === 1) {
                    return Http::response(['id' => 42, 'status' => 'PENDING'], 200);
                }

                return Http::response(['data' => [
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Caption', 'media' => []]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'Caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ]], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame(2, $lookups);
        Http::assertSentCount(3);
    }

    public function test_canonical_connection_failure_is_retried_without_recreating(): void
    {
        $lookups = 0;
        Http::fake(function ($request) use (&$lookups) {
            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                return Http::response(['id' => 43, 'status' => 'published'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/43') {
                $lookups++;

                if ($lookups < 3) {
                    throw new ConnectionException('connection refused');
                }

                return Http::response([
                    'id' => 43,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Caption', 'media' => []]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'Caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame(3, $lookups);
        $this->assertCount(1, Http::recorded(
            fn ($request): bool => $request->url() === 'https://postsyncer.com/api/v1/posts',
        ));
    }

    public function test_canonical_payload_mismatch_becomes_uncertain_without_recreating(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['id' => 44, 'status' => 'published'], 201),
            'postsyncer.com/api/v1/posts/44' => Http::response([
                'id' => 44,
                'workspace_id' => 15211,
                'content' => [['text' => 'Wrong caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('outcome is uncertain', (string) $post->publish_error);
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertNotNull($post->publish_progress['current']);
        $this->assertCount(1, Http::recorded(
            fn ($request): bool => $request->url() === 'https://postsyncer.com/api/v1/posts',
        ));
    }

    public function test_a_pending_post_is_not_published_if_approval_changes_after_enqueue(): void
    {
        Http::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'draft',
            'publish_state' => 'queued',
            'approval_state' => 'pending',
        ]);

        $this->action->handle($post, []);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('This post needs human approval before it can be published.', $post->publish_error);
        Http::assertNothingSent();
    }

    public function test_schedule_sets_status_scheduled(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 99,
                'status' => 'scheduled',
                'scheduled_at' => '2026-08-26T09:12:00+06:00',
            ], 201),
            'postsyncer.com/api/v1/posts/99' => Http::response([
                'id' => 99,
                'workspace_id' => 15211,
                'content' => [[
                    'text' => 'Scheduled caption',
                    'media' => [],
                ]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Scheduled caption',
                ]]],
                'status' => 'SCHEDULED',
                'scheduled_at' => '2026-08-26T09:12:00+06:00',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Scheduled caption'],
        ]);
        $config = TelegramBotConfig::factory()->for($workspace)->connected()->create();
        $request = TelegramPostRequest::factory()->for($workspace)->create([
            'telegram_bot_config_id' => $config->id,
            'post_id' => $post->id,
            'state' => TelegramPostRequest::APPROVED,
        ]);

        $this->action->handle($post, [
            'confirm_ask' => false,
            'when' => '2026-08-26T09:12:00+06:00',
            'telegram_request_id' => $request->id,
        ]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('scheduled', $post->status);
        $this->assertSame('SCHEDULED', $post->postsyncer['groups'][0]['status']);
        $this->assertSame('2026-08-26T09:12:00+06:00', $post->postsyncer['groups'][0]['scheduled_at']);
        $this->assertSame(TelegramPostRequest::PUBLISHED, $request->refresh()->state);

        Http::assertSent(fn ($request) => $request->url() === 'https://postsyncer.com/api/v1/posts'
            && $request['schedule_type'] === 'schedule'
            && $request['schedule_for']['date'] === '2026-08-26'
            && $request['schedule_for']['timezone'] === 'Asia/Dhaka');
    }

    public function test_retry_resumes_after_a_later_group_fails_without_recreating_earlier_groups(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook', 'linkedin'],
            'captions' => [
                'main' => [
                    'facebook' => [
                        'caption' => 'FB caption',
                        'images' => ['https://example.com/fb.png'],
                    ],
                    'linkedin' => [
                        'caption' => 'LinkedIn caption',
                        'images' => [],
                    ],
                ],
            ],
        ]);

        $createCalls = 0;
        $retrying = false;
        Http::fake(function ($request) use (&$createCalls, &$retrying) {
            if (str_ends_with($request->url(), '/media/upload/url')) {
                return $retrying
                    ? Http::response(['media' => [['id' => 915]], 'count_stored' => 1], 200)
                    : Http::response(['media' => [], 'count_stored' => 0], 200);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/10') {
                return Http::response([
                    'id' => 10,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'LinkedIn caption', 'media' => []]],
                    'platforms' => [['platform' => 'linkedin', 'account_id' => 102, 'settings' => []]],
                    'status' => 'SCHEDULED',
                    'scheduled_at' => '2026-08-26T09:12:00+06:00',
                ], 200);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/11') {
                return Http::response([
                    'id' => 11,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'FB caption', 'media' => [['id' => 915]]]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'FB caption',
                    ]]],
                    'status' => 'SCHEDULED',
                    'scheduled_at' => '2026-08-26T09:12:00+06:00',
                ], 200);
            }

            if ($request->url() !== 'https://postsyncer.com/api/v1/posts') {
                return Http::response(['message' => 'Unexpected request'], 500);
            }

            $createCalls++;

            return Http::response([
                'id' => $createCalls === 1 ? 10 : 11,
                'status' => 'scheduled',
                'scheduled_at' => '2026-08-26T09:12:00+06:00',
            ], 201);
        });

        $options = [
            'confirm_ask' => false,
            'when' => '2026-08-26T09:12:00+06:00',
        ];

        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertNull($post->postsyncer);
        $this->assertCount(1, $post->publish_progress['completed_groups']);
        $this->assertSame('10', $post->publish_progress['completed_groups'][0]['post_id']);
        $this->assertIsString($post->publish_progress['completed_groups'][0]['group_key']);

        $retrying = true;

        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('scheduled', $post->status);
        $this->assertSame('succeeded', $post->publish_progress['state']);
        $this->assertCount(2, $post->postsyncer['groups']);
        $this->assertSame(['10', '11'], array_column($post->postsyncer['groups'], 'post_id'));
        $this->assertArrayNotHasKey('group_key', $post->postsyncer['groups'][0]);
        Http::assertSentCount(6);
    }

    public function test_failure_keeps_a_newer_reconciled_checkpoint_over_stale_local_progress(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook', 'linkedin'],
            'captions' => [
                'main' => [
                    'facebook' => [
                        'caption' => 'FB caption',
                        'images' => ['https://example.com/fb.png'],
                    ],
                    'linkedin' => [
                        'caption' => 'LinkedIn caption',
                        'images' => [],
                    ],
                ],
            ],
        ]);
        $createCalls = 0;

        Http::fake(function ($request) use ($post, &$createCalls) {
            if (str_ends_with($request->url(), '/media/upload/url')) {
                return Http::response([
                    'media' => [['id' => 915]],
                    'count_stored' => 1,
                ], 200);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/10') {
                return Http::response([
                    'id' => 10,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'LinkedIn caption', 'media' => []]],
                    'platforms' => [['platform' => 'linkedin', 'account_id' => 102, 'settings' => []]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            if ($request->url() !== 'https://postsyncer.com/api/v1/posts') {
                return Http::response(['message' => 'Unexpected request'], 500);
            }

            $createCalls++;
            if ($createCalls === 1) {
                return Http::response(['id' => 10, 'status' => 'published'], 201);
            }

            $latestPost = $post->fresh();
            $progress = $latestPost->publish_progress;
            $progress['completed_groups'][0]['post_id'] = '110';
            $progress['current']['phase'] = 'retryable';
            $progress['current']['media_ids'] = [916];
            $latestPost->forceFill(['publish_progress' => $progress])->save();

            return Http::response(['message' => 'invalid account'], 422);
        });

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('110', $post->publish_progress['completed_groups'][0]['post_id']);
        $this->assertSame('retryable', $post->publish_progress['current']['phase']);
        $this->assertSame(2, $createCalls);
    }

    public function test_duplicate_delivery_after_success_does_not_publish_again_or_mark_failure(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'published',
            ], 201),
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

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Publish once'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'must not publish'], 500),
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('posted', $post->status);
        Http::assertNothingSent();
    }

    public function test_stale_run_does_not_write_after_the_token_rotates_during_create(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
        ]);

        $createCalled = false;
        Http::fake(function ($request) use ($post, &$createCalled) {
            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                $createCalled = true;
                Post::query()->whereKey($post->id)->update([
                    'publish_state' => 'queued',
                    'publish_progress' => [
                        'run_token' => 'new-run',
                        'state' => 'queued',
                    ],
                ]);

                return Http::response(['id' => 42, 'status' => 'published'], 201);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $this->action->handle($post, ['confirm_ask' => false], 'old-run');

        $post->refresh();
        $this->assertSame('queued', $post->publish_state);
        $this->assertNull($post->postsyncer);
        $this->assertSame('new-run', $post->publish_progress['run_token']);
        $this->assertTrue($createCalled);
    }

    public function test_unknown_create_outcome_is_not_replayed(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'gateway timeout'], 500),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Publish once'],
        ]);
        $options = ['when' => '2026-08-26T09:12:00+06:00'];

        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('outcome is uncertain', (string) $post->publish_error);
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertNotNull($post->publish_progress['current']);
        $this->assertNotEmpty($post->publish_progress['current']['idempotency_key']);
        $this->assertSame([], $post->publish_progress['current']['media_ids']);
        $this->assertNull($post->postsyncer);

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 99,
                'status' => 'scheduled',
            ], 201),
        ]);

        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('uncertain', $post->publish_progress['state']);
        Http::assertNothingSent();
    }

    public function test_complete_progress_can_finalize_without_another_external_call(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'scheduled',
                'scheduled_at' => '2026-08-26T09:12:00+06:00',
            ], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Scheduled caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Scheduled caption',
                ]]],
                'status' => 'SCHEDULED',
                'scheduled_at' => '2026-08-26T09:12:00+06:00',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Scheduled caption'],
        ]);
        $options = [
            'when' => '2026-08-26T09:12:00+06:00',
            'confirm_ask' => false,
        ];

        $this->action->handle($post, $options);
        $post->refresh();
        $progress = $post->publish_progress;
        $post->forceFill([
            'status' => 'ready',
            'publish_state' => 'failed',
            'publish_error' => 'simulated finalization interruption',
            'postsyncer' => null,
            'publish_progress' => [
                ...$progress,
                'state' => 'failed',
            ],
        ])->save();

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'must not publish'], 500),
        ]);

        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('scheduled', $post->status);
        Http::assertNothingSent();
    }

    public function test_uncertain_create_can_be_verified_and_resumed(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'gateway timeout'], 500),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Scheduled caption'],
        ]);
        $options = [
            'when' => '2026-08-26T09:12:00+06:00',
            'confirm_ask' => false,
        ];

        $this->action->handle($post, $options);
        $post->refresh();

        Http::fake([
            'postsyncer.com/api/v1/posts/99' => Http::response([
                'id' => 99,
                'workspace_id' => 15211,
                'content' => [[
                    'text' => 'Scheduled caption',
                    'media' => [],
                ]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Scheduled caption',
                ]]],
                'status' => 'SCHEDULED',
                'scheduled_at' => '2026-08-26T09:12:00+06:00',
            ], 200),
        ]);

        $this->action->reconcile($post, 99);

        $post->refresh();
        $this->assertNull($post->publish_progress['current']);
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertSame('99', $post->publish_progress['completed_groups'][0]['post_id']);

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'message' => 'must not create again',
            ], 500),
        ]);

        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('scheduled', $post->status);
        Http::assertNothingSent();
    }

    public function test_reconciliation_replaces_a_duplicate_completed_checkpoint(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'message' => 'gateway timeout',
            ], 500),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
        ]);
        $options = ['confirm_ask' => false];

        $this->action->handle($post, $options);
        $post->refresh();

        $progress = $post->publish_progress;
        $progress['completed_groups'][] = [
            'index' => 0,
            'group_key' => $progress['current']['group_key'],
            'post_id' => '98',
            'status' => 'PUBLISHED',
            'scheduled_at' => null,
            'platforms' => ['facebook'],
            'language' => 'bangla',
        ];
        $post->forceFill(['publish_progress' => $progress])->save();

        Http::fake([
            'postsyncer.com/api/v1/posts/99' => Http::response([
                'id' => 99,
                'workspace_id' => 15211,
                'content' => [['text' => 'Caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $this->action->reconcile($post, 99);

        $post->refresh();
        $this->assertCount(1, $post->publish_progress['completed_groups']);
        $this->assertSame('99', $post->publish_progress['completed_groups'][0]['post_id']);

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'message' => 'must not create again',
            ], 500),
        ]);
        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        Http::assertNothingSent();
    }

    public function test_partial_reconciliation_records_published_and_supplemental_groups(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'message' => 'gateway timeout',
            ], 500),
        ]);

        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'publish_enabled' => true,
            'languages' => [
                'bangla' => [
                    'workspace_id' => '15211',
                    'platforms' => [
                        'facebook' => ['account_id' => 100],
                        'tiktok' => ['account_id' => 3508],
                    ],
                ],
            ],
            'post_types' => [
                'platforms' => [
                    'facebook' => ['text' => 'on'],
                    'tiktok' => ['text' => 'on'],
                ],
                'overrides' => [],
            ],
        ]);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook', 'tiktok'],
            'captions' => [
                'facebook' => 'Caption',
                'tiktok' => 'Caption',
            ],
        ]);

        $this->action->handle($post, ['confirm_ask' => true]);
        $post->refresh();

        Http::fake([
            'postsyncer.com/api/v1/posts/99' => Http::response([
                'id' => 99,
                'workspace_id' => 15211,
                'content' => [['text' => 'Caption', 'media' => []]],
                'platforms' => [
                    ['platform' => 'facebook', 'status' => 'PUBLISHED', 'settings' => [
                        'post_type' => 'POST', 'caption' => 'Caption',
                    ]],
                    ['platform' => 'tiktok', 'status' => 'FAILED', 'settings' => [
                        'description' => 'Caption',
                    ]],
                ],
                'status' => 'PARTIALLY_FAILED',
            ], 200),
            'postsyncer.com/api/v1/analytics/posts/99' => Http::response([
                'accounts' => [
                    ['account_id' => 100, 'platform' => 'facebook'],
                    ['account_id' => 3508, 'platform' => 'tiktok'],
                ],
            ], 200),
            'postsyncer.com/api/v1/posts/100' => Http::response([
                'id' => 100,
                'workspace_id' => 15211,
                'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                'platforms' => [
                    ['platform' => 'tiktok', 'status' => 'PUBLISHED', 'settings' => [
                        'description' => 'Caption',
                    ]],
                ],
                'status' => 'PUBLISHED',
            ], 200),
            'postsyncer.com/api/v1/analytics/posts/100' => Http::response([
                'accounts' => [
                    ['account_id' => 3508, 'platform' => 'tiktok'],
                ],
            ], 200),
        ]);

        $this->action->reconcile($post, 99, true, [[
            'postsyncer_id' => 100,
            'platforms' => ['tiktok'],
            'media_ids' => [915],
        ]]);

        $post->refresh();
        $progress = $post->publish_progress;
        $this->assertSame(['facebook'], $progress['completed_groups'][0]['platforms']);
        $this->assertSame('100', $progress['supplemental_groups'][0]['post_id']);

        $this->action->handle($post, ['confirm_ask' => true]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertCount(2, $post->postsyncer['groups']);
        $this->assertSame(['facebook'], $post->postsyncer['groups'][0]['platforms']);
        $this->assertSame(['tiktok'], $post->postsyncer['groups'][1]['platforms']);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://postsyncer.com/api/v1/posts');
    }

    public function test_partial_failure_recovery_creates_failed_platform_replacement_via_content_machine(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [['id' => 915]],
                'count_stored' => 1,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::sequence()
                ->push(['message' => 'gateway timeout'], 500)
                ->push([
                    'id' => 100,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                    'platforms' => [[
                        'platform' => 'tiktok',
                        'status' => 'PUBLISHED',
                        'settings' => ['description' => 'Caption'],
                    ]],
                    'status' => 'PUBLISHED',
                ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'publish_enabled' => true,
            'languages' => [
                'bangla' => [
                    'workspace_id' => '15211',
                    'platforms' => [
                        'facebook' => ['account_id' => 100],
                        'tiktok' => ['account_id' => 3508],
                    ],
                ],
            ],
            'post_types' => [
                'platforms' => [
                    'facebook' => ['photo' => 'on'],
                    'tiktok' => ['photo' => 'on'],
                ],
                'overrides' => [],
            ],
        ]);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook', 'tiktok'],
            'captions' => [
                'facebook' => 'Caption',
                'tiktok' => 'Caption',
            ],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);

        try {
            $this->action->handle($post, ['confirm_ask' => true]);
        } catch (PostsyncerException) {
            // The uncertain create is the state this recovery test exercises.
        }
        $post->refresh();
        $this->assertSame('uncertain', $post->publish_progress['state']);

        Http::fake(function ($request) {
            $url = $request->url();

            if ($request->method() === 'POST') {
                return Http::response([
                    'id' => 100,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                    'platforms' => [[
                        'platform' => 'tiktok',
                        'status' => 'PUBLISHED',
                        'settings' => ['description' => 'Caption'],
                    ]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            if ($url === 'https://postsyncer.com/api/v1/posts/99') {
                return Http::response([
                    'id' => 99,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                    'platforms' => [
                        ['platform' => 'facebook', 'status' => 'PUBLISHED', 'settings' => [
                            'post_type' => 'POST', 'caption' => 'Caption',
                        ]],
                        ['platform' => 'tiktok', 'status' => 'FAILED', 'settings' => [
                            'description' => 'Caption',
                        ]],
                    ],
                    'status' => 'PARTIALLY_FAILED',
                ], 200);
            }

            if ($url === 'https://postsyncer.com/api/v1/analytics/posts/99') {
                return Http::response([
                    'accounts' => [
                        ['account_id' => 100, 'platform' => 'facebook'],
                        ['account_id' => 3508, 'platform' => 'tiktok'],
                    ],
                ], 200);
            }

            if ($url === 'https://postsyncer.com/api/v1/posts/100') {
                return Http::response([
                    'id' => 100,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                    'platforms' => [[
                        'platform' => 'tiktok',
                        'status' => 'PUBLISHED',
                        'settings' => ['description' => 'Caption'],
                    ]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            if ($url === 'https://postsyncer.com/api/v1/analytics/posts/100') {
                return Http::response([
                    'accounts' => [['account_id' => 3508, 'platform' => 'tiktok']],
                ], 200);
            }

            return Http::response(['message' => 'unexpected request'], 500);
        });

        $this->action->recoverPartialFailure($post, 99);

        $post->refresh();
        $progress = $post->publish_progress;
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('failed', $progress['state']);
        $this->assertNull($progress['current']);
        $this->assertSame('completed', $progress['partial_recovery']['state']);
        $this->assertSame('100', $progress['supplemental_groups'][0]['post_id']);
        $this->assertSame(['facebook'], $progress['completed_groups'][0]['platforms']);

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'message' => 'must not create again',
            ], 500),
        ]);
        $this->action->handle($post, ['confirm_ask' => true]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertCount(2, $post->postsyncer['groups']);
        Http::assertNothingSent();
    }

    public function test_reconciliation_rejects_a_failed_remote_post(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Scheduled caption'],
        ]);
        $options = [
            'when' => '2026-08-26T09:12:00+06:00',
            'confirm_ask' => false,
        ];

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'gateway timeout'], 500),
        ]);
        $this->action->handle($post, $options);

        Http::fake([
            'postsyncer.com/api/v1/posts/99' => Http::response([
                'id' => 99,
                'workspace_id' => 15211,
                'content' => [[
                    'text' => 'Scheduled caption',
                    'media' => [],
                ]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Scheduled caption',
                ]]],
                'status' => 'FAILED',
                'scheduled_at' => '2026-08-26T09:12:00+06:00',
            ], 200),
        ]);

        $this->expectException(PostsyncerException::class);
        $this->expectExceptionMessage('not in a publishable state');
        $this->action->reconcile($post, 99);
    }

    public function test_confirm_failed_reconciliation_requires_the_explicit_flag(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Scheduled caption'],
        ]);
        $options = [
            'when' => '2026-08-26T09:12:00+06:00',
            'confirm_ask' => false,
        ];

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'gateway timeout'], 500),
        ]);
        $this->action->handle($post, $options);

        Http::fake([
            'postsyncer.com/api/v1/posts/99' => Http::response([
                'id' => 99,
                'workspace_id' => 15211,
                'content' => [['text' => 'Scheduled caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Scheduled caption',
                ]]],
                'status' => 'FAILED',
                'scheduled_at' => '2026-08-26T09:12:00+06:00',
            ], 200),
        ]);

        try {
            $this->action->reconcile($post, 99);
            $this->fail('Reconciliation should require explicit confirmation for FAILED.');
        } catch (PostsyncerException $exception) {
            $this->assertStringContainsString('not in a publishable state', $exception->getMessage());
        }

        $this->action->reconcile($post, 99, true);

        $post->refresh();
        $group = $post->publish_progress['completed_groups'][0];
        $this->assertSame('FAILED', $group['status']);
        $this->assertSame('FAILED', $group['remote_status']);
        $this->assertTrue($group['operator_confirmed']);

        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['message' => 'must not create again'], 500),
        ]);
        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('scheduled', $post->status);
        $this->assertSame('FAILED', $post->postsyncer['groups'][0]['status']);
        Http::assertNothingSent();
    }

    public function test_transient_media_failure_is_rethrown_for_queue_retry(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'message' => 'temporary outage',
            ], 503),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);

        $this->expectException(PostsyncerException::class);
        $this->action->handle($post, ['confirm_ask' => false]);
    }

    private function attachScratchpadFile(
        Post $post,
        Workspace $workspace,
        string $filename,
        string $kind,
        string $role,
        int $position,
        ?string $platform = null,
        ?string $language = null,
    ): MediaAsset {
        $media = MediaAsset::factory()->for($workspace)->create([
            'kind' => $kind,
            'disk' => 'scratchpad',
            'path' => $workspace->id.'/'.$filename,
            'original_filename' => $filename,
            'mime' => $kind === 'video' ? 'video/mp4' : 'image/png',
        ]);
        Storage::disk('scratchpad')->put($media->path, $filename);
        Attachment::factory()->for($post, 'attachable')->for($media)->create([
            'role' => $role,
            'platform' => $platform,
            'language' => $language,
            'position' => $position,
        ]);

        return $media;
    }

    public function test_publish_ignores_motion_slides_and_uploads_only_the_image_set(): void
    {
        Storage::fake('scratchpad');
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [['id' => 915]],
                'count_stored' => 1,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::response(['id' => 42, 'status' => 'published'], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'IG caption', 'media' => [['id' => 915]]]],
                'platforms' => [
                    ['platform' => 'instagram', 'account_id' => 101, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'IG caption',
                    ]],
                ],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'draft',
            'publish_state' => 'queued',
            'language' => 'bn',
            'platforms' => ['instagram'],
            'captions' => ['main' => ['instagram' => ['caption' => 'IG caption']]],
        ]);
        $cover = $this->attachScratchpadFile($post, $workspace, 'cover.png', 'image', 'image', 0);
        $slide = $this->attachScratchpadFile(
            $post,
            $workspace,
            'slide-1.mp4',
            'video',
            'motion',
            1,
            'instagram',
            'bn',
        );

        $this->action->handle($post, ['confirm_ask' => false]);

        $this->assertSame('succeeded', $post->refresh()->publish_state);
        $upload = Http::recorded(
            fn ($request): bool => $request->url() === 'https://postsyncer.com/api/v1/media/upload/url',
        )->first();
        $urls = $upload[0]->data()['urls'];

        $this->assertCount(1, $urls);
        $this->assertStringContainsString("/publish-media/posts/{$post->id}/{$cover->id}?", $urls[0]);
        $this->assertStringNotContainsString("/{$slide->id}?", $urls[0]);
    }

    public function test_publish_with_a_facebook_motion_list_still_uploads_only_its_images(): void
    {
        Storage::fake('scratchpad');
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [['id' => 915]],
                'count_stored' => 1,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::response(['id' => 42, 'status' => 'published'], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'FB caption', 'media' => [['id' => 915]]]],
                'platforms' => [
                    ['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'FB caption',
                    ]],
                ],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'draft',
            'publish_state' => 'queued',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['main' => ['facebook' => [
                'caption' => 'FB caption',
                'images' => ['cover.png'],
                'motion' => ['slide-1.mp4'],
            ]]],
        ]);
        $cover = $this->attachScratchpadFile($post, $workspace, 'cover.png', 'image', 'image', 0);
        $slide = $this->attachScratchpadFile(
            $post,
            $workspace,
            'slide-1.mp4',
            'video',
            'motion',
            1,
            'instagram',
            'bn',
        );

        $this->action->handle($post, ['confirm_ask' => false]);

        $this->assertSame('succeeded', $post->refresh()->publish_state);
        $upload = Http::recorded(
            fn ($request): bool => $request->url() === 'https://postsyncer.com/api/v1/media/upload/url',
        )->first();
        $urls = $upload[0]->data()['urls'];

        $this->assertCount(1, $urls);
        $this->assertStringContainsString("/publish-media/posts/{$post->id}/{$cover->id}?", $urls[0]);
        $this->assertStringNotContainsString("/{$slide->id}?", $urls[0]);
    }

    public function test_youtube_image_group_rejected_by_postsyncer_is_a_failed_group_not_a_blind_retry(): void
    {
        Storage::fake('scratchpad');
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [['id' => 915], ['id' => 916]],
                'count_stored' => 2,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::response([
                'message' => 'YouTube rejected the image set',
            ], 422),
        ]);

        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'publish_enabled' => true,
            'languages' => [
                'bangla' => [
                    'workspace_id' => '15211',
                    'platforms' => [
                        'youtube' => ['account_id' => 103, 'handle' => '@harun'],
                    ],
                ],
            ],
            'post_types' => [
                'platforms' => [
                    'youtube' => ['reel' => 'on', 'photo' => 'ask', 'carousel' => 'ask'],
                ],
                'overrides' => [],
            ],
        ]);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'draft',
            'publish_state' => 'queued',
            'language' => 'bn',
            'platforms' => ['youtube'],
            'captions' => [
                'main' => [
                    'youtube' => ['caption' => 'YT caption', 'images' => ['a.png', 'b.png']],
                ],
            ],
        ]);
        $this->attachScratchpadFile($post, $workspace, 'a.png', 'image', 'image', 0);
        $this->attachScratchpadFile($post, $workspace, 'b.png', 'image', 'image', 1);

        // Confirmed ask gate. The 422 must be recorded, not thrown back to the queue.
        $this->action->handle($post, ['confirm_ask' => true]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('PostSyncer API error 422', (string) $post->publish_error);
        $progress = $post->publish_progress;
        $this->assertSame('failed', $progress['state']);
        $this->assertSame([], $progress['completed_groups'] ?? []);
        $this->assertSame(0, $progress['current']['index']);
        $this->assertSame('retryable', $progress['current']['phase']);
        Http::assertSentCount(2);
    }

    public function test_failure_leaves_pipeline_status_and_sets_publish_error(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'message' => 'Invalid workspace',
            ], 422),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook', 'instagram'],
            'captions' => [
                'main' => [
                    'facebook' => ['caption' => 'FB caption'],
                    'instagram' => ['caption' => 'IG caption'],
                ],
            ],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);
        $config = TelegramBotConfig::factory()->for($workspace)->connected()->create();
        $request = TelegramPostRequest::factory()->for($workspace)->create([
            'telegram_bot_config_id' => $config->id,
            'post_id' => $post->id,
            'state' => TelegramPostRequest::APPROVED,
        ]);

        $this->action->handle($post, [
            'confirm_ask' => false,
            'telegram_request_id' => $request->id,
        ]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('PostSyncer API error 422', $post->publish_error);
        $this->assertSame('ready', $post->status);
        $this->assertNull($post->postsyncer);
        $this->assertSame(TelegramPostRequest::FAILED, $request->refresh()->state);
        $this->assertStringContainsString('PostSyncer API error 422', (string) $request->error_message);
    }

    public function test_dashboard_publish_does_not_change_telegram_request_state(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'published',
            ], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Dashboard publish', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Dashboard publish',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Dashboard publish'],
        ]);
        $config = TelegramBotConfig::factory()->for($workspace)->connected()->create();
        $request = TelegramPostRequest::factory()->for($workspace)->create([
            'telegram_bot_config_id' => $config->id,
            'post_id' => $post->id,
            'state' => TelegramPostRequest::APPROVED,
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $this->assertSame(TelegramPostRequest::APPROVED, $request->refresh()->state);
    }

    public function test_worker_fails_closed_when_dashboard_publish_is_disabled(): void
    {
        Http::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        PostsyncerConfig::write($workspace, ['publish_enabled' => false]);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Disabled publish'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('PostSyncer publishing is disabled in Settings.', $post->publish_error);
        Http::assertNothingSent();
    }

    public function test_dashboard_publish_failure_does_not_change_telegram_request_state(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'message' => 'Invalid account configuration',
            ], 422),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Dashboard failure'],
        ]);
        $config = TelegramBotConfig::factory()->for($workspace)->connected()->create();
        $request = TelegramPostRequest::factory()->for($workspace)->create([
            'telegram_bot_config_id' => $config->id,
            'post_id' => $post->id,
            'state' => TelegramPostRequest::APPROVED,
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $this->assertSame(TelegramPostRequest::APPROVED, $request->refresh()->state);
    }

    public function test_create_validation_error_is_not_marked_as_uncertain_or_retried(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'message' => 'Invalid account configuration',
            ], 422),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('Invalid account configuration', (string) $post->publish_error);
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertNull($post->publish_progress['current']);
    }

    public function test_failed_create_can_retry_after_content_plan_changes(): void
    {
        $createCalls = 0;
        Http::fake(function ($request) use (&$createCalls) {
            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                $createCalls++;

                return $createCalls === 1
                    ? Http::response(['message' => 'invalid caption'], 422)
                    : Http::response(['id' => 42, 'status' => 'published'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                return Http::response([
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Changed caption', 'media' => []]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'Changed caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Original caption'],
        ]);
        $options = ['confirm_ask' => false];

        $this->action->handle($post, $options);
        $post->update(['captions' => ['facebook' => 'Changed caption']]);
        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame(2, $createCalls);
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
    }

    public function test_create_response_without_a_status_is_not_finalized(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
            ], 201),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('outcome is uncertain', (string) $post->publish_error);
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertNotNull($post->publish_progress['current']);
        $this->assertNull($post->postsyncer);
    }

    public function test_publish_now_accepts_a_post_still_in_progress(): void
    {
        // TikTok photo posts are still IN_PROGRESS when CM looks the post up right after the create.
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['id' => 42, 'status' => 'IN_QUEUE'], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Caption',
                ]]],
                'status' => 'IN_PROGRESS',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('IN_PROGRESS', $post->postsyncer['groups'][0]['status']);
    }

    public function test_failed_create_response_is_not_finalized(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'FAILED',
            ], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Caption',
                ]]],
                'status' => 'FAILED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('not in a publishable state', (string) $post->publish_error);
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertNotNull($post->publish_progress['current']);
        $this->assertNull($post->postsyncer);
    }

    public function test_scheduled_create_response_must_include_the_requested_schedule(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'SCHEDULED',
            ], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Caption',
                ]]],
                'status' => 'SCHEDULED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
        ]);

        $this->action->handle($post, [
            'confirm_ask' => false,
            'when' => '2026-08-26T09:12:00+06:00',
        ]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('no verifiable schedule', (string) $post->publish_error);
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertNotNull($post->publish_progress['current']);
        $this->assertNull($post->postsyncer);
    }

    public function test_post_changes_during_publish_are_not_finalized_as_success(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Original caption'],
        ]);
        $changed = false;

        Http::fake(function ($request) use ($post, &$changed) {
            if ($request->url() === 'https://postsyncer.com/api/v1/posts' && ! $changed) {
                Post::query()->whereKey($post->id)->update([
                    'captions' => ['facebook' => 'Changed caption'],
                ]);
                $changed = true;

                return Http::response(['id' => 42, 'status' => 'published'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                return Http::response([
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Original caption', 'media' => []]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'Original caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('changed while', (string) $post->publish_error);
        $this->assertNull($post->postsyncer);
    }

    public function test_plan_drift_can_be_recovered_from_the_stored_payload_snapshot(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Original caption'],
        ]);
        $changed = false;

        Http::fake(function ($request) use ($post, &$changed) {
            if ($request->url() === 'https://postsyncer.com/api/v1/posts' && ! $changed) {
                Post::query()->whereKey($post->id)->update([
                    'captions' => ['facebook' => 'Changed caption'],
                ]);
                $changed = true;

                return Http::response(['id' => 42, 'status' => 'published'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                return Http::response([
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Original caption', 'media' => []]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'Original caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $this->action->handle($post, ['confirm_ask' => false]);
        $post->refresh();

        $this->assertSame('failed', $post->publish_state);
        $this->assertNull($post->postsyncer);
        $this->assertCount(1, $post->publish_progress['completed_groups']);

        $this->action->recoverPlanDrift($post);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('posted', $post->status);
        $this->assertTrue($post->publish_progress['plan_drift_recovered']);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
        $this->assertSame(2, count(Http::recorded(fn ($request): bool => $request->url() === 'https://postsyncer.com/api/v1/posts/42')));
    }

    public function test_empty_media_upload_response_fails_instead_of_publishing_text(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [],
                'count_stored' => 0,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'published',
            ], 201),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => [
                'main' => [
                    'facebook' => ['caption' => 'FB caption'],
                ],
            ],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('incomplete media upload response', (string) $post->publish_error);
        $this->assertSame('ready', $post->status);
        Http::assertNotSent(fn ($request) => $request->url() === 'https://postsyncer.com/api/v1/posts');
    }

    public function test_missing_account_mapping_is_retriable_without_uploading_media(): void
    {
        $ready = false;
        Http::fake(function ($request) use (&$ready) {
            if (! $ready) {
                return Http::response(['message' => 'Unexpected request'], 500);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/media/upload/url') {
                return Http::response([
                    'media' => [['id' => 915]],
                    'count_stored' => 1,
                ], 200);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                return Http::response(['id' => 42, 'status' => 'published'], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                return Http::response([
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'Caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        PostsyncerConfig::write($workspace, [
            'languages' => [
                'bangla' => [
                    'platforms' => [
                        'facebook' => ['account_id' => null],
                    ],
                ],
            ],
        ]);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
            'image_drive_urls' => ['https://drive.google.com/file/d/image/view'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('No account id mapped', (string) $post->publish_error);
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertNull($post->publish_progress['current']);
        $this->assertTrue($post->canRetryPublish());
        Http::assertNothingSent();

        PostsyncerConfig::write($workspace, [
            'languages' => [
                'bangla' => [
                    'platforms' => [
                        'facebook' => ['account_id' => 100],
                    ],
                ],
            ],
        ]);
        $ready = true;

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
    }

    public function test_legacy_missing_account_checkpoint_reuses_registered_media_after_mapping_fix(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [['id' => 999]],
                'count_stored' => 1,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'published',
            ], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        PostsyncerConfig::write($workspace, [
            'languages' => [
                'bangla' => [
                    'platforms' => [
                        'facebook' => ['account_id' => null],
                    ],
                ],
            ],
        ]);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
            'image_drive_urls' => ['https://drive.google.com/file/d/image/view'],
        ]);
        $legacy = $this->legacyGroup($post, $workspace);
        PostsyncerConfig::write($workspace, [
            'languages' => [
                'bangla' => [
                    'platforms' => [
                        'facebook' => ['account_id' => 100],
                    ],
                ],
            ],
        ]);
        $post->forceFill([
            'publish_state' => 'failed',
            'publish_error' => 'PostSyncer create outcome is uncertain. Reconcile PostSyncer before retrying. No account id mapped for platform facebook.',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-1',
                'run_token' => 'run-1',
                'options' => ['when' => null, 'confirm_ask' => false],
                'plan_hash' => 'legacy-plan',
                'planned_groups' => [['index' => 0, 'group_key' => $legacy['key']]],
                'completed_groups' => [],
                'current' => [
                    'index' => 0,
                    'group_key' => $legacy['key'],
                    'phase' => 'creating',
                    'idempotency_key' => 'legacy-request',
                    'media_ids' => [915],
                    'media_urls' => $legacy['media_urls'],
                ],
                'state' => 'uncertain',
            ],
        ])->save();

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/media/upload/url'));
        Http::assertSent(fn ($request): bool => $request->url() === 'https://postsyncer.com/api/v1/posts'
            && $request['content'][0]['media'] === [915]);
    }

    public function test_legacy_missing_account_checkpoint_is_not_rebound_when_media_changes(): void
    {
        Http::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        PostsyncerConfig::write($workspace, [
            'languages' => [
                'bangla' => [
                    'platforms' => [
                        'facebook' => ['account_id' => null],
                    ],
                ],
            ],
        ]);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
            'image_drive_urls' => ['https://drive.google.com/file/d/image/view'],
        ]);
        $legacy = $this->legacyGroup($post, $workspace);
        PostsyncerConfig::write($workspace, [
            'languages' => [
                'bangla' => [
                    'platforms' => [
                        'facebook' => ['account_id' => 100],
                    ],
                ],
            ],
        ]);
        $post->forceFill([
            'publish_state' => 'failed',
            'publish_error' => 'No account id mapped for platform facebook.',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-1',
                'run_token' => 'run-1',
                'options' => ['when' => null, 'confirm_ask' => false],
                'plan_hash' => 'legacy-plan',
                'planned_groups' => [['index' => 0, 'group_key' => $legacy['key']]],
                'completed_groups' => [],
                'current' => [
                    'index' => 0,
                    'group_key' => $legacy['key'],
                    'phase' => 'creating',
                    'idempotency_key' => 'legacy-request',
                    'media_ids' => [915],
                    'media_urls' => ['https://example.com/a-different-image.png'],
                ],
                'state' => 'uncertain',
            ],
        ])->save();

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('cannot be repaired safely', (string) $post->publish_error);
        $this->assertSame('uncertain', $post->publish_progress['state']);
        Http::assertNothingSent();
    }

    public function test_partial_publish_account_mapping_rebases_only_the_unfinished_group(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/accounts' => Http::response([
                'data' => [[
                    'id' => 7541,
                    'workspace_id' => 853,
                    'platform' => 'instagram',
                    'username' => 'harundotdev',
                    'has_expired' => false,
                ]],
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        PostsyncerConfig::write($workspace, [
            'languages' => [
                'english' => [
                    'workspace_id' => '853',
                    'platforms' => [
                        'facebook' => ['account_id' => 200, 'handle' => '@english'],
                        'instagram' => ['account_id' => 7364, 'handle' => '@harundotdev'],
                    ],
                ],
            ],
            'post_types' => [
                'platforms' => [
                    'facebook' => ['text' => 'on'],
                    'instagram' => ['text' => 'on'],
                ],
                'overrides' => [],
            ],
        ]);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook', 'instagram'],
            'captions' => [
                'Bangla' => [
                    'facebook' => ['caption' => 'Bangla caption'],
                ],
                'English' => [
                    'facebook' => ['caption' => 'English Facebook caption'],
                    'instagram' => ['caption' => 'English Instagram caption'],
                ],
            ],
        ]);

        $config = PostsyncerConfig::fromWorkspace($workspace);
        $options = [
            'when' => '2026-09-04T09:23:00+06:00',
            'platforms' => ['facebook', 'instagram'],
            'confirm_ask' => false,
        ];
        $oldPlan = $this->action->freezePlan($post, $config, $options);
        $oldCurrentKey = $oldPlan['groups'][1]['group_key'];
        $oldIdempotencyKey = hash('sha256', 'operation-repair|1|'.$oldCurrentKey);

        $post->forceFill([
            'publish_state' => 'failed',
            'publish_error' => 'PostSyncer account 7364 was not found.',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-repair',
                'run_token' => 'run-repair',
                'options' => $oldPlan['options'],
                'plan_hash' => $oldPlan['hash'],
                'planned_groups' => $oldPlan['groups'],
                'completed_groups' => [[
                    'index' => 0,
                    'group_key' => $oldPlan['groups'][0]['group_key'],
                    'post_id' => '135500',
                    'status' => 'SCHEDULED',
                    'scheduled_at' => '2026-09-04 09:23',
                    'platforms' => ['facebook'],
                    'language' => 'bangla',
                ]],
                'current' => [
                    'index' => 1,
                    'group_key' => $oldCurrentKey,
                    'phase' => 'retryable',
                    'idempotency_key' => $oldIdempotencyKey,
                    'media_ids' => [],
                    'media_urls' => [],
                ],
                'state' => 'failed',
            ],
        ])->save();

        $this->action->repairAccountMapping(
            $post,
            $workspace,
            new RepairPostAccountMappingData('english', 'instagram', '7364', '7541'),
        );

        $post->refresh();
        $workspace->refresh();
        $updatedConfig = PostsyncerConfig::fromWorkspace($workspace);
        $updatedProgress = $post->publish_progress;
        $updatedCurrent = $updatedProgress['current'];

        $this->assertSame(
            '7541',
            (string) $updatedConfig->language('english')['platforms']['instagram']['account_id'],
        );
        $this->assertSame('@harundotdev', $updatedConfig->language('english')['platforms']['instagram']['handle']);
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('failed', $updatedProgress['state']);
        $this->assertNotSame($oldPlan['hash'], $updatedProgress['plan_hash']);
        $this->assertSame($oldPlan['groups'][0]['group_key'], $updatedProgress['completed_groups'][0]['group_key']);
        $this->assertNotSame($oldCurrentKey, $updatedCurrent['group_key']);
        $this->assertNotSame($oldIdempotencyKey, $updatedCurrent['idempotency_key']);
        $this->assertSame('retryable', $updatedCurrent['phase']);
        $this->assertSame('7541', (string) $updatedCurrent['expected_payload']['accounts'][1]['id']);
        $this->assertStringContainsString('repaired from 7364 to 7541', (string) $post->publish_error);
        Http::assertSentCount(1);
    }

    public function test_account_mapping_repair_refuses_an_unverified_target_account(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/accounts' => Http::response(['data' => []], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        PostsyncerConfig::write($workspace, [
            'languages' => [
                'english' => [
                    'workspace_id' => '853',
                    'platforms' => [
                        'instagram' => ['account_id' => 7364],
                    ],
                ],
            ],
        ]);
        $post = Post::factory()->for($workspace)->create([
            'language' => 'en',
            'platforms' => ['instagram'],
            'captions' => ['instagram' => 'Caption'],
        ]);

        $this->expectException(PostsyncerException::class);
        $this->expectExceptionMessage('was not found in workspace 853');

        $this->action->repairAccountMapping(
            $post,
            $workspace,
            new RepairPostAccountMappingData('english', 'instagram', '7364', '7541'),
        );

        $workspace->refresh();
        $this->assertSame(
            '7364',
            (string) PostsyncerConfig::fromWorkspace($workspace)
                ->language('english')['platforms']['instagram']['account_id'],
        );
    }

    public function test_create_reconciliation_rejects_an_uncertain_media_upload(): void
    {
        Http::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'publish_state' => 'failed',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-1',
                'run_token' => 'run-1',
                'options' => ['when' => null, 'confirm_ask' => false],
                'plan_hash' => 'plan-1',
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => [
                    'index' => 0,
                    'group_key' => 'group-1',
                    'phase' => 'uploading',
                    'idempotency_key' => 'request-1',
                    'media_ids' => [],
                    'media_urls' => ['https://example.com/image.png'],
                ],
                'state' => 'uncertain',
            ],
        ]);

        $exception = null;
        try {
            $this->action->reconcile($post, 99);
        } catch (PostsyncerException $thrown) {
            $exception = $thrown;
        }

        $this->assertInstanceOf(PostsyncerException::class, $exception);
        $this->assertStringContainsString('uncertain postsyncer create', strtolower((string) $exception?->getMessage()));
        Http::assertNothingSent();
    }

    public function test_retryable_media_checkpoint_without_plan_metadata_is_not_reset(): void
    {
        Http::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
            'publish_state' => 'failed',
            'publish_error' => 'PostSyncer create was rejected.',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-1',
                'run_token' => 'run-1',
                'options' => ['when' => null, 'confirm_ask' => false],
                'plan_hash' => null,
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => [
                    'index' => 0,
                    'group_key' => 'group-1',
                    'phase' => 'retryable',
                    'idempotency_key' => 'request-1',
                    'media_ids' => [915],
                ],
                'state' => 'failed',
            ],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertStringContainsString('no plan metadata', (string) $post->publish_error);
        $this->assertSame('retryable', $post->publish_progress['current']['phase']);
        $this->assertSame([915], $post->publish_progress['current']['media_ids']);
        Http::assertNothingSent();
    }

    /**
     * A one-image Facebook post whose PostSyncer calls answer 429 the given number of times
     * before they work.
     *
     * @param  array{upload?: int, create?: int, verify?: int}  $rateLimited
     * @param  array<string, int>  $calls
     * @param  array<string, string>  $headers
     */
    private function rateLimitedPost(
        array $rateLimited,
        array &$calls,
        string $message = 'Too Many Attempts.',
        array $headers = ['Retry-After' => '50'],
    ): Post {
        Sleep::fake();
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $calls = ['upload' => 0, 'create' => 0, 'verify' => 0];

        Http::fake(function ($request) use ($rateLimited, &$calls, $message, $headers) {
            $call = match (true) {
                str_ends_with($request->url(), '/media/upload/url') => 'upload',
                $request->url() === 'https://postsyncer.com/api/v1/posts' => 'create',
                default => 'verify',
            };

            if ($call === 'create' && $message === 'timeout') {
                throw new ConnectionException('Operation timed out');
            }

            if (++$calls[$call] <= ($rateLimited[$call] ?? 0)) {
                return Http::response(['message' => $message], 429, $headers);
            }

            return match ($call) {
                'upload' => Http::response(['media' => [['id' => 915]], 'count_stored' => 1], 200),
                'create' => Http::response(['id' => 42, 'status' => 'published'], 201),
                default => Http::response([
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST', 'caption' => 'Caption',
                    ]]],
                    'status' => 'PUBLISHED',
                ], 200),
            };
        });

        return Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);
    }

    public function test_a_rate_limited_image_upload_and_create_wait_and_then_succeed(): void
    {
        $calls = [];
        $post = $this->rateLimitedPost(['upload' => 1, 'create' => 1], $calls);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
        $this->assertSame(['upload' => 2, 'create' => 2, 'verify' => 1], $calls);
        Sleep::assertSequence([Sleep::for(52)->seconds(), Sleep::for(52)->seconds()]);
    }

    public function test_a_rate_limit_that_outlasts_the_retries_is_a_plain_retryable_failure(): void
    {
        $calls = [];
        $post = $this->rateLimitedPost(['upload' => 3], $calls);

        // Not rethrown: the job has already waited, so the worker must not spin on it.
        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertNull($post->publish_progress['current']);
        $this->assertStringContainsString('rate limit', (string) $post->publish_error);
        $this->assertStringContainsString('Retry in a minute', (string) $post->publish_error);
        $this->assertStringNotContainsString('uncertain', (string) $post->publish_error);
        // Two padded 52-second waits fit the 120-second budget; the third 429 ends the attempt.
        Sleep::assertSequence([Sleep::for(52)->seconds(), Sleep::for(52)->seconds()]);
        $this->assertSame(3, $calls['upload']);

        // No reconciliation step: publishing again simply works.
        $this->action->handle($post, ['confirm_ask' => false]);

        $this->assertSame('succeeded', $post->refresh()->publish_state);
        $this->assertSame(4, $calls['upload']);
    }

    public function test_a_rate_limited_create_keeps_its_uploaded_media_for_the_retry(): void
    {
        $calls = [];
        $post = $this->rateLimitedPost(['create' => 3], $calls);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertSame('retryable', $post->publish_progress['current']['phase']);
        $this->assertStringContainsString('rate limit', (string) $post->publish_error);

        $this->action->handle($post, ['confirm_ask' => false]);

        $this->assertSame('succeeded', $post->refresh()->publish_state);
        $this->assertSame(1, $calls['upload']);
    }

    public function test_a_429_on_create_without_the_throttle_signature_is_not_resent_and_stays_uncertain(): void
    {
        $calls = [];
        // Relayed by PostSyncer's create handler, which may already have stored the post.
        $post = $this->rateLimitedPost(
            ['create' => 9],
            $calls,
            'Instagram rate limit reached',
            ['Retry-After' => '5', 'X-RateLimit-Remaining' => '0'],
        );

        $this->action->handle($post, ['confirm_ask' => false]);
        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame(1, $calls['create']);
        Sleep::assertNeverSlept();
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertSame('creating', $post->publish_progress['current']['phase']);
        $this->assertStringContainsString('create outcome is uncertain', (string) $post->publish_error);
        $this->assertStringNotContainsString('before storing anything', (string) $post->publish_error);
    }

    public function test_a_rate_limited_verify_lookup_after_create_stays_uncertain_and_says_the_post_exists(): void
    {
        $calls = [];
        $post = $this->rateLimitedPost(['verify' => 99], $calls);

        $this->action->handle($post, ['confirm_ask' => false]);
        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame(1, $calls['create']);
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertStringContainsString('PostSyncer accepted post 42', (string) $post->publish_error);
        $this->assertStringContainsString('rejected the lookup', (string) $post->publish_error);
        $this->assertStringNotContainsString('before storing anything', (string) $post->publish_error);
        $this->assertStringNotContainsString('Retry in a minute', (string) $post->publish_error);
    }

    public function test_a_create_timeout_still_becomes_uncertain(): void
    {
        $calls = [];
        $post = $this->rateLimitedPost([], $calls, 'timeout');

        try {
            $this->action->handle($post, ['confirm_ask' => false]);
        } catch (\Throwable) {
            // Whether the worker sees it or not, the record must say uncertain.
        }

        $post->refresh();
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertStringContainsString('create outcome is uncertain', (string) $post->publish_error);
        Sleep::assertNeverSlept();
    }

    public function test_a_throttled_create_resumes_after_the_completed_group_without_recreating_it(): void
    {
        Sleep::fake();
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook', 'linkedin'],
            'captions' => ['main' => [
                'facebook' => ['caption' => 'FB caption', 'images' => []],
                'linkedin' => ['caption' => 'LinkedIn caption', 'images' => []],
            ]],
        ]);

        /** @var list<string> $created the caption of every create that was sent */
        $created = [];
        $throttled = 2;
        $remote = fn (int $id, string $platform, int $account, array $settings): array => [
            'id' => $id,
            'workspace_id' => 15211,
            'content' => [['text' => ($platform === 'facebook' ? 'FB' : 'LinkedIn').' caption', 'media' => []]],
            'platforms' => [['platform' => $platform, 'account_id' => $account, 'settings' => $settings]],
            'status' => 'PUBLISHED',
        ];
        Http::fake(function ($request) use (&$created, &$throttled, $remote) {
            if ($request->url() !== 'https://postsyncer.com/api/v1/posts') {
                return str_ends_with($request->url(), '/posts/10')
                    ? Http::response($remote(10, 'linkedin', 102, []), 200)
                    : Http::response($remote(11, 'facebook', 100, ['post_type' => 'POST', 'caption' => 'FB caption']), 200);
            }

            $created[] = $request['content'][0]['text'];

            if (count($created) > 1 && $throttled-- > 0) {
                return Http::response(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '5']);
            }

            return Http::response(['id' => end($created) === 'LinkedIn caption' ? 10 : 11, 'status' => 'published'], 201);
        });

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        // The second group's create was throttled, resent once, and then failed cleanly.
        $this->assertCount(3, $created);
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertCount(1, $post->publish_progress['completed_groups']);
        $this->assertStringNotContainsString('uncertain', (string) $post->publish_error);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertEqualsCanonicalizing(['10', '11'], array_column($post->postsyncer['groups'], 'post_id'));
        // One create for the first group, ever; every later create is the second group's.
        $this->assertCount(4, $created);
        $this->assertCount(1, array_keys($created, $created[0], true));
    }

    public function test_uncertain_media_upload_can_be_reconciled_without_uploading_again(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);
        $uploadCalls = 0;

        Http::fake(function ($request) use (&$uploadCalls) {
            if (str_ends_with($request->url(), '/media/upload/url')) {
                $uploadCalls++;

                return $uploadCalls === 1
                    ? Http::response(['message' => 'temporary outage'], 503)
                    : Http::response(['message' => 'upload must not be retried'], 500);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                return Http::response(['id' => 42, 'status' => 'published'], 201);
            }

            return Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200);
        });

        try {
            $this->action->handle($post, ['confirm_ask' => false]);
        } catch (PostsyncerException $exception) {
            $this->assertTrue($exception->retryable);
        }

        $post->refresh();
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertSame('uploading', $post->publish_progress['current']['phase']);

        $this->action->reconcileMedia($post, [915]);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertSame('retryable', $post->publish_progress['current']['phase']);
        $this->assertSame(['915'], $post->publish_progress['current']['media_ids']);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
        $this->assertSame(1, $uploadCalls);
    }

    public function test_verified_absent_media_upload_can_be_reset_and_retried(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);
        $uploadCalls = 0;

        Http::fake(function ($request) use (&$uploadCalls) {
            if (str_ends_with($request->url(), '/media/upload/url')) {
                $uploadCalls++;

                return $uploadCalls === 1
                    ? Http::response(['message' => 'temporary outage'], 503)
                    : Http::response([
                        'media' => [['id' => 915]],
                        'count_stored' => 1,
                    ], 200);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                return Http::response([
                    'id' => 42,
                    'status' => 'scheduled',
                    'scheduled_at' => '2099-09-03T09:00:00+06:00',
                ], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                return Http::response([
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST',
                        'caption' => 'Caption',
                    ]]],
                    'status' => 'SCHEDULED',
                    'scheduled_at' => '2099-09-03T09:00:00+06:00',
                ], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        try {
            $this->action->handle($post, [
                'when' => '2099-09-03T09:00:00+06:00',
                'confirm_ask' => false,
            ]);
        } catch (PostsyncerException $exception) {
            $this->assertTrue($exception->outcomeUnknown);
        }

        $post->refresh();
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertSame('uploading', $post->publish_progress['current']['phase']);
        $this->assertSame([], $post->publish_progress['current']['media_ids']);

        $this->action->reconcileMediaAbsent($post);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertNull($post->publish_progress['current']);
        $this->assertSame(
            'operator_confirmed_absent',
            $post->publish_progress['media_upload_recovery']['mode'],
        );

        $this->action->handle($post, [
            'when' => '2099-09-03T09:00:00+06:00',
            'confirm_ask' => false,
        ]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('scheduled', $post->status);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
        $this->assertSame(2, $uploadCalls);
    }

    public function test_verified_absent_create_can_be_reconciled_without_reuploading_media(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Caption'],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);
        $uploadCalls = 0;
        $createCalls = 0;

        Http::fake(function ($request) use (&$uploadCalls, &$createCalls) {
            if (str_ends_with($request->url(), '/media/upload/url')) {
                $uploadCalls++;

                return Http::response([
                    'media' => [['id' => 915]],
                    'count_stored' => 1,
                ], 200);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts') {
                $createCalls++;

                return $createCalls === 1
                    ? Http::response(['message' => 'temporary outage'], 500)
                    : Http::response([
                        'id' => 42,
                        'status' => 'scheduled',
                        'scheduled_at' => '2099-09-03T09:00:00+06:00',
                    ], 201);
            }

            if ($request->url() === 'https://postsyncer.com/api/v1/posts/42') {
                return Http::response([
                    'id' => 42,
                    'workspace_id' => 15211,
                    'content' => [['text' => 'Caption', 'media' => [['id' => 915]]]],
                    'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                        'post_type' => 'POST',
                        'caption' => 'Caption',
                    ]]],
                    'status' => 'SCHEDULED',
                    'scheduled_at' => '2099-09-03T09:00:00+06:00',
                ], 200);
            }

            return Http::response(['message' => 'Unexpected request'], 500);
        });

        $options = [
            'when' => '2099-09-03T09:00:00+06:00',
            'confirm_ask' => false,
        ];

        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame('uncertain', $post->publish_progress['state']);
        $this->assertSame('creating', $post->publish_progress['current']['phase']);
        $this->assertSame([915], $post->publish_progress['current']['media_ids']);

        $this->action->reconcileCreateAbsent($post);

        $post->refresh();
        $this->assertSame('failed', $post->publish_state);
        $this->assertSame('failed', $post->publish_progress['state']);
        $this->assertSame('retryable', $post->publish_progress['current']['phase']);
        $this->assertSame(['915'], $post->publish_progress['current']['media_ids']);
        $this->assertSame(
            'operator_confirmed_absent',
            $post->publish_progress['create_recovery']['mode'],
        );

        $this->action->handle($post, $options);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);
        $this->assertSame('scheduled', $post->status);
        $this->assertSame('42', $post->postsyncer['groups'][0]['post_id']);
        $this->assertSame(1, $uploadCalls);
        $this->assertSame(2, $createCalls);
    }

    public function test_sets_running_before_api_calls(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['id' => 1, 'status' => 'published'], 201),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'draft',
            'publish_state' => 'queued',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Hello'],
        ]);

        $seenRunning = false;
        Http::fake(function ($request) use ($post, &$seenRunning) {
            $post->refresh();
            if ($post->publish_state === 'running') {
                $seenRunning = true;
            }

            return Http::response(['id' => 1, 'status' => 'published'], 201);
        });

        $this->action->handle($post, ['confirm_ask' => false]);

        $this->assertTrue($seenRunning);
    }

    public function test_facebook_first_comment_is_sent_as_second_content_item(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [['id' => 915]],
                'count_stored' => 1,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'published',
            ], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [
                    ['text' => 'FB caption', 'media' => [['id' => 915]]],
                    [
                        'text' => 'SemiAnalysis numbers here',
                        'media' => [],
                        'is_first_comment' => true,
                        'first_comment_delay' => 1,
                    ],
                ],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'FB caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => [
                'main' => [
                    'facebook' => [
                        'caption' => 'FB caption',
                        'first_comment' => 'SemiAnalysis numbers here',
                    ],
                ],
            ],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        $post->refresh();
        $this->assertSame('succeeded', $post->publish_state);

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://postsyncer.com/api/v1/posts') {
                return false;
            }

            $content = $request['content'] ?? [];

            return count($content) === 2
                && ($content[0]['text'] ?? null) === 'FB caption'
                && ($content[0]['media'] ?? null) === [915]
                && ($content[1]['text'] ?? null) === 'SemiAnalysis numbers here'
                && ($content[1]['is_first_comment'] ?? null) === true
                && ($content[1]['first_comment_delay'] ?? null) === 1;
        });
    }

    public function test_threads_group_does_not_get_is_first_comment_content_item(): void
    {
        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'publish_enabled' => true,
            'languages' => [
                'bangla' => [
                    'workspace_id' => '15211',
                    'platforms' => [
                        'threads' => ['account_id' => 200, 'handle' => '@harun'],
                    ],
                ],
            ],
            'post_types' => [
                'platforms' => [
                    'threads' => ['text' => 'on', 'photo' => 'on'],
                ],
                'overrides' => [],
            ],
        ]);

        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response([
                'media' => [['id' => 915]],
                'count_stored' => 1,
            ], 200),
            'postsyncer.com/api/v1/posts' => Http::response([
                'id' => 42,
                'status' => 'published',
            ], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Threads caption', 'media' => [['id' => 915]]]],
                'platforms' => [['platform' => 'threads', 'account_id' => 200, 'settings' => [
                    'title' => 'Threads caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'language' => 'bn',
            'platforms' => ['threads'],
            'captions' => [
                'main' => [
                    'threads' => [
                        'caption' => 'Threads caption',
                        'first_comment' => 'should not become a first comment',
                    ],
                ],
            ],
            'image_drive_urls' => ['https://drive.google.com/file/d/abc/view'],
        ]);

        $this->action->handle($post, ['confirm_ask' => false]);

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://postsyncer.com/api/v1/posts') {
                return false;
            }

            $content = $request['content'] ?? [];

            return count($content) === 1
                && ! isset($content[0]['is_first_comment']);
        });
    }
}
