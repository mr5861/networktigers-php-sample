<?php

namespace App\Services;

use App\Models\Guest;
use App\Models\NetAccount;
use App\Models\Package;
use App\Services\Radius\RadiusClient;
use Illuminate\Support\Carbon;

/**
 * Creates and maintains the RADIUS identity (net_accounts row) behind each
 * kind of access. Nothing is ever created on the router.
 */
class AccessService
{
    public function __construct(private RadiusClient $radius) {}

    public function residentPackageFor(Guest $guest): ?Package
    {
        if ($guest->package_id && $guest->package?->is_active) {
            return $guest->package;
        }
        $id = $guest->vip ? setting('pms.package_vip_id') : setting('pms.package_standard_id');
        $package = $id ? Package::active()->find($id) : null;

        return $package ?? Package::active()->where('type', 'resident')->where('is_vip', $guest->vip)->orderBy('sort')->first()
            ?? Package::active()->where('type', 'resident')->orderBy('sort')->first();
    }

    public function guestExpiry(Guest $guest): Carbon
    {
        $grace = max(1, (int) setting('pms.checkout_grace_hours', 2));
        $checkout = $guest->check_out ?? now()->endOfDay();

        // Late check-out: while the PMS still lists the guest as in-house, keep
        // access alive (the 5-minute sync keeps pushing this forward) — but only
        // if that information is fresh. If the PMS sync is failing we can't know
        // whether the guest has left, so the stay is not extended.
        if ($guest->status === 'in_house' && $checkout->lt(now()) && \App\Services\Pms\GuestSyncService::isFresh()) {
            $checkout = now();
        }

        return $checkout->copy()->addHours($grace);
    }

    /** Ensure the guest has a usable account; returns null when no resident package exists. */
    public function accountForGuest(Guest $guest): ?NetAccount
    {
        $package = $this->residentPackageFor($guest);
        if (! $package) {
            return null;
        }

        $account = $guest->account ?? new NetAccount([
            'username' => 'g'.$guest->id,
            'radius_password' => NetAccount::generatePassword(),
            'owner_type' => Guest::class,
            'owner_id' => $guest->id,
            'valid_from' => now(),
        ]);

        if (! $account->exists || $account->package_id !== $package->id) {
            $account->applyPackage($package);
        }
        $account->expires_at = $this->guestExpiry($guest);
        if (in_array($account->status, ['expired', null], true) || ! $account->exists) {
            $account->status = 'active'; // re-activate after an extended stay
        }
        $account->save();

        return $account;
    }

    /** Called when PMS changes check-out date or VIP flag. */
    public function refreshGuestAccount(Guest $guest): void
    {
        $account = $guest->account;
        if (! $account) {
            return;
        }
        $package = $this->residentPackageFor($guest);
        if ($package && $account->package_id !== $package->id) {
            $account->applyPackage($package);
        }
        $account->expires_at = $this->guestExpiry($guest);
        if ($account->status === 'expired' && $account->expires_at->isFuture() && $guest->status === 'in_house') {
            $account->status = 'active';
        }
        $account->save();
    }

    public function revokeGuestAccount(Guest $guest): void
    {
        $account = $guest->account;
        if (! $account) {
            return;
        }
        $account->update(['status' => 'expired', 'expires_at' => now()]);
        $this->radius->disconnectAccount($account);
    }

    /**
     * Add a purchased package to a visitor's account. An account that is
     * still usable is topped up (volume added, validity extended); otherwise
     * it starts fresh with the new package.
     */
    public function creditCustomer(\App\Models\Customer $customer, Package $package): NetAccount
    {
        $account = $customer->account ?? new NetAccount([
            'username' => 'c'.$customer->id,
            'radius_password' => NetAccount::generatePassword(),
            'owner_type' => \App\Models\Customer::class,
            'owner_id' => $customer->id,
        ]);
        $packageBytes = $package->data_limit_mb ? $package->data_limit_mb * 1048576 : null;

        if ($account->exists && $account->isUsable()) {
            $account->data_limit_bytes = ($account->data_limit_bytes === null || $packageBytes === null)
                ? null
                : $account->data_limit_bytes + $packageBytes;
            $base = $account->expires_at && $account->expires_at->isFuture() ? $account->expires_at : now();
            $account->expires_at = $package->duration_hours ? $base->copy()->addHours($package->duration_hours) : null;
            $account->rate_down_kbps = max($account->rate_down_kbps, $package->rate_down_kbps);
            $account->rate_up_kbps = max($account->rate_up_kbps, $package->rate_up_kbps);
            $account->max_devices = max($account->max_devices, $package->max_devices);
            $account->package_id = $package->id;
        } else {
            if ($account->exists) {
                // Start counting from zero for the new package.
                $account->usage_base_bytes = app(UsageService::class)->accountingTotal($account);
                $account->used_bytes = 0;
                $account->devices()->delete(); // per-device usage counts again from valid_from
            }
            $account->applyPackage($package);
            $account->valid_from = now();
            $account->expires_at = $package->duration_hours ? now()->addHours($package->duration_hours) : null;
        }
        $account->status = 'active';
        $account->low_notified_at = null; // new volume: warn again when it runs low
        $account->save();

        return $account;
    }

    /**
     * Value for the hotspot login form. With CHAP (MikroTik default) the router
     * sends chap-id/chap-challenge as octal-escaped strings, e.g. "\315".
     */
    public static function hotspotPassword(string $password, ?string $chapId, ?string $chapChallenge): string
    {
        if ($chapId === null || $chapId === '' || $chapChallenge === null || $chapChallenge === '') {
            return $password;
        }

        return md5(stripcslashes($chapId).$password.stripcslashes($chapChallenge));
    }
}