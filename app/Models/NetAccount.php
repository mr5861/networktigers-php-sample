<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * A RADIUS identity. FreeRADIUS reads it through the radcheck/radreply views.
 */
class NetAccount extends Model
{
    public const STATUSES = [
        'active' => 'Active',
        'suspended' => 'Suspended',
        'expired' => 'Expired',
        'exhausted' => 'Quota Exhausted',
    ];

    protected $fillable = [
        'username', 'radius_password', 'owner_type', 'owner_id', 'is_staff', 'persistent', 'package_id', 'rate_down_kbps',
        'rate_up_kbps', 'data_limit_bytes', 'used_bytes', 'usage_base_bytes', 'max_devices', 'valid_from', 'expires_at',
        'status', 'last_seen_at', 'notes', 'reset_hours', 'quota_scope', 'period_started_at',
    ];

    protected $hidden = ['radius_password'];

    protected $casts = [
        'valid_from' => 'datetime',
        'expires_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'period_started_at' => 'datetime',
        'is_staff' => 'boolean',
        'persistent' => 'boolean',
    ];

    public const QUOTA_SCOPES = [
        'account' => 'Shared across room/account',
        'device' => 'Per device',
    ];

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(RadAcct::class, 'username', 'username');
    }

    public function devices(): HasMany
    {
        return $this->hasMany(NetAccountDevice::class);
    }

    public function perDevice(): bool
    {
        return $this->quota_scope === 'device';
    }

    /** When the volume is granted again (recurring packages, account-wide quota). */
    public function nextResetAt(): ?\Illuminate\Support\Carbon
    {
        return $this->reset_hours && $this->period_started_at ? $this->period_started_at->copy()->addHours($this->reset_hours) : null;
    }

    /** Usage row of one device (per-device packages); null if the device hasn't used it yet. */
    public function deviceUsage(?string $mac): ?NetAccountDevice
    {
        $mac = DeviceBlock::normalizeMac($mac);

        return $mac ? $this->devices()->where('mac', $mac)->first() : null;
    }

    /** Message shown to a guest whose account can't be used right now. */
    public function unusableMessage(): string
    {
        if ($this->status === 'exhausted' && ($next = $this->nextResetAt()) && ($this->expires_at === null || $next->lt($this->expires_at))) {
            return __('portal.period_exhausted', ['time' => portal_time($next)]);
        }

        return __('portal.account_'.$this->status);
    }

    public function activeSessions(): HasMany
    {
        return $this->sessions()->whereNull('acctstoptime');
    }

    public static function generatePassword(): string
    {
        return Str::random(24);
    }

    /** Copy limits from a package onto this account (does not save). */
    public function applyPackage(Package $package): static
    {
        $this->package_id = $package->id;
        $this->rate_down_kbps = $package->rate_down_kbps;
        $this->rate_up_kbps = $package->rate_up_kbps;
        $this->max_devices = $package->max_devices;
        $this->data_limit_bytes = $package->data_limit_mb ? $package->data_limit_mb * 1048576 : null;
        if ($this->reset_hours !== $package->reset_hours || $this->quota_scope !== ($package->quota_scope ?: 'account')) {
            $this->period_started_at = null; // anchored again at the next connection
        }
        $this->reset_hours = $package->reset_hours;
        $this->quota_scope = $package->quota_scope ?: 'account';

        return $this;
    }

    public function remainingBytes(): ?int
    {
        return $this->data_limit_bytes === null || $this->perDevice() ? null : max(0, $this->data_limit_bytes - $this->used_bytes);
    }

    public function usagePercent(): ?int
    {
        return $this->data_limit_bytes && ! $this->perDevice() ? (int) min(100, round($this->used_bytes * 100 / $this->data_limit_bytes)) : null;
    }

    public function isUsable(): bool
    {
        return $this->status === 'active'
            && ($this->valid_from === null || $this->valid_from->isPast())
            && ($this->expires_at === null || $this->expires_at->isFuture())
            && ($this->data_limit_bytes === null || $this->perDevice() || $this->used_bytes < $this->data_limit_bytes);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function ownerLabel(): string
    {
        return match ($this->owner_type) {
            Guest::class => 'Room '.$this->owner?->room.' - '.$this->owner?->fullName(),
            Customer::class => 'Mobile '.$this->owner?->mobile,
            Voucher::class => 'Voucher '.$this->owner?->code,
            default => '—',
        };
    }
}