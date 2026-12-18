<?php
// Reconcile or resend a saved Origin backup without creating a new backup.

namespace local_coursemigrator_origin;

defined('MOODLE_INTERNAL') || die();

final class migration_recovery {
    public static function kind(\stdClass $record): string {
        $error = strtolower((string)($record->error_message ?: $record->destination_message));
        if (in_array($record->destination_status, ['pending', 'success'], true)
                || preg_match('/http (?:code: |code )?504|gateway timeout|timed out/', $error)) {
            return 'reconcile';
        }
        if (strpos($error, 'mbz file is missing') !== false || strpos($error, 'completed sftp backup is missing') !== false) {
            return 'missing';
        }
        if (strpos($error, 'already exists on the destination') !== false
                && strpos($error, 'shortname') !== false) {
            return 'duplicate';
        }
        return $record->destination_status === 'failed' ? 'reconcile' : '';
    }

    public static function run(int $migrationid): void {
        global $CFG, $DB;

        $log = new migration_log("Saved backup migration $migrationid");
        $log->write('Ad hoc recovery job started.');
        $record = $DB->get_record('course_migrator', ['id' => $migrationid]);
        if (!$record) {
            $log->write('Skipped because the migration record no longer exists.');
            return;
        }
        $lock = migration_queue::lock((int)$record->source_course_id);
        if (!$lock) {
            $log->write('Course lock is busy. Moodle will retry the job.');
            throw new \RuntimeException('Course is being migrated by another task.');
        }

        try {
            $record = $DB->get_record('course_migrator', ['id' => $migrationid], '*', MUST_EXIST);
            $kind = self::kind($record);
            if ($kind === '' || $record->backup_status !== 'success' || $record->verification_status === 'success'
                    || empty($record->mbz_filename)) {
                $log->write('Skipped because the saved backup or Destination status no longer qualifies.');
                return;
            }
            $counts = json_decode((string)$record->course_metadata_json, true);
            $snapshot = json_decode((string)$record->source_snapshot, true);
            $transferid = $snapshot['transfer']['id'] ?? '';
            if (!$transferid && preg_match('/SFTP transfer ID: ([a-f0-9]{32})\b/i', (string)$record->error_message, $match)) {
                $transferid = strtolower($match[1]);
            }
            if (!self::counts_match($counts, $counts)) {
                throw new \RuntimeException('The saved course statistics are incomplete. Review the original backup.');
            }

            $log->write("Step 1. Checking Destination status for course {$record->source_course_id}. Recovery action: $kind.");
            $status = destination_client::status([
                'source_url' => $CFG->wwwroot,
                'source_course_id' => (int)$record->source_course_id,
                'filename' => $record->mbz_filename,
                'transfer_id' => $transferid,
            ]);
            $state = $status['state'] ?? 'unknown';
            $log->write('Destination status: ' . $state . '.');
            if ($state === 'verified') {
                if (!self::counts_match($counts, $status['source_counts'] ?? null)) {
                    throw new \RuntimeException('Destination verified a different source statistics snapshot.');
                }
                self::complete($record, $status['course'] ?? []);
                sftp_transport::cleanup_acknowledged($transferid, $status);
                $log->write('Existing Destination restore verified. Updated the Origin report.');
                return;
            }
            if ($state === 'unverified' && !empty($status['course']['id'])
                    && self::counts_match($counts, $status['source_counts'] ?? null)) {
                self::record_unverified($migrationid, $status['course'], $status['mismatches'] ?? []);
                $log->write('Destination restored the course. One or more verification checks failed.');
                return;
            }
            // A stale pending record with no submitted transfer can safely reuse its saved backup.
            $unsent = $record->destination_status === 'pending' && $record->verification_status === 'pending'
                && $transferid === '' && $state === 'not_found'
                && (int)$record->updated_at < time() - HOURSECS;
            // A staging error occurred before the metadata request. Confirm there is no Destination receipt before retrying.
            $stagingfailed = $transferid === '' && $state === 'not_found'
                && preg_match('/SFTP could not (?:connect|verify|authenticate|upload|finalize)/i', (string)$record->error_message);
            if (($kind === 'reconcile' && !$unsent && !$stagingfailed) || !in_array($state, ['not_found', 'failed'], true)) {
                self::note($migrationid, 'Destination reconciliation: ' . ($status['state'] ?? 'unknown')
                    . '. No new upload or restore was started.');
                $log->write('Waiting for reconciliation or manual review. No retry was sent.');
                return;
            }

            if ($DB->record_exists('course_migrator', [
                'source_course_id' => $record->source_course_id,
                'destination_status' => 'success',
            ])) {
                self::note($migrationid, 'A different Origin migration already restored this course. Review the report.');
                $log->write('Skipped because another Origin migration already restored this course.');
                return;
            }

            $course = $DB->get_record('course', ['id' => $record->source_course_id], 'id,category');
            if (!$course || !migration_queue::approved($course)) {
                throw new \RuntimeException('The original course is unavailable or its approval was revoked.');
            }
            $shortname = $record->source_course_shortname;
            if ($kind === 'duplicate') {
                $suffix = migration_settings::institute_shortname();
                if ($suffix === '') {
                    throw new \RuntimeException('Set the institute short name before retrying a duplicate course.');
                }
                $suffix = '-' . \core_text::substr($suffix, 0, 50);
                // The repeated collision needs review after applying the suffix once.
                $shortname = \core_text::substr($shortname, 0, 255 - \core_text::strlen($suffix)) . $suffix;
                if (($snapshot['course']['shortname'] ?? null) === $shortname) {
                    self::note($migrationid, 'The suffixed shortname is already in use. Review the Destination course.');
                    $log->write('Skipped because the institute-suffixed shortname is already in use.');
                    return;
                }
            }

            $filename = $record->mbz_filename;
            $log->write('Step 2. Locating the recorded backup in Moodle file storage.');
            $directory = make_request_directory();
            $localfile = $directory . DIRECTORY_SEPARATOR . 'recovery.mbz';
            $files = get_file_storage()->get_area_files(
                \context_course::instance($course->id)->id, 'backup', 'course', false, 'id ASC', false
            );
            $file = null;
            foreach ($files as $candidate) {
                if ($candidate->get_filename() !== $filename) {
                    continue;
                }
                if ($file && $file->get_contenthash() !== $candidate->get_contenthash()) {
                    throw new \RuntimeException('More than one different saved backup has this filename.');
                }
                $file = $candidate;
            }
            if (!$file) {
                throw new \RuntimeException('The recorded MBZ was not found in the Moodle course backup area.');
            }

            try {
                if (!$file->copy_content_to($localfile)) {
                    throw new \RuntimeException('Could not copy the saved Moodle backup.');
                }
                $transport = new sftp_transport(migration_settings::sftp());
                $log->write('Step 3. Uploading the saved backup by SFTP.');
                $transfer = $transport->upload($localfile);
                $payload = json_encode([
                    'source' => ['moodle_url' => $CFG->wwwroot, 'course_id' => (int)$course->id,
                        'category_id' => (int)$course->category],
                    'course' => ['fullname' => $record->source_course_fullname, 'shortname' => $shortname],
                    'metadata_counts' => $counts,
                    'hierarchy' => [
                        'institute' => $record->institute,
                        'program' => $record->program,
                        'batch' => $record->batch,
                        'semester' => $record->semester,
                        'specialization' => $record->specialization,
                    ],
                    'backup' => ['filename' => $filename],
                    'transfer' => ['protocol' => 'sftp'] + $transfer,
                ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $DB->update_record('course_migrator', [
                    'id' => $migrationid,
                    'source_snapshot' => $payload,
                    'destination_status' => 'pending',
                    'destination_message' => 'Recovery sent the existing backup. Waiting for Destination.',
                    'updated_at' => time(),
                ]);
                try {
                    $log->write('Step 4. SFTP upload completed. Submitting restore metadata over HTTPS.');
                    $result = destination_client::submit($payload)['response']['data'] ?? [];
                } catch (\Throwable $e) {
                    $DB->update_record('course_migrator', [
                        'id' => $migrationid,
                        'destination_status' => 'failed',
                        'destination_message' => $e->getMessage(),
                        'error_message' => $e->getMessage(),
                        'updated_at' => time(),
                    ]);
                    throw $e;
                }
                $verification = $result['verification'] ?? [];
                if (($result['transfer_id'] ?? null) !== $transfer['id']
                        || empty($verification['restore_completed'])
                        || empty($verification['course_exists'])) {
                    self::note($migrationid, 'Destination has not verified the recovered upload. Origin course retained.');
                    $log->write('Destination verification is pending. See the Origin report.');
                    return;
                }
                $restored = ['id' => $verification['courseid'] ?? 0] + ($result['course'] ?? []);
                if (empty($verification['success'])) {
                    self::record_unverified($migrationid, $restored, $verification['metadata_verification']['comparison'] ?? []);
                    $log->write('Destination restored the course. One or more verification checks failed.');
                    return;
                }
                self::complete($record, $restored);
                sftp_transport::cleanup_acknowledged($transfer['id'], $result);
                $log->write('Destination restore verified. Updated the Origin report.');
            } finally {
                if (is_file($localfile)) {
                    unlink($localfile);
                }
            }
        } catch (\Throwable $e) {
            self::note($migrationid, $e->getMessage());
            $log->write('Recovery failed (' . get_class($e) . '). See the verification message in the Origin report.');
        } finally {
            $lock->release();
            $log->write('Ad hoc recovery job ended.');
        }
    }

    private static function counts_match($first, $second): bool {
        if (!is_array($first) || !is_array($second)) {
            return false;
        }
        foreach (['enrolled_users', 'course_files', 'students_private_files', 'activities',
            'attendance_activities', 'attendance_sessions', 'feedback_activities'] as $key) {
            $count = filter_var($first[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($count === false || $count !== filter_var($second[$key] ?? null, FILTER_VALIDATE_INT)) {
                return false;
            }
        }
        return true;
    }

    public static function record_unverified(int $id, array $course, array $comparison): void {
        global $DB;

        if ((int)($course['id'] ?? 0) <= 1) {
            throw new \RuntimeException('Destination did not confirm a valid restored course ID.');
        }
        $differences = [];
        foreach ($comparison as $key => $counts) {
            if (empty($counts['match'])) {
                $differences[] = $key . ' (' . ($counts['source'] ?? 'unknown') . ' → '
                    . ($counts['destination'] ?? 'unknown') . ')';
            }
        }
        $DB->update_record('course_migrator', [
            'id' => $id,
            'destination_course_id' => $course['id'],
            'destination_course_fullname' => $course['fullname'] ?? null,
            'destination_course_shortname' => $course['shortname'] ?? null,
            'destination_status' => 'success',
            'destination_message' => 'Destination restored the course.',
            'verification_status' => 'failed',
            'verification_message' => 'Destination verification failed. Origin course retained.'
                . ($differences ? ' Differences (Origin → Destination): ' . implode(', ', $differences) . '.' : ''),
            'updated_at' => time(),
        ]);
    }

    private static function complete(\stdClass $record, array $course): void {
        global $DB;

        if ((int)($course['id'] ?? 0) <= 1) {
            throw new \RuntimeException('Destination did not confirm a valid restored course ID.');
        }
        $DB->update_record('course_migrator', [
            'id' => $record->id,
            'destination_course_id' => $course['id'],
            'destination_course_fullname' => $course['fullname'] ?? null,
            'destination_course_shortname' => $course['shortname'] ?? null,
            'destination_status' => 'success',
            'destination_message' => 'Destination restore confirmed by background recovery.',
            'verification_status' => 'success',
            'verification_message' => 'Destination verified the saved backup. Review the Origin course before cleanup.',
            'error_message' => null,
            'updated_at' => time(),
        ]);
    }

    private static function note(int $id, string $message): void {
        global $DB;
        $DB->update_record('course_migrator', [
            'id' => $id,
            'verification_message' => $message,
            'updated_at' => time(),
        ]);
    }
}
