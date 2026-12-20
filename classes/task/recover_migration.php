<?php
// Reconcile a single existing Origin migration.

namespace local_coursemigrator_origin\task;

defined('MOODLE_INTERNAL') || die();

final class recover_migration extends \core\task\adhoc_task {
    public function execute(): void {
        \local_coursemigrator_origin\migration_recovery::check_destination((int)$this->get_custom_data()->migrationid);
    }
}
