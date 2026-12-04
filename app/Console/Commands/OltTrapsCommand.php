<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Olt\OltTraps;
use Throwable;

/** The SNMP trap receiver (radiusone-olt-traps.service). A trap only makes the portal read that OLT now; nothing is changed on an OLT. */
final class OltTrapsCommand extends RadiusOneCommand
{
    protected $signature = 'radiusone:olt-traps {--port=}';
    protected $description = 'Listen for SNMP traps from the OLTs and read an OLT at once when it reports a change (runs as a service)';

    public function handle(): int
    {
        try {
            $port = (int) ($this->option('port') ?: OltTraps::port());
            $socket = OltTraps::listen($port);
            $this->line('Listening for SNMP traps on UDP ' . $port);
            $run = true;
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
                pcntl_signal(SIGTERM, static function () use (&$run): void {
                    $run = false;
                });
                pcntl_signal(SIGINT, static function () use (&$run): void {
                    $run = false;
                });
            }
            OltTraps::serve($socket, static function () use (&$run): bool {
                return $run;
            });
            return self::SUCCESS;
        } catch (Throwable $e) {
            return $this->failure('SNMP trap receiver failed', $e, true);
        }
    }
}
