<?php

declare(strict_types=1);

namespace App\Support\Olt;

use App\Support\Snmp;
use RuntimeException;

/**
 * What a Huawei MA5800 says about its GPON ONUs, read over SNMP and from "display mac-address". Only reads.
 * Rows are indexed <ifIndex of the PON port>.<ONT ID>. Values the OLT does not have stay null, and the page shows "-".
 */
final class HuaweiMa5800
{
    private const BASE = '1.3.6.1.4.1.2011.6.128.1.1.2';
    private const IF_DESCR = '1.3.6.1.2.1.2.2.1.2';
    private const SLOT = '1.3.6.1.4.1.2011.6.3.3.2.1';
    private const FRAME = '1.3.6.1.4.1.2011.6.3.3.1.1';
    private const FAN = '1.3.6.1.4.1.2011.5.25.31.1.1.10.1';
    private const BOARD = '1.3.6.1.4.1.2011.2.6.7.1.1.2.1';
    private const FRAME_POWER = '1.3.6.1.4.1.2011.2.6.7.1.1.1.1';
    /** The fan tray: each fan's speed in RPM (9.1.2), and the tray's alarms by name (3.1.2) and state (3.1.4, 1 is normal). */
    private const FAN_TRAY = '1.3.6.1.4.1.2011.6.1.1';
    private const UPTIME = '1.3.6.1.2.1.1.3.0';
    private const SERVICE_PORT = '1.3.6.1.4.1.2011.5.14.5';
    /** The OLT's value for "no reading", for example the optical power of an offline ONU. */
    private const NO_READING = 2147483647;
    /** Enough for a full X7: 7 boards × 16 ports × 128 ONUs, and then some. */
    private const WALK_LIMIT = 200000;

    private const COLUMNS = [
        'sn' => '43.1.3',
        'line_profile' => '43.1.7',
        'service_profile' => '43.1.8',
        'description' => '43.1.9',
        'onu_model' => '45.1.4',
        'active' => '46.1.1',
        'status' => '46.1.15',
        'distance_m' => '46.1.20',
        'mac_count' => '46.1.21',
        'last_up_at' => '46.1.22',
        'last_down_at' => '46.1.23',
        'down_cause' => '46.1.24',
        'temperature_c' => '51.1.1',
        'rx_dbm' => '51.1.4',
        'olt_rx_dbm' => '51.1.6',
    ];

    private const DOWN_CAUSES = [
        1 => 'Fibre: loss of signal (LOS)', 2 => 'Fibre: LOSi/LOBi', 3 => 'Fibre: LOFI', 4 => 'SFI', 5 => 'LOAI', 6 => 'LOAMI',
        7 => 'Deactivate failed', 8 => 'Deactivated', 9 => 'ONU reset', 10 => 'ONU re-registered', 11 => 'Pop-up failed',
        13 => 'Power off (dying gasp)', 15 => 'LOKI', 18 => 'Deactivated by ring protection', 30 => 'Optical module shut down',
        31 => 'Reset by command', 32 => 'Reset by its button', 33 => 'Reset by its software', 34 => 'Deactivated: broadcast attack',
        35 => 'Operator check failed', 37 => 'Rogue ONU detected',
    ];

    /** @return list<array<string, mixed>> every ONU the OLT has configured */
    public static function readOnus(Snmp $snmp): array
    {
        $ports = self::ports($snmp->walk(self::IF_DESCR, 5000));
        $values = [];
        foreach (self::COLUMNS as $name => $column) {
            $root = self::BASE . '.' . $column;
            foreach ($snmp->walk($root, self::WALK_LIMIT) as $oid => $value) {
                $values[substr((string) $oid, strlen($root) + 1)][$name] = $value;
            }
        }
        $onus = [];
        foreach ($values as $index => $row) {
            $onu = self::onu((string) $index, $row, $ports);
            if ($onu !== null) {
                $onus[] = $onu;
            }
        }
        return $onus;
    }

