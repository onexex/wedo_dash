<?php
/* ==========================================================================
   dbbackup-auto.php  —  the daily database backup, page-load fallback.

   POST (no body)  ->  204, then, after the answer has gone, today's automatic
                       backup if it is due (dbb_auto_run, includes/db-backup-lib.php)

   includes/wd-header.php asks for this (navigator.sendBeacon) on the first page
   load after dbb_auto_hour() when the daily backup is switched on and not yet
   made today, i.e. when the cron job (tools/dbbackup-daily.php) did not run.
   Any signed-in person's page may ask; nothing is returned, and dbb_auto_run()
   makes the backup at most once a day whoever asks how often.
   ========================================================================== */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
date_default_timezone_set("Asia/Manila");

if (!isset($_SESSION['id']) || $_SESSION['id'] == "0" || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(204);
    exit;
}
session_write_close();

include 'w_conn.php';
require_once __DIR__ . '/../includes/db-backup-lib.php';

if (!dbb_auto_due(dbb_settings())) { http_response_code(204); exit; }

// answer at once; the backup carries on after the browser has moved on
@set_time_limit(0);
@ignore_user_abort(true);
http_response_code(204);
header('Content-Length: 0');
header('Connection: close');
while (ob_get_level() > 0) { ob_end_flush(); }
flush();
if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
elseif (function_exists('litespeed_finish_request')) { @litespeed_finish_request(); }

try {
    $pdo = new PDO("mysql:host=$servername;dbname=$db;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    dbb_auto_run($pdo, ['host' => $servername, 'user' => $username, 'pass' => $password, 'name' => $db], 'page');
} catch (Throwable $e) {
    error_log('[wedo backup auto] ' . $e->getMessage());
}
