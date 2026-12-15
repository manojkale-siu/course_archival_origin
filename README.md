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

Moodle registers **Course Migrator user cleanup** automatically. The implementation is in `classes/task/user_cleanup_cron.php`. It runs daily at 11:00 AM in the Moodle server timezone through the standard Moodle cron. Find it under **Site administration → Server → Scheduled tasks**.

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

Origin uses bundled phpseclib 4.0.4 for file transfer. The Origin web runtime must use 64-bit PHP 8.1 or later on a Moodle version that supports that PHP runtime. Configure the following in the Origin Moodle `config.php` before its `lib/setup.php` include. Use the dedicated institute account, keep the private key outside the web root, and obtain the Destination host-key fingerprint from the server administrator.

```php
$CFG->local_coursemigrator_origin_sftp = [
    'host' => 'ARCHIVE_SSH_HOST',
    'port' => 22,
    'username' => 'INSTITUTE_SFTP_ACCOUNT',
    'keypath' => '/private/path/to/origin_sftp_key',
    'hostfingerprint' => 'SHA256:REPLACE_WITH_VERIFIED_OPENSSH_FINGERPRINT',
    'directory' => '/incoming',
    'timeout' => 3600,
    // Optional if the supplied fingerprint belongs to a specific host key type.
    // 'hostkeyalgorithm' => 'ecdsa-sha2-nistp256',
    // Optional for an encrypted private key. Read the passphrase from a server-side secret.
    // 'passphrase' => getenv('COURSEMIGRATOR_SFTP_PASSPHRASE'),
];
```

**Deployment dependency.** The checked-in Destination receiver only supports multipart uploads. Deploy a Destination receiver that implements this contract before installing this Origin version for migrations.

- Origin uploads a uniquely named `<id>.part` file to its SFTP inbox and renames it to `<id>.mbz` after checking the remote byte count.
- The existing HTTPS endpoint receives an `application/x-www-form-urlencoded` POST containing only the `metadata` JSON field. The current HTTPS authentication header and course metadata are retained. The JSON includes `transfer` with `protocol: "sftp"`, `id` (32 lowercase hex characters), `size` (bytes), and `sha256` (64 lowercase hex characters).
- Destination must map the authenticated Origin to its own inbox. Resolve the path from that inbox and validated ID, check the file size and SHA-256 digest, and make repeat requests for the same ID idempotent. Return the existing verification result and echo the accepted ID in `data.transfer_id`. Origin requires that matching ID and successful restore verification before cleanup.
- A failed or interrupted transfer can leave a staging file behind. Destination should retain completed files when a response might have been lost and expire abandoned staging files according to its operational policy. Upload and restore are still part of the synchronous migration flow. FPM, web server and proxy timeouts can still affect the request.

## Background migration and recovery

Course selection queues one Moodle ad hoc task per approved course. The task collects statistics and runs the existing backup, transfer and cleanup flow under the requesting user's permissions. Check **Migration Report** for progress.

**Recover course migrations** runs daily at 11:00 AM in Moodle's server timezone and queues up to 20 saved-backup recovery jobs per run. It also resumes up to 20 approved backups that have been pending for over an hour and have no existing backup, transfer or queued job. The task uses the saved requester when available. Legacy pending rows without a requester are checked under the cron administrator. User cleanup has its own scheduled task. Missing-file errors use the recorded Moodle backup. A shortname collision retries with the institute shortname appended on Destination only. Origin uses the Moodle site shortname unless you set `$CFG->local_coursemigrator_origin_institute_shortname` in its configuration.

A 504 or connection timeout triggers an authenticated status check with Destination. The task updates Origin when Destination verifies the matching restore. It does not resend a timed-out upload with an unknown outcome or delete an Origin course as part of recovery. The report records unresolved cases for review. Deploy the Destination status endpoint first and use the same Origin mapping and HTTPS token as for SFTP transfers.
