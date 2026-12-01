<?php

namespace App\Models;

use App\Models\admin\Zone;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Citizen extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;

    protected $table = 'citizens';

    protected $fillable = [
        'dni',
        'first_name',
        'last_name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function zoneAssignments(): HasMany
    {
        return $this->hasMany(CitizenZoneAssignment::class);
    }

    public function activeZoneAssignment(): HasOne
    {
        return $this->hasOne(CitizenZoneAssignment::class)
            ->whereNull('ended_at');
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(CitizenRating::class);
    }
}
