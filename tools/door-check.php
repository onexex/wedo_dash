<?php
/* ==========================================================================
   door-check.php  —  is the office biometric reachable, and does it still take
   WeDo's Comm Key? If not, the people chosen in Door Control > Alerts get a
   phone notification (includes/door-alert-lib.php). Run by cron every 5
   minutes; see tools/door-check.md for the cPanel line.

     php tools/door-check.php

   Only asks the device who it is: never unlocks or changes anything. If this
   never runs, WeDo's own pages check every 10 minutes while someone has one
   open (query/door-watch.php). Command line only.
   ========================================================================== */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('Asia/Manila');

require dirname(__DIR__) . '/w_conn.php';
require_once dirname(__DIR__) . '/includes/door-alert-lib.php';

try {
    $pdo = new PDO("mysql:host=$servername;dbname=$db;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    fwrite(STDERR, "Could not connect to the database.\n");
    exit(1);
}

$r = door_alert_check($pdo);
$stamp = date('Y-m-d H:i');
switch ($r['status']) {
    case 'off':
        fwrite(STDERR, "$stamp  door alerts are not set up here: run sql/2026-12-28-add-door-alerts.sql\n");
        exit(1);
    case 'unset':  echo "$stamp  no door device is set up on this server\n"; break;
    case 'nobody': echo "$stamp  nobody is chosen in Door Control > Alerts, so the device was not checked\n"; break;
    case 'checked':
        $did = ['none' => '', 'waiting' => ', alert if it is still down at the next check', 'alert' => ', ALERT SENT', 'reminder' => ', reminder sent',
                'recovered' => ', "working again" sent', 'unsent' => ', alert NOT sent: no phone could be reached', 'busy' => ', another check is running'][$r['did']] ?? '';
        echo "$stamp  {$r['state']}$did\n";
        break;
}
exit(0);
