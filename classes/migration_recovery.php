<?php
// Recover saved backups through independent Destination, transfer and verification jobs.

namespace local_coursemigrator_origin;

use local_coursemigrator_origin\task\transfer_backup;

defined('MOODLE_INTERNAL') || die();

final class migration_recovery {
    public const COURSE_METRICS = ['enrolled_users', 'course_files', 'activities',
        'attendance_activities', 'attendance_sessions', 'feedback_activities'];

    public static function check_destination(int $id): void {
        self::with_course($id, 'Destination status', 'destination_message', static function ($record, $log): void {
            global $DB;

            if (!self::needs_destination($record)) {
                return;
            }
            [$status, $snapshot, $transferid] = self::status($record);
            $state = $status['state'] ?? 'unknown';
            $log->write('Destination status: ' . $state . '.');
            $course = $status['course'] ?? [];
            $matchedidentity = ($status['matched_restore_identity'] ?? false) === true;
            if ($matchedidentity && !self::counts_match(self::counts($record, $snapshot), $status['source_counts'] ?? [])) {
                $conflict = !empty($status['matched_other_backup']) ? 'different_backup' : 'ambiguous';
                self::destination_review((int)$record->id, 'Destination status: ' . $conflict
                    . '. The matching course receipt has different saved statistics.');
                return;
            }
            if (in_array($state, ['verified', 'unverified'], true) && (int)($course['id'] ?? 0) > 1) {
                $DB->update_record('course_migrator', [
                    'id' => $record->id,
                    'destination_course_id' => (int)$course['id'],
                    'destination_course_fullname' => $course['fullname'] ?? null,
                    'destination_course_shortname' => $course['shortname'] ?? null,
                    'destination_status' => 'success',
                    'transfer_method' => $transferid === '' ? 'https' : 'sftp',
                    'destination_message' => $matchedidentity
                        ? 'Destination restore confirmed by matching the course shortname and category hierarchy.'
                        : 'Destination restore confirmed by cron.',
                    'error_message' => null,
                    'updated_at' => time(),
                ]);
                return;
            }

            $plan = self::retry_plan($record, $snapshot, $transferid, $status);
            if ($plan !== '') {
                if (!self::source_for_retry($record, $log)) {
                    return;
                }
                self::note($record->id, 'destination_message', 'Destination status: ' . $state . '. SFTP recovery is eligible.');
                migration_queue::queue_stage_job(new transfer_backup(), (int)$record->id);
            } else if (in_array($state, ['ambiguous', 'different_backup'], true)) {
                self::destination_review((int)$record->id, 'Destination status: ' . $state
                    . '. Review the matching course, receipts and archived backup in Destination.');
            } else {
                self::note($record->id, 'destination_message', 'Destination status: ' . $state
                    . '. Waiting for confirmation or review.');
            }
        });
    }

