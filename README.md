# Course Archival and Cleanup Manager Origin

`coursemigrator_origin` is a Moodle 4.0.6+ local plugin for institute LMS sites. The first migration attempt sends the MBZ and metadata in a single multipart HTTPS POST to the R-LMS receiver at `https://lmsarchive.siu.edu.in/local/coursemigrator/receive.php`. Moodle cron uses SFTP to recover eligible migrations from their saved backups.

## Install on an institute LMS

1. Upload the release ZIP under **Site administration → Plugins → Install plugins**, or copy `coursemigrator_origin` to `local/coursemigrator_origin` and run the standard Moodle upgrade.
2. Go to **Site administration → Plugins → Plugins overview** and choose **Settings** for `coursemigrator_origin`. Enter and save the **Secret token** accepted by the deployed receiver. Use the eye icon to show or hide the token. On an upgrade from a version that used a token in `backup.php`, enter it in Settings again.
3. Select **Course Archival & Cleanup Manager** from the Moodle custom menu. The common entry URL is `/local/coursemigrator_origin/index.php`.

Installation and upgrade add the menu entry to **Custom menu items**. Uninstall removes the plugin entry and preserves other menu items. Active Directors land on Director Approval and can open Migration Report in read-only mode. Director access takes precedence for accounts that also have management permissions. Other site administrators and Moodle managers land on Migration and can access its report. Other logged-in users see an access-denied message.

Installation creates missing migration and approval tables and reuses existing tables and records. For Moodle 4.0.6 compatibility, installation or upgrade renames the legacy approval table to `course_migrator_approval` when the new table is absent. The tables are retained on uninstall.

When switching from the standalone deployment, update links from `/attendance-report/coursemigrator/` and disable the old standalone cron entry. If you installed the earlier Origin plugin as `local_coursemigrator`, uninstall that Origin plugin before installing `local_coursemigrator_origin`. Moodle treats them as separate plugins.

## Approval review and revocation

On **Director Approval**, **Revoke Selected Approvals** opens a fresh list of active approvals. It opens on directly approved categories. Switch to **Individually approved courses** to revoke an individual course approval. Select the approvals in that dialog and confirm. A course can remain eligible through another approved category after its individual approval is revoked.

On **Migration**, **Approved categories and courses** opens a read-only view of both lists. **Print to PDF** opens the browser print dialog, where you can choose **Save as PDF**.

## Scheduled user cleanup

Moodle registers **Course Migrator user cleanup** automatically. The implementation is in `classes/task/user_cleanup_cron.php`. It runs daily at 12:05 AM in the Moodle server timezone through the standard Moodle cron. Find it under **Site administration → Server → Scheduled tasks**.

Each run appends timestamped entries to `logs/user_cleanup_cron.log` beside `public_html`. On layouts without a `public_html` ancestor, the task uses `logs` inside Moodle's data directory. The Moodle cron account needs write access to the log directory and file.

The scheduled task defaults to dry-run mode. Review its output before disabling **Run user cleanup in dry-run mode** to allow account deletion. Live cleanup protects site administrators and rechecks for active enrolments immediately before deletion. Moodle's account deletion API removes core account data and files stored in the user context. Origin checks the deleted account's Private files area and removes any remaining entries through Moodle's File API. Moodle's Data privacy workflow handles additional plugin data according to the site's settings and retention rules. [Moodle data privacy](https://docs.moodle.org/405/en/Data_privacy)

The user cleanup task handles Pending and earlier Skipped records after backup, restore, verification, course cleanup and Recycle Bin cleanup all succeed. A live check with no eligible users completes the User Cleanup stage.

### Running cleanup manually

Moodle 4.0.6 uses PHP `passthru()` to start its CLI runner from the browser **Run now** button. If the browser reports `Call to undefined function core\task\passthru()`, check `disable_functions` in **Site administration → Server → PHP info**. The hosting administrator controls whether that function is available to web PHP.

With server access, run the following from the Moodle directory as the same OS user that runs Moodle cron. Confirm the plugin is in dry-run mode if you only want to test it.

