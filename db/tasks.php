<?php
// Moodle schedules these independent stages through its standard cron runner.

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname' => '\local_coursemigrator_origin\task\user_cleanup_cron',
        'blocking' => 0,
        'minute' => '5',
        'hour' => '0',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        'classname' => '\local_coursemigrator_origin\task\migration_recovery_cron',
        'blocking' => 0,
        'minute' => '*/5',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        'classname' => '\local_coursemigrator_origin\task\destination_status_cron',
        'blocking' => 0,
        'minute' => '*/5',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        'classname' => '\local_coursemigrator_origin\task\verification_cleanup_cron',
        'blocking' => 0,
        'minute' => '*/5',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
];
