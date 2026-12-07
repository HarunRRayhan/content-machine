<?php

namespace App\Data\Socialreins;

/**
 * Where a video goes in its series' SocialReins list: brain's `list_id` and, when the video
 * belongs before a later part that is already in the list, the 1-based `position` to take.
 * No position appends.
 */
final readonly class SeriesListData
{
    public function __construct(
        public string $listId,
        public ?int $position = null,
    ) {}

    /**
     * The fields a `POST /post-groups` body takes.
     *
     * @return array{list_id: string, position?: int}
     */
    public function toArray(): array
    {
        return ['list_id' => $this->listId] + ($this->position === null ? [] : ['position' => $this->position]);
    }
}
