<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Package extends Model
{
    public const TYPES = [
        'resident' => 'In-House Guest',
        'paid' => 'Paid (Visitor)',
        'voucher' => 'Voucher',
    ];

    protected $fillable = [
        'name', 'type', 'rate_down_kbps', 'rate_up_kbps', 'data_limit_mb',
        'duration_hours', 'reset_hours', 'quota_scope', 'max_devices', 'price_minor', 'description', 'sort', 'is_vip', 'is_active',
    ];

    protected $casts = [
        'is_vip' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function accounts(): HasMany
    {
        return $this->hasMany(NetAccount::class);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function speedLabel(): string
    {
        if (! $this->rate_down_kbps && ! $this->rate_up_kbps) {
            return 'Unlimited';
        }

        return speed_human($this->rate_down_kbps).' / '.speed_human($this->rate_up_kbps);
    }

    public function volumeLabel(): string
    {
        return $this->data_limit_mb ? bytes_human($this->data_limit_mb * 1048576) : 'Unlimited';
    }

    /** e.g. "1 GB every 24h, per device" */
    public function quotaLabel(): string
    {
        $label = $this->volumeLabel();
        if ($this->data_limit_mb && $this->reset_hours) {
            $label .= ' every '.($this->reset_hours % 24 === 0 ? ($this->reset_hours === 24 ? 'day' : ($this->reset_hours / 24).' days') : $this->reset_hours.' hours');
        }
        if ($this->data_limit_mb && $this->quota_scope === 'device') {
            $label .= ', per device';
        }

        return $label;
    }

    public function durationLabel(): string
    {
        if (! $this->duration_hours) {
            return $this->type === 'resident' ? 'Until check-out' : 'Unlimited';
        }

        return $this->duration_hours % 24 === 0
            ? ($this->duration_hours / 24).' days'
            : $this->duration_hours.' hours';
    }

    /** Amount charged at the bank: package price + VAT (setting sales.vat_percent, default 10%). */
    public function priceWithVat(): int
    {
        return (int) round($this->price_minor * (100 + (float) setting('sales.vat_percent', 10)) / 100);
    }

    public function scopeActive($q)
    {
        return $q->where('is_active', true);
    }
}