<?php
/* ==========================================================================
   dbbackup-daily.php  —  the daily automatic database backup (Database Backup),
   and the upload to Google Drive of any backup not there yet. Run by cron once
   a day; see tools/dbbackup-gdrive.md for the cPanel line.

     php tools/dbbackup-daily.php           make today's backup (if switched on), then upload
     php tools/dbbackup-daily.php --upload  only upload what is not on Google Drive yet

   Safe to run more than once: a day that is already backed up is skipped. The
   daily backup is switched on and off on the Database Backup page. If this never
   runs, the first page load after 1:00 AM makes the backup instead
   (includes/wd-header.php). Command line only.
   ========================================================================== */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('Asia/Manila');

require dirname(__DIR__) . '/w_conn.php';
require_once dirname(__DIR__) . '/includes/gdrive-lib.php';

try {
    $pdo = new PDO("mysql:host=$servername;dbname=$db;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}

$stamp = date('Y-m-d H:i');
$fail  = false;
$done  = ['uploaded' => [], 'failed' => []];   // what the daily run already uploaded
if (!in_array('--upload', $argv, true)) {
    $r = dbb_auto_run($pdo, ['host' => $servername, 'user' => $username, 'pass' => $password, 'name' => $db], 'cron');
    switch ($r['status']) {
        case 'made':   echo "$stamp  backup made: {$r['file']}\n"; $done = ($r['drive'] ?? []) + $done; break;
        case 'done':   echo "$stamp  today's backup was already made\n"; break;
        case 'busy':   echo "$stamp  another run is making the backup right now\n"; break;
        case 'off':    echo "$stamp  the daily backup is switched off (Database Backup page)\n"; break;
        case 'failed': fwrite(STDERR, "$stamp  backup FAILED" . ($r['file'] ? ": {$r['file']}" : '') . "\n"); $fail = true; break;
    }
}

$s = gdr_sync($pdo);   // whatever is still waiting, manual backups the page could not upload included
if ($s['status'] === 'ok' || $s['status'] === 'busy') {
    $s['uploaded'] = array_merge($done['uploaded'], $s['uploaded']);
    $s['failed']   = $done['failed'] + $s['failed'];
}
switch ($s['status']) {
    case 'off':  echo "$stamp  Google Drive: not connected\n"; break;
    case 'busy': echo "$stamp  Google Drive: another upload is running\n"; break;
    case 'auth': fwrite(STDERR, "$stamp  Google Drive: {$s['msg']}\n"); $fail = true; break;
    case 'ok':
        foreach ($s['uploaded'] as $n) { echo "$stamp  Google Drive: uploaded $n\n"; }
        foreach ($s['failed'] as $n => $why) { fwrite(STDERR, "$stamp  Google Drive: FAILED $n — $why\n"); $fail = true; }
        if ($s['msg'] !== '') { fwrite(STDERR, "$stamp  Google Drive: {$s['msg']}\n"); $fail = true; }
        if (!$s['uploaded'] && !$s['failed'] && $s['msg'] === '') { echo "$stamp  Google Drive: nothing to upload\n"; }
        break;
}
exit($fail ? 1 : 0);