    /**
     * How many bytes each ONU has sent and received, added up over its service ports. The OLT counts per service port:
     * the table at 2.1 says which ONU a service port belongs to (columns 2 to 5: frame, slot, port, ONU number), and
     * the one at 3.1 has its counters (7 from the ONU, 8 to the ONU).
     *
     * @return array<string, array{up:float,down:float}> "frame/slot/port/onu" => bytes
     */
    public static function readTraffic(Snmp $snmp): array
    {
        $column = static function (string $column) use ($snmp): array {
            $rows = [];
            $prefix = self::SERVICE_PORT . '.' . $column;
            foreach ($snmp->walk($prefix, self::WALK_LIMIT) as $oid => $value) {
                $rows[substr((string) $oid, strlen($prefix) + 1)] = $value;
            }
            return $rows;
        };
        $up = $column('3.1.7');
        if (!$up) {
            return [];
        }
        $down = $column('3.1.8');
        [$frames, $slots, $ports, $onus] = [$column('2.1.2'), $column('2.1.3'), $column('2.1.4'), $column('2.1.5')];
        $traffic = [];
        foreach ($onus as $index => $onu) {
            if (!is_numeric($onu) || $onu < 0 || !is_numeric($up[$index] ?? null) || !is_numeric($down[$index] ?? null) || !isset($frames[$index], $slots[$index], $ports[$index])) {
                continue;
            }
            $key = (int) $frames[$index] . '/' . (int) $slots[$index] . '/' . (int) $ports[$index] . '/' . (int) $onu;
            $traffic[$key] = ['up' => ($traffic[$key]['up'] ?? 0.0) + (float) $up[$index], 'down' => ($traffic[$key]['down'] ?? 0.0) + (float) $down[$index]];
        }
        return $traffic;
    }

    /**
     * ONUs that are plugged in but not added (hwGponDeviceAutoFindOntInfoSn), by serial number: one small read, to know
     * whether there is anything to add before logging in.
     *
     * @return list<string>
     */
    public static function readAutofind(Snmp $snmp): array
    {
        $serials = [];
        foreach ($snmp->walk(self::BASE . '.48.1.2', 500) as $raw) {
            $sn = is_string($raw) ? self::serial($raw) : '';
            if (preg_match('/^[A-Z0-9]{12,16}$/D', $sn)) {
                $serials[$sn] = true;
            }
        }
        return array_map('strval', array_keys($serials));
    }

    /** The light one ONU receives right now, in dBm; null while it is offline or the OLT has no reading for it yet. */
    public static function onuRx(Snmp $snmp, int $frame, int $slot, int $port, int $ont): ?float
    {
        $ifIndex = array_search([$frame, $slot, $port], self::ports($snmp->walk(self::IF_DESCR, 4000)), true);
        if ($ifIndex === false) {
            return null;
        }
        $run = self::BASE . '.' . self::COLUMNS['status'] . ".$ifIndex.$ont";
        $rx = self::BASE . '.' . self::COLUMNS['rx_dbm'] . ".$ifIndex.$ont";
        $got = $snmp->get([$run, $rx]);
        return (int) ($got[$run] ?? 0) === 1 ? self::power($got[$rx] ?? null, 0) : null;
    }

    /**
     * The PON ports among the OLT's interfaces (a walk of ifDescr).
     *
     * @param  array<string, mixed>  $descriptions
     * @return array<int, array{int,int,int}> ifIndex => frame, slot, port
     */
    public static function ponPorts(array $descriptions): array
    {
        return self::ports($descriptions);
    }

