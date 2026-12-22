<?php
// Register the site-wide menu entry on existing Origin installations.

defined('MOODLE_INTERNAL') || die();

/**
 * Upgrade the Course Migrator Origin plugin.
 *
 * @param int $oldversion Current installed plugin version
 * @return bool
 */
function xmldb_local_coursemigrator_origin_upgrade(int $oldversion): bool {
    global $DB;

    if ($oldversion < 2026112302) {
        \local_coursemigrator_origin\custom_menu::add();
        upgrade_plugin_savepoint(true, 2026112302, 'local', 'coursemigrator_origin');
    }
    if ($oldversion < 2026112303) {
        require_once(__DIR__ . '/install.php');
        xmldb_local_coursemigrator_origin_install();
        upgrade_plugin_savepoint(true, 2026112303, 'local', 'coursemigrator_origin');
    }
    if ($oldversion < 2026112304) {
        // Moodle refreshes the default schedule after an upgrade. Update customized schedules too.
        $task = \core\task\manager::get_scheduled_task(
            \local_coursemigrator_origin\task\user_cleanup_cron::class
        );
        if ($task && $task->is_customised()) {
            $task->set_minute('0');
            $task->set_hour('11');
            $task->set_day('*');
            $task->set_month('*');
            $task->set_day_of_week('*');
            \core\task\manager::configure_scheduled_task($task);
        }
        upgrade_plugin_savepoint(true, 2026112304, 'local', 'coursemigrator_origin');
    }
    if ($oldversion < 2026121502) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('course_migrator');
        $field = new xmldb_field('backup_requested_by', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'backup_message');
        if (!$manager->field_exists($table, $field)) {
            $manager->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026121502, 'local', 'coursemigrator_origin');
    }
    if ($oldversion < 2026121601) {
        foreach ([
            \local_coursemigrator_origin\task\migration_recovery_cron::class,
            \local_coursemigrator_origin\task\user_cleanup_cron::class,
        ] as $classname) {
            $task = \core\task\manager::get_scheduled_task($classname);
            if ($task) {
                $task->set_minute('5');
                $task->set_hour('0');
                $task->set_day('*');
                $task->set_month('*');
                $task->set_day_of_week('*');
                \core\task\manager::configure_scheduled_task($task);
            }
        }
        [$classes, $params] = $DB->get_in_or_equal([
            '\\' . \local_coursemigrator_origin\task\migrate_course::class,
            '\\' . \local_coursemigrator_origin\task\recover_migration::class,
        ]);
        $DB->set_field_select('task_adhoc', 'nextruntime',
            \local_coursemigrator_origin\migration_queue::next_nightly_run(),
            "classname $classes AND (timestarted IS NULL OR timestarted = 0)", $params);
        upgrade_plugin_savepoint(true, 2026121601, 'local', 'coursemigrator_origin');
    }
    if ($oldversion < 2026122002) {
        $task = \core\task\manager::get_scheduled_task(\local_coursemigrator_origin\task\migration_recovery_cron::class);
        if ($task && (string)$task->get_minute() === '5' && (string)$task->get_hour() === '0'
                && $task->get_day() === '*' && $task->get_month() === '*' && $task->get_day_of_week() === '*') {
            $task->set_minute('*/5');
            $task->set_hour('*');
            \core\task\manager::configure_scheduled_task($task);
        }
        [$classes, $params] = $DB->get_in_or_equal([
            '\\' . \local_coursemigrator_origin\task\migrate_course::class,
            '\\' . \local_coursemigrator_origin\task\recover_migration::class,
        ]);
        $now = time();
        $DB->set_field_select('task_adhoc', 'nextruntime', $now,
            "classname $classes AND nextruntime > ? AND (timestarted IS NULL OR timestarted = 0)",
            array_merge($params, [$now]));
        upgrade_plugin_savepoint(true, 2026122002, 'local', 'coursemigrator_origin');
    }
    if ($oldversion < 2026122202) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('course_migrator');
        $field = new xmldb_field('transfer_method', XMLDB_TYPE_CHAR, '8', null, XMLDB_NOTNULL, null, 'https', 'mbz_filename');
        if (!$manager->field_exists($table, $field)) {
            $manager->add_field($table, $field);
        }
        require_once(__DIR__ . '/install.php');
        local_coursemigrator_origin_backfill_transfer_methods();
        upgrade_plugin_savepoint(true, 2026122202, 'local', 'coursemigrator_origin');
    }
    return true;
}
