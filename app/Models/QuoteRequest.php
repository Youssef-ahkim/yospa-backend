<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QuoteRequest extends Model
{
    public const STATUSES = [
        'new',
        'contacted',
        'qualified',
        'converted',
        'rejected',
    ];

    public const PLANS = [
        'classic',
        'premium',
        'enterprise',
    ];

    protected $fillable = [
        'full_name',
        'spa_name',
        'email',
        'phone',
        'city',
        'branches_count',
        'team_size',
        'plan_interest',
        'message',
        'status',
        'admin_notes',
    ];

    protected $casts = [
        'branches_count' => 'integer',
        'contacted_at'   => 'datetime',
    ];
}