    /**
     * @param  array<string, mixed>  $descriptions
     * @return array<int, array{int,int,int}> ifIndex => frame, slot, port
     */
    private static function ports(array $descriptions): array
    {
        $ports = [];
        foreach ($descriptions as $oid => $text) {
            if (is_string($text) && preg_match('~pon[^0-9]*(\d+)\s*/\s*(\d+)\s*/\s*(\d+)~i', $text, $match)) {
                $ports[(int) substr((string) $oid, strrpos((string) $oid, '.') + 1)] = [(int) $match[1], (int) $match[2], (int) $match[3]];
            }
        }
        return $ports;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, array{int,int,int}>  $ports
     * @return array<string, mixed>|null
     */
    private static function onu(string $index, array $row, array $ports): ?array
    {
        if (!preg_match('/^(\d+)\.(\d+)$/D', $index, $match) || !isset($row['sn'])) {
            return null;
        }
        $sn = self::serial((string) $row['sn']);
        $position = $ports[(int) $match[1]] ?? self::positionFromIndex((int) $match[1]);
        if ($sn === '' || $position === null) {
            return null;
        }
        return [
            'frame' => $position[0], 'slot' => $position[1], 'port' => $position[2], 'ont_id' => (int) $match[2],
            'sn' => $sn,
            'description' => self::text($row['description'] ?? '', 190),
            'onu_model' => self::text($row['onu_model'] ?? '', 64),
            'line_profile' => self::text($row['line_profile'] ?? '', 64),
            'service_profile' => self::text($row['service_profile'] ?? '', 64),
            'status' => match ((int) ($row['status'] ?? 0)) {
                1 => 'online', 2 => 'offline', default => 'unknown'
            },
            // The OLT's own switch for the ONU: 1 on, 2 turned off by an operator.
            'active' => match ((int) ($row['active'] ?? 0)) {
                1 => 1, 2 => 0, default => null
            },
            'down_cause' => self::DOWN_CAUSES[(int) ($row['down_cause'] ?? 0)] ?? '',
            'last_up_at' => self::dateTime($row['last_up_at'] ?? null),
            'last_down_at' => self::dateTime($row['last_down_at'] ?? null),
            'distance_m' => self::number($row['distance_m'] ?? null, 0, 100000),
            'mac_count' => self::number($row['mac_count'] ?? null, 0, 100000),
            'temperature_c' => self::number($row['temperature_c'] ?? null, -60, 150),
            'rx_dbm' => self::power($row['rx_dbm'] ?? null, 0),
            'olt_rx_dbm' => self::power($row['olt_rx_dbm'] ?? null, 10000),
        ];
    }

    /**
     * The usual MA5800 numbering, for a PON port whose name did not say where it is.
     *
     * @return array{int,int,int}|null
     */
    private static function positionFromIndex(int $ifIndex): ?array
    {
        $offset = $ifIndex - 4194304000;
        return $offset >= 0 && $offset % 256 === 0 ? [0, (int) ($offset / 8192), (int) (($offset % 8192) / 256)] : null;
    }

    /** Eight bytes on the wire: four letters of vendor, then four bytes shown as hex. HWTC1234ABCD. */
    public static function serial(string $raw): string
    {
        if (strlen($raw) === 8 && preg_match('/^[A-Za-z0-9]{4}/', $raw)) {
            return strtoupper(substr($raw, 0, 4) . bin2hex(substr($raw, 4)));
        }
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw) ?? '');
    }

    public static function normalizeSerial(string $typed): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $typed) ?? '');
    }

    private static function text(mixed $raw, int $length): string
    {
        $text = is_scalar($raw) ? trim((string) $raw, " \t\r\n\0") : '';
        $text = (string) preg_replace('/[\x00-\x1f\x7f]/', '', mb_scrub($text, 'UTF-8'));
        return mb_substr($text, 0, $length);
    }

    private static function number(mixed $raw, int $min, int $max): ?int
    {
        if (!is_numeric($raw) || (int) $raw === self::NO_READING || (int) $raw < $min || (int) $raw > $max) {
            return null;
        }
        return (int) $raw;
    }

    /** Hundredths of a dBm. The OLT adds 10000 to the power it receives from the ONU. */
    private static function power(mixed $raw, int $offset): ?float
    {
        if (!is_numeric($raw) || (int) $raw === self::NO_READING) {
            return null;
        }
        $dbm = ((int) $raw - $offset) / 100;
        return $dbm >= -60 && $dbm <= 20 ? round($dbm, 2) : null;
    }

    /** An SNMP DateAndTime (RFC 2579): the OLT's own clock, so it is kept as it was read. */
    private static function dateTime(mixed $raw): ?string
    {
        if (!is_string($raw) || !in_array(strlen($raw), [8, 11], true)) {
            return null;
        }
        $b = array_values(unpack('C*', $raw) ?: []);
        $year = $b[0] * 256 + $b[1];
        if ($year < 2000 || $year > 2100 || !checkdate($b[2], $b[3], $year) || $b[4] > 23 || $b[5] > 59 || $b[6] > 60) {
            return null;
        }
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $b[2], $b[3], $b[4], $b[5], $b[6]);
    }

    /**
     * The OLT's cards and ports. Slot rows and board rows share the index <frame>.<slot>. A value the OLT reports as
     * unavailable, such as the CPU of a card without one, stays null.
     *
     * @return array{boards:list<array<string, mixed>>,ports:list<array<string, mixed>>,fans:list<array<string, mixed>>,power_w:?int,uptime_s:?int}
     */
    public static function readHardware(Snmp $snmp): array
    {
        $table = static function (string $root, string $column) use ($snmp): array {
            $rows = [];
            $prefix = $root . '.' . $column;
            foreach ($snmp->walk($prefix, 5000) as $oid => $value) {
                $rows[substr((string) $oid, strlen($prefix) + 1)] = $value;
            }

            return $rows;
        };
        $names = $table(self::SLOT, '21');
        $status = $table(self::SLOT, '8');
        $serials = $table(self::SLOT, '11');
        $cpu = $table(self::BOARD, '5');
        $memory = $table(self::BOARD, '6');
        $temperature = $table(self::BOARD, '10');
        $slotTemperature = $table(self::SLOT, '13');
        $workMode = $table(self::SLOT, '6');
        $online = $table(self::BOARD, '8');
        $power = $table(self::BOARD, '17');
        $watts = $table(self::BOARD, '11');
        $boards = [];
        foreach ($names as $index => $name) {
            $name = self::text($name, 64);
            if ($name === '' || !preg_match('/^(?:.*\.)?(\d+)\.(\d+)$/D', (string) $index, $m)) {
                continue;
            }
            $boards[] = [
                'frame' => (int) $m[1], 'slot' => (int) $m[2], 'name' => $name,
                'status_code' => is_numeric($status[$index] ?? null) ? (int) $status[$index] : null,
                'serial' => self::text($serials[$index] ?? '', 64),
                'cpu_pct' => self::number($cpu[$index] ?? null, 0, 100),
                'mem_pct' => self::number($memory[$index] ?? null, 0, 100),
                'temperature_c' => self::number($temperature[$index] ?? null, -40, 150) ?? self::number($slotTemperature[$index] ?? null, -40, 150),
                'online_code' => is_numeric($online[$index] ?? null) ? (int) $online[$index] : null,
                'work_mode' => is_numeric($workMode[$index] ?? null) ? (int) $workMode[$index] : null,
                'power_input' => is_numeric($power[$index] ?? null) ? (int) $power[$index] : null,
                'power_w' => self::number($watts[$index] ?? null, 0, 5000),
            ];
        }

        $if = '1.3.6.1.2.1.2.2.1';
        $ifx = '1.3.6.1.2.1.31.1.1.1';
        $types = $table($if, '3');
        $ifNames = $table($ifx, '1') ?: $table($if, '2');
        $ports = [];
        $columns = null;
        foreach ($ifNames as $index => $name) {
            $name = self::text($name, 64);
            $kind = self::portKind($name, (int) ($types[$index] ?? 0));
            if ($kind === null || !ctype_digit((string) $index)) {
                continue;
            }
            $columns ??= [
                'alias' => $table($ifx, '18'), 'admin' => $table($if, '7'), 'oper' => $table($if, '8'), 'speed' => $table($ifx, '15'),
                'in' => $table($ifx, '6'), 'out' => $table($ifx, '10'), 'in_err' => $table($if, '14'), 'out_err' => $table($if, '20'),
            ];
            $up = static fn (mixed $v) => match ((int) $v) {
                1 => 1, 2 => 0, default => null
            };
            $ports[] = [
                'if_index' => (int) $index, 'name' => $name, 'kind' => $kind,
                'alias' => self::text($columns['alias'][$index] ?? '', 128),
                'admin_up' => $up($columns['admin'][$index] ?? 0),
                'oper_up' => $up($columns['oper'][$index] ?? 0),
                'speed_mbps' => is_numeric($columns['speed'][$index] ?? null) ? (int) $columns['speed'][$index] : null,
                'in_octets' => is_numeric($columns['in'][$index] ?? null) ? $columns['in'][$index] : null,
                'out_octets' => is_numeric($columns['out'][$index] ?? null) ? $columns['out'][$index] : null,
                'in_errors' => is_numeric($columns['in_err'][$index] ?? null) ? $columns['in_err'][$index] : null,
                'out_errors' => is_numeric($columns['out_err'][$index] ?? null) ? $columns['out_err'][$index] : null,
            ];
        }

        // The whole frame's power use in watts, and how long the OLT has been up (hundredths of a second).
        $frameWatts = array_filter(array_map(static fn ($v) => self::number($v, 1, 20000), $table(self::FRAME_POWER, '11')), static fn ($v) => $v !== null);
        $ticks = $snmp->get([self::UPTIME])[self::UPTIME] ?? null;

        return [
            'boards' => $boards, 'ports' => $ports, 'fans' => self::fans($table),
            'power_w' => $frameWatts ? array_sum($frameWatts) : null,
            'uptime_s' => is_numeric($ticks) && $ticks >= 0 ? (int) ($ticks / 100) : null,
        ];
    }

    /**
     * Fans, from the two places Huawei's MIBs have them. Many models fill in neither, and the list is then empty.
     *
     * An MA5800's fan tray reports each fan's speed instead, and that is used when it is there.
     *
     * @return list<array{label:string,state:string,ok:int,speed_pct:?int,speed_rpm?:?int}>
     */
    private static function fans(callable $table): array
    {
        $fans = [];
        $rpm = $table(self::FAN_TRAY, '9.1.2');
        if ($rpm) {
            $alarms = [];
            $states = $table(self::FAN_TRAY, '3.1.4');
            foreach ($table(self::FAN_TRAY, '3.1.2') as $index => $name) {
                // -1 is "not applicable", for example a power alarm on a tray without that sensor.
                if (is_numeric($states[$index] ?? null) && !in_array((int) $states[$index], [1, -1], true)) {
                    $alarms[(string) strtok((string) $index, '.')][] = self::text($name, 40);
                }
            }
            foreach ($rpm as $index => $speed) {
                [$frame, $fan] = array_pad(explode('.', (string) $index), 2, '0');
                $speed = self::number($speed, 0, 100000);
                $state = match (true) {
                    !empty($alarms[$frame]) => implode(', ', $alarms[$frame]),
                    $speed === 0 => 'Stopped',
                    default => 'Normal',
                };
                $fans[] = ['label' => ($frame === '0' ? 'Fan ' : 'Frame ' . $frame . ' fan ') . $fan, 'state' => $state, 'ok' => $state === 'Normal' ? 1 : 0, 'speed_pct' => null, 'speed_rpm' => $speed];
            }

            return $fans;
        }
        $state = $table(self::FAN, '7');
        $present = $table(self::FAN, '6');
        $speed = $table(self::FAN, '5');
        foreach ($state as $index => $value) {
            if ((int) ($present[$index] ?? 1) === 2) {
                continue;
            }
            $fans[] = ['label' => 'Fan ' . str_replace('.', '/', (string) $index), 'state' => (int) $value === 1 ? 'Normal' : 'Abnormal', 'ok' => (int) $value === 1 ? 1 : 0, 'speed_pct' => self::number($speed[$index] ?? null, 0, 100)];
        }
        foreach ($table(self::FRAME, '21') as $frame => $bits) {
            $fan = self::frameFan((string) $frame, (string) $bits);
            if ($fan !== null) {
                $fans[] = $fan;
            }
        }

        return $fans;
    }

    /**
     * hwFrameFanAlarm, BITS with bit 0 first: 0 query not supported, 1 lost contact, 2 a fan blocked, 3 several blocked.
     *
     * @return array{label:string,state:string,ok:int,speed_pct:null}|null
     */
    public static function frameFan(string $frame, string $bits): ?array
    {
        if ($bits === '' || (ord($bits[0]) & 0x80)) {
            return null;
        }
        $byte = ord($bits[0]);
        $state = match (true) {
            (bool) ($byte & 0x40) => 'No contact with the fans',
            (bool) ($byte & 0x10) => 'Several fans blocked',
            (bool) ($byte & 0x20) => 'A fan is blocked',
            default => 'Normal',
        };

        return ['label' => 'Fans in frame ' . $frame, 'state' => $state, 'ok' => $state === 'Normal' ? 1 : 0, 'speed_pct' => null];
    }

    /** GPON ports have ifType 250. Physical uplinks have an Ethernet type and a frame/slot/port name. */
    private static function portKind(string $name, int $type): ?string
    {
        if ($type === 250 || preg_match('~pon[^0-9]*\d+\s*/\s*\d+\s*/\s*\d+~i', $name)) {
            return 'pon';
        }

        return in_array($type, [6, 62, 117], true) && preg_match('~\d+\s*/\s*\d+\s*/\s*\d+~', $name) ? 'uplink' : null;
    }

    /**
     * The MACs behind ONUs from "display mac-address all". On a GPON row the VPI column is the ONT ID and VCI the GEM
     * port. Other rows, such as MACs learned on the uplink, are not behind an ONU and are left out.
     *
     * @return list<array{mac:string,vlan:int,frame:int,slot:int,port:int,ont_id:int}>
     *
     * @throws RuntimeException when the output is not a MAC table, so an old list is never wiped by an error message
     */
    public static function parseMacTable(string $output): array
    {
        // The OLT prints the next page straight after its "More" line, having moved the cursor back over it with
        // terminal codes, so the first row of each page shares that line.
        $output = (string) preg_replace('/\x1b\[[0-9;?]*[A-Za-z]/', '', str_replace("\r", '', $output));
        $output = (string) preg_replace('/-+\s*more\s*\([^)]*\)\s*-*/i', "\n", $output);
        if (!preg_match('~F\s*/\s*S\s*/\s*P~i', $output) && !preg_match('/(there is not any|no) .*mac/i', $output)) {
            throw new RuntimeException('The OLT did not answer with a MAC table: ' . mb_substr(trim($output), -200));
        }
        $rows = [];
        foreach (explode("\n", $output) as $line) {
            if (preg_match('~^\s*\S+\s+\S+\s+(\S*pon)\s+([0-9a-f]{4})-([0-9a-f]{4})-([0-9a-f]{4})\s+\S+\s+(\d+)\s*/\s*(\d+)\s*/\s*(\d+)\s+(\d+)\s+\S+\s+(\d+)\s*$~i', $line, $m)) {
                $rows[] = ['mac' => strtolower($m[2] . $m[3] . $m[4]), 'vlan' => (int) $m[9], 'frame' => (int) $m[5], 'slot' => (int) $m[6], 'port' => (int) $m[7], 'ont_id' => (int) $m[8]];
            }
        }
        // Rows there, but none understood: a different firmware's layout. An empty list would look like "no MACs".
        if (!$rows && preg_match('/^.*\\S*pon\\s+[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}.*$/mi', $output, $line)) {
            throw new RuntimeException('This OLT prints its MAC table in a layout the portal does not understand: ' . mb_substr(trim($line[0]), 0, 120));
        }

        return $rows;
    }
}
