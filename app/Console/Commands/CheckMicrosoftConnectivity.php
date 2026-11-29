<?php

namespace App\Console\Commands;

use App\Services\MicrosoftAuthService;
use Illuminate\Console\Command;

class CheckMicrosoftConnectivity extends Command
{
    protected $signature = 'microsoft:check';

    protected $description = 'Test whether this server can reach Microsoft login and Graph over HTTPS.';

    public function handle(MicrosoftAuthService $microsoft): int
    {
        $this->info('Checking outbound HTTPS from this PHP process...');

        $ok = true;
        foreach ($microsoft->probeConnectivity() as $name => $result) {
            if ($result['ok']) {
                $this->line(sprintf('  %s: reachable (HTTP %s)', $name, $result['status'] ?? '?'));

                continue;
            }

            $ok = false;
            $this->error(sprintf('  %s: %s', $name, $result['error'] ?: 'unreachable'));
        }

        if (! $ok) {
            $this->newLine();
            $this->warn('The browser can still open Microsoft login. This app must also reach those hosts from the server.');
            $this->warn('Allow outbound 443 to login.microsoftonline.com and graph.microsoft.com, or set MICROSOFT_HTTP_PROXY.');

            return self::FAILURE;
        }

        $this->info('This server can reach Microsoft.');

        return self::SUCCESS;
    }
}
