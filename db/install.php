<?php
// Install the Origin tables or reuse an existing standalone deployment's tables.

defined('MOODLE_INTERNAL') || die();

/**
 * Provision the database tables required by Course Migrator Origin.
 */
function xmldb_local_coursemigrator_origin_install(): void {
    global $DB;

    $manager = $DB->get_manager();
    $schemafile = new xmldb_file(__DIR__ . '/origin_schema.xml');
    if (!$schemafile->loadXMLStructure() || !$schemafile->isLoaded()) {
        throw new ddl_exception('ddlxmlfileerror', null, 'Could not load the Course Migrator Origin schema.');
    }
    $schema = $schemafile->getStructure();
    $legacyapproval = new xmldb_table('course_migrator_category_approval');
    $approval = $schema->getTable('course_migrator_approval');
    if (!$manager->table_exists($approval) && $manager->table_exists($legacyapproval)) {
        $manager->rename_table($legacyapproval, $approval->getName());
    }

    foreach ($schema->getTables() as $table) {
        if (!$manager->table_exists($table)) {
            $manager->create_table($table);
            continue;
        }

        // Preserve existing records and add any fields missing from an older deployment.
        foreach ($table->getFields() as $field) {
            if (!$manager->field_exists($table, $field)) {
                $manager->add_field($table, $field);
            }
        }
        foreach ($table->getIndexes() as $index) {
            if (!$manager->index_exists($table, $index)) {
                $manager->add_index($table, $index);
            }
        }
    }

    local_coursemigrator_origin_backfill_transfer_methods();
    \local_coursemigrator_origin\custom_menu::add();
}

/**
 * Identify existing SFTP submissions from the saved transfer descriptor.
 */
function local_coursemigrator_origin_backfill_transfer_methods(): void {
    global $DB;

    $lastid = 0;
    while ($records = $DB->get_records_select(
        'course_migrator',
        'id > :lastid AND transfer_method = :method AND source_snapshot IS NOT NULL',
        ['lastid' => $lastid, 'method' => 'https'],
        'id ASC',
        'id, source_snapshot',
        0,
        500
    )) {
        $ids = [];
        foreach ($records as $record) {
            $lastid = (int)$record->id;
            $snapshot = json_decode($record->source_snapshot, true);
            $transfer = $snapshot['transfer'] ?? [];
            if (($transfer['protocol'] ?? '') === 'sftp'
                    && is_string($transfer['id'] ?? null) && preg_match('/\A[a-f0-9]{32}\z/', $transfer['id'])) {
                $ids[] = $lastid;
            }
        }
        if ($ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids);
            $DB->set_field_select('course_migrator', 'transfer_method', 'sftp', "id $insql", $params);
        }
    }
}

/**
 * Resume an interrupted installation. The table and field checks make this repeatable.
 */
function xmldb_local_coursemigrator_origin_install_recovery(): void {
    xmldb_local_coursemigrator_origin_install();
}
