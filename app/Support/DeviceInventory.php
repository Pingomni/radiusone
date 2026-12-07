<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Olt\OltInventory;
use App\Support\Olt\Olts;
use RuntimeException;

/**
 * The network's devices and the software they run, as one list: this server, the routers and the OLTs. It is the
 * list an auditor or a regulator asks for (name, kind of device, vendor, model, firmware version, end of life).
 *
 * The server's hardware is read from the kernel; a router is asked over SNMP when the list is made; an OLT's version
 * is the one its last inventory read. Whether a
 * device is past its end of life is not something a device says about itself: that column is left for the operator.
 */
final class DeviceInventory
{
    public const HEADERS = ['Name', 'Device type', 'Vendor', 'Model', 'Firmware version', 'End of life (yes + year / no)', 'Address', 'Note'];

    private const SYS_DESCR = '1.3.6.1.2.1.1.1.0';
    /** ENTITY-MIB, the chassis: its model name and software revision. */
    private const ENT_MODEL = '1.3.6.1.2.1.47.1.1.1.1.13.1';
    private const ENT_SOFTWARE = '1.3.6.1.2.1.47.1.1.1.1.10.1';

    /** @return iterable<array<string, string>> */
    public static function rows(): iterable
    {
        yield from self::server();
        $snmp = NasMonitor::available() ? array_column(Db::select('SELECT * FROM nas_snmp'), null, 'nas_id') : [];
        foreach (Db::select('SELECT n.*, m.vendor FROM nas n LEFT JOIN nas_metadata m ON m.nas_id=n.id WHERE COALESCE(m.pending_delete,0)=0 ORDER BY n.shortname') as $nas) {
            yield self::router($nas, $snmp[(int) $nas['id']] ?? null);
        }
        if (!SchemaCompatibility::problems('olt')) {
            foreach (Db::select('SELECT * FROM olts ORDER BY name') as $olt) {
                yield self::olt($olt);
            }
        }
    }

    /**
     * @param  array<string, string>  $row
     * @return list<string> one row of the file, in the order of HEADERS.
     */
    public static function cells(array $row): array
    {
        return [$row['name'], $row['type'], $row['vendor'], $row['model'], $row['firmware'], '', $row['address'], $row['note']];
    }

    /** Makers of server management controllers, by the IANA number the controller answers with: the maker, and what it calls its controller. */
    private const BMC_MAKERS = [11 => ['HP', 'iLO'], 47488 => ['HPE', 'iLO'], 674 => ['Dell', 'iDRAC'], 10876 => ['Supermicro', 'BMC'], 19046 => ['Lenovo', 'XClarity Controller'], 2 => ['IBM', 'IMM']];

    /**
     * This server's hardware, as the kernel shows it under /sys: the machine with its BIOS, and its management
     * controller (iLO, iDRAC and the like) when it has one the kernel talks to. The operating system is in the note:
     * it is software, not the hardware's firmware.
     *
     * @return list<array<string, string>>
     */
    public static function server(string $sys = '/sys'): array
    {
        $read = static fn (string $path): string => self::text(@file_get_contents($sys . '/' . $path) ?: '');
        $os = '';
        if (preg_match('/^PRETTY_NAME="?([^"\n]+)"?$/m', (string) @file_get_contents('/etc/os-release'), $m)) {
            $os = trim($m[1]);
        }
        $version = self::text(@file_get_contents(App::root('VERSION')) ?: '');
        $host = (string) (gethostname() ?: 'RADIUS server');
        $bios = $read('class/dmi/id/bios_version');
        $date = $read('class/dmi/id/bios_date');
        $rows = [[
            'name' => $host, 'type' => 'Server', 'vendor' => $read('class/dmi/id/sys_vendor'), 'model' => $read('class/dmi/id/product_name'),
            'firmware' => $bios !== '' ? 'BIOS ' . $bios . ($date !== '' ? ' (' . $date . ')' : '') : '', 'address' => '',
            'note' => implode(', ', array_filter(['RadiusOne' . ($version !== '' ? ' ' . $version : '') . ' server', $os, php_uname('s') . ' ' . php_uname('r')])),
        ]];
        foreach (glob($sys . '/class/ipmi/ipmi*/device/bmc', GLOB_ONLYDIR) ?: [] as $i => $bmc) {
            $at = substr($bmc, strlen($sys) + 1);
            $firmware = $read($at . '/firmware_revision');
            if ($firmware === '' || $i > 0) {
                continue;
            }
            // "0x00b980": the maker's number, in hexadecimal.
            [$maker, $product] = self::BMC_MAKERS[(int) hexdec($read($at . '/manufacturer_id'))] ?? [$rows[0]['vendor'], 'BMC'];
            $ipmi = $read($at . '/ipmi_version');
            $rows[] = ['name' => $host . ' ' . $product, 'type' => 'Server management controller', 'vendor' => $maker, 'model' => $product, 'firmware' => $firmware, 'address' => '',
                'note' => 'Built into ' . $host . ($ipmi !== '' ? ', IPMI ' . $ipmi : '')];
        }
        return $rows;
    }