```sh
php admin/cli/scheduled_task.php --execute='\local_coursemigrator_origin\task\user_cleanup_cron'
```

The regular Moodle CLI cron does not use the browser launcher. Check the task's **Last run** and **Logs** in Scheduled tasks to verify execution.

## SFTP migration setup

Origin uses bundled phpseclib 4.0.4 and requires 64-bit PHP 8.1 or later on a Moodle version that supports that PHP runtime. Open the plugin's **Settings** under **Site administration → Plugins → Plugins overview**. Enter the SSH host, port, username, private key file path, verified Destination SSH host fingerprint, and remote SFTP directory. The timeout, host key algorithm, encrypted key passphrase, and institute short name are optional. Store the private key outside the web root and make it readable by the Moodle cron account.

Saved connection settings take precedence over the legacy Moodle configuration. Blank settings fall back to existing config.php values when present. Use Destination v1.1.8 or later for both transports, current restore verification and retained archive confirmation. The Origin HTTPS token must match the Destination shared Origin authentication token. The SFTP directory must resolve to the Destination receiver's inbox at `/data/temp`.

- Origin uploads a uniquely named `<id>.part` file to its SFTP inbox and renames it to `<id>.mbz` after checking the remote byte count.
- The existing HTTPS endpoint receives an `application/x-www-form-urlencoded` POST containing only the `metadata` JSON field. The current HTTPS authentication header and course metadata are retained. The JSON includes `transfer` with `protocol: "sftp"`, `id` (32 lowercase hex characters), `size` (bytes), and `sha256` (64 lowercase hex characters).
- Destination validates the transfer ID, file size and checksum. If an SFTP metadata response is lost and Destination has no receipt, Origin can submit the same saved metadata with the same transfer ID.
- Destination performs the restore within the HTTPS request for both transports. The first attempt also uploads the MBZ within that request, so the Destination upload limit, PHP runtime and gateway timeouts can affect it.

## Migration page and scheduled recovery

On `migration.php`, **Backup Selected Courses** starts each approved course immediately. The page displays the outcome for each selected course. Origin retains the source course until Destination confirms the restore and the required metadata counts match.

Starting with Origin v1.4.7 and Destination v1.1.9, verification uses six counts: enrolled users, course files, activities, attendance activities, attendance sessions, and feedback activities. Account Private files are outside the standard course MBZ and are omitted from new backup metadata, Source Course Statistics, and the CSV statistics column. The upgrade preserves existing backup snapshots and report records. If cron rechecks an earlier restore, it uses the six course counts and updates the status normally.

In **Migration Report**, use **Migration status** to filter on Pending, Success, Skipped, Failed or Error in any stage. The combined options show Failed or Error, or Pending, Failed or Error. **Created from** and **Created to** filter by the migration record's creation date in your Moodle timezone. Either date can be left blank, and the selected dates are inclusive. The report shows 30 records per page and applies the same filters to CSV export. Click the ID under **Destination Course** to open the course on LMS Archive.

Origin stores the file transfer method in `course_migrator.transfer_method` (`https` or `sftp`). HTTPS POST is the default. If cron starts an eligible SFTP fallback, Origin records SFTP. Once Destination confirms the exact restore receipt, the field records the method used for that backup. The upgrade identifies older SFTP records from saved transfer descriptors. Older records without that evidence keep the HTTPS default.

Moodle registers the following recovery tasks under **Site administration → Server → Scheduled tasks**. They scan every five minutes by default and queue independent ad hoc jobs for individual courses.

1. **Queue pending Course Archival backups** resumes pending or failed backups that have no saved MBZ. Its per-course workers recheck Director approval and the requester's permissions before collecting statistics and saving the Moodle backup.
2. **Check Course Archival Destination status** checks for a matching restore only after the backup succeeds. It records confirmed restores and queues a separate SFTP transfer job when a retry is eligible. That job rechecks Destination and reuses the saved MBZ. A recent HTTPS timeout with no matching receipt gets a one-hour reconciliation window. A pending restore, an ambiguous receipt or a different completed backup stays in the report for reconciliation or review.
3. **Verify Course Archival restores and finish cleanup** runs only after backup and Destination restore both succeed. It checks the restored course ID and the six counts against those saved with the backup. Origin accepts a Private files difference reported by an older Destination when it is the sole difference and the six saved counts are confirmed. SFTP recovery still requires a matching transfer and confirmation of the retained archive before clearing staging and proceeding to Origin course and Recycle Bin cleanup.
4. **Course Migrator user cleanup** stays on its separate daily schedule and handles user accounts.