    public static function retry_transfer(int $id): void {
        self::with_course($id, 'SFTP recovery', 'destination_message', static function ($record, $log): void {
            global $DB;

            if (!self::needs_destination($record)) {
                return;
            }
            [$status, $snapshot, $transferid] = self::status($record);
            $plan = self::retry_plan($record, $snapshot, $transferid, $status);
            if ($plan === '') {
                $log->write('Destination no longer qualifies for an SFTP retry.');
                return;
            }
            $course = self::source_for_retry($record, $log);
            if (!$course) {
                return;
            }

            $counts = self::counts($record, $snapshot);
            if (!self::counts_match($counts, $counts)) {
                throw new \RuntimeException('The saved source statistics are incomplete. Review the original backup.');
            }
            if ($plan === 'staged') {
                // Destination binds a transfer ID to the exact metadata payload.
                $payload = (string)$record->source_snapshot;
            } else {
                $shortname = $snapshot['course']['shortname'] ?? $record->source_course_shortname;
                if ($plan === 'conflict') {
                    $snapshot['backup']['conflict_retry'] = true;
                    $snapshot['backup']['filename'] = $record->mbz_filename;
                }
                if ($plan === 'rename') {
                    $suffix = migration_settings::institute_shortname();
                    if ($suffix === '') {
                        throw new \RuntimeException('Set the institute short name before retrying a duplicate shortname.');
                    }
                    $suffix = '-' . \core_text::substr($suffix, 0, 50);
                    $shortname = \core_text::substr($record->source_course_shortname, 0, 255 - \core_text::strlen($suffix))
                        . $suffix;
                    if (($snapshot['course']['shortname'] ?? null) === $shortname) {
                        throw new \RuntimeException('The institute-suffixed shortname is already in use. Review the Destination course.');
                    }
                }
                $payload = self::stage($record, $course, $snapshot, $shortname, $counts);
            }

            $DB->update_record('course_migrator', [
                'id' => $record->id,
                'source_snapshot' => $payload,
                'transfer_method' => 'sftp',
                'destination_status' => 'pending',
                'destination_message' => 'Submitting the saved SFTP backup to Destination.',
                'error_message' => null,
                'updated_at' => time(),
            ]);
            try {
                destination_client::submit($payload);
            } catch (\Throwable $e) {
                $DB->update_record('course_migrator', [
                    'id' => $record->id,
                    'destination_status' => 'failed',
                    'destination_message' => $e->getMessage(),
                    'error_message' => $e->getMessage(),
                    'updated_at' => time(),
                ]);
                throw $e;
            }
            $log->write('SFTP backup submitted. Destination and verification tasks will update the remaining statuses.');
        });
    }

    public static function verify(int $id): void {
        self::with_course($id, 'Verification and cleanup', 'verification_message', static function ($record, $log): void {
            global $DB;

            if ($record->backup_status !== 'success' || $record->destination_status !== 'success'
                    || (int)$record->destination_course_id <= 1 || empty($record->mbz_filename)
                    || ($record->verification_status === 'success' && $record->course_cleanup_status === 'success')) {
                return;
            }
            [$status, $snapshot, $transferid] = self::status($record);
            $course = $status['course'] ?? [];
            $state = $status['state'] ?? 'unknown';
            $counts = array_intersect_key(self::counts($record, $snapshot), array_flip(self::COURSE_METRICS));
            if ((int)($course['id'] ?? 0) !== (int)$record->destination_course_id
                    || !self::counts_match($counts, $status['source_counts'] ?? [])) {
                throw new \RuntimeException('Destination did not confirm the saved course and statistics. Origin course retained.');
            }
            $matchedother = ($status['matched_other_backup'] ?? false) === true;
            if ($matchedother && ($status['archive_retained'] ?? false) !== true) {
                throw new \RuntimeException('Destination did not confirm the archive for the matching restore. Origin course retained.');
            }
            $method = $transferid === '' ? 'https' : 'sftp';
            $mismatches = $status['mismatches'] ?? [];
            if (!is_array($mismatches)) {
                throw new \RuntimeException('Destination returned invalid verification results. Origin course retained.');
            }
            $recounted = false;
            $savedfilecount = $counts['course_files'];
            if ($state === 'unverified') {
                // Destination versions before 1.1.9 can report this account-level count.
                $privateonly = array_keys($mismatches) === ['students_private_files'];
                unset($mismatches['students_private_files']);
                if (!$privateonly && array_keys($mismatches) === ['course_files']) {
                    $refreshed = self::refresh_legacy_file_counts($record, $snapshot, $counts, $mismatches['course_files']);
                    if ($refreshed !== null) {
                        $counts = $refreshed;
                        $recounted = true;
                    }
                }
                if (!$privateonly && !$recounted) {
                    self::record_unverified((int)$record->id, $course, $mismatches, $method);
                    return;
                }
                $mismatches = [];
                $state = 'verified';
            }
            if ($state !== 'verified' || $mismatches) {
                throw new \RuntimeException('Destination verification is ' . $state . '. Origin course retained.');
            }

            $DB->update_record('course_migrator', [
                'id' => $record->id,
                'transfer_method' => $method,
                'verification_status' => 'success',
                'verification_message' => $recounted
                    ? 'Destination confirmed the restore. Recounted Origin course files after excluding intermediate assignment PDFs ('
                        . $savedfilecount . ' → ' . $counts['course_files'] . '). All required counts match.'
                    : 'Destination confirmed the course restore and all required metadata counts.',
                'verification_details' => json_encode($counts, JSON_INVALID_UTF8_SUBSTITUTE),
                'error_message' => null,
                'updated_at' => time(),
            ]);
            if ($transferid !== '' && !$matchedother && !sftp_transport::cleanup_acknowledged($transferid, $status)) {
                self::note($record->id, 'course_cleanup_message',
                    'Waiting for the Destination archive check or SFTP staging cleanup.');
                $log->write('SFTP staging cleanup is pending. Origin course retained.');
                return;
            }
            require_once(__DIR__ . '/../migration_worker.php');
            $result = coursemigrator_finish_cleanup((int)$record->source_course_id, (int)$record->id);
            $log->write($result['message']);
        });
    }

