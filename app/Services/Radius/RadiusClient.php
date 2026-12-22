<?php

namespace App\Services\Radius;

use App\Models\Nas;
use App\Models\NetAccount;
use App\Models\RadAcct;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * Sends RADIUS Disconnect-Request (RFC 5176) to the MikroTik router so a
 * session ends immediately (checkout, quota exhausted, operator kick).
 * Uses `radclient` from freeradius-utils. Router needs: /radius incoming set accept=yes
 */
class RadiusClient
{
    public function disconnectSession(RadAcct $session): bool
    {
        $nas = Nas::where('nasname', $session->nasipaddress)->first() ?? Nas::first();
        if (! $nas) {
            Log::warning('radius.disconnect: no NAS configured');

            return false;
        }

        $attrs = [
            'User-Name' => $session->username,
            'Acct-Session-Id' => $session->acctsessionid,
        ];
        if ($session->framedipaddress) {
            $attrs['Framed-IP-Address'] = $session->framedipaddress;
        }

        $ok = $this->send($nas->nasname, (int) setting('radius.coa_port', 3799), $nas->secret, 'disconnect', $attrs);

        if ($ok) {
            // The router will send Accounting-Stop too; close locally in case it is lost.
            $session->forceFill([
                'acctstoptime' => now(),
                'acctterminatecause' => 'Admin-Reset',
            ])->save();
        }

        return $ok;
    }

    /** Disconnect every online session of an account. Returns number disconnected. */
    public function disconnectAccount(NetAccount $account): int
    {
        $count = 0;
        foreach ($account->activeSessions()->get() as $session) {
            if ($this->disconnectSession($session)) {
                $count++;
            }
        }

        return $count;
    }

    private function send(string $host, int $port, string $secret, string $type, array $attrs): bool
    {
        $payload = collect($attrs)
            ->map(fn ($v, $k) => $k.' = "'.addcslashes((string) $v, '"\\').'"')
            ->implode("\n");

        $result = Process::timeout(10)
            ->input($payload."\n")
            ->run(['radclient', '-r', '2', '-t', '3', "{$host}:{$port}", $type, $secret]);

        $out = $result->output().$result->errorOutput();
        $ok = $result->successful() && str_contains($out, 'Disconnect-ACK');

        Log::info('radius.disconnect', ['host' => $host, 'user' => $attrs['User-Name'] ?? null, 'ok' => $ok, 'out' => trim($out)]);

        return $ok;
    }
}