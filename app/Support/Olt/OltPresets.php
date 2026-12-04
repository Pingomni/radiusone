<?php

declare(strict_types=1);

namespace App\Support\Olt;

use App\Support\Db;
use RuntimeException;

/**
 * Presets for adding ONUs: the mode, profiles, VLAN, GEM port and traffic tables used together, saved under a name per
 * OLT. Choosing one fills the form on New ONUs; what is sent to the OLT is still checked there (OltManager::authorize).
 */
final class OltPresets
{
    /** What a preset holds: the fields of the New ONUs form that are the same for every ONU of one kind. */
    public const FIELDS = ['mode', 'line_profile', 'service_profile', 'vlan', 'gem', 'traffic_up', 'traffic_down', 'wan_profile', 'route_profile'];

    public const MAX = 50;

    public static function available(): bool
    {
        static $has = null;
        return $has ??= (bool) Db::value('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME="olt_presets"');
    }

    /** @return list<array{id:int,name:string,settings:array<string, string>}> */
    public static function all(int $oltId): array
    {
        if (!self::available()) {
            return [];
        }
        return array_values(array_map(static function (array $row): array {
            $saved = json_decode((string) $row['settings'], true);
            $settings = [];
            foreach (self::FIELDS as $field) {
                $settings[$field] = is_array($saved) && is_scalar($saved[$field] ?? null) ? (string) $saved[$field] : '';
            }
            return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'settings' => $settings];
        }, Db::select('SELECT id,name,settings FROM olt_presets WHERE olt_id=? ORDER BY name', [$oltId])));
    }

    /**
     * Saves the form's values under a name; a preset of that name is replaced.
     *
     * @param  array<string, mixed>  $input
     * @return string the name as saved
     */
    public static function save(int $oltId, string $name, array $input, string $by): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $name));
        if ($name === '' || mb_strlen($name) > 60) {
            throw new RuntimeException('Give the preset a name (up to 60 characters).');
        }
        $settings = ['mode' => ($input['mode'] ?? '') === 'bridge' ? 'bridge' : 'router'];
        foreach (array_diff(self::FIELDS, ['mode']) as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            if ($value !== '' && !preg_match('/^\d{1,5}$/D', $value)) {
                throw new RuntimeException('Choose the profiles, VLAN and traffic tables before saving the preset.');
            }
            $settings[$field] = $value;
        }
        foreach (['line_profile', 'service_profile', 'vlan', 'traffic_up', 'traffic_down'] as $required) {
            if (($settings[$required] ?? '') === '') {
                throw new RuntimeException('Choose the profiles, VLAN and traffic tables before saving the preset.');
            }
        }
        $exists = Db::value('SELECT id FROM olt_presets WHERE olt_id=? AND name=?', [$oltId, $name]);
        if (!$exists && (int) Db::value('SELECT COUNT(*) FROM olt_presets WHERE olt_id=?', [$oltId]) >= self::MAX) {
            throw new RuntimeException('This OLT already has ' . self::MAX . ' presets. Delete one first.');
        }
        Db::exec('INSERT INTO olt_presets (olt_id,name,settings,created_by,created_at) VALUES (?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE settings=VALUES(settings),created_by=VALUES(created_by)',
            [$oltId, $name, json_encode($settings, JSON_THROW_ON_ERROR), mb_substr($by, 0, 80)]);
        return $name;
    }

    /** @return ?string the name of the preset removed */
    public static function delete(int $oltId, int $id): ?string
    {
        $name = Db::value('SELECT name FROM olt_presets WHERE olt_id=? AND id=?', [$oltId, $id]);
        if ($name === null || $name === false) {
            return null;
        }
        Db::exec('DELETE FROM olt_presets WHERE olt_id=? AND id=?', [$oltId, $id]);
        // New ONUs are no longer added by themselves with it.
        if (Db::value('SHOW COLUMNS FROM olts LIKE "auto_preset_id"')) {
            Db::exec('UPDATE olts SET auto_preset_id=NULL WHERE id=? AND auto_preset_id=?', [$oltId, $id]);
        }
        return (string) $name;
    }
}
