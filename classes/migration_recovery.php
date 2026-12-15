<?php
// Reconcile or resend a saved Origin backup without creating a new backup.

namespace local_coursemigrator_origin;

defined('MOODLE_INTERNAL') || die();

final class migration_recovery {
    public static function kind(\stdClass $record): string {
        $error = strtolower((string)($record->error_message ?: $record->destination_message));
        if ($record->destination_status === 'pending' || preg_match('/http (?:code: |code )?504|gateway timeout|timed out/', $error)) {
            return 'reconcile';
        }
        if (strpos($error, 'mbz file is missing') !== false || strpos($error, 'completed sftp backup is missing') !== false) {
            return 'missing';
        }
        if (strpos($error, 'already exists on the destination') !== false
                && strpos($error, 'shortname') !== false) {
            return 'duplicate';
        }
        return '';
    }

    public static function run(int $migrationid): void {
        global $CFG, $DB, $SITE;

        $record = $DB->get_record('course_migrator', ['id' => $migrationid]);
        if (!$record) {
            return;
        }
        $lock = migration_queue::lock((int)$record->source_course_id);
        if (!$lock) {
            throw new \RuntimeException('Course is being migrated by another task.');
        }

        try {
            $record = $DB->get_record('course_migrator', ['id' => $migrationid], '*', MUST_EXIST);
            $kind = self::kind($record);
            if ($kind === '' || $record->backup_status !== 'success' || $record->destination_status === 'success'
                    || empty($record->mbz_filename)) {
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

            $status = destination_client::status([
                'source_url' => $CFG->wwwroot,
                'source_course_id' => (int)$record->source_course_id,
                'filename' => $record->mbz_filename,
                'transfer_id' => $transferid,
            ]);
            if (($status['state'] ?? '') === 'verified') {
                if (!self::counts_match($counts, $status['source_counts'] ?? null)) {
                    throw new \RuntimeException('Destination verified a different source statistics snapshot.');
                }
                self::complete($record, $status['course'] ?? []);
                return;
            }
            $state = $status['state'] ?? '';
            // A stale pending record with no submitted transfer can safely reuse its saved backup.
            $unsent = $record->destination_status === 'pending' && $transferid === '' && $state === 'not_found'
                && (int)$record->updated_at < time() - HOURSECS;
            if (($kind === 'reconcile' && !$unsent) || !in_array($state, ['not_found', 'failed'], true)) {
                self::note($migrationid, 'Destination reconciliation: ' . ($status['state'] ?? 'unknown')
                    . '. No new upload or restore was started.');
                return;
            }

            if ($DB->record_exists('course_migrator', [
                'source_course_id' => $record->source_course_id,
                'destination_status' => 'success',
            ])) {
                self::note($migrationid, 'A different Origin migration already restored this course. Review the report.');
                return;
            }

            $course = $DB->get_record('course', ['id' => $record->source_course_id], 'id,category');
            if (!$course || !migration_queue::approved($course)) {
                throw new \RuntimeException('The original course is unavailable or its approval was revoked.');
            }
            $shortname = $record->source_course_shortname;
            if ($kind === 'duplicate') {
                $suffix = trim((string)($CFG->local_coursemigrator_origin_institute_shortname ?? $SITE->shortname));
                if ($suffix === '') {
                    throw new \RuntimeException('Set the institute short name before retrying a duplicate course.');
                }
                $suffix = '-' . \core_text::substr($suffix, 0, 50);
                // The repeated collision needs review after applying the suffix once.
                $shortname = \core_text::substr($shortname, 0, 255 - \core_text::strlen($suffix)) . $suffix;
                if (($snapshot['course']['shortname'] ?? null) === $shortname) {
                    self::note($migrationid, 'The suffixed shortname is already in use. Review the Destination course.');
                    return;
                }
            }

            $filename = $record->mbz_filename;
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
                $transport = new sftp_transport($CFG->local_coursemigrator_origin_sftp ?? []);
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
                        || empty($verification['success']) || empty($verification['restore_completed'])
                        || empty($verification['course_exists'])) {
                    self::note($migrationid, 'Destination has not verified the recovered upload. Origin course retained.');
                    return;
                }
                self::complete($record, ($result['course'] ?? []) + ['id' => $verification['courseid'] ?? 0]);
            } finally {
                if (is_file($localfile)) {
                    unlink($localfile);
                }
            }
        } catch (\Throwable $e) {
            self::note($migrationid, $e->getMessage());
            mtrace('Migration ' . $migrationid . ': ' . $e->getMessage());
        } finally {
            $lock->release();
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
