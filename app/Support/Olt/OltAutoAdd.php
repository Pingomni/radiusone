<?php

declare(strict_types=1);

namespace App\Support\Olt;

use App\Support\Db;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Adds new ONUs by themselves, for an OLT that has a preset chosen for it (Edit → Add new ONUs automatically) and allows
 * changes. Each minute the poller asks the OLT over SNMP which ONUs are plugged in but not added (one cheap read); only
 * when there is one does it log in and add it, the same way an operator does on New ONUs, with the preset's settings.
 * An ONU the OLT refuses, or whose signal is too weak, is left alone for an hour and noted in the OLT's history.
 */
final class OltAutoAdd
{
    /** New ONUs added per OLT in one run: each is a login and, with a lowest signal set, a wait for it to come online. */
    public const PER_RUN = 5;

    /** How long an ONU that could not be added is left alone. */
    public const RETRY_SECONDS = 3600;

    /** @return array{added:int,failed:int} */
    public static function run(): array
    {
        $summary = ['added' => 0, 'failed' => 0];
        if (!OltPresets::available() || !Db::value('SHOW COLUMNS FROM olts LIKE "auto_preset_id"')) {
            return $summary;
        }
        foreach (Db::select('SELECT * FROM olts WHERE enabled=1 AND auto_preset_id IS NOT NULL ORDER BY id') as $olt) {
            if (!OltManager::canChange($olt)) {
                continue;
            }
            $preset = array_values(array_filter(OltPresets::all((int) $olt['id']), static fn (array $p) => $p['id'] === (int) $olt['auto_preset_id']))[0] ?? null;
            if ($preset === null) {
                continue;
            }
            try {
                $found = HuaweiMa5800::readAutofind(Olts::snmp($olt, 20.0, 3.0, 1));
            } catch (Throwable) {
                // The regular read reports an OLT that does not answer.
                continue;
            }
            $tried = 0;
            foreach ($found as $sn) {
                $key = 'olt-auto-add:' . (int) $olt['id'] . ':' . $sn;
                if ($tried >= self::PER_RUN || Cache::has($key)) {
                    continue;
                }
                $tried++;
                try {
                    OltManager::authorize($olt, $preset['settings'] + ['sn' => $sn, 'description' => 'New ' . $sn], ['auto' => $preset['name']]);
                    $summary['added']++;
                } catch (RuntimeException $e) {
                    $summary['failed']++;
                    Cache::put($key, 1, self::RETRY_SECONDS);
                    OltChangelog::add((int) $olt['id'], 'onu_auto_failed', $sn, null, ['reason' => mb_substr($e->getMessage(), 0, 300), 'preset' => $preset['name']], 'portal', 'system');
                }
            }
        }
        return $summary;
    }
}
