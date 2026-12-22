<?php
// Read and revoke explicit course and category approvals.

namespace local_coursemigrator_origin;

defined('MOODLE_INTERNAL') || die();

final class approvals {
    /** Get existing, directly approved categories and individually approved courses. */
    public static function listing(): array {
        global $DB;

        $records = $DB->get_records_sql(
            "SELECT a.id, a.category_id, c.fullname, c.shortname, cc.path
               FROM {course_migrator_approval} a
          LEFT JOIN {course} c ON c.id = a.approved_course_id AND c.id <> :siteid
               JOIN {course_categories} cc ON cc.id = COALESCE(NULLIF(a.category_id, 0), c.category)
              WHERE a.approval_status = :approved",
            ['siteid' => SITEID, 'approved' => 'approved']
        );
        $result = ['categories' => [], 'courses' => []];
        if (!$records) {
            return $result;
        }

        $categories = $DB->get_records('course_categories', [], '', 'id, name');
        foreach ($records as $record) {
            $names = [];
            foreach (explode('/', trim($record->path, '/')) as $categoryid) {
                if (isset($categories[$categoryid])) {
                    $names[] = $categories[$categoryid]->name;
                }
            }
            $path = implode(' / ', $names);
            if ($record->category_id) {
                $result['categories'][] = ['approvalid' => (int)$record->id, 'path' => $path];
            } else {
                $result['courses'][] = [
                    'approvalid' => (int)$record->id,
                    'path' => $path,
                    'name' => $record->fullname,
                    'shortname' => $record->shortname,
                ];
            }
        }
        usort($result['categories'], static function (array $left, array $right): int {
            return strnatcasecmp($left['path'], $right['path']);
        });
        usort($result['courses'], static function (array $left, array $right): int {
            return strnatcasecmp($left['path'], $right['path']) ?: strnatcasecmp($left['name'], $right['name']);
        });
        return $result;
    }

    /** Serialize approval changes made by Directors. */
    public static function lock() {
        $factory = \core\lock\lock_config::get_lock_factory('local_coursemigrator_origin');
        $lock = $factory->get_lock('director_approvals', 5);
        if (!$lock) {
            throw new \moodle_exception('approvalsbusy', 'local_coursemigrator_origin');
        }
        return $lock;
    }

    /** Revoke only the selected rows that still have an active approval. */
    public static function revoke(array $ids, int $userid): int {
        global $DB;

        $lock = self::lock();
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $count = 0;
                $now = time();
                $records = $DB->get_records_list('course_migrator_approval', 'id', $ids, '',
                    'id, category_id, approval_status');
                foreach ($records as $record) {
                    if ($record->approval_status === 'approved') {
                        $DB->update_record('course_migrator_approval', [
                            'id' => $record->id,
                            'approval_status' => 'revoked',
                            'revoked_by' => $userid,
                            'revoked_at' => $now,
                            'comments' => $record->category_id
                                ? 'Approval revoked by Director.' : 'Course approval revoked by Director.',
                            'updated_at' => $now,
                        ]);
                        $count++;
                    }
                }
                $transaction->allow_commit();
                return $count;
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }
}
