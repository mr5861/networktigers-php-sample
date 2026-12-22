<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/** In-house guest, synced from the hotel PMS web service. */
class Guest extends Model
{
    protected $fillable = [
        'room', 'reg_card', 'wifi_password', 'first_name', 'last_name', 'mobile', 'nationality', 'check_in', 'check_out',
        'guests_count', 'vip', 'status', 'package_id', 'synced_at',
    ];

    protected $casts = [
        'check_in' => 'datetime',
        'check_out' => 'datetime',
        'synced_at' => 'datetime',
        'hoteldb_pushed_at' => 'datetime',
        'vip' => 'boolean',
        'wifi_password' => 'encrypted',
    ];

    protected static function booted(): void
    {
        static::creating(function (Guest $g) {
            $g->wifi_password ??= self::newWifiPassword();
        });
        // New password (or room change) → must be written to the hotel database again.
        static::saving(function (Guest $g) {
            if ($g->isDirty('wifi_password') || $g->isDirty('room')) {
                $g->hoteldb_pushed_at = null;
            }
        });
    }

    /** Random 6-digit numeric code (no leading-zero confusion: 100000-999999). */
    public static function newWifiPassword(): string
    {
        return (string) random_int(100000, 999999);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function account(): MorphOne
    {
        return $this->morphOne(NetAccount::class, 'owner');
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function scopeInHouse($q)
    {
        return $q->where('status', 'in_house');
    }
}