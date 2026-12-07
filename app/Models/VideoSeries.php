<?php

namespace App\Models;

use App\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $workspace_id
 * @property string $slug
 * @property string $title
 * @property array<string, array<string, mixed>>|null $socialreins_lists SocialReins set id => its list (see SeriesListLinks)
 */
class VideoSeries extends Model
{
    use BelongsToWorkspace;

    protected $table = 'video_series';

    protected $fillable = ['workspace_id', 'slug', 'title'];

    protected function casts(): array
    {
        return ['socialreins_lists' => 'array'];
    }

    /** @return HasMany<Video, $this> */
    public function videos(): HasMany
    {
        return $this->hasMany(Video::class, 'series_id')->orderBy('series_part');
    }
}
