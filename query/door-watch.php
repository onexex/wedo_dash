<?php
/* ==========================================================================
   door-watch.php  —  door device check, page-load fallback.

   POST (no body)  ->  204, then, after the answer has gone, the device is
                       checked if nothing else has lately (door_alert_due /
                       door_alert_check, includes/door-alert-lib.php)

   includes/wd-header.php asks for this (navigator.sendBeacon) when the cron job
   (tools/door-check.php) is not running. Any signed-in person's page may ask;
   nothing is returned, and the device is asked at most once every 10 minutes
   this way whoever asks how often.
   ========================================================================== */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
date_default_timezone_set("Asia/Manila");

if (!isset($_SESSION['id']) || $_SESSION['id'] == "0" || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(204);
    exit;
}
session_write_close();

include 'w_conn.php';
require_once __DIR__ . '/../includes/door-alert-lib.php';

// answer at once; the check carries on after the browser has moved on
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
    if (door_alert_due($pdo)) { door_alert_check($pdo); }
} catch (Throwable $e) {
    error_log('[wedo door alert] ' . $e->getMessage());
}
