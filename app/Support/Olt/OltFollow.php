<?php

declare(strict_types=1);

namespace App\Support\Olt;

use App\Support\Db;
use App\Support\SchemaCompatibility;
use RuntimeException;
use Throwable;

/**
 * An ONU that follows its client, for an OLT that has it turned on under Edit and allows changes. The poller runs this
 * each minute; nothing here reads an OLT, it works from the last read and only changes what differs.
 *
 * "Turn off the ONU of a blocked client": while every client linked to an ONU gets no service (disabled, suspended,
 * archived, or expired on a plan with no restricted service) the ONU is turned off, and turned on again when one of
 * them has service. The portal only turns on what it turned off itself: an ONU an operator turned off stays off, and
 * one an operator turned back on by hand is left alone until its client has service again.
 *
 * "Name the ONU after its client": an ONU whose name on the OLT is its client's ("Name username", or the username
 * alone) is renamed when the client is. A name typed by hand is never touched, and one changed by hand stops following.
 */
final class OltFollow
{
    /** Changes per OLT in one run, so a day on which many clients expire does not hold the poller up. */
    public const PER_RUN = 40;

    /** How long an ONU the OLT refused to change is left alone. */
    public const RETRY_SECONDS = 600;

    private const NO_SERVICE = ['administrative_suspension', 'commercial_expiry'];

    public static function available(): bool
    {
        static $has = null;
        return $has ??= (bool) Db::value('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="olt_onu_follow"');
    }

    /**
     * Whether the client gets no service at all. An expired client on a plan with restricted service still has service.
     *
     * @param  array<string, mixed>  $client  a customer_profiles row, with the published policy's "reason" when there is one
     */
    public static function noService(array $client): bool
    {
        if (empty($client['enabled']) || in_array($client['account_status'] ?? '', ['disabled', 'suspended', 'archived'], true)) {
            return true;
        }
        return in_array($client['reason'] ?? '', self::NO_SERVICE, true);
    }

    /**
     * The two names an ONU is given for a client: "Name username", and the username alone.
     *
     * @param  array<string, mixed>  $client
     * @return array{full:string,user:string}
     */
    public static function names(array $client): array
    {
        $name = trim(($client['first_name'] ?? '') . ' ' . ($client['last_name'] ?? '')) ?: (string) ($client['company_name'] ?? '');
        return ['full' => HuaweiCli::description(trim($name . ' ' . $client['username'])), 'user' => HuaweiCli::description((string) $client['username'])];
    }