    /**
     * @param  array<string, mixed>  $nas
     * @param  array<string, mixed>|null  $settings  its SNMP settings
     * @return array<string, string>
     */
    private static function router(array $nas, ?array $settings): array
    {
        $vendor = strtolower((string) (($nas['vendor'] ?? '') ?: ($nas['type'] ?? '')));
        $row = [
            'name' => (string) ($nas['shortname'] ?: $nas['nasname']), 'type' => 'Router',
            'vendor' => ['mikrotik' => 'MikroTik', 'cisco' => 'Cisco'][$vendor] ?? ($vendor === 'generic' || $vendor === 'other' ? '' : ucfirst($vendor)),
            'model' => '', 'firmware' => '', 'address' => (string) $nas['nasname'], 'note' => '',
        ];
        if (!NasMonitor::configured($settings)) {
            $row['note'] = 'SNMP is not set up: model and version are not known.';
            return $row;
        }
        try {
            return self::identify($row, $vendor, NasMonitor::client($nas, (array) $settings, 4.0)->get(...));
        } catch (RuntimeException $e) {
            $row['note'] = 'No answer over SNMP: ' . mb_substr($e->getMessage(), 0, 120);
            return $row;
        }
    }

    /**
     * What the device says it is.
     *
     * @param  array<string, string>  $row
     * @param  callable(list<string>): array<string, mixed>  $get  Snmp::get(); tests pass recorded answers
     * @return array<string, string>
     */
    public static function identify(array $row, string $vendor, callable $get): array
    {
        $oids = [self::SYS_DESCR, self::ENT_MODEL, self::ENT_SOFTWARE];
        if ($vendor === 'mikrotik') {
            array_push($oids, NasMonitor::MT_VERSION, NasMonitor::MT_BOARD, NasMonitor::MT_FIRMWARE);
        }
        $values = array_map(self::text(...), $get($oids));
        $description = strtok($values[self::SYS_DESCR] ?? '', "\r\n") ?: '';
        if ($description === '' && ($values[self::ENT_MODEL] ?? '') === '') {
            throw new RuntimeException('the device answered without a system description.');
        }
        if ($vendor === 'mikrotik') {
            // sysDescr is "RouterOS CCR1036-8G-2S+": the board, when the MikroTik MIB is not answered.
            $row['model'] = ($values[NasMonitor::MT_BOARD] ?? '') ?: trim((string) preg_replace('/^RouterOS\s*/i', '', $description));
            $os = $values[NasMonitor::MT_VERSION] ?? '';
            $boot = $values[NasMonitor::MT_FIRMWARE] ?? '';
            $row['firmware'] = implode(', ', array_filter([$os !== '' ? 'RouterOS ' . $os : '', $boot !== '' ? 'RouterBOOT ' . $boot : '']));
        } else {
            $row['model'] = $values[self::ENT_MODEL] ?? '';
            // "Cisco IOS Software [Cupertino], ... Version 17.9.4a, RELEASE SOFTWARE (fc3)"
            $row['firmware'] = preg_match('/\bVersion\s+([^\s,]+)/i', $description, $m) ? $m[1] : (($values[self::ENT_SOFTWARE] ?? '') ?: '');
        }
        if ($row['firmware'] === '') {
            $row['firmware'] = mb_substr($description, 0, 160);
        }
        return $row;
    }

    /**
     * @param  array<string, mixed>  $olt
     * @return array<string, string>
     */
    private static function olt(array $olt): array
    {
        $label = Olts::MODELS[$olt['model']] ?? (string) $olt['model'];
        [$vendor, $model] = array_pad(explode(' ', $label, 2), 2, '');
        $version = (array) (OltInventory::saved($olt)['version'] ?? []);
        $software = self::text($version['software'] ?? '');
        $patch = self::text($version['patch'] ?? '');
        return [
            'name' => (string) $olt['name'], 'type' => 'OLT', 'vendor' => $vendor, 'model' => self::text($version['product'] ?? '') ?: $model,
            'firmware' => $software . ($software !== '' && $patch !== '' ? ' ' . $patch : ''), 'address' => (string) $olt['host'],
            'note' => $software !== '' ? '' : 'The version is read with the OLT\'s inventory (OLT → Overview): not read yet.',
        ];
    }

    private static function text(mixed $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub((string) $value, 'UTF-8')));
    }
}
