<?php

declare(strict_types=1);

namespace App\Support\Olt;

use App\Support\Db;
use App\Support\Secrets;
use App\Support\Snmp;
use RuntimeException;

/** The list of OLTs and their saved settings. Passwords stay sealed and are never sent to the browser. */
final class Olts
{
    /**
     * The one rule for "weak signal", used by the menu, the Overview, the OLT page and its graph: an ONU that is online
     * and receives less than the level, at the ONU or at the OLT. An offline ONU's last reading is old, so it does not count.
     * $onu is the olt_onus alias; $level a column or "?" (then bind the level twice).
     */
    public static function weakSql(string $onu, string $level): string
    {
        return "({$onu}.status = 'online' AND ({$onu}.rx_dbm < {$level} OR {$onu}.olt_rx_dbm < {$level}))";
    }

    /** Only models whose commands and values have been built for. */
    public const MODELS = ['huawei_ma5800_x7' => 'Huawei MA5800-X7'];

    /**
     * @return array<string, mixed>|null
     */
    public static function find(int $id): ?array
    {
        return Db::row('SELECT * FROM olts WHERE id=?', [$id]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $stored
     * @return array<string, mixed> the settings, ready to save. Throws a readable error for anything wrong.
     */
    public static function validated(array $input, ?array $stored): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            throw new RuntimeException('Name is required (up to 80 characters).');
        }
        $model = (string) ($input['model'] ?? '');
        if (!isset(self::MODELS[$model])) {
            throw new RuntimeException('Choose a supported OLT model.');
        }
        $host = trim((string) ($input['host'] ?? ''));
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            throw new RuntimeException('Enter the OLT\'s management IP address.');
        }
        $version = (string) ($input['snmp_version'] ?? '2c');
        if (!in_array($version, ['1', '2c', '3'], true)) {
            throw new RuntimeException('Choose SNMP v3, v2c or v1.');
        }
        $secret = static function (string $field, string $column, string $label) use ($input, $stored): ?string {
            $typed = (string) ($input[$field] ?? '');
            if ($typed === '') {
                return $stored[$column] ?? null;
            }
            if (strlen($typed) > Secrets::MAX_LENGTH || preg_match('/[\x00-\x1f\x7f]/', $typed)) {
                throw new RuntimeException($label . ' is too long or has characters that cannot be used.');
            }
            return Secrets::encrypt($typed);
        };
        $values = [
            'name' => $name, 'model' => $model, 'host' => $host,
            'enabled' => empty($input['enabled']) ? 0 : 1,
            'snmp_version' => $version,
            'snmp_port' => self::port($input['snmp_port'] ?? 161, 'SNMP'),
            'snmp_community' => $secret('snmp_community', 'snmp_community', 'SNMP community'),
            // SNMP (read and write) and telnet are both required: every OLT saved here has all three.
            'snmp_write_enabled' => 1,
            'snmp_write_community' => $secret('snmp_write_community', 'snmp_write_community', 'SNMP write community'),
            'v3_user' => trim((string) ($input['v3_user'] ?? '')),
            'v3_auth_protocol' => strtolower((string) (($input['v3_auth_protocol'] ?? '') ?: 'none')),
            'v3_auth_password' => $secret('v3_auth_password', 'v3_auth_password', 'Authentication password'),
            'v3_priv_protocol' => strtolower((string) (($input['v3_priv_protocol'] ?? '') ?: 'none')),
            'v3_priv_password' => $secret('v3_priv_password', 'v3_priv_password', 'Privacy password'),
            'v3_context' => trim((string) ($input['v3_context'] ?? '')),
            'telnet_enabled' => 1,
            'telnet_port' => self::port($input['telnet_port'] ?? 23, 'Telnet'),
            'telnet_user' => $secret('telnet_user', 'telnet_user', 'Telnet user'),
            'telnet_password' => $secret('telnet_password', 'telnet_password', 'Telnet password'),
            'rx_warning' => self::level($input['rx_warning'] ?? ($stored['rx_warning'] ?? -27), 'weak'),
            'rx_critical' => self::level($input['rx_critical'] ?? ($stored['rx_critical'] ?? -30), 'very weak'),
            'min_rx_authorize' => trim((string) ($input['min_rx_authorize'] ?? '')) === '' ? null : self::level($input['min_rx_authorize'], 'lowest for a new ONU'),
            // Only one of this OLT's own presets; a new OLT has none yet.
            'auto_preset_id' => $stored && OltPresets::available() && ($preset = Db::value('SELECT id FROM olt_presets WHERE id=? AND olt_id=?', [(int) ($input['auto_preset_id'] ?? 0), $stored['id']])) ? (int) $preset : null,
            'max_onus_per_pon' => self::maxOnus($input['max_onus_per_pon'] ?? ($stored['max_onus_per_pon'] ?? self::MAX_ONUS)),
            'manage_enabled' => empty($input['manage_enabled']) ? 0 : 1,
            // An ONU that follows its client (OltFollow): off unless turned on here.
            'follow_block' => empty($input['follow_block']) ? 0 : 1,
            'follow_name' => empty($input['follow_name']) ? 0 : 1,
        ];
        if ($values['rx_critical'] > $values['rx_warning']) {
            throw new RuntimeException('The "very weak" signal level must be lower than the "weak" one, for example -30 and -27.');
        }
        if ($version === '3') {
            Snmp::validateUsm(self::usm($values));
        } elseif (Secrets::reveal($values['snmp_community']) === '') {
            throw new RuntimeException('Enter the read-only SNMP community.');
        }
        // With SNMP v3 the OLT's own user writes; v1 and v2c need a community that may.
        if ($version !== '3' && Secrets::reveal($values['snmp_write_community']) === '') {
            throw new RuntimeException('Enter the SNMP read-write community.');
        }
        if (Secrets::reveal($values['telnet_user']) === '' || Secrets::reveal($values['telnet_password']) === '') {
            throw new RuntimeException('Telnet needs a username and a password.');
        }
        return $values;
    }

    /** A Huawei GPON port takes ONU numbers 0 to 127. */
    public const MAX_ONUS = 128;

    private static function maxOnus(mixed $value): int
    {
        if (!is_numeric($value) || (int) $value != $value || (int) $value < 1 || (int) $value > self::MAX_ONUS) {
            throw new RuntimeException('Max ONUs per PON port must be a whole number from 1 to ' . self::MAX_ONUS . '.');
        }
        return (int) $value;
    }

    private static function level(mixed $value, string $label): float
    {
        if (!is_numeric($value) || (float) $value > -8 || (float) $value < -40) {
            throw new RuntimeException('The "' . $label . '" signal level must be between -40 and -8 dBm.');
        }
        return round((float) $value, 1);
    }

    private static function port(mixed $value, string $label): int
    {
        $port = (int) $value;
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException($label . ' port must be between 1 and 65535.');
        }
        return $port;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function save(?int $id, array $values): int
    {
        $columns = array_keys($values);
        if ($id !== null) {
            Db::exec('UPDATE olts SET ' . implode(',', array_map(static fn ($c) => $c . '=?', $columns)) . ',updated_at=NOW() WHERE id=?', [...array_values($values), $id]);
            return $id;
        }
        Db::exec('INSERT INTO olts (' . implode(',', $columns) . ',created_at,updated_at) VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ',NOW(),NOW())', array_values($values));
        return (int) Db::pdo()->lastInsertId();
    }

    /**
     * @param  array<string, mixed>  $olt
     * @return array<string, mixed>
     */
    private static function usm(array $olt): array
    {
        return [
            'user' => (string) ($olt['v3_user'] ?? ''), 'context' => (string) ($olt['v3_context'] ?? ''),
            'auth' => (string) ($olt['v3_auth_protocol'] ?? 'none'), 'auth_pass' => Secrets::reveal($olt['v3_auth_password'] ?? ''),
            'priv' => (string) ($olt['v3_priv_protocol'] ?? 'none'), 'priv_pass' => Secrets::reveal($olt['v3_priv_password'] ?? ''),
        ];
    }

    /**
     * An OLT answers slowly while it reads optical levels, so this waits longer than the NAS poller.
     *
     * @param  array<string, mixed>  $olt
     */
    public static function snmp(array $olt, float $budget = 600.0, float $timeout = 3.0, int $retries = 2): Snmp
    {
        return new Snmp(
            (string) $olt['host'],
            Secrets::reveal($olt['snmp_community'] ?? ''),
            (string) $olt['snmp_version'],
            (int) $olt['snmp_port'],
            $timeout,
            $retries,
            $budget,
            $olt['snmp_version'] === '3' ? self::usm($olt) : [],
        );
    }

    /**
     * For changes (HuaweiSnmpWrite): the write community, or with SNMP v3 the OLT's own user. A change is sent once:
     * the OLT refuses a value it already has, so a repeat of one that arrived would look like a refusal.
     *
     * @param  array<string, mixed>  $olt
     */
    public static function snmpWrite(array $olt): Snmp
    {
        return new Snmp(
            (string) $olt['host'],
            $olt['snmp_version'] === '3' ? '' : Secrets::reveal($olt['snmp_write_community'] ?? ''),
            (string) $olt['snmp_version'],
            (int) $olt['snmp_port'],
            5.0,
            0,
            20.0,
            $olt['snmp_version'] === '3' ? self::usm($olt) : [],
        );
    }

    /**
     * @param  array<string, mixed>  $olt
     */
    public static function cli(array $olt, float $budget = 240.0): OltCli
    {
        return new OltCli((string) $olt['host'], (int) $olt['telnet_port'], Secrets::reveal($olt['telnet_user'] ?? ''), Secrets::reveal($olt['telnet_password'] ?? ''), $budget);
    }

    /**
     * Tries the saved settings: reads the system name over SNMP, checks that SNMP may write (nothing is changed) and
     * logs in over telnet.
     *
     * @param  array<string, mixed>  $olt
     * @return array{ok:bool,lines:list<string>}
     */
    public static function test(array $olt): array
    {
        $lines = [];
        $ok = true;
        try {
            $description = (string) (self::snmp($olt, 12.0, 2.0, 1)->get(['1.3.6.1.2.1.1.1.0'])['1.3.6.1.2.1.1.1.0'] ?? '');
            if ($description === '') {
                throw new RuntimeException('The OLT answered without a system description.');
            }
            $description = mb_substr(mb_scrub(trim($description), 'UTF-8'), 0, 255);
            Db::exec('UPDATE olts SET system_description=? WHERE id=?', [$description, $olt['id']]);
            $lines[] = 'SNMP works: ' . mb_substr($description, 0, 80) . '.';
            if (!preg_match('/MA5800|Huawei/i', $description)) {
                $ok = false;
                $lines[] = 'This does not look like a Huawei MA5800. Check the address.';
            }
        } catch (RuntimeException $e) {
            $ok = false;
            $lines[] = 'SNMP failed: ' . $e->getMessage();
        }
        if (!empty($olt['snmp_write_enabled'])) {
            try {
                HuaweiSnmpWrite::for($olt)->check();
                $lines[] = 'SNMP write works.';
            } catch (RuntimeException $e) {
                $ok = false;
                $lines[] = 'SNMP write failed: ' . $e->getMessage();
            }
        }
        if ($olt['telnet_enabled']) {
            try {
                self::cli($olt, 25.0)->check();
                $lines[] = 'Telnet login works.';
            } catch (RuntimeException $e) {
                $ok = false;
                $lines[] = 'Telnet failed: ' . $e->getMessage();
            }
        }
        return ['ok' => $ok, 'lines' => $lines];
    }

    /** The name part of an ONU description. SmartOLT saves "Name_descr_Address" in one description. */
    public static function onuName(string $description): string
    {
        return trim(explode('_descr_', $description, 2)[0]);
    }

    /**
     * @param  array<string, mixed>  $onu
     */
    public static function position(array $onu): string
    {
        return $onu['frame'] . '/' . $onu['slot'] . '/' . $onu['port'] . ':' . $onu['ont_id'];
    }
}
