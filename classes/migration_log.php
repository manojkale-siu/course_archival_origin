<?php
// Record background migration decisions in Moodle and in a private log.

namespace local_coursemigrator_origin;

defined('MOODLE_INTERNAL') || die();

final class migration_log {
    private ?string $file = null;
    private string $context;

    public function __construct(string $context) {
        global $CFG;

        $this->context = $context;
        $root = realpath($CFG->dirroot);
        $directory = $CFG->dataroot . '/logs';
        for ($path = $root; $path && dirname($path) !== $path; $path = dirname($path)) {
            if (strcasecmp(basename($path), 'public_html') === 0) {
                $directory = dirname($path) . '/logs';
                $root = $path;
                break;
            }
        }
        if ($root && (is_dir($directory) || @mkdir($directory, 0700, true) || is_dir($directory))) {
            $resolved = realpath($directory);
            if ($resolved && stripos($resolved . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR) !== 0) {
                $this->file = $resolved . DIRECTORY_SEPARATOR . 'migration_recovery_cron.log';
            }
        }
        if ($this->file === null) {
            mtrace('Recovery log directory unavailable. Messages will appear in Moodle task logs.');
        }
    }

    public function write(string $message): void {
        $message = '[' . $this->context . '] ' . str_replace(["\r", "\n"], ' ', $message);
        mtrace($message);
        if ($this->file !== null) {
            $line = date('c') . ' ' . $message . PHP_EOL;
            if (is_link($this->file) || @file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
                mtrace('Could not append to the recovery log. Messages will appear in Moodle task logs.');
                $this->file = null;
            }
        }
    }
}
