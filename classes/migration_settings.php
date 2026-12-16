<?php
// Read Origin settings saved by the site administrator.

namespace local_coursemigrator_origin;

defined('MOODLE_INTERNAL') || die();

final class migration_settings {
    public const COMPONENT = 'local_coursemigrator_origin';

    public static function sftp(): array {
        global $CFG;

        $settings = $CFG->local_coursemigrator_origin_sftp ?? [];
        foreach (['host', 'port', 'username', 'keypath', 'hostfingerprint', 'directory', 'timeout', 'hostkeyalgorithm'] as $key) {
            $value = get_config(self::COMPONENT, 'sftp' . $key);
            $numeric = in_array($key, ['port', 'timeout'], true);
            if ($value !== false && $value !== '' && (!$numeric || (int)$value !== 0)) {
                $settings[$key] = $numeric ? (int)$value : trim((string)$value);
            }
        }
        $passphrase = get_config(self::COMPONENT, 'sftppassphrase');
        if ($passphrase !== false && $passphrase !== '') {
            $settings['passphrase'] = \core\encryption::decrypt($passphrase);
        }
        return $settings;
    }

    public static function institute_shortname(): string {
        global $CFG, $SITE;

        $configured = get_config(self::COMPONENT, 'instituteshortname');
        $value = $configured === false ? ($CFG->local_coursemigrator_origin_institute_shortname ?? '') : $configured;
        return trim($value) !== '' ? trim($value) : $SITE->shortname;
    }
}
