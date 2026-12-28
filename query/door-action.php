<?php
/* ==========================================================================
   door-action.php  —  reads + writes for door.php (Management > Door Control).
   POST action=status|enrolled|add|rename|unlock|restart|settings|alerts|alerttest, returns JSON. Every action needs the `doorctl`
   right and the per-session token from door_csrf_token(); restart also needs `doorrst`, settings, alerts and alerttest also need `doorset`. Rules and the
   device conversation: includes/door-lib.php; who is alerted: includes/door-alert-lib.php.
   ========================================================================== */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
date_default_timezone_set("Asia/Manila");
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function door_out($code, array $body) { http_response_code($code); echo json_encode($body); exit; }

if (!isset($_SESSION['id']) || $_SESSION['id'] == "0") {
    door_out(401, ['status' => 'error', 'msg' => 'Your session has expired — please sign in again.']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    door_out(405, ['status' => 'error', 'msg' => 'POST only.']);
}

include 'w_conn.php';
require_once __DIR__ . '/../includes/door-alert-lib.php';   // and door-lib.php

try {
    $pdo = new PDO("mysql:host=$servername;dbname=$db;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    door_out(500, ['status' => 'error', 'msg' => 'Database unavailable.']);
}

if (!hash_equals(door_csrf_token(), (string) ($_POST['token'] ?? ''))) {
    door_out(419, ['status' => 'error', 'msg' => 'This page has expired — reload it and try again.']);
}
if (!door_can($pdo)) {
    door_out(403, ['status' => 'error', 'msg' => 'You do not have access to Door Control.']);
}
if (!door_ready($pdo)) {
    door_out(503, ['status' => 'error', 'msg' => 'This feature is not set up on this server yet (database update pending).']);
}

$action = (string) ($_POST['action'] ?? '');
$actor  = (string) $_SESSION['id'];
session_write_close();   // the device can take seconds to answer: don't hold up the person's other tabs

try {
    switch ($action) {
    case 'status':
        $device = door_status();
        // this look counts for the alerts too; sending can take seconds, so only after the answer has gone
        register_shutdown_function(function () use ($pdo, $device) {
            if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
            elseif (function_exists('litespeed_finish_request')) { @litespeed_finish_request(); }
            try { if (door_alert_ready($pdo)) { door_alert_observe($pdo, $device); } }
            catch (Throwable $e) { error_log('[wedo door alert] ' . $e->getMessage()); }
        });
        door_out(200, ['status' => 'ok', 'device' => $device, 'log' => door_log_rows($pdo)]);

    case 'enrolled':
        $r = door_enrolled();
        door_out($r['ok'] ? 200 : 422, ['status' => $r['ok'] ? 'ok' : 'error'] + $r);

    case 'add':
        $r = door_add($pdo, $actor, (string) ($_POST['userId'] ?? ''), (string) ($_POST['name'] ?? ''));
        door_out($r['ok'] ? 200 : 422, ['status' => $r['ok'] ? 'ok' : 'error', 'log' => door_log_rows($pdo)] + $r);

    case 'rename':
        $r = door_rename($pdo, $actor, (int) ($_POST['uid'] ?? 0), (string) ($_POST['userId'] ?? ''), (string) ($_POST['name'] ?? ''));
        door_out($r['ok'] ? 200 : 422, ['status' => $r['ok'] ? 'ok' : 'error', 'log' => door_log_rows($pdo)] + $r);

    case 'unlock':
        $r = door_unlock($pdo, $actor, (string) ($_POST['note'] ?? ''));
        door_out($r['ok'] ? 200 : 422, ['status' => $r['ok'] ? 'ok' : 'error', 'log' => door_log_rows($pdo)] + $r);

    case 'restart':
        if (!door_can_restart($pdo, $actor)) {
            door_out(403, ['status' => 'error', 'msg' => 'You do not have access to restart the device.']);
        }
        $r = door_restart($pdo, $actor);
        door_out($r['ok'] ? 200 : 422, ['status' => $r['ok'] ? 'ok' : 'error', 'log' => door_log_rows($pdo)] + $r);

    case 'settings':
        if (!door_can_settings($pdo, $actor)) {
            door_out(403, ['status' => 'error', 'msg' => 'You do not have access to change the device settings.']);
        }
        $r = door_settings_save($pdo, $actor, $_POST);
        door_out($r['ok'] ? 200 : 422, ['status' => $r['ok'] ? 'ok' : 'error', 'log' => door_log_rows($pdo)] + $r);

    case 'alerts':
    case 'alerttest':
        if (!door_can_settings($pdo, $actor)) {
            door_out(403, ['status' => 'error', 'msg' => 'You do not have access to change the door alerts.']);
        }
        if (!door_alert_ready($pdo)) {
            door_out(503, ['status' => 'error', 'msg' => 'Alerts are not set up on this server yet (database update pending).']);
        }
        if ($action === 'alerttest') {
            $r = door_alert_test($pdo, $actor);
        } else {
            $ids = json_decode((string) ($_POST['people'] ?? ''), true);
            if (!is_array($ids)) { door_out(422, ['status' => 'error', 'msg' => 'The list could not be read. Reload the page and try again.']); }
            $r = door_alert_save($pdo, $actor, $ids);
        }
        door_out($r['ok'] ? 200 : 422, ['status' => $r['ok'] ? 'ok' : 'error', 'log' => door_log_rows($pdo)] + $r);
    }
    door_out(400, ['status' => 'error', 'msg' => 'Unknown action.']);
} catch (Throwable $e) {
    error_log('[wedo door] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    door_out(500, ['status' => 'error', 'msg' => 'Something went wrong. Nothing was done. Try again.']);
}
