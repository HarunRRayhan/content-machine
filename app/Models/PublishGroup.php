<?php

namespace App\Models;

use App\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * One in-flight publish checkpoint row (Post or Video, PostSyncer or
 * SocialReins). Deliberately thin: no orchestration, no observer, no
 * repository — PublishState is the single writer (D-06). The BelongsToWorkspace
 * concern supplies the workspace relation and the tenant scope.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $subject_type
 * @property int $subject_id
 * @property string $provider
 * @property int $slot
 * @property int $sequence
 * @property string $state
 * @property string|null $phase
 * @property string $payload_hash
 * @property string|null $lease_token
 * @property string|null $run_token
 * @property int $poll_attempt
 * @property string|null $error
 * @property array<string, mixed>|null $request
 */
class PublishGroup extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'workspace_id', 'subject_type', 'subject_id', 'provider', 'slot', 'sequence',
        'state', 'phase', 'payload_hash', 'lease_token', 'run_token', 'poll_attempt',
        'error', 'request',
    ];

    protected function casts(): array
    {
        return ['request' => 'array'];
    }
}
