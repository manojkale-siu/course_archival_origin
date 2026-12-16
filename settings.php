<?php
// Administrator navigation and settings for Course Migrator Origin.

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_coursemigrator_origin_settings', get_string('pluginname', 'local_coursemigrator_origin'));
    if ($ADMIN->fulltree) {
        if (!function_exists('passthru')) {
            $settings->add(new admin_setting_heading(
                'local_coursemigrator_origin/cronrunnowwarning',
                get_string('cronrunnowwarning', 'local_coursemigrator_origin'),
                get_string('cronrunnowwarning_desc', 'local_coursemigrator_origin')
            ));
        }
        $settings->add(new admin_setting_heading(
            'local_coursemigrator_origin/setupnote',
            get_string('setupnoteheading', 'local_coursemigrator_origin'),
            get_string('setupnote', 'local_coursemigrator_origin')
        ));
        $settings->add(new \local_coursemigrator_origin\admin_setting_receiver_token(
            'local_coursemigrator_origin/receivetoken',
            get_string('receivetoken', 'local_coursemigrator_origin'),
            get_string('receivetoken_desc', 'local_coursemigrator_origin'),
            ''
        ));
        $settings->add(new admin_setting_configcheckbox(
            'local_coursemigrator_origin/usercleanupdryrun',
            get_string('usercleanupdryrun', 'local_coursemigrator_origin'),
            get_string('usercleanupdryrun_desc', 'local_coursemigrator_origin'),
            1
        ));
        $component = 'local_coursemigrator_origin';
        $settings->add(new admin_setting_heading(
            "$component/sftpheading",
            get_string('sftpheading', $component),
            get_string('sftpheading_desc', $component)
        ));
        foreach (['sftphost', 'sftpport', 'sftpusername', 'sftpkeypath', 'sftphostfingerprint',
            'sftpdirectory', 'sftptimeout', 'sftphostkeyalgorithm', 'instituteshortname'] as $name) {
            $numeric = in_array($name, ['sftpport', 'sftptimeout'], true);
            $settings->add(new admin_setting_configtext(
                "$component/$name",
                get_string($name, $component),
                get_string($name . '_desc', $component),
                $numeric ? 0 : '',
                $numeric ? PARAM_INT : PARAM_RAW_TRIMMED
            ));
        }
        $settings->add(new \local_coursemigrator_origin\admin_setting_receiver_token(
            "$component/sftppassphrase",
            get_string('sftppassphrase', $component),
            get_string('sftppassphrase_desc', $component),
            ''
        ));
    }
    $ADMIN->add('localplugins', $settings);
    $ADMIN->add('localplugins', new admin_externalpage(
        'local_coursemigrator_origin_page',
        get_string('pluginname', 'local_coursemigrator_origin'),
        new moodle_url('/local/coursemigrator_origin/index.php')
    ));
}
