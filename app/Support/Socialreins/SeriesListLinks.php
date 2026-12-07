<?php

namespace App\Support\Socialreins;

use App\Models\SocialreinsGroup;
use App\Models\Video;
use App\Models\VideoSeries;
use App\Models\Workspace;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Videos\VideoScriptSeries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The SocialReins list of a video series, kept on `video_series.socialreins_lists` per
 * SocialReins set: one list per set, because a set-limited token makes a list of its own
 * set and such a list holds only that set's posts. CM has one set per language, so a
 * series has one list per language it is published in (two languages on one set share it).
 *
 * `generation` numbers the create: it is part of the Idempotency-Key, so the same
 * generation can never make a second list, and a list brain no longer has (or a refused
 * create) moves to the next one.
 */
final class SeriesListLinks
{
    /** Brain's limit for a list name, which is the playlist title too. */
    public const MAX_NAME_CHARS = 60;

    /** The series a video publishes under, as its page shows it: assigned, numbered and declared in the script. */
    public static function seriesOf(Video $video): ?VideoSeries
    {
        if ($video->series_id === null || $video->series_part === null
            || ! VideoScriptSeries::includesSeries($video->script_markdown)) {
            return null;
        }

        return $video->series;
    }

    /**
     * The series title as brain takes a list name: no `<`, `>` or control character, at
     * most 60 characters. Null when nothing is left.
     */
    public static function listName(string $title): ?string
    {
        $name = (string) preg_replace('/[<>\p{Cc}]+/u', ' ', $title);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if (mb_strlen($name) > self::MAX_NAME_CHARS) {
            $name = rtrim(mb_substr($name, 0, self::MAX_NAME_CHARS - 1)).'…';
        }

        return $name === '' ? null : $name;
    }

    public static function idempotencyKey(VideoSeries $series, string $setId, int $generation): string
    {
        return "cm:ws{$series->workspace_id}:series:{$series->id}:list:{$setId}:{$generation}";
    }

    /** @return array{list_id: string|null, generation: int, error: string|null, error_at: string|null, linked_at: string|null} */
    public static function entry(VideoSeries $series, string $setId): array
    {
        $entry = $series->socialreins_lists[$setId] ?? [];
        $text = fn (string $key): ?string => is_string($entry[$key] ?? null) && $entry[$key] !== '' ? $entry[$key] : null;

        return [
            'list_id' => $text('list_id'),
            'generation' => max(1, (int) ($entry['generation'] ?? 1)),
            'error' => $text('error'),
            'error_at' => $text('error_at'),
            'linked_at' => $text('linked_at'),
        ];
    }

    /**
     * Change one set's entry under the series row lock; the callback gets the current entry
     * and returns the new one. Whatever it returns is returned here.
     *
     * @template T
     *
     * @param  \Closure(array{list_id: string|null, generation: int, error: string|null, error_at: string|null, linked_at: string|null}, \Closure(array<string, mixed>): void): T  $change
     * @return T|null null when the series is gone
     */
    public static function locked(VideoSeries $series, string $setId, \Closure $change): mixed
    {
        return DB::transaction(function () use ($series, $setId, $change): mixed {
            $locked = VideoSeries::query()->withoutGlobalScopes()->whereKey($series->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return null;
            }

            $save = function (array $entry) use ($locked, $setId): void {
                $locked->forceFill(['socialreins_lists' => [...($locked->socialreins_lists ?? []), $setId => $entry]])->save();
            };

            return $change(self::entry($locked, $setId), $save);
        });
    }

    /** Keep why the series has no list (or lost it) in this set, for the series page and the log. */
    public static function recordProblem(VideoSeries $series, string $setId, string $message): void
    {
        Log::warning('SocialReins series list: '.$message, ['series_id' => $series->id, 'set_id' => $setId]);

        self::locked($series, $setId, function (array $entry, \Closure $save) use ($message): void {
            $save([...$entry, 'error' => $message, 'error_at' => CarbonImmutable::now()->toIso8601String()]);
        });
    }

    /**
     * The 1-based position a video takes in its series' list: that of the first post in the
     * list that belongs to a later part of the series. Null appends, which is right when
     * every part in the list comes before this one. Parts that were never sent to the list
     * (published before lists, or not at all) are simply not there, so a missing part
     * neither leaves a gap nor pushes the position past the end.
     *
     * @param  array<mixed>  $items  the list's `items` in order: `post_id`, `position`
     */
    public static function position(Video $video, array $items): ?int
    {
        if ($items === [] || $video->series_id === null || $video->series_part === null) {
            return null;
        }

        $later = Video::query()->withoutGlobalScopes()
            ->where('series_id', $video->series_id)
            ->where('series_part', '>', $video->series_part)
            ->pluck('id');

        if ($later->isEmpty()) {
            return null;
        }

        $posts = [];
        $rows = SocialreinsGroup::query()
            ->where('subject_type', 'video')
            ->whereIn('subject_id', $later)
            ->where('state', SocialreinsGroup::CREATED)
            ->get(['id', 'results']);
        foreach ($rows as $row) {
            foreach (array_keys($row->results ?? []) as $postId) {
                $posts[$postId] = true;
            }
        }

        foreach ($items as $item) {
            if (is_array($item) && is_string($item['post_id'] ?? null) && isset($posts[$item['post_id']])
                && is_int($item['position'] ?? null) && $item['position'] >= 1) {
                return $item['position'];
            }
        }

        return null;
    }

    /**
     * For the series page: per language with a SocialReins set, whether the series has a
     * list there. Empty when the workspace does not publish through SocialReins.
     *
     * @return list<array{language: string, linked: bool, error: string|null}>
     */
    public static function summary(VideoSeries $series, Workspace $workspace): array
    {
        if (! SocialreinsConfig::usesSocialreins($workspace) && SocialreinsConfig::postsyncerEnabled($workspace)) {
            return [];
        }

        $config = SocialreinsConfig::fromWorkspace($workspace);
        $summary = [];

        foreach (PostsyncerConfig::LANGUAGES as $language) {
            $setId = $config->setId($language);
            if ($setId === null) {
                continue;
            }

            $entry = self::entry($series, $setId);
            $summary[] = [
                'language' => $language,
                'linked' => $entry['list_id'] !== null,
                'error' => $entry['error'],
            ];
        }

        return $summary;
    }
}
