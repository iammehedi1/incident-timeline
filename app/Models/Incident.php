<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Incident extends Model
{
    public const SEVERITIES = ['sev1', 'sev2', 'sev3', 'sev4'];

    public const STATUSES = ['investigating', 'identified', 'monitoring', 'resolved'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    /** Stable order: timestamp, then id, so same-second entries never swap. */
    public function evidence(): HasMany
    {
        return $this->hasMany(Evidence::class)->orderBy('occurred_at')->orderBy('id');
    }

    public function hypotheses(): HasMany
    {
        return $this->hasMany(Hypothesis::class)->orderBy('recorded_at')->orderBy('id');
    }
}
