<?php

namespace App\Models;

use App\Traits\BelongsToSpa;
use Illuminate\Database\Eloquent\Model;

class Team extends Model
{
    use BelongsToSpa;

    protected $fillable = [
        'spa_id',
        'name',
        'slug',
        'description',
        'color',
        'is_active',
        'sort_order',
    ];

    protected $attributes = [
        'is_active'  => true,
        'color'      => 'violet',
        'sort_order' => 0,
    ];

    protected $casts = [
        'is_active'  => 'boolean',
        'sort_order' => 'integer',
    ];

    public function therapists()
    {
        return $this->hasMany(Therapist::class)->orderBy('name');
    }
}
