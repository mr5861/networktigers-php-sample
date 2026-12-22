<?php

namespace App\Services\Pms;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Client for the hotel PMS web service.
 *
 * Contract (JSON, header "Authorization: Bearer <token>"):
 *   GET {residents_url}                         -> {"guests":[{...}, ...]}  all in-house guests
 *   GET {lookup_url}?room=1204&reg_card=458721  -> {"guests":[{...}]}       0 or 1 guest
 * Guest fields: room, reg_card, first_name, last_name, mobile, nationality,
 *               check_in, check_out ("Y-m-d H:i:s"), guests_count, vip (bool)
 */
class PmsClient
{
    public function isConfigured(): bool
    {
        return (bool) setting('pms.residents_url');
    }

    /** @return array<int, array> normalized guests */
    public function residents(): array
    {
        return $this->guestsFrom($this->http()->get(setting('pms.residents_url')));
    }

    /** Real-time lookup used at login so a guest checked in a minute ago can connect. */
    public function lookup(string $room, string $regCard): ?array
    {
        $url = setting('pms.lookup_url');
        if (! $url) {
            return null;
        }
        $guests = $this->guestsFrom($this->http()->get($url, ['room' => $room, 'reg_card' => $regCard]));

        foreach ($guests as $g) {
            if ($g['room'] === $room && $g['reg_card'] === $regCard) {
                return $g;
            }
        }

        return null;
    }

    private function http(): PendingRequest
    {
        $req = Http::acceptJson()
            ->timeout((int) setting('pms.timeout', 8))
            ->retry(2, 300, throw: false);

        if ($token = setting('pms.token')) {
            $req = $req->withToken($token);
        }

        // The hotel API uses a private CA; trust it for these calls only (not system-wide).
        if (is_file($ca = self::caFile())) {
            $req = $req->withOptions(['verify' => $ca]);
        }

        return $req;
    }

    public static function caFile(): string
    {
        return storage_path('app/private/pms-ca.crt');
    }

    private function guestsFrom($response): array
    {
        if (! $response->successful()) {
            throw new RuntimeException(match ($response->status()) {
                401 => 'PMS API bearer token is missing or invalid (HTTP 401)',
                503 => 'Hotel PMS web service is currently unavailable (HTTP 503)',
                default => 'PMS HTTP '.$response->status(),
            });
        }
        $json = $response->json();
        $list = $json['guests'] ?? (array_is_list((array) $json) ? $json : null);
        if (! is_array($list)) {
            throw new RuntimeException('PMS response has no "guests" array');
        }

        return array_values(array_filter(array_map([$this, 'normalize'], $list)));
    }

    public static function normalizeKey(?string $v): string
    {
        return strtoupper(preg_replace('/\s+/', '', en_num(trim((string) $v))));
    }

    private function normalize(mixed $g): ?array
    {
        if (! is_array($g) || empty($g['room']) || empty($g['reg_card'])) {
            return null;
        }

        return [
            'room' => self::normalizeKey($g['room']),
            'reg_card' => self::normalizeKey($g['reg_card']),
            'first_name' => $g['first_name'] ?? null,
            'last_name' => $g['last_name'] ?? null,
            'mobile' => normalize_mobile($g['mobile'] ?? null),
            'nationality' => $g['nationality'] ?? null,
            'check_in' => $g['check_in'] ?? null,
            'check_out' => $g['check_out'] ?? null,
            'guests_count' => max(1, (int) ($g['guests_count'] ?? 1)),
            'vip' => filter_var($g['vip'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}