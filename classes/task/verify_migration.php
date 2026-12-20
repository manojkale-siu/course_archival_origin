<?php
// Verify one restored course and complete its Origin cleanup.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\migration_recovery;

defined('MOODLE_INTERNAL') || die();

final class verify_migration extends \core\task\adhoc_task {
    public function execute(): void {
        migration_recovery::verify((int)$this->get_custom_data()->migrationid);
    }
}
