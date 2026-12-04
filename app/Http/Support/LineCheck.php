<?php

declare(strict_types=1);

namespace App\Http\Support;

use App\Http\Controllers\OnuController;
use App\Support\Accounting;
use App\Support\Auth;
use App\Support\ClientQuery;
use App\Support\Db;
use App\Support\Olt\OltFollow;
use App\Support\Olt\OltManager;
use App\Support\Olt\OltMapper;
use App\Support\Olt\OltMonitor;
use App\Support\Olt\Olts;
use App\Support\SchemaCompatibility;
use RuntimeException;
use Throwable;

/**
 * "Check line" on a client's page: one answer to "why does this customer have no internet", from the account, the ONU,
 * its fibre signal, the other ONUs on the same PON port, and the session. Opening the page answers from what the portal
 * already has (the OLT's last read); Check now asks the OLT about this one ONU. It only reads.
 */
final class LineCheck
{
    /** Drops in 24 hours from which a line that works is called unstable. */
    private const UNSTABLE_DROPS = 3;

    /** A rejected login older than this says nothing about now. */
    private const REJECT_SECONDS = 900;

    /**
     * @param  array<string, mixed>  $client  a customer_profiles row
     * @return array<string, mixed>
     */
    public static function for(array $client, bool $live = false): array
    {
        $username = (string) $client['username'];
        $ids = ClientQuery::usernames($username);
        $status = Clients::statusLabel($client);
        $checks = [];
        $check = static function (string $label, string $tone, string $text) use (&$checks): void {
            $checks[] = ['label' => $label, 'tone' => $tone, 'text' => $text];
        };

        // The account.
        $expiry = trim((string) ($client['expiry_date'] ?? ''));
        $reason = SchemaCompatibility::problems('policy') ? '' : (string) Db::value('SELECT reason FROM access_policies WHERE username=?', [$username]);
        $restricted = $status === 'expired' && $reason === 'restricted_service';
        $check('Account', match ($status) {
            'enabled' => 'good', 'expired' => $restricted ? 'warning' : 'danger', 'archived', 'draft' => 'neutral', default => 'danger'
        }, match ($status) {
            'enabled' => 'Enabled' . ($expiry !== '' ? ', until ' . $expiry : ''),
            'expired' => 'Expired' . ($expiry !== '' ? ' on ' . $expiry : '') . ($restricted ? ', on the restricted plan' : ', no service'),
            'archived' => 'Archived',
            default => ucfirst($status) . ', no service',
        });

        // The session.
        $in = ClientQuery::inUsernames('r.username', $ids);
        $session = Db::row('SELECT r.framedipaddress,r.acctstarttime,r.callingstationid FROM radacct r WHERE ' . $in . ' AND ' . Accounting::freshSql('r') . ' ORDER BY r.acctstarttime DESC LIMIT 1', $ids);
        $last = $session ? null : Db::row('SELECT r.acctstarttime,r.acctstoptime,r.acctterminatecause FROM radacct r WHERE ' . $in . ' ORDER BY r.acctstarttime DESC LIMIT 1', $ids);
        $rejected = null;
        if (!$session) {
            try {
                $auth = Db::row('SELECT r.reply,r.authdate FROM radpostauth r WHERE ' . $in . ' ORDER BY r.authdate DESC LIMIT 1', $ids);
                $at = $auth ? strtotime((string) $auth['authdate']) : false;
                if ($auth && $at && stripos((string) $auth['reply'], 'reject') !== false && $at >= time() - self::REJECT_SECONDS) {
                    $rejected = substr((string) $auth['authdate'], 11, 5);
                }
            } catch (Throwable) {
                $rejected = null;
            }
        }
        $dhcp = ($client['auth_method'] ?? 'pppoe') === 'dhcp';
        $check('Session', $session ? 'good' : ($rejected !== null ? 'danger' : 'neutral'), match (true) {
            (bool) $session => 'Online since ' . substr((string) $session['acctstarttime'], 0, 16) . ($session['framedipaddress'] ? ', IP ' . $session['framedipaddress'] : ''),
            $rejected !== null => 'Login rejected at ' . $rejected,
            $last !== null => 'Offline' . ($last['acctstoptime'] ? ' since ' . substr((string) $last['acctstoptime'], 0, 16) : '') . ((string) $last['acctterminatecause'] !== '' ? ' (' . $last['acctterminatecause'] . ')' : ''),
            default => 'Never connected',
        });

        // The ONU, from the last read, and from the OLT itself when asked.
        $onu = null;
        $facts = null;
        $liveError = null;
        $asked = false;
        $canAsk = false;
        $linked = Auth::can('nas.view') && OltMonitor::available() ? OltMapper::forCustomer((int) $client['id']) : null;
        if ($linked !== null) {
            $row = $linked['onu'];
            $olt = Olts::find((int) $linked['link']['olt_id']);
            if ($row === null || $olt === null) {
                $check('ONU', 'warning', $linked['link']['sn'] . ' is not on ' . $linked['link']['olt_name'] . ' any more');
            } else {
                $facts = self::onuFacts($olt, $row);
                $canAsk = OltManager::canRead($olt);
                if ($live && $canAsk) {
                    try {
                        $read = OnuController::liveRead($olt, $row, false)['data'];
                        $asked = true;
                        $rx = is_numeric($read['optical']['rx'] ?? null) ? (float) $read['optical']['rx'] : null;
                        $facts = [
                            'online' => ($read['state']['run'] ?? '') === 'online',
                            'active' => (bool) ($read['state']['active'] ?? true),
                            'rx' => ($read['state']['run'] ?? '') === 'online' ? ($rx ?? $facts['rx']) : null,
                            'cause' => (string) (($read['state']['downCause'] ?? '') ?: $facts['cause']),
                            'lan' => array_map(static fn (array $p) => ['port' => (int) $p['port'], 'up' => (bool) $p['up'], 'on' => $p['on'], 'speed' => (string) $p['speed']], $read['lan'] ?? []),
                            'wans' => array_map(static fn (array $w) => ['status' => (string) $w['status'], 'type' => (string) $w['type']], $read['wans'] ?? []),
                        ] + $facts;
                    } catch (RuntimeException $e) {
                        $liveError = $e->getMessage();
                    }
                }
                $onu = [
                    'oltId' => (int) $olt['id'], 'id' => (int) $row['id'], 'sn' => (string) $row['sn'], 'olt' => (string) $olt['name'], 'position' => Olts::position($row),
                    'online' => $facts['online'], 'active' => $facts['active'],
                    'canChange' => Auth::can('nas.manage') && OltManager::canQuickChange($olt) && !Clients::isArchived($client),
                    'offByPortal' => OltFollow::offByPortal((int) $olt['id'], (string) $row['sn']),
                ];
                $check('ONU', !$facts['active'] ? 'warning' : ($facts['online'] ? 'good' : 'danger'), (!$facts['active'] ? 'Turned off' : ($facts['online'] ? 'Online' : 'Offline' . ($facts['cause'] !== '' ? ': ' . $facts['cause'] : '')))
                    . ', ' . $olt['name'] . ' ' . Olts::position($row));
                if ($facts['online']) {
                    $check('Signal', $facts['rx'] === null ? 'neutral' : ($facts['rx'] < $facts['veryWeak'] ? 'danger' : ($facts['rx'] < $facts['weak'] ? 'warning' : 'good')), $facts['rx'] === null ? 'No reading' : self::dbm($facts['rx'])
                        . ($facts['rx'] < $facts['veryWeak'] ? ', very weak' : ($facts['rx'] < $facts['weak'] ? ', weak' : ', good')));
                }
                $check('PON port', $facts['outage'] !== null ? 'danger' : 'neutral', $facts['outage'] !== null ? OltMonitor::outageText($facts['outage']) : $facts['ponOnline'] . ' of ' . $facts['ponTotal'] . ' ONUs online');
                if ($facts['drops'] > 0) {
                    $check('Drops', $facts['drops'] >= self::UNSTABLE_DROPS ? 'warning' : 'neutral', $facts['drops'] . ' in 24 hours');
                }
                if (isset($facts['lan']) && $facts['online']) {
                    $up = array_values(array_filter($facts['lan'], static fn (array $p) => $p['up']));
                    $check('LAN ports', $up ? 'good' : 'warning', $up ? implode(', ', array_map(static fn (array $p) => 'LAN ' . $p['port'] . ' up' . ($p['speed'] !== '' ? ' ' . $p['speed'] . 'M' : ''), $up)) : 'Nothing plugged in');
                }
            }
        }

        return [
            'verdict' => self::verdict($client, $status, $restricted, $expiry, (bool) $session, $rejected, $dhcp, $linked !== null, $facts),
            'checks' => $checks,
            'onu' => $onu,
            'session' => (bool) $session,
            'asked' => $asked,
            'error' => $liveError,
            'canAsk' => $canAsk,
            'seen' => $facts['seen'] ?? null,
        ];
    }

