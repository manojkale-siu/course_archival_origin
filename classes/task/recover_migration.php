<?php
// Reconcile a single existing Origin migration.

namespace local_coursemigrator_origin\task;

defined('MOODLE_INTERNAL') || die();

final class recover_migration extends \core\task\adhoc_task {
    public function execute(): void {
        \local_coursemigrator_origin\migration_queue::run_serially(function (): void {
            if (\local_coursemigrator_origin\migration_queue::defer_if_pending($this)) {
                return;
            }
            \local_coursemigrator_origin\migration_recovery::run((int)$this->get_custom_data()->migrationid);
        });
    }
}