    private static function with_course(int $id, string $stage, string $messagefield, callable $work): void {
        global $DB;

        $record = $DB->get_record('course_migrator', ['id' => $id], 'id,source_course_id');
        if (!$record) {
            return;
        }
        $log = new migration_log($stage . ' migration ' . $id . ', course ' . $record->source_course_id);
        $lock = migration_queue::lock((int)$record->source_course_id);
        if (!$lock) {
            throw new \RuntimeException('This course is being migrated by another request. Moodle will retry this job.');
        }
        try {
            $record = $DB->get_record('course_migrator', ['id' => $id]);
            if ($record && migration_queue::is_latest($record)) {
                $work($record, $log);
            }
        } catch (\Throwable $e) {
            self::note($id, $messagefield, $e->getMessage());
            $log->write($e->getMessage());
        } finally {
            $lock->release();
        }
    }

    private static function needs_destination(\stdClass $record): bool {
        global $DB;

        return $record->backup_status === 'success' && !empty($record->mbz_filename)
            && in_array($record->destination_status, ['pending', 'failed'], true)
            && !$DB->record_exists('course_migrator', [
                'source_course_id' => $record->source_course_id,
                'destination_status' => 'success',
            ]);
    }

    /** Read the current course and its approval independently of Moodle visibility. */
    private static function source_for_retry(\stdClass $record, migration_log $log): ?\stdClass {
        global $DB;

        $courseid = (int)$record->source_course_id;
        $course = $DB->get_record('course', ['id' => $courseid], 'id,category');
        if (!$course) {
            $message = "Origin course ID $courseid was not found. Check the source course and saved backup before retrying.";
        } else if (!migration_queue::approved($course)) {
            $message = "Origin course ID $courseid has no active Director approval. "
                . 'Check the individual approval and its current category path.';
        } else {
            return $course;
        }
        self::destination_review((int)$record->id, $message);
        $log->write($message);
        return null;
    }

    /** Flag a recovery blocker while retaining the original transfer error and retry timing. */
    private static function destination_review(int $id, string $message): void {
        global $DB;

        $DB->update_record('course_migrator', [
            'id' => $id,
            'destination_status' => 'failed',
            'destination_message' => $message,
        ]);
    }

    private static function status(\stdClass $record): array {
        global $CFG;

        $snapshot = json_decode((string)$record->source_snapshot, true) ?: [];
        $transferid = $snapshot['transfer']['id'] ?? '';
        if ($transferid === '' && preg_match('/SFTP transfer ID: ([a-f0-9]{32})\b/i', (string)$record->error_message, $match)) {
            $transferid = strtolower($match[1]);
        }
        $hierarchy = $snapshot['hierarchy'] ?? [];
        $expected = [];
        foreach (['institute', 'program', 'batch', 'semester', 'specialization'] as $level) {
            $expected[] = trim((string)($hierarchy[$level] ?? $record->{$level} ?? ''));
        }
        $status = destination_client::status([
            'source_url' => $snapshot['source']['moodle_url'] ?? $CFG->wwwroot,
            'source_course_id' => (int)$record->source_course_id,
            'filename' => $record->mbz_filename,
            'transfer_id' => $transferid,
            'expected_shortname' => $snapshot['course']['shortname'] ?? $record->source_course_shortname,
            'expected_hierarchy' => json_encode($expected, JSON_THROW_ON_ERROR),
        ]);
        if ($transferid !== '' && isset($status['course']['id']) && ($status['transfer_id'] ?? null) !== $transferid) {
            throw new \RuntimeException('Destination returned a different SFTP transfer ID.');
        }
        return [$status, $snapshot, $transferid];
    }