    /**
     * What the last read says about the ONU and its PON port.
     *
     * @param  array<string, mixed>  $olt
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function onuFacts(array $olt, array $row): array
    {
        $port = $row['frame'] . '/' . $row['slot'] . '/' . $row['port'];
        $pon = Db::row('SELECT COUNT(*) AS total,COALESCE(SUM(status="online"),0) AS online FROM olt_onus WHERE olt_id=? AND frame=? AND slot=? AND port=?', [$olt['id'], $row['frame'], $row['slot'], $row['port']]) ?? [];
        $outage = null;
        // An outage is only this customer's answer when their ONU is one of those that are down.
        foreach ($row['status'] === 'online' ? [] : OltMonitor::ponOutages() as $o) {
            if ($o['olt_id'] === (int) $olt['id'] && $o['port'] === $port) {
                $outage = $o;
            }
        }
        return [
            'online' => $row['status'] === 'online',
            'active' => $row['active'] === null ? true : (bool) $row['active'],
            'rx' => $row['status'] === 'online' && $row['rx_dbm'] !== null ? (float) $row['rx_dbm'] : null,
            'weak' => (float) ($olt['rx_warning'] ?? -27),
            'veryWeak' => (float) ($olt['rx_critical'] ?? -30),
            'cause' => (string) $row['down_cause'],
            'downAt' => (string) ($row['last_down_at'] ?? ''),
            'port' => $port,
            'ponTotal' => (int) ($pon['total'] ?? 0),
            'ponOnline' => (int) ($pon['online'] ?? 0),
            'outage' => $outage,
            'drops' => OltMonitor::disconnections((int) $olt['id'], (string) $row['sn'])['day'],
            'seen' => (string) $row['seen_at'],
        ];
    }

    private static function dbm(float $value): string
    {
        return number_format($value, 1) . ' dBm';
    }

    /**
     * The one answer, most decisive first: the account, then the fibre, then the session.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>|null  $onu
     * @return array{tone:string,title:string,text:string}
     */
    private static function verdict(array $client, string $status, bool $restricted, string $expiry, bool $session, ?string $rejected, bool $dhcp, bool $linked, ?array $onu): array
    {
        $say = static fn (string $tone, string $title, string $text): array => compact('tone', 'title', 'text');
        if ($status === 'archived') {
            return $say('neutral', 'Archived client', 'An archived client has no service.');
        }
        if (in_array($status, ['disabled', 'suspended'], true)) {
            return $say('danger', 'No service: the account is ' . $status, 'Enable the account on the Account tab to give the service back.');
        }
        if ($status === 'expired' && !$restricted) {
            return $say('danger', 'No service: expired' . ($expiry !== '' ? ' on ' . $expiry : ''), 'The service comes back when the client is renewed.');
        }
        $note = $restricted ? ' The account expired' . ($expiry !== '' ? ' on ' . $expiry : '') . ', so it is on the restricted plan.' : '';
        if ($onu !== null) {
            if (!$onu['active']) {
                return $say('warning', 'The ONU is turned off on the OLT', 'Turn the ONU on to give the service back.');
            }
            if (!$onu['online']) {
                $at = $onu['downAt'] !== '' ? ' at ' . substr($onu['downAt'], 0, 16) : '';
                $others = $onu['ponTotal'] > 1 ? ' ' . $onu['ponOnline'] . ' of ' . $onu['ponTotal'] . ' ONUs on PON ' . $onu['port'] . ' are online.' : '';
                if ($onu['outage'] !== null) {
                    return $say('danger', 'PON outage, not this customer alone', OltMonitor::outageText($onu['outage']) . '. The fault is on the network side.');
                }
                if (str_contains($onu['cause'], 'Power off')) {
                    return $say('danger', 'Power is off at the customer', 'The ONU reported losing power' . $at . '. Ask the customer to check its power adapter and socket.');
                }
                if (str_contains($onu['cause'], 'LOS') || str_starts_with($onu['cause'], 'Fibre')) {
                    return $say('danger', 'Fibre cut or unplugged', 'The ONU lost the light' . $at . '.' . $others . ' Check the fibre cord at the ONU, then the drop cable.');
                }
                return $say('danger', 'The ONU is offline', ($onu['cause'] !== '' ? 'Last reason: ' . $onu['cause'] . $at . '.' : 'The OLT gave no reason.') . $others);
            }
            if ($session) {
                if ($onu['rx'] !== null && $onu['rx'] < $onu['veryWeak']) {
                    return $say('warning', 'Online, but the signal is very weak', 'The ONU receives ' . self::dbm($onu['rx']) . '. Expect drops and low speed until the fibre is cleaned or repaired.' . $note);
                }
                if ($onu['drops'] >= self::UNSTABLE_DROPS) {
                    return $say('warning', 'Online, but unstable', 'The ONU went offline ' . $onu['drops'] . ' times in the last 24 hours.' . $note);
                }
                if ($onu['rx'] !== null && $onu['rx'] < $onu['weak']) {
                    return $say('warning', 'Online, with a weak signal', 'The ONU receives ' . self::dbm($onu['rx']) . '. It works, but has little reserve.' . $note);
                }
                return $say($restricted ? 'warning' : 'good', $restricted ? 'Online on the restricted plan' : 'Everything works', 'The ONU is online' . ($onu['rx'] !== null ? ' with a good signal (' . self::dbm($onu['rx']) . ')' : '') . ' and the client is connected.' . $note);
            }
            if ($rejected !== null) {
                return $say('danger', 'The fibre works, but the login is rejected', 'The router tried to connect at ' . $rejected . ' and was refused. Check the username and password set in the router' . (!empty($client['mac_lock']) ? ', and the MAC lock' : '') . '.');
            }
            if (isset($onu['lan']) && $onu['lan'] !== [] && !array_filter($onu['lan'], static fn (array $p) => $p['up'])) {
                $off = array_filter($onu['lan'], static fn (array $p) => $p['on'] === false);
                return $say('warning', 'The fibre works, but nothing is plugged into the ONU', $off ? 'A LAN port of the ONU is turned off. Turn it on under ONU.' : 'No LAN port has a link. The router is off, or its cable to the ONU is out.');
            }
            $down = array_values(array_filter($onu['wans'] ?? [], static fn (array $w) => $w['status'] !== '' && strtolower($w['status']) !== 'connected'));
            if ($down) {
                return $say('warning', 'The fibre works, but the ONU is not connecting', 'The ONU\'s own internet connection is "' . $down[0]['status'] . '". Check its ' . ($dhcp ? 'settings' : 'PPPoE login') . ' under ONU.');
            }
            return $say('warning', 'The fibre works, but there is no session', $dhcp ? 'The ONU is online, but the client\'s device has not asked for an address. Ask the customer to restart it.' : 'The ONU is online, but the router is not dialling. Ask the customer to restart the router and check its cable to the ONU.');
        }
        $fibre = $linked ? ' The linked ONU is not on the OLT any more.' : ' No ONU is linked, so the fibre is not checked.';
        if ($session) {
            return $say($restricted ? 'warning' : 'good', $restricted ? 'Online on the restricted plan' : 'Connected', 'The client has a session.' . $note . $fibre);
        }
        if ($rejected !== null) {
            return $say('danger', 'The login is rejected', 'The router tried to connect at ' . $rejected . ' and was refused. Check the username and password set in the router.' . $fibre);
        }
        return $say('warning', 'Not connected', 'There is no session.' . $fibre);
    }
}
