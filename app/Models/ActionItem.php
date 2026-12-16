<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $incident_id
 * @property string $title
 * @property string $kind
 * @property string $owner
 * @property Carbon $due_on
 * @property bool $done
 */
class ActionItem extends Model
{
    public const KINDS = ['prevent', 'detect', 'mitigate', 'process'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'done' => 'boolean'];
    }
}
