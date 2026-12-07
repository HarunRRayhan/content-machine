<?php

namespace App\Actions\Socialreins;

use App\Data\Socialreins\SeriesListData;
use App\Models\Video;
use App\Models\VideoSeries;
use App\Support\Socialreins\SeriesListLinks;
use App\Support\Socialreins\SocialreinsClient;
use App\Support\Socialreins\SocialreinsConfig;
use App\Support\Socialreins\SocialreinsException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes sure the series of a video has a SocialReins list in the set of the language being
 * published, and says where the video goes in it. The list is made once (the series title
 * is its name) and reused: its id is kept on the series per set.
 *
 * - The stored list is read first (`GET /lists/{id}`). Brain's 404 means it is gone: a new
 *   one is made under the next Idempotency-Key and replaces the stored id.
 * - The create carries `cm:ws<ws>:series:<id>:list:<set>:<generation>`, so two publishes at
 *   once, or a create whose answer was lost, end up with the same list. The series row is
 *   locked while brain is asked.
 * - The list is optional. Any failure returns null (the video publishes without a list),
 *   is kept on the series for its page, and the next video of the series tries again.
 */
class EnsureSeriesListAction
{
    public function handle(Video $video, string $language, SocialreinsConfig $config): ?SeriesListData
    {
        $series = SeriesListLinks::seriesOf($video);
        $setId = $config->setId($language);

        if ($series === null || $setId === null) {
            return null;
        }

        try {
            return SeriesListLinks::locked(
                $series,
                $setId,
                fn (array $entry, \Closure $save): ?SeriesListData => $this->ensure($video, $series, $setId, new SocialreinsClient($config, $language), $entry, $save),
            );
        } catch (Throwable $exception) {
            // Never let the list stop the video: note it and publish without one.
            Log::warning('SocialReins series list: '.$exception->getMessage(), ['series_id' => $series->id, 'set_id' => $setId]);

            try {
                SeriesListLinks::recordProblem($series, $setId, 'The list could not be prepared. The video was published without it.');
            } catch (Throwable) {
                // Already logged above.
            }

            return null;
        }
    }

    /**
     * @param  array{list_id: string|null, generation: int, error: string|null, error_at: string|null, linked_at: string|null}  $entry
     * @param  \Closure(array<string, mixed>): void  $save
     */
    private function ensure(Video $video, VideoSeries $series, string $setId, SocialreinsClient $client, array $entry, \Closure $save): ?SeriesListData
    {
        if ($entry['list_id'] !== null) {
            try {
                $list = $client->postList($entry['list_id']);
            } catch (SocialreinsException $exception) {
                // Brain could not say. The stored list is most likely still there; should it
                // be gone, brain refuses the group and it is sent again without the list.
                Log::warning('SocialReins series list could not be read: '.$exception->getMessage(), ['series_id' => $series->id, 'set_id' => $setId]);

                return new SeriesListData($entry['list_id']);
            }

            if ($list !== null) {
                if ($entry['error'] !== null) {
                    $save([...$entry, 'error' => null, 'error_at' => null]);
                }

                return new SeriesListData($entry['list_id'], SeriesListLinks::position($video, (array) ($list['items'] ?? [])));
            }

            // Gone at SocialReins: the old key would only replay the deleted list.
            $entry = [...$entry, 'list_id' => null, 'linked_at' => null, 'generation' => $entry['generation'] + 1];
        }

        $now = CarbonImmutable::now()->toIso8601String();
        $name = SeriesListLinks::listName($series->title);

        if ($name === null) {
            $save([...$entry, 'error' => 'The series title has nothing SocialReins takes as a list name.', 'error_at' => $now]);

            return null;
        }

        $key = SeriesListLinks::idempotencyKey($series, $setId, $entry['generation']);

        try {
            $list = $client->createList($key, ['name' => $name, 'social_set_id' => $setId]);
            $listId = (string) $list['id'];
            $items = (array) ($list['items'] ?? []);
        } catch (SocialreinsException $exception) {
            [$listId, $refused] = $exception->errorCode === 'idempotency_key_reused'
                // The title changed since this key was first sent: take the list the key made.
                ? $this->madeBy($client, $key)
                : [null, $exception->isDefinitive()];

            if ($listId === null) {
                Log::warning('SocialReins series list was not made: '.$exception->getMessage(), ['series_id' => $series->id, 'set_id' => $setId]);
                $save([
                    ...$entry,
                    // A stored refusal replays under its key for 30 days: the next try needs a new one.
                    'generation' => $entry['generation'] + ($refused ? 1 : 0),
                    'error' => $exception->getMessage(),
                    'error_at' => $now,
                ]);

                return null;
            }

            $items = [];
        }

        $save([...$entry, 'list_id' => $listId, 'linked_at' => $now, 'error' => null, 'error_at' => null]);

        return new SeriesListData($listId, SeriesListLinks::position($video, $items));
    }

    /**
     * What an Idempotency-Key that was already used made.
     *
     * @return array{0: string|null, 1: bool} the list id, or none and whether brain stored a refusal
     */
    private function madeBy(SocialreinsClient $client, string $key): array
    {
        try {
            $record = $client->lookupKey($key);
        } catch (SocialreinsException) {
            return [null, false];
        }

        if ($record === null || ($record['status'] ?? null) !== 'done') {
            return [null, false];
        }

        $status = (int) ($record['response_status'] ?? 0);
        $id = is_array($record['response_body'] ?? null) ? ($record['response_body']['id'] ?? null) : null;

        return $status >= 200 && $status < 300 && is_string($id) && $id !== ''
            ? [$id, false]
            : [null, $status >= 400 && $status < 500];
    }
}
