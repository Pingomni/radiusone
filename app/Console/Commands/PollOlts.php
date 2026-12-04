<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Db;
use App\Support\Olt\OltAutoAdd;
use App\Support\Olt\OltFollow;
use App\Support\Olt\OltSync;
use Throwable;

final class PollOlts extends RadiusOneCommand
{
    protected $signature = 'radiusone:poll-olts';
    protected $description = 'Read ONUs from the OLTs that are due and link clients to them; add new ONUs on an OLT that has a preset chosen for that; turn off, turn on or rename ONUs that follow their client';

    public function handle(): int
    {
        try {
            // One at a time: a slow OLT can take longer than the minute between runs.
            $lock = 'radiusone:poll-olts:' . substr(hash('sha256', (string) Db::value('SELECT DATABASE()')), 0, 30);
            if ((int) Db::value('SELECT GET_LOCK(?,0)', [$lock]) !== 1) {
                $this->json(['state' => 'skipped']);
                return self::BUSY;
            }
            try {
                $summary = OltSync::due();
                // Off unless an OLT has a preset chosen for it under Edit.
                $summary += OltAutoAdd::run();
                // Off unless an OLT has "Turn off the ONU of a blocked client" or "Name the ONU after its client" on.
                $summary += OltFollow::run();
            } finally {
                Db::value('SELECT RELEASE_LOCK(?)', [$lock]);
            }
            $this->json($summary);
            return $summary['failed'] > 0 ? 2 : self::SUCCESS;
        } catch (Throwable $e) {
            return $this->failure('OLT sync failed', $e);
        }
    }
}
