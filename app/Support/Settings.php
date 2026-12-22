<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Key/value settings stored in the database, editable from the admin panel.
 * Secrets (tokens, passwords) are stored encrypted with APP_KEY.
 */
class Settings
{
    private const CACHE_KEY = 'app_settings';

    /** Keys whose values are stored encrypted. */
    public const SECRET_KEYS = [
        'pms.token', 'sms.token', 'payment_gateway.password', 'radius.secret', 'hoteldb.password',
    ];

    public function all(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function () {
            return Setting::all()->mapWithKeys(function (Setting $s) {
                $value = $s->value;
                if ($s->encrypted && $value !== null && $value !== '') {
                    try {
                        $value = Crypt::decryptString($value);
                    } catch (\Throwable) {
                        $value = null;
                    }
                }

                return [$s->key => $value];
            })->all();
        });
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->all()[$key] ?? null;

        return ($value === null || $value === '') ? $default : $value;
    }

    public function set(string $key, mixed $value): void
    {
        $encrypted = in_array($key, self::SECRET_KEYS, true);
        $stored = $value;
        if ($encrypted && $value !== null && $value !== '') {
            $stored = Crypt::encryptString((string) $value);
        }

        Setting::updateOrCreate(['key' => $key], ['value' => $stored, 'encrypted' => $encrypted]);
        Cache::forget(self::CACHE_KEY);
    }

    public function setMany(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value);
        }
    }
}