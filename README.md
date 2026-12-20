# Course Archival and Cleanup Manager Origin

`coursemigrator_origin` is a Moodle 4.0.6+ local plugin for institute LMS sites. It sends Moodle backups over SFTP and posts migration metadata to the R-LMS receiver at `https://lmsarchive.siu.edu.in/local/coursemigrator/receive.php`.

## Install on an institute LMS

1. Upload the release ZIP under **Site administration → Plugins → Install plugins**, or copy `coursemigrator_origin` to `local/coursemigrator_origin` and run the standard Moodle upgrade.
2. Go to **Site administration → Plugins → Plugins overview** and choose **Settings** for `coursemigrator_origin`. Enter and save the **Secret token** accepted by the deployed receiver. Use the eye icon to show or hide the token. On an upgrade from a version that used a token in `backup.php`, enter it in Settings again.
3. Select **Course Archival & Cleanup Manager** from the Moodle custom menu. The common entry URL is `/local/coursemigrator_origin/index.php`.

Installation and upgrade add the menu entry to **Custom menu items**. Uninstall removes the plugin entry and preserves other menu items. Active Directors land on Director Approval and can open Migration Report in read-only mode. Director access takes precedence for accounts that also have management permissions. Other site administrators and Moodle managers land on Migration and can access its report. Other logged-in users see an access-denied message.

Installation creates missing migration and approval tables and reuses existing tables and records. For Moodle 4.0.6 compatibility, installation or upgrade renames the legacy approval table to `course_migrator_approval` when the new table is absent. The tables are retained on uninstall.

When switching from the standalone deployment, update links from `/attendance-report/coursemigrator/` and disable the old standalone cron entry. If you installed the earlier Origin plugin as `local_coursemigrator`, uninstall that Origin plugin before installing `local_coursemigrator_origin`. Moodle treats them as separate plugins.

## Scheduled user cleanup

Moodle registers **Course Migrator user cleanup** automatically. The implementation is in `classes/task/user_cleanup_cron.php`. It runs daily at 12:05 AM in the Moodle server timezone through the standard Moodle cron. Find it under **Site administration → Server → Scheduled tasks**.

Each run appends timestamped entries to `logs/user_cleanup_cron.log` beside `public_html`. On layouts without a `public_html` ancestor, the task uses `logs` inside Moodle's data directory. The Moodle cron account needs write access to the log directory and file.

The new scheduled task starts in dry-run mode. Review its output before disabling **Run user cleanup in dry-run mode** to allow account deletion.

### Running cleanup manually

Moodle 4.0.6 uses PHP `passthru()` to start its CLI runner from the browser **Run now** button. If the browser reports `Call to undefined function core\task\passthru()`, check `disable_functions` in **Site administration → Server → PHP info**. The hosting administrator controls whether that function is available to web PHP.

With server access, run the following from the Moodle directory as the same OS user that runs Moodle cron. Confirm the plugin is in dry-run mode if you only want to test it.

```sh
php admin/cli/scheduled_task.php --execute='\local_coursemigrator_origin\task\user_cleanup_cron'
```

The regular Moodle CLI cron does not use the browser launcher. Check the task's **Last run** and **Logs** in Scheduled tasks to verify execution.

## SFTP migration setup

Origin uses bundled phpseclib 4.0.4 and requires 64-bit PHP 8.1 or later on a Moodle version that supports that PHP runtime. Open the plugin's **Settings** under **Site administration → Plugins → Plugins overview**. Enter the SSH host, port, username, private key file path, verified Destination SSH host fingerprint, and remote SFTP directory. The timeout, host key algorithm, encrypted key passphrase, and institute short name are optional. Store the private key outside the web root and make it readable by the Moodle cron account.

Saved connection settings take precedence over the legacy Moodle configuration. Blank settings fall back to existing config.php values when present. Destination v1.1.3 supports both SFTP and the reconciliation endpoint. Configure its per-Origin mapping with the matching Origin URL, HTTPS token, and server-side inbox path before running migrations.

- Origin uploads a uniquely named `<id>.part` file to its SFTP inbox and renames it to `<id>.mbz` after checking the remote byte count.
- The existing HTTPS endpoint receives an `application/x-www-form-urlencoded` POST containing only the `metadata` JSON field. The current HTTPS authentication header and course metadata are retained. The JSON includes `transfer` with `protocol: "sftp"`, `id` (32 lowercase hex characters), `size` (bytes), and `sha256` (64 lowercase hex characters).
- Destination must map the authenticated Origin to its own inbox. Resolve the path from that inbox and validated ID, check the file size and SHA-256 digest, and make repeat requests for the same ID idempotent. Return the existing verification result and echo the accepted ID in `data.transfer_id`. Origin requires that matching ID and successful restore verification before cleanup.
- A failed or interrupted transfer can leave a staging file behind. Destination should retain completed files when a response might have been lost and expire abandoned staging files according to its operational policy. Upload and restore are still part of the synchronous migration flow. FPM, web server and proxy timeouts can still affect the request.

## Background migration and recovery

Course selection queues one Moodle ad hoc task per approved course for the next 12:05 AM in Moodle's server timezone. Moodle cron processes the queue after it becomes due. Backup, recovery and user cleanup share an Origin lock so their work cannot overlap. The persistent migration log is logs/migration_recovery_cron.log beside public_html or under Moodle's data directory.

**Recover course migrations** runs daily at 12:05 AM. It queues eligible pending and failed backups without a saved file or transfer, including a backup that failed before creation because an SFTP setting was missing. Fix the settings and leave the course queued for the next recovery run. Existing queued jobs are reused. The task rechecks course approval and requester permissions before creating the backup. User cleanup has its own scheduled task at the same time.

For a saved backup with a pending or failed Destination status, the worker first checks the Destination receipt. It updates Origin when Destination verifies the matching backup and saved counts. Missing-file errors can reuse the saved backup. A shortname collision can retry with the institute short name appended on Destination. A verification failure, incomplete receipt, or uncertain restore remains available for review when Destination cannot confirm the outcome. Recovery retains the Origin course and avoids starting another restore when the previous outcome is uncertain.

A confirmed restore appears as Destination success even when verification fails. The nightly scan continues checking that receipt and reports count differences. Once Destination confirms verification and the retained archive, Origin removes only that transfer's completed staging file over SFTP. Cleanup errors appear in Moodle task logs.

First backup attempts take priority over failed backup retries and saved-backup recovery. A recovery job that encounters a queued first attempt defers through Moodle's retry mechanism. The scheduled scan preserves the due time of a job that is already queued. Moodle's class-wide ad hoc runner executes due jobs, so a future job can still appear in the task list while Run all reports no tasks to run.