The migration preview, new backups, and recovery recounts use the same Source Course Statistics query, which excludes `assignfeedback_editpdf/partial`. Starting with Origin v1.4.9, the verification task can reconcile an earlier restore with a course-file count mismatch. It checks the matching Destination receipt, confirms the surplus equals the count of Origin intermediate assignment PDFs that predate the backup, and recounts Origin statistics. The recount must match the restored file count and preserve the other five saved counts. Origin records the verification result and keeps the original backup statistics as history. A successful recheck can proceed to the usual cleanup of the Origin course. It uses the existing Destination restore and requires no upload or restore request.

The browser and cron jobs use a per-course lock. Courses advance by their own recorded statuses, so one course's failure does not block another. Existing queued backup and Destination jobs are picked up after the upgrade. Recovery activity is available in Moodle task logs and in `logs/migration_recovery_cron.log` beside `public_html` or under Moodle's data directory.

## Troubleshooting recovery and file verification

- **Source course or approval.** An approved course can be archived while hidden or under a hidden category. If the source course exists, check its individual approval or its current category path in Director Approval. A course moved out of an approved branch needs an approval that covers its new location.
- **Ambiguous receipt.** With Origin v1.4.10 and Destination v1.1.11, the status task sends the saved shortname and category hierarchy for the backup. If Destination can identify one matching restored course with consistent receipt data, Origin confirms the Destination stage after checking the saved source statistics. The verification task then checks the actual restored statistics as usual. If ambiguity remains, compare the receipts and confirm which restore and archived MBZ are valid.
- **Different backup.** With Origin v1.4.11 and Destination v1.1.12, Destination can confirm a restore linked to another receipt for the same Origin course if the shortname, full category path and retained archive agree. Origin also checks the saved source statistics before advancing to verification. For either receipt conflict, if Destination confirms the shortname is free and a matching restore is idle, Origin can resend the saved MBZ once over SFTP. If the submission is interrupted, it can replay the same transfer ID while Destination has no receipt for it. Occupied shortnames and unresolved receipt conflicts remain available for review.
- **Course files.** This is a count of Moodle database records in the course context and its descendants. Both sites exclude directory placeholders, `backup/course`, and the Assign PDF feedback areas `combined` and `pages`. Starting with Origin v1.4.8 and Destination v1.1.10, the queries also exclude `assignfeedback_editpdf/partial`, an intermediate PDF area omitted from standard course backups. They still count `readonlypages` and original submission files. The new Origin rule applies when collecting statistics for a new backup. Earlier backups keep their saved expected counts. Compare the grouped counts below with `files.xml` inside the saved MBZ to distinguish files missing at backup from files missing after restore.
- **Moodle Private files.** Older verification messages may still list a Private files mismatch. Scheduled user cleanup removes account Private files when an eligible account is deleted. [Moodle Private files](https://docs.moodle.org/405/en/Private_files)

Run this read-only comparison on both sites. Use each site's Moodle table prefix and the local course ID on each site.

```sql
SET @course_id = 123;

SELECT f.component, f.filearea, COUNT(*) AS file_count
FROM mdl_context root
JOIN mdl_context ctx
  ON ctx.id = root.id OR ctx.path LIKE CONCAT(root.path, '/%')
JOIN mdl_files f ON f.contextid = ctx.id
WHERE root.contextlevel = 50
  AND root.instanceid = @course_id
  AND f.filename <> '.'
  AND NOT (f.component = 'assignfeedback_editpdf' AND f.filearea IN ('combined', 'pages', 'partial'))
  AND NOT (f.component = 'backup' AND f.filearea = 'course')
GROUP BY f.component, f.filearea
ORDER BY f.component, f.filearea;
```
