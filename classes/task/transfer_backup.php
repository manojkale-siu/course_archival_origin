<?php
// Send one previously saved backup by SFTP after checking Destination.

namespace local_coursemigrator_origin\task;

use local_coursemigrator_origin\migration_recovery;

defined('MOODLE_INTERNAL') || die();

final class transfer_backup extends \core\task\adhoc_task {
    public function execute(): void {
        migration_recovery::retry_transfer((int)$this->get_custom_data()->migrationid);
    }
}
