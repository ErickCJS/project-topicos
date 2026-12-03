<?php

namespace App\Models;

use App\Models\admin\Zone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CitizenZoneAssignment extends Model
{
    protected $fillable = [
        'citizen_id',
        'zone_id',
        'latitude',
        'longitude',
        'accuracy',
	'assignment_method',
        'assigned_at',
        'ended_at',
    ];

    protected $hidden = [
        'active_citizen_id',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'accuracy' => 'decimal:2',
            'assigned_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function citizen(): BelongsTo
    {
        return $this->belongsTo(Citizen::class);
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('ended_at');
    }

    public function isActive(): bool
    {
        return $this->ended_at === null;
    }
}
