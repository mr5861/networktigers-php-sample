<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    protected $fillable = [
        'customer_id', 'package_id', 'net_account_id', 'amount_minor', 'gateway', 'status', 'ref_id',
        'sale_reference_id', 'res_code', 'card_pan', 'paid_at', 'settled_at', 'client_ip', 'client_mac',
    ];

    protected $casts = [
        'paid_at' => 'datetime',
        'settled_at' => 'datetime',
        'accounting_posted_at' => 'datetime',
        'accounting_attempted_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(NetAccount::class, 'net_account_id');
    }
}