<?php

namespace App\Services\Pms;

use App\Models\Guest;
use Illuminate\Support\Facades\Log;
use PDO;

/**
 * Writes each in-house guest's Wi-Fi login (room number + 6-digit password)
 * back into the hotel's own SQL Server database, so reception sees it in the
 * hotel software. Connects with FreeTDS (pdo_dblib). Only the two configured
 * columns of the guest's own row are ever updated.
 */
class HotelDbWriter
{
    private ?PDO $pdo = null;

    public function isEnabled(): bool
    {
        return (bool) setting('hoteldb.enabled') && $this->isConfigured();
    }

    public function isConfigured(): bool
    {
        return setting('hoteldb.host') && setting('hoteldb.database') && setting('hoteldb.username');
    }

    /** Column layout of the target table, for the settings "test" button. */
    public function columns(): array
    {
        $st = $this->pdo()->prepare('SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
        $st->execute([$this->ident('table')]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Update this guest's row; returns the number of matched rows. */
    public function push(Guest $guest): int
    {
        $sql = sprintf(
            'UPDATE [%s] SET [%s] = ?, [%s] = ? WHERE [%s] = ?',
            $this->ident('table'), $this->ident('user_column'), $this->ident('password_column'), $this->ident('key_column')
        );
        $st = $this->pdo()->prepare($sql);
        $st->execute([(string) $guest->room, (string) $guest->wifi_password, (string) $guest->reg_card]);

        return $st->rowCount();
    }

    /**
     * Push every in-house guest whose current password has not been written
     * yet (new guests, regenerated passwords, earlier failures).
     *
     * @return array{pushed:int, not_found:int, failed:int}
     */
    public function pushPending(): array
    {
        $r = ['pushed' => 0, 'not_found' => 0, 'failed' => 0];
        if (! $this->isEnabled()) {
            return $r;
        }
        foreach (Guest::inHouse()->whereNull('hoteldb_pushed_at')->get() as $guest) {
            $result = $this->pushAndMark($guest);
            $r[$result]++;
            if ($result === 'failed') {
                break; // connection problem: retry everything on the next sync
            }
        }

        return $r;
    }

    /** @return 'pushed'|'not_found'|'failed'|'disabled' */
    public function pushAndMark(Guest $guest): string
    {
        if (! $this->isEnabled()) {
            return 'disabled';
        }
        try {
            $rows = $this->push($guest);
        } catch (\Throwable $e) {
            $this->pdo = null;
            app(\App\Support\Settings::class)->set('hoteldb.last_error', mb_substr($e->getMessage(), 0, 250));
            Log::warning('hoteldb.push failed', ['guest' => $guest->id, 'error' => $e->getMessage()]);

            return 'failed';
        }
        // A row that doesn't exist yet (not found) is retried on later syncs only
        // after the password changes again; mark it so we don't hammer the DB.
        $guest->forceFill(['hoteldb_pushed_at' => now()])->saveQuietly();
        app(\App\Support\Settings::class)->set('hoteldb.last_error', null);
        if ($rows === 0) {
            Log::info('hoteldb.push no matching row', ['guest' => $guest->id, 'reg_card' => $guest->reg_card]);

            return 'not_found';
        }

        return 'pushed';
    }

    /** Shared connection to the hotel SQL Server (also used by the accounting poster). */
    public function connection(): PDO
    {
        return $this->pdo();
    }

    public function reset(): void
    {
        $this->pdo = null;
    }

    private function pdo(): PDO
    {
        if ($this->pdo) {
            return $this->pdo;
        }
        // "server\INSTANCE" (named instance): FreeTDS finds the instance's dynamic
        // port through SQL Browser (UDP 1434), so the port setting is ignored.
        $host = (string) setting('hoteldb.host');
        $server = str_contains($host, '\\') ? $host : $host.':'.(int) (setting('hoteldb.port') ?: 1433);
        $dsn = sprintf('dblib:host=%s;dbname=%s;charset=UTF-8', $server, setting('hoteldb.database'));

        return $this->pdo = new PDO($dsn, setting('hoteldb.username'), (string) setting('hoteldb.password'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    }

    /** Table/column names come from settings; allow only plain identifiers. */
    private function ident(string $key): string
    {
        $defaults = ['table' => 'guest_registrations', 'user_column' => 'wifi_username', 'password_column' => 'wifi_password', 'key_column' => ''];
        $v = (string) (setting('hoteldb.'.$key) ?: $defaults[$key]);
        if ($v === '' && $key === 'key_column') {
            throw new \RuntimeException('Hotel database key column is not configured.');
        }
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/', $v)) {
            throw new \RuntimeException('Invalid hotel database table/column identifier: '.$key);
        }

        return $v;
    }
}