    private static function retry_plan(\stdClass $record, array $snapshot, string $transferid, array $status): string {
        $state = $status['state'] ?? 'unknown';
        if (in_array($state, ['ambiguous', 'different_backup'], true)) {
            if (($status['retry_allowed'] ?? false) !== true) {
                return '';
            }
            if (empty($snapshot['backup']['conflict_retry'])) {
                return 'conflict';
            }
            // An interrupted submission can reuse the existing SFTP ID if Destination has no receipt for it.
            return ($status['receipt_missing'] ?? false) === true && isset($snapshot['transfer']['id']) ? 'staged' : '';
        }
        if (!in_array($state, ['not_found', 'failed'], true)) {
            return '';
        }
        if (!empty($snapshot['backup']['conflict_retry'])) {
            return $state === 'not_found' && isset($snapshot['transfer']['id']) ? 'staged' : '';
        }
        $error = strtolower((string)$record->error_message);
        if (strpos($error, 'shortname') !== false && strpos($error, 'already exists on the destination') !== false) {
            return 'rename';
        }
        if (strpos($error, 'file is missing') !== false || strpos($error, 'mbz upload failed') !== false
                || strpos($error, 'completed sftp backup is missing') !== false
                || strpos($error, 'http 413') !== false || strpos($error, 'failed to save mbz file') !== false) {
            return 'new';
        }
        if ($state !== 'not_found') {
            return '';
        }
        if ($transferid !== '') {
            // Only replay when the original byte-for-byte request is available.
            return isset($snapshot['transfer']['id']) ? 'staged' : '';
        }
        if (array_key_exists('https_attempted_at', $snapshot['backup'] ?? []) && $snapshot['backup']['https_attempted_at'] === null) {
            return 'new';
        }
        // An HTTPS timeout can precede a late receipt. Give the request time to settle before falling back.
        return (int)$record->updated_at < time() - HOURSECS ? 'new' : '';
    }

    private static function stage(\stdClass $record, \stdClass $course, array $snapshot, string $shortname, array $counts): string {
        global $CFG, $DB;

        $filename = $record->mbz_filename;
        $files = get_file_storage()->get_area_files(
            \context_course::instance($course->id)->id, 'backup', 'course', false, 'id ASC', false
        );
        $file = null;
        foreach ($files as $candidate) {
            if ($candidate->get_filename() === $filename) {
                if ($file && $file->get_contenthash() !== $candidate->get_contenthash()) {
                    throw new \RuntimeException('More than one different saved backup has this filename.');
                }
                $file = $candidate;
            }
        }
        if (!$file) {
            throw new \RuntimeException('The recorded MBZ was not found in the Moodle course backup area.');
        }

        $localfile = make_request_directory() . DIRECTORY_SEPARATOR . 'recovery.mbz';
        try {
            if (!$file->copy_content_to($localfile)) {
                throw new \RuntimeException('Could not copy the saved Moodle backup.');
            }
            $transport = new sftp_transport(migration_settings::sftp());
            $DB->set_field('course_migrator', 'transfer_method', 'sftp', ['id' => $record->id]);
            $transfer = $transport->upload($localfile);
            $snapshot += [
                'source' => ['moodle_url' => $CFG->wwwroot, 'course_id' => (int)$course->id,
                    'category_id' => (int)$course->category],
                'course' => ['fullname' => $record->source_course_fullname],
                'metadata_counts' => $counts,
                'hierarchy' => ['institute' => $record->institute, 'program' => $record->program, 'batch' => $record->batch,
                    'semester' => $record->semester, 'specialization' => $record->specialization],
                'backup' => ['filename' => $filename],
            ];
            $snapshot['course']['shortname'] = $shortname;
            $snapshot['transfer'] = ['protocol' => 'sftp'] + $transfer;
            return json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } finally {
            if (is_file($localfile)) {
                unlink($localfile);
            }
        }
    }

