<?php
// English strings for Course Migrator Origin.

$string['pluginname'] = 'coursemigrator_origin';
$string['missingreceivetoken'] = 'Ask a site administrator to save a valid secret token in the Course Migrator Origin settings before starting a backup.';
$string['taskusercleanup'] = 'Course Migrator user cleanup';
$string['usercleanupdryrun'] = 'Run user cleanup in dry-run mode';
$string['usercleanupdryrun_desc'] = 'When enabled, the scheduled task reports eligible accounts without deleting them or changing cleanup statuses. Disable this setting to allow user deletion.';

$string['accessdenied'] = 'Access denied';
$string['coursemigrator_origin:manage'] = 'Manage course archival and view migration reports';
$string['directoraccessdenied'] = 'Only active Directors can access the Director Approval page.';
$string['entryaccessdenied'] = 'Course Archival is available to site administrators, Moodle managers, and active Directors.';
$string['managementaccessdenied'] = 'This page is for migration operators. Directors can access Director Approval and Migration Report.';
$string['migrationreport'] = 'Migration Report';
$string['reportstatus'] = 'Migration status';
$string['reportstatusall'] = 'All statuses';
$string['reportstatuspending'] = 'Pending';
$string['reportstatussuccess'] = 'Success';
$string['reportstatusskipped'] = 'Skipped';
$string['reportstatusfailed'] = 'Failed';
$string['reportstatuserror'] = 'Error';
$string['reportstatuserrors'] = 'Errors';
$string['reportstatusattention'] = 'Pending or errors';
$string['reportdatefrom'] = 'Created from';
$string['reportdateto'] = 'Created to';
$string['reportdateinvalid'] = 'Enter valid dates for the Created from and Created to filters.';
$string['reportdaterangeinvalid'] = 'The Created to date must be on or after the Created from date.';
$string['revokeapprovals'] = 'Revoke Selected Approvals';
$string['approvaltype'] = 'Approval type';
$string['approvedcategoriesandcourses'] = 'Approved categories and courses';
$string['approvedcategories'] = 'Approved categories';
$string['approvedindividualcourses'] = 'Individually approved courses';
$string['noapprovedcategories'] = 'There are no approved categories.';
$string['noapprovedcourses'] = 'There are no individually approved courses.';
$string['approvalcoverage'] = 'A category approval covers its descendants. The course list shows individual approvals.';
$string['approvalsbusy'] = 'Another Director is saving approvals. Please try again.';
$string['approvalsloadfailed'] = 'Could not load the approved categories and courses. Please try again.';
$string['revokeselect'] = 'Select at least one approval to revoke.';
$string['revokedcount'] = 'Revoked {$a} approval(s).';
$string['revokenone'] = 'The selected approvals are no longer active.';
$string['revokefailed'] = 'Could not revoke the selected approvals. Please try again.';
$string['approvalrefreshfailed'] = 'Reload this page to refresh the approval tree.';
$string['backtomigration'] = 'Back to Migration';
$string['printapprovalspdf'] = 'Print to PDF';

$string['receivetoken'] = 'Secret token';
$string['receivetoken_desc'] = 'Enter the shared token accepted by the R-LMS archive receiver. Use the eye icon to show or hide the token.';
$string['setupnoteheading'] = 'Setup note';
$string['setupnote'] = 'Save the R-LMS receiver secret token before sending course backups. If a token was previously set in backup.php, enter it here after upgrading.';
$string['overviewnote'] = 'Set the R-LMS receiver secret token in Settings before sending backups.';
$string['invalidreceivetoken'] = 'Enter the receiver token on a single line.';

$string['cronrunnowwarning'] = 'Browser task runner unavailable';
$string['cronrunnowwarning_desc'] = 'Moodle uses the PHP passthru function to launch scheduled tasks from the Run now button. The web PHP runtime does not provide this function. A server administrator can run the task with Moodle CLI or review the web PHP configuration.';

$string['processhelp'] = 'If you want to know more about this process or question first read this docs : <a href="https://drive.google.com/drive/folders/1X9lhv81lGm2sHeHkozCSNr0RYpl8B5DC?usp=sharing">Link (click here)</a>';
$string['migrationprocesshelp'] = 'If you want to know more about this process or question first read this docs : <a href="https://drive.google.com/drive/folders/1X9lhv81lGm2sHeHkozCSNr0RYpl8B5DC?usp=sharing" target="_blank" rel="noopener noreferrer">Link (click here)</a>';

$string['migrationrecoverytask'] = 'Queue pending Course Archival backups';
$string['destinationstatustask'] = 'Check Course Archival Destination status';
$string['verificationcleanuptask'] = 'Verify Course Archival restores and finish cleanup';

$string['sftpheading'] = 'Destination SFTP connection';
$string['sftpheading_desc'] = 'Use the SSH details confirmed by the Destination administrator. Saved values take precedence over legacy settings in Moodle config.php.';
$string['sftphost'] = 'SSH host';
$string['sftphost_desc'] = 'Hostname or IP address of the Destination SSH server.';
$string['sftpport'] = 'SSH port';
$string['sftpport_desc'] = 'Use 0 to use port 22 or the legacy configured port.';
$string['sftpusername'] = 'SSH username';
$string['sftpusername_desc'] = 'Dedicated SFTP account for this Origin.';
$string['sftpkeypath'] = 'Private key file path';
$string['sftpkeypath_desc'] = 'Absolute path outside the web root. The Moodle cron user must be able to read the file.';
$string['sftphostfingerprint'] = 'Destination SSH host fingerprint';
$string['sftphostfingerprint_desc'] = 'Verified OpenSSH SHA256 fingerprint of the Destination server host key.';
$string['sftpdirectory'] = 'Remote SFTP directory';
$string['sftpdirectory_desc'] = 'Absolute inbox path as seen by the SFTP account, for example /incoming.';
$string['sftptimeout'] = 'SFTP transfer timeout';
$string['sftptimeout_desc'] = 'Transfer timeout in seconds. Use 0 to use 3600 seconds or the legacy configured timeout.';
$string['sftphostkeyalgorithm'] = 'SSH host key algorithm';
$string['sftphostkeyalgorithm_desc'] = 'Optional algorithm matching the pinned host key.';
$string['sftppassphrase'] = 'SSH private key passphrase';
$string['sftppassphrase_desc'] = 'Optional passphrase for an encrypted private key. Moodle stores this value encrypted.';
$string['instituteshortname'] = 'Institute short name';
$string['instituteshortname_desc'] = 'Suffix used for a Destination shortname collision. Defaults to the existing configuration or the Moodle site short name.';
