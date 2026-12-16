<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $incident_id
 * @property string $statement
 * @property string $disposition
 * @property string|null $note
 * @property Carbon $recorded_at
 * @property Carbon|null $decided_at
 */
class Hypothesis extends Model
{
    public const DISPOSITIONS = ['open', 'confirmed', 'rejected'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Incident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    /**
     * Evidence the disposition rests on.
     *
     * @return BelongsToMany<Evidence, $this>
     */
    public function evidence(): BelongsToMany
    {
        return $this->belongsToMany(Evidence::class)->orderBy('evidence.id');
    }
}