    private static function counts(\stdClass $record, array $snapshot): array {
        $counts = $snapshot['metadata_counts'] ?? json_decode((string)$record->course_metadata_json, true);
        return is_array($counts) ? $counts : [];
    }

    private static function counts_match(array $first, array $second): bool {
        foreach (self::COURSE_METRICS as $key) {
            $count = filter_var($first[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($count === false || $count !== filter_var($second[$key] ?? null, FILTER_VALIDATE_INT)) {
                return false;
            }
        }
        return true;
    }

    /** Reconcile counts saved before intermediate assignment PDFs were excluded. */
    private static function refresh_legacy_file_counts(\stdClass $record, array $snapshot, array $saved, $difference): ?array {
        global $DB;

        if (!empty($snapshot['backup']['course_files_exclude_partial']) || !is_array($difference)) {
            return null;
        }
        $oldcount = (int)$saved['course_files'];
        $reported = filter_var($difference['source'] ?? null, FILTER_VALIDATE_INT);
        $restored = filter_var($difference['destination'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $cutoff = strtotime((string)($snapshot['backup']['created_at'] ?? '')) ?: (int)$record->created_at;
        $courseid = (int)$record->source_course_id;
        if ($reported !== $oldcount || $restored === false || $restored >= $oldcount || $cutoff <= 0
                || !$DB->record_exists('course', ['id' => $courseid])) {
            return null;
        }

        require_once(__DIR__ . '/../course_statistics.php');
        if (coursemigrator_count_legacy_partial_files($courseid, $cutoff) !== $oldcount - $restored) {
            return null;
        }
        $expected = $saved;
        $expected['course_files'] = $restored;
        $refreshed = get_course_metadata_counts($courseid);
        return self::counts_match($expected, $refreshed) ? $refreshed : null;
    }

    public static function record_unverified(int $id, array $course, array $comparison, string $method = 'https'): void {
        global $DB;

        if ((int)($course['id'] ?? 0) <= 1) {
            throw new \RuntimeException('Destination did not confirm a valid restored course ID.');
        }
        $differences = [];
        $guidance = [];
        foreach ($comparison as $key => $counts) {
            if (empty($counts['match'])) {
                $differences[] = $key . ' (' . ($counts['source'] ?? 'unknown') . ' → '
                    . ($counts['destination'] ?? 'unknown') . ')';
                if ($key === 'course_files') {
                    $guidance[] = 'Compare file counts by component and file area on both sites and review the saved MBZ file manifest.';
                }
            }
        }
        $DB->update_record('course_migrator', [
            'id' => $id,
            'destination_course_id' => $course['id'],
            'destination_course_fullname' => $course['fullname'] ?? null,
            'destination_course_shortname' => $course['shortname'] ?? null,
            'destination_status' => 'success',
            'transfer_method' => $method,
            'destination_message' => 'Destination restored the course.',
            'verification_status' => 'failed',
            'verification_message' => 'Destination verification failed. Origin course retained.'
                . ($differences ? ' Differences (Origin → Destination): ' . implode(', ', $differences) . '.' : '')
                . ($guidance ? ' ' . implode(' ', $guidance) : ''),
            'verification_details' => json_encode($comparison, JSON_INVALID_UTF8_SUBSTITUTE),
            'error_message' => null,
            'updated_at' => time(),
        ]);
    }

    private static function note(int $id, string $field, string $message): void {
        global $DB;
        $DB->set_field('course_migrator', $field, $message, ['id' => $id]);
    }
}
