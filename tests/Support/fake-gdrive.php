<?php
/* -----------------------------------------------------------------------------
 * A pretend Google (OAuth + Drive v3) for tests/DatabaseBackupDriveTest.php, run
 * as a router of PHP's built-in server:
 *
 *   FAKE_GDRIVE_STATE=<state.json> php -S 127.0.0.1:<port> fake-gdrive.php
 *
 * Speaks just what includes/gdrive-lib.php uses: the token endpoint (codes
 * "good-code", "no-refresh", "no-scope"), revoke, about, files list / create
 * folder / trash, and resumable uploads in pieces. Everything it was told and
 * every file "on Drive" is in the state file, for the test to look at.
 * Never reachable over HTTP on a server: CLI built-in server only.
 * -------------------------------------------------------------------------- */
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }

$stateFile = (string) getenv('FAKE_GDRIVE_STATE');
$lock = fopen($stateFile . '.lock', 'c');
flock($lock, LOCK_EX);
$S = json_decode((string) @file_get_contents($stateFile), true) ?: [];
$S += ['files' => [], 'sessions' => [], 'revoked' => [], 'refresh' => [], 'puts' => 0, 'calls' => []];

$method = $_SERVER['REQUEST_METHOD'];
$path   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body   = file_get_contents('php://input');
$hdr    = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
$S['calls'][] = "$method $path";

