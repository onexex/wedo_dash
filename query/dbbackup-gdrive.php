<?php
/* ==========================================================================
   dbbackup-gdrive.php  —  Maintenance > Database Backup: Google Drive and the
   daily backup switch.

   POST token=<dbb_csrf_token()> do=connect       -> Google's sign-in page
   GET  code=… state=…  (or error=…)              -> back from Google: save the connection
   POST token=…  do=disconnect                    -> forget it (files on Drive stay)
   POST token=…  do=auto  on=1|0                  -> the daily backup on / off
   POST token=…  do=sync                          -> JSON: upload what is not on Drive yet

   Gated by the `dbbackup` access right. connect / disconnect / auto and the
   return from Google go back to dbbackup.php with a message (session flash).
   This exact address must be an authorized redirect URI of the OAuth client
   (includes/gdrive-lib.php, tools/dbbackup-gdrive.md).
   ========================================================================== */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
date_default_timezone_set("Asia/Manila");

function dbg_back(string $kind, string $msg): void
{
    $_SESSION['dbb_flash'] = [$kind, $msg];
    header('Location: ../dbbackup.php');
    exit;
}

function dbg_json(int $code, array $data): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

$isSync = ($_POST['do'] ?? '') === 'sync';
if (!isset($_SESSION['id']) || $_SESSION['id'] == "0") {
    if ($isSync) { dbg_json(401, ['ok' => false, 'msg' => 'Your session has expired — please sign in again.']); }
    header('Location: ../login.php');
    exit;
}

include 'w_conn.php';
require_once __DIR__ . '/../includes/gdrive-lib.php';

try {
    $pdo = new PDO("mysql:host=$servername;dbname=$db;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    if ($isSync) { dbg_json(500, ['ok' => false, 'msg' => 'Database unavailable.']); }
    http_response_code(500); exit('Database unavailable.');
}

$me = (string) $_SESSION['id'];
if (!dbb_can_backup($pdo, $me)) {
    if ($isSync) { dbg_json(403, ['ok' => false, 'msg' => 'You do not have access to Database Backup.']); }
    header('Location: ../404?');
    exit;
}

/* ---- back from Google's sign-in page ---- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $state = (string) ($_GET['state'] ?? '');
    $want  = (string) ($_SESSION['gdr_state'] ?? '');
    unset($_SESSION['gdr_state']);
    if ($want === '' || !hash_equals($want, $state)) {
        dbg_back('err', 'That Google sign-in had expired or did not start here. Click Connect Google Drive again.');
    }
    if (isset($_GET['error'])) {
        dbg_back('err', $_GET['error'] === 'access_denied'
            ? 'Google Drive was not connected: access was not allowed on Google\'s page.'
            : 'Google Drive was not connected (' . preg_replace('/[^a-z_]/', '', (string) $_GET['error']) . ').');
    }
    $code = (string) ($_GET['code'] ?? '');
    if ($code === '') { dbg_back('err', 'Google did not send a sign-in code. Try again.'); }
    $r = gdr_connect($pdo, $me, $code);
    dbg_back($r['ok'] ? 'ok' : 'err', $r['msg']);
}

/* ---- the page's buttons ---- */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !hash_equals(dbb_csrf_token(), (string) ($_POST['token'] ?? ''))) {
    if ($isSync) { dbg_json(400, ['ok' => false, 'msg' => 'This page has expired — reload Database Backup and try again.']); }
    dbg_back('err', 'This page had expired. Try again.');
}

switch ((string) ($_POST['do'] ?? '')) {
    case 'connect':
        $cfg = gdr_config();
        if ($cfg === null) { dbg_back('err', 'Google Drive is not set up on this server yet (see tools/dbbackup-gdrive.md).'); }
        $_SESSION['gdr_state'] = bin2hex(random_bytes(16));
        header('Location: ' . gdr_auth_url($cfg, $_SESSION['gdr_state']));
        exit;

    case 'disconnect':
        gdr_disconnect($pdo, $me);
        dbg_back('ok', 'Google Drive is disconnected. Backups already saved there stay in that Drive.');

    case 'auto':
        $on = ($_POST['on'] ?? '') === '1';
        try {
            dbb_settings_update(function ($s) use ($on, $me) {
                $s['auto']['on'] = $on;
                $s['auto']['by'] = $me;
                $s['auto']['at'] = date('Y-m-d H:i:s');
                return $s;
            });
        } catch (Throwable $e) {
            dbg_back('err', $e->getMessage());
        }
        dbb_log($pdo, $me, DBB_LOG_PREFIX . ': daily automatic backup switched ' . ($on ? 'on' : 'off'));
        dbg_back('ok', $on
            ? 'The daily automatic backup is on. It runs every day from ' . date('g:i A', mktime(dbb_auto_hour(), 0)) . ' (Manila).'
            : 'The daily automatic backup is off.');

    case 'sync':
        session_write_close();   // uploads take a while: don't lock the user's other tabs
        $r = gdr_sync($pdo);
        dbg_json(200, ['ok' => in_array($r['status'], ['ok', 'busy'], true), 'status' => $r['status'], 'uploaded' => $r['uploaded'],
                       'failed' => $r['failed'], 'pending' => $r['pending'], 'msg' => $r['msg']]);
}
dbg_back('err', 'Unknown action.');
