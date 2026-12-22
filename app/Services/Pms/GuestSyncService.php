<?php

namespace App\Services\Pms;

use App\Models\Guest;
use App\Services\AccessService;
use App\Support\Settings;
use Illuminate\Support\Facades\Log;

/**
 * Mirrors in-house guests from the PMS. A guest missing from the PMS list is
 * treated as checked out and loses internet access.
 */
class GuestSyncService
{
    public function __construct(private PmsClient $pms, private AccessService $access, private Settings $settings) {}

    /** @return array{seen:int, created:int, checked_out:int} */
    public function syncAll(): array
    {
        $rows = $this->pms->residents();
        $seenIds = [];
        $created = 0;

        foreach ($rows as $row) {
            $guest = $this->upsert($row);
            $created += $guest->wasRecentlyCreated ? 1 : 0;
            $seenIds[] = $guest->id;
        }

        $checkedOut = 0;
        Guest::inHouse()->whereNotIn('id', $seenIds)->each(function (Guest $g) use (&$checkedOut) {
            $this->checkout($g);
            $checkedOut++;
        });

        $this->settings->set('pms.last_sync_at', now()->toDateTimeString());
        $this->settings->set('pms.last_sync_error', null);

        // Write Wi-Fi logins of new guests (and earlier failures) into the hotel SQL database.
        $hotelDb = app(HotelDbWriter::class)->pushPending();

        return ['seen' => count($seenIds), 'created' => $created, 'checked_out' => $checkedOut, 'hoteldb' => $hotelDb];
    }

    /** Minutes without a successful PMS sync after which the data counts as stale. */
    public const STALE_MINUTES = 30;

    /** True when the last successful PMS sync is recent enough to trust "in-house". */
    public static function isFresh(): bool
    {
        $last = setting('pms.last_sync_at');

        return $last && \Illuminate\Support\Carbon::parse($last)->gt(now()->subMinutes(self::STALE_MINUTES));
    }

    /** Sync has been failing for longer than STALE_MINUTES (or never succeeded while configured). */
    public static function isFailing(): bool
    {
        return setting('pms.residents_url') && setting('pms.last_sync_error') && ! self::isFresh();
    }

    /** Find an in-house guest by room number + the 6-digit Wi-Fi password given at reception. */
    public function findByWifiPassword(string $room, string $password): ?Guest
    {
        $room = PmsClient::normalizeKey($room);
        $password = preg_replace('/\D/', '', en_num($password));
        if (strlen($password) !== 6) {
            return null;
        }

        // A room has only a few in-house guests; passwords are encrypted, so compare in PHP.
        return Guest::inHouse()->where('room', $room)->orderByDesc('check_in')->get()
            ->first(fn (Guest $g) => $g->wifi_password && hash_equals($g->wifi_password, $password));
    }

    /** Find an in-house guest by room + registration card: local first, then live PMS lookup. */
    public function findForLogin(string $room, string $regCard): ?Guest
    {
        $room = PmsClient::normalizeKey($room);
        $regCard = PmsClient::normalizeKey($regCard);

        $guest = Guest::inHouse()->where('room', $room)->where('reg_card', $regCard)->first();
        if ($guest && (! $guest->check_out || $guest->check_out->isFuture())) {
            return $guest;
        }

        try {
            $row = $this->pms->lookup($room, $regCard);
        } catch (\Throwable $e) {
            Log::warning('pms.lookup failed', ['error' => $e->getMessage()]);

            return $guest; // fall back to the last synced data
        }

        return $row ? $this->upsert($row) : null;
    }

    public function upsert(array $row): Guest
    {
        $guest = Guest::firstOrNew(['room' => $row['room'], 'reg_card' => $row['reg_card']]);
        $guest->fill($row);
        $guest->status = 'in_house';
        $guest->synced_at = now();
        // Stay extended, VIP changed, or guest back in the PMS after a (mistaken) checkout
        $dirtyCheckout = $guest->isDirty('check_out') || $guest->isDirty('vip') || $guest->isDirty('status');
        $guest->save();

        // Overstay: account about to expire although the PMS still lists the guest.
        $acc = $guest->account;
        if ($acc && $acc->expires_at && $acc->expires_at->lt(now()->addMinutes(30))) {
            $dirtyCheckout = true;
        }

        if ($dirtyCheckout && $guest->account) {
            $this->access->refreshGuestAccount($guest);
        }
        if ($guest->wasRecentlyCreated) {
            $this->sendWelcome($guest);
        }

        return $guest;
    }

    /** Welcome SMS with Wi-Fi instructions for guests who checked in within the last day. */
    private function sendWelcome(Guest $guest): void
    {
        if (! setting('sms.welcome_enabled') || ! $guest->mobile) {
            return;
        }
        if ($guest->check_in && $guest->check_in->lt(now()->subDay())) {
            return; // avoid messaging everyone on the very first sync
        }
        $sms = app(\App\Services\Sms\SmsSenderInterface::class);
        if (! $sms->isConfigured()) {
            return;
        }
        $text = strtr(setting('sms.welcome_text', "Welcome to {hotel}, {name}.\nWi-Fi login: Room {room}, Password {password}."), [
            '{name}' => $guest->fullName() ?: 'Guest',
            '{room}' => $guest->room,
            '{password}' => $guest->wifi_password,
            '{hotel}' => setting('hotel.name', 'Sample Hotel'),
        ]);
        $sms->send($guest->mobile, $text, 'welcome');
    }

    public function checkout(Guest $guest): void
    {
        $guest->update(['status' => 'checked_out']);
        $this->access->revokeGuestAccount($guest);
        Log::info('pms.checkout', ['room' => $guest->room, 'guest' => $guest->id]);
    }
}