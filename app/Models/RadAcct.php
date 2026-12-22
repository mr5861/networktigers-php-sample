<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** FreeRADIUS accounting record (one row per hotspot session). Written by FreeRADIUS. */
class RadAcct extends Model
{
    protected $table = 'radacct';

    protected $primaryKey = 'radacctid';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'acctstarttime' => 'datetime',
        'acctupdatetime' => 'datetime',
        'acctstoptime' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(NetAccount::class, 'username', 'username');
    }

    public function totalBytes(): int
    {
        return (int) $this->acctinputoctets + (int) $this->acctoutputoctets;
    }

    public function scopeOnline($q)
    {
        return $q->whereNull('acctstoptime');
    }
}