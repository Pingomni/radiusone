<?php

declare(strict_types=1);

namespace App\Support\Olt;

use App\Support\Snmp;
use App\Support\SnmpError;
use RuntimeException;

/**
 * The changes a Huawei MA5800 takes over SNMP SET: one request each, answered in a tenth of a second where the
 * command line needs a login and several commands. The objects are Huawei's HUAWEI-XPON-MIB
 * (hwXponDeviceControlObjects, 1.3.6.1.4.1.2011.6.128.1.1.2) and IF-MIB's ifAdminStatus; OBJECTS lists them.
 * Checked on an MA5800-X7 running V100R018C00.
 *
 * Every change follows the command line's own care (OltManager): the OLT is first asked which serial number is at the
 * ONU's position, the value is read before (the OLT refuses a value it already has) and read again afterwards, so the
 * OLT is believed and not the absence of an error. Nothing typed in the browser is sent except a cleaned description.
 */
final class HuaweiSnmpWrite
{
    private const BASE = '1.3.6.1.4.1.2011.6.128.1.1.2';

    private const IF_DESCR = '1.3.6.1.2.1.2.2.1.2';

    /** What is read and written here: column under BASE (or the full OID), the MIB's name for it, and its values. */
    public const OBJECTS = [
        'serial' => ['43.1.3', 'hwGponDeviceOntSn', 'read'],
        'description' => ['43.1.9', 'hwGponDeviceOntDespt', 'text, up to 64 characters here'],
        'active' => ['46.1.1', 'hwGponDeviceOntControlActive', 'activate(1), deactivate(2)'],
        'reset' => ['46.1.2', 'hwGponDeviceOntControlReset', 'reset(1)'],
        'run' => ['46.1.15', 'hwGponDeviceOntControlRunStatus', 'read: online(1), offline(2)'],
        'lan' => ['62.1.5', 'hwGponDeviceOntEthernetOperateStatus', 'on(1), off(2)'],
        'autofind' => ['21.1.4', 'hwGponDeviceOltControlAutofindOntEnable', 'enable(1), disable(2)'],
        'admin' => ['1.3.6.1.2.1.2.2.1.7', 'ifAdminStatus', 'up(1), down(2)'],
    ];

    public function __construct(private Snmp $read, private Snmp $write) {}

    /** @param  array<string, mixed>  $olt */
    public static function for(array $olt): self
    {
        return new self(Olts::snmp($olt, 20.0, 3.0, 1), Olts::snmpWrite($olt));
    }

    private static function oid(string $object, string $index): string
    {
        $column = self::OBJECTS[$object][0];
        return (str_starts_with($column, '1.3.') ? $column : self::BASE . '.' . $column) . '.' . $index;
    }

    /** One read; an OLT that does not answer is "unreachable", so the caller may use telnet. */
    private function get(string $object, string $index): mixed
    {
        $oid = self::oid($object, $index);
        try {
            return $this->read->get([$oid])[$oid] ?? null;
        } catch (SnmpError $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new OltUnreachable($e->getMessage(), 0, $e);
        }
    }

    /** One SET, and the line kept in the changelog for it. */
    private function set(string $object, string $index, int|string $value, string $where, string $shown): string
    {
        try {
            $this->write->set([[self::oid($object, $index), $value]]);
        } catch (SnmpError $e) {
            $code = (int) $e->getCode();
            throw new RuntimeException($code === 16 || $code === 6
                ? 'The OLT did not let the SNMP write community change this. Check the write community under Edit.'
                : ($code > 18 ? 'The OLT refused the change (Huawei code ' . $code . ').' : str_replace('The device', 'The OLT', $e->getMessage())));
        } catch (RuntimeException $e) {
            throw new OltUnreachable($e->getMessage(), 0, $e);
        }
        return 'snmp set ' . self::OBJECTS[$object][1] . ' ' . $where . ' = ' . $shown;
    }

    /** The PON port's interface number, from the OLT's own list of interfaces. */
    private function ponIndex(int $frame, int $slot, int $port): int
    {
        try {
            $names = $this->read->walk(self::IF_DESCR, 4000);
        } catch (SnmpError $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new OltUnreachable($e->getMessage(), 0, $e);
        }
        foreach (HuaweiMa5800::ponPorts($names) as $ifIndex => $position) {
            if ($position === [$frame, $slot, $port]) {
                return $ifIndex;
            }
        }
        throw new RuntimeException("The OLT has no PON port $frame/$slot/$port.");
    }

    /**
     * The ONU's index on the OLT, once the OLT confirms the same serial number is at that position.
     *
     * @param  array<string, mixed>  $onu
     */
    private function onuIndex(array $onu): string
    {
        $index = $this->ponIndex((int) $onu['frame'], (int) $onu['slot'], (int) $onu['port']) . '.' . (int) $onu['ont_id'];
        $serial = $this->get('serial', $index);
        if (!is_string($serial) || $serial === '') {
            throw new RuntimeException('The OLT has no ONU at ' . Olts::position($onu) . ' any more. Use Read now, then try again.');
        }
        if (HuaweiMa5800::serial($serial) !== (string) $onu['sn']) {
            throw new RuntimeException('The OLT now has a different ONU at ' . Olts::position($onu) . '. Nothing was changed. Use Read now, then try again.');
        }
        return $index;
    }

    /**
     * @param  array<string, mixed>  $onu
     * @return list<string> what was sent
     */
    public function reboot(array $onu): array
    {
        $index = $this->onuIndex($onu);
        if ((int) $this->get('run', $index) !== 1) {
            throw new RuntimeException('This ONU is offline, so it cannot be restarted from the OLT.');
        }
        return [$this->set('reset', $index, 1, Olts::position($onu), 'reset')];
    }

    /**
     * @param  array<string, mixed>  $onu
     * @return list<string>
     */
    public function setActive(array $onu, bool $active): array
    {
        $index = $this->onuIndex($onu);
        $want = $active ? 1 : 2;
        if ((int) $this->get('active', $index) === $want) {
            return [];
        }
        $sent = [$this->set('active', $index, $want, Olts::position($onu), $active ? 'activate' : 'deactivate')];
        if ((int) $this->get('active', $index) !== $want) {
            throw new RuntimeException('The OLT accepted the change, but still shows this ONU as ' . ($active ? 'turned off' : 'active') . '.');
        }
        return $sent;
    }

    /**
     * @param  array<string, mixed>  $onu
     * @param  string  $description  already cleaned (HuaweiCli::description)
     * @return list<string>
     */
    public function describe(array $onu, string $description): array
    {
        $index = $this->onuIndex($onu);
        if ($this->get('description', $index) === $description) {
            return [];
        }
        $sent = [$this->set('description', $index, $description, Olts::position($onu), '"' . $description . '"')];
        if ($this->get('description', $index) !== $description) {
            throw new RuntimeException('The OLT accepted the change, but still shows the old description.');
        }
        return $sent;
    }

    /**
     * @param  array<string, mixed>  $onu
     * @return list<string>
     */
    public function lanPort(array $onu, int $eth, bool $on): array
    {
        $index = $this->onuIndex($onu) . '.' . $eth;
        $now = $this->get('lan', $index);
        if (!in_array($now, [1, 2], true)) {
            throw new RuntimeException('This ONU has no LAN port ' . $eth . '.');
        }
        $want = $on ? 1 : 2;
        if ($now === $want) {
            return [];
        }
        $sent = [$this->set('lan', $index, $want, Olts::position($onu) . ' eth ' . $eth, $on ? 'on' : 'off')];
        if ((int) $this->get('lan', $index) !== $want) {
            throw new RuntimeException('The OLT accepted the change, but LAN port ' . $eth . ' still shows as ' . ($on ? 'off' : 'on') . '.');
        }
        return $sent;
    }

    /**
     * Autofind on or off, or the PON port itself off or on.
     *
     * @return array{sent:list<string>,autofind:?bool,admin:?bool} what was sent, and the port as the OLT shows it afterwards
     */
    public function port(int $frame, int $slot, int $port, string $object, bool $on): array
    {
        $index = (string) $this->ponIndex($frame, $slot, $port);
        $where = "$frame/$slot/$port";
        $want = $on ? 1 : 2;
        $sent = [];
        if ((int) $this->get($object, $index) !== $want) {
            $sent[] = $this->set($object, $index, $want, $where, $object === 'admin' ? ($on ? 'up' : 'down') : ($on ? 'enable' : 'disable'));
            if ((int) $this->get($object, $index) !== $want) {
                throw new RuntimeException("The OLT accepted the change, but port $where still shows the old setting.");
            }
        }
        $state = static fn (mixed $v): ?bool => in_array($v, [1, 2], true) ? $v === 1 : null;
        return ['sent' => $sent, 'autofind' => $state($this->get('autofind', $index)), 'admin' => $state($this->get('admin', $index))];
    }

    /**
     * Whether this community (or SNMPv3 user) may write, without changing anything: the OLT is sent the autofind
     * setting its first PON port already has. An OLT answers "may not write" to a read community, and refuses an
     * unchanged value with a code of its own when writing is allowed.
     */
    public function check(): void
    {
        try {
            $rows = $this->read->walk(self::BASE . '.' . self::OBJECTS['autofind'][0], 1);
        } catch (RuntimeException $e) {
            throw new RuntimeException($e->getMessage());
        }
        $oid = (string) array_key_first($rows);
        if ($oid === '' || !in_array($rows[$oid], [1, 2], true)) {
            throw new RuntimeException('The OLT lists no PON port to check with.');
        }
        try {
            $this->write->set([[$oid, (int) $rows[$oid]]]);
        } catch (SnmpError $e) {
            if ((int) $e->getCode() <= 18) {
                throw new RuntimeException((int) $e->getCode() === 16 || (int) $e->getCode() === 6 ? 'this community may read but not write.' : lcfirst($e->getMessage()));
            }
            // Huawei's own code for "it is already set that way": the OLT took the request as a write.
        }
    }
}