$out = function (int $code, $json = null, array $headers = []) use (&$S, $stateFile, $lock) {
    file_put_contents($stateFile, json_encode($S, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    flock($lock, LOCK_UN);
    foreach ($headers as $h) { header($h); }
    http_response_code($code);   // after Location:, which would make it a 302
    if ($json !== null) { header('Content-Type: application/json'); echo json_encode($json); }
    exit;
};
$authed = function () use ($hdr, &$S) {
    $t = preg_replace('/^Bearer\s+/', '', (string) ($hdr['authorization'] ?? ''));
    return in_array($t, $S['access'] ?? [], true);
};
$deny = fn() => $out(401, ['error' => ['code' => 401, 'message' => 'Invalid Credentials']]);
$newId = fn($p) => $p . bin2hex(random_bytes(6));

/* ---- OAuth ---- */
if ($path === '/token' && $method === 'POST') {
    parse_str($body, $f);
    if (($f['client_id'] ?? '') !== 'test-client' || ($f['client_secret'] ?? '') !== 'test-secret') {
        $out(401, ['error' => 'invalid_client', 'error_description' => 'The OAuth client was not found.']);
    }
    $access = $newId('at-');
    if (($f['grant_type'] ?? '') === 'authorization_code') {
        $code = $f['code'] ?? '';
        if (!in_array($code, ['good-code', 'no-refresh', 'no-scope'], true)) { $out(400, ['error' => 'invalid_grant', 'error_description' => 'Bad Request']); }
        $S['redirect_uri'] = $f['redirect_uri'] ?? '';
        $S['access'][] = $access;
        $r = ['access_token' => $access, 'expires_in' => 3599, 'token_type' => 'Bearer',
              'scope' => $code === 'no-scope' ? 'openid' : 'https://www.googleapis.com/auth/drive.file'];
        if ($code !== 'no-refresh') { $r['refresh_token'] = $S['refresh'][] = $newId('rt-'); }
        $out(200, $r);
    }
    if (($f['grant_type'] ?? '') === 'refresh_token') {
        $rt = $f['refresh_token'] ?? '';
        if (!in_array($rt, $S['refresh'], true) || in_array($rt, $S['revoked'], true)) {
            $out(400, ['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']);
        }
        $S['access'][] = $access;
        $out(200, ['access_token' => $access, 'expires_in' => 3599, 'token_type' => 'Bearer']);
    }
    $out(400, ['error' => 'unsupported_grant_type']);
}
if ($path === '/revoke' && $method === 'POST') {
    parse_str($body, $f);
    $S['revoked'][] = $f['token'] ?? '';
    $out(200, []);
}

/* ---- Drive ---- */
if ($path === '/drive/v3/about' && $method === 'GET') {
    if (!$authed()) { $deny(); }
    $out(200, ['user' => ['emailAddress' => 'backups@example.com', 'displayName' => 'Backup Account']]);
}
if ($path === '/drive/v3/files' && $method === 'GET') {
    if (!$authed()) { $deny(); }
    $q = (string) ($_GET['q'] ?? '');
    $list = [];
    foreach ($S['files'] as $id => $f) {
        if (!empty($f['trashed'])) { continue; }
        if (preg_match("/^mimeType = 'application\\/vnd.google-apps.folder' and name = '(.*)' and trashed = false$/", $q, $m)) {
            if ($f['mimeType'] === 'application/vnd.google-apps.folder' && $f['name'] === stripslashes($m[1])) { $list[] = ['id' => $id, 'name' => $f['name']]; }
        } elseif (preg_match("/^'([^']+)' in parents and trashed = false$/", $q, $m)) {
            if (in_array($m[1], $f['parents'] ?? [], true)) { $list[] = ['id' => $id, 'name' => $f['name']]; }
        }
    }
    $out(200, ['files' => $list]);
}
if ($path === '/drive/v3/files' && $method === 'POST') {
    if (!$authed()) { $deny(); }
    $j = json_decode($body, true) ?: [];
    $id = $newId('fold-');
    $S['files'][$id] = ['name' => $j['name'] ?? '', 'mimeType' => $j['mimeType'] ?? '', 'parents' => [], 'trashed' => false];
    $out(200, ['id' => $id]);
}
if (preg_match('#^/drive/v3/files/([^/]+)$#', $path, $m) && $method === 'PATCH') {
    if (!$authed()) { $deny(); }
    if (!isset($S['files'][$m[1]])) { $out(404, ['error' => ['code' => 404, 'message' => 'File not found']]); }
    $j = json_decode($body, true) ?: [];
    if (isset($j['trashed'])) { $S['files'][$m[1]]['trashed'] = (bool) $j['trashed']; }
    $out(200, ['id' => $m[1]]);
}

/* ---- resumable upload ---- */
if ($path === '/upload/drive/v3/files' && $method === 'POST') {
    if (!$authed()) { $deny(); }
    $j = json_decode($body, true) ?: [];
    $parent = $j['parents'][0] ?? '';
    if (!isset($S['files'][$parent]) || !empty($S['files'][$parent]['trashed'])) {
        $out(404, ['error' => ['code' => 404, 'message' => "File not found: $parent."]]);
    }
    $sid = $newId('up-');
    $S['sessions'][$sid] = ['name' => $j['name'] ?? '', 'parent' => $parent, 'size' => (int) ($hdr['x-upload-content-length'] ?? -1),
                            'type' => $hdr['x-upload-content-type'] ?? '', 'got' => 0];
    file_put_contents("$stateFile.$sid", '');
    $out(200, null, ['Location: http://' . $_SERVER['HTTP_HOST'] . "/upload-session/$sid"]);
}
if (preg_match('#^/upload-session/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $sid = $m[1];
    if (!isset($S['sessions'][$sid])) { $out(404, ['error' => ['code' => 404, 'message' => 'No such upload']]); }
    $u =& $S['sessions'][$sid];
    $range = (string) ($hdr['content-range'] ?? '');
    if (preg_match('#^bytes (\d+)-(\d+)/(\d+)$#', $range, $r)) {
        $S['puts']++;
        if ((int) $r[1] !== $u['got'] || strlen($body) !== (int) $r[2] - (int) $r[1] + 1) { $out(400, ['error' => ['code' => 400, 'message' => 'Bad piece']]); }
        file_put_contents("$stateFile.$sid", $body, FILE_APPEND);
        $u['got'] += strlen($body);
    }
    if ($u['got'] < $u['size']) { $out(308, null, ['Range: bytes=0-' . ($u['got'] - 1)]); }
    $id = $newId('file-');
    $S['files'][$id] = ['name' => $u['name'], 'mimeType' => $u['type'], 'parents' => [$u['parent']], 'trashed' => false,
                        'size' => $u['got'], 'sha1' => sha1_file("$stateFile.$sid")];
    @unlink("$stateFile.$sid");
    unset($S['sessions'][$sid]);
    $out(200, ['id' => $id]);
}

$out(404, ['error' => ['code' => 404, 'message' => "fake-gdrive: no route for $method $path"]]);