    /** @return array{turned_off:int,turned_on:int,renamed:int,follow_failed:int} */
    public static function run(): array
    {
        $summary = ['turned_off' => 0, 'turned_on' => 0, 'renamed' => 0, 'follow_failed' => 0];
        if (!self::available()) {
            return $summary;
        }
        $policy = !SchemaCompatibility::problems('policy');
        // Also an OLT that had it on: what the portal turned off there is turned on again.
        foreach (Db::select('SELECT * FROM olts WHERE enabled=1 AND manage_enabled=1 AND (follow_block=1 OR follow_name=1 OR id IN (SELECT olt_id FROM olt_onu_follow WHERE off_by IS NOT NULL OR name_form IS NOT NULL)) ORDER BY id') as $olt) {
            if (!OltManager::canQuickChange($olt)) {
                continue;
            }
            $clients = [];
            foreach (Db::select('SELECT l.sn,c.username,c.first_name,c.last_name,c.company_name,c.enabled,c.account_status' . ($policy ? ',p.reason' : '') . '
                FROM customer_onus l JOIN customer_profiles c ON c.id=l.customer_id' . ($policy ? ' LEFT JOIN access_policies p ON p.username=c.username' : '') . '
                WHERE l.olt_id=? AND l.source<>"none" ORDER BY c.username', [$olt['id']]) as $row) {
                $clients[(string) $row['sn']][] = $row;
            }
            $state = array_column(Db::select('SELECT * FROM olt_onu_follow WHERE olt_id=?', [$olt['id']]), null, 'sn');
            $onus = array_column(Db::select('SELECT * FROM olt_onus WHERE olt_id=?', [$olt['id']]), null, 'sn');
            $changes = 0;
            // An ONU the portal turned off stays in the list after its client is unlinked, so it is turned on again.
            foreach (array_unique([...array_keys($clients), ...array_keys($state)]) as $sn) {
                $sn = (string) $sn;
                $onu = $onus[$sn] ?? null;
                $was = $state[$sn] ?? null;
                if ($onu === null) {
                    // Removed from the OLT: there is nothing left to follow or undo.
                    Db::exec('DELETE FROM olt_onu_follow WHERE olt_id=? AND sn=?', [$olt['id'], $sn]);
                    continue;
                }
                if ($changes >= self::PER_RUN || ($was !== null && $was['tried_at'] !== null && strtotime((string) $was['tried_at']) > time() - self::RETRY_SECONDS)) {
                    continue;
                }
                $linked = $clients[$sn] ?? [];
                try {
                    if ($olt['follow_block'] || ($was['off_by'] ?? null) !== null) {
                        $changes += self::block($olt, $onu, $linked, $was, $summary);
                    }
                    if ($olt['follow_name'] || ($was['name_form'] ?? null) !== null) {
                        $changes += self::name($olt, $onu, $linked, $was, (bool) $olt['follow_name'], $summary);
                    }
                    if (($was['error'] ?? null) !== null) {
                        self::save((int) $olt['id'], $sn, ['tried_at' => null, 'error' => null]);
                    }
                } catch (RuntimeException $e) {
                    $summary['follow_failed']++;
                    $changes++;
                    $message = mb_substr($e->getMessage(), 0, 250);
                    // Said once in the OLT's history, not every ten minutes.
                    if (($was['error'] ?? null) !== $message) {
                        OltChangelog::add((int) $olt['id'], 'onu_follow_failed', $sn, Olts::position($onu), ['reason' => $message, 'client' => (string) ($linked[0]['username'] ?? '')], 'portal', 'system');
                    }
                    self::save((int) $olt['id'], $sn, ['tried_at' => date('Y-m-d H:i:s'), 'error' => $message]);
                }
            }
        }
        return $summary;
    }

    /**
     * @param  array<string, mixed>  $olt
     * @param  array<string, mixed>  $onu
     * @param  list<array<string, mixed>>  $linked
     * @param  array<string, mixed>|null  $was
     * @param  array{turned_off:int,turned_on:int,renamed:int,follow_failed:int}  $summary
     * @return int changes made on the OLT
     */
    private static function block(array $olt, array $onu, array $linked, ?array $was, array &$summary): int
    {
        // Not read yet: nothing is known about the ONU's own switch.
        if ($onu['active'] === null) {
            return 0;
        }
        $active = (bool) $onu['active'];
        $offBy = $was['off_by'] ?? null;
        $who = implode(', ', array_column($linked, 'username'));
        if ($olt['follow_block'] && $linked === []) {
            // Nobody is linked: the ONU stays as it is, and is turned on when a client with service is linked to it.
            return 0;
        }
        if ($olt['follow_block'] && !array_filter($linked, static fn (array $c) => !self::noService($c))) {
            if ($active && $offBy === null) {
                OltManager::setActive($olt, $onu, false, ['client' => $who, 'why' => 'client has no service']);
                self::save((int) $olt['id'], (string) $onu['sn'], ['off_by' => 'portal', 'tried_at' => null, 'error' => null]);
                $summary['turned_off']++;
                return 1;
            }
            if ($active && $offBy === 'portal') {
                // Turned back on by hand: the operator's decision stands while this client stays blocked.
                self::save((int) $olt['id'], (string) $onu['sn'], ['off_by' => 'kept']);
            }
            return 0;
        }
        // The client has service again, or following was turned off for this OLT: the portal undoes its own work.
        if ($offBy === 'portal' && !$active) {
            OltManager::setActive($olt, $onu, true, ['client' => $who, 'why' => $olt['follow_block'] ? 'client has service again' : 'following turned off']);
            self::save((int) $olt['id'], (string) $onu['sn'], ['off_by' => null, 'tried_at' => null, 'error' => null]);
            $summary['turned_on']++;
            return 1;
        }
        if ($offBy !== null) {
            self::save((int) $olt['id'], (string) $onu['sn'], ['off_by' => null]);
        }
        return 0;
    }

    /**
     * @param  array<string, mixed>  $olt
     * @param  array<string, mixed>  $onu
     * @param  list<array<string, mixed>>  $linked
     * @param  array<string, mixed>|null  $was
     * @param  array{turned_off:int,turned_on:int,renamed:int,follow_failed:int}  $summary
     * @return int changes made on the OLT
     */
    private static function name(array $olt, array $onu, array $linked, ?array $was, bool $on, array &$summary): int
    {
        $form = $was['name_form'] ?? null;
        // One ONU shared by several clients has no one name to follow.
        if (!$on || count($linked) !== 1) {
            if ($form !== null) {
                self::save((int) $olt['id'], (string) $onu['sn'], ['name_form' => null, 'name_seen' => null]);
            }
            return 0;
        }
        [$name, $note] = array_pad(explode('_descr_', (string) $onu['description'], 2), 2, '');
        $name = trim($name);
        $names = self::names($linked[0]);
        foreach ($names as $key => $candidate) {
            if ($candidate !== '' && $name === $candidate) {
                if ($form !== $key || ($was['name_seen'] ?? null) !== $name) {
                    self::save((int) $olt['id'], (string) $onu['sn'], ['name_form' => $key, 'name_seen' => $name]);
                }
                return 0;
            }
        }
        if ($form === null) {
            return 0;
        }
        if (($was['name_seen'] ?? null) !== $name || ($names[$form] ?? '') === '') {
            // Renamed by hand on the OLT: it is the operator's name now.
            self::save((int) $olt['id'], (string) $onu['sn'], ['name_form' => null, 'name_seen' => null]);
            return 0;
        }
        // The description holds 64 characters: the address after the name gives way to the name.
        $wanted = $names[$form];
        $room = 64 - strlen($wanted) - strlen('_descr_');
        $note = $room > 0 ? trim(substr(trim($note), 0, $room)) : '';
        $saved = OltManager::describe($olt, $onu, $note === '' ? $wanted : $wanted . '_descr_' . $note, ['client' => (string) $linked[0]['username'], 'why' => 'client renamed']);
        self::save((int) $olt['id'], (string) $onu['sn'], ['name_seen' => Olts::onuName($saved), 'tried_at' => null, 'error' => null]);
        $summary['renamed']++;
        return 1;
    }

    /**
     * Notes on an ONU the portal is following. A change by an operator forgets a refusal, so it is tried again at once.
     *
     * @param  array<string, mixed>  $values
     */
    public static function save(int $oltId, string $sn, array $values): void
    {
        if (!self::available()) {
            return;
        }
        try {
            Db::exec('INSERT IGNORE INTO olt_onu_follow (olt_id,sn,updated_at) VALUES (?,?,NOW())', [$oltId, $sn]);
            Db::exec('UPDATE olt_onu_follow SET ' . implode(',', array_map(static fn (string $c) => $c . '=?', array_keys($values))) . ',updated_at=NOW() WHERE olt_id=? AND sn=?', [...array_values($values), $oltId, $sn]);
            Db::exec('DELETE FROM olt_onu_follow WHERE olt_id=? AND sn=? AND off_by IS NULL AND name_form IS NULL AND error IS NULL', [$oltId, $sn]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Whether the portal turned this ONU off because its client has no service. */
    public static function offByPortal(int $oltId, string $sn): bool
    {
        return self::available() && Db::value('SELECT off_by FROM olt_onu_follow WHERE olt_id=? AND sn=?', [$oltId, $sn]) === 'portal';
    }
}
