<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $title
 * @property string $severity
 * @property string $status
 * @property string $affected_service
 * @property string $summary
 * @property string $customer_impact
 * @property string $timezone
 * @property Carbon $started_at
 * @property Carbon|null $detected_at
 * @property Carbon|null $acknowledged_at
 * @property Carbon|null $mitigated_at
 * @property Carbon|null $resolved_at
 */
class Incident extends Model
{
    public const SEVERITIES = ['sev1', 'sev2', 'sev3', 'sev4'];

    public const STATUSES = ['investigating', 'identified', 'monitoring', 'resolved'];

    /** Milestones an operator can set, in the order they should happen. */
    public const MILESTONES = ['started_at', 'detected_at', 'acknowledged_at', 'mitigated_at', 'resolved_at'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime', 'detected_at' => 'datetime', 'acknowledged_at' => 'datetime',
            'mitigated_at' => 'datetime', 'resolved_at' => 'datetime',
        ];
    }

    /**
     * Stable order: timestamp, then id, so same-second entries never swap.
     *
     * @return HasMany<Evidence, $this>
     */
    public function evidence(): HasMany
    {
        return $this->hasMany(Evidence::class)->orderBy('occurred_at')->orderBy('id');
    }

    /** @return HasMany<Hypothesis, $this> */
    public function hypotheses(): HasMany
    {
        return $this->hasMany(Hypothesis::class)->orderBy('recorded_at')->orderBy('id');
    }

    /** @return HasMany<ContributingFactor, $this> */
    public function factors(): HasMany
    {
        return $this->hasMany(ContributingFactor::class)->orderBy('id');
    }

    /** @return HasMany<ActionItem, $this> */
    public function actions(): HasMany
    {
        return $this->hasMany(ActionItem::class)->orderBy('due_on')->orderBy('id');
    }
}
