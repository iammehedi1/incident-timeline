<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $incident_id
 * @property string $category
 * @property string $description
 */
class ContributingFactor extends Model
{
    public const CATEGORIES = ['trigger', 'latent', 'detection', 'response'];

    protected $guarded = [];
}
