<?php

namespace App\Models;

use App\Support\LogImport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $incident_id
 * @property Carbon $occurred_at
 * @property Carbon|null $last_occurred_at
 * @property int $count
 * @property string $visibility
 * @property string $source
 * @property string|null $time_note
 * @property string $body
 */
class Evidence extends Model
{
    public const VISIBILITIES = ['internal', 'customer'];

    protected $table = 'evidence';

    protected $guarded = [];

    protected $attributes = ['count' => 1];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'last_occurred_at' => 'datetime', 'count' => 'integer'];
    }

    /**
     * Attributes for an entry produced by LogImport::parse(). Imported lines are internal until an operator shares them.
     *
     * @param  array{occurred_at: string, last_occurred_at: ?string, count: int, source: string, body: string, line: int, line_end: int, time_basis: string, zone: string, notes: list<string>}  $e
     * @return array<string, mixed>
     */
    public static function fromImport(array $e): array
    {
        return [
            'occurred_at' => CarbonImmutable::parse($e['occurred_at']),
            'last_occurred_at' => $e['last_occurred_at'] ? CarbonImmutable::parse($e['last_occurred_at']) : null,
            'count' => $e['count'],
            'visibility' => 'internal',
            'source' => $e['source'],
            'time_note' => LogImport::timeNote($e),
            'body' => $e['body'],
        ];
    }

    /** @return BelongsTo<Incident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }
}
