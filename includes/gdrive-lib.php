<?php
/* =============================================================================
 * includes/gdrive-lib.php — Database Backup > copies on Google Drive.
 *
 * Someone with the `dbbackup` right clicks "Connect Google Drive" on the
 * Database Backup page and signs in to a Google account (Gmail or Workspace).
 * WeDo asks only for the drive.file scope: it can see and change the files it
 * creates, nothing else in that Drive. It makes a folder there
 * ("WeDo Backups (<site>)") and from then on every backup kept on the server,
 * manual or automatic, is uploaded into it; the newest gdr_config()['keep']
 * (default 30) stay, older ones go to that Drive's trash.
 *
 * Setup per server (tools/dbbackup-gdrive.md): a Google Cloud OAuth client
 * ("Web application") with this site's query/dbbackup-gdrive.php as an
 * authorized redirect URI, then in config.local.php
 *     'gdrive' => ['client_id' => '…', 'client_secret' => '…', 'keep' => 30],
 * Env GDRIVE_CLIENT_ID / GDRIVE_CLIENT_SECRET / WEDO_GDRIVE_KEEP win over it.
 * No client = the page says Google Drive is not set up; nothing else changes.
 *
 * The connection (account, folder, refresh token sealed with AES-256-GCM under
 * a key derived from the client secret) and each backup's upload result are in
 * uploads/backups/settings.json (dbb_settings()). Plain cURL against Google's
 * REST API: no SDK. Env WEDO_GDRIVE_API points every call at another base URL
 * (tests use tests/Support/fake-gdrive.php).
 *
 * Used by: dbbackup.php, query/dbbackup-gdrive.php, query/dbbackup-download.php,
 *          query/dbbackup-auto.php, tools/dbbackup-daily.php (via dbb_auto_run)
 * ========================================================================== */

require_once __DIR__ . '/db-backup-lib.php';
require_once __DIR__ . '/mail-lib.php';   // wd_site_url()

const GDR_SCOPE     = 'https://www.googleapis.com/auth/drive.file';
const GDR_KEEP      = 30;          // copies kept on Drive (older ones are trashed)
const GDR_CHUNK     = 8388608;     // upload in 8 MB pieces (Drive wants multiples of 256 KB)
const GDR_PER_RUN   = 3;           // backups uploaded per sync, newest first
const GDR_MAX_TRIES = 5;           // a backup that failed this often is not tried again
const GDR_FOLDER_MIME = 'application/vnd.google-apps.folder';

/** The OAuth client, or null when Google Drive is not set up on this server. */
function gdr_config(): ?array
{
    $cfg    = wd_local_config();
    $g      = is_array($cfg['gdrive'] ?? null) ? $cfg['gdrive'] : [];
    $env    = function ($name, $key, $default = '') use ($g) {
        $v = getenv($name);
        return trim((string) (($v !== false && $v !== '') ? $v : ($g[$key] ?? $default)));
    };
    $id     = $env('GDRIVE_CLIENT_ID', 'client_id');
    $secret = $env('GDRIVE_CLIENT_SECRET', 'client_secret');
    if ($id === '' || $secret === '') { return null; }
    return ['client_id' => $id, 'client_secret' => $secret, 'keep' => max(1, (int) $env('WEDO_GDRIVE_KEEP', 'keep', (string) GDR_KEEP))];
}

/** Upload piece size. Env WEDO_GDRIVE_CHUNK (tests) must stay a multiple of 256 KB. */
function gdr_chunk(): int
{
    $env = (int) getenv('WEDO_GDRIVE_CHUNK');
    return ($env >= 262144 && $env % 262144 === 0) ? $env : GDR_CHUNK;
}

/** Google's endpoints (or the test fake's, env WEDO_GDRIVE_API). */
function gdr_url(string $kind): string
{
    $base = rtrim((string) getenv('WEDO_GDRIVE_API'), '/');
    $real = [
        'auth'   => 'https://accounts.google.com/o/oauth2/v2/auth',
        'token'  => 'https://oauth2.googleapis.com/token',
        'revoke' => 'https://oauth2.googleapis.com/revoke',
        'drive'  => 'https://www.googleapis.com/drive/v3',
        'upload' => 'https://www.googleapis.com/upload/drive/v3',
    ];
    if ($base === '') { return $real[$kind]; }
    return $base . ['auth' => '/auth', 'token' => '/token', 'revoke' => '/revoke', 'drive' => '/drive/v3', 'upload' => '/upload/drive/v3'][$kind];
}

/** Where Google sends the browser back after sign-in. Must be listed in the OAuth client exactly. */
function gdr_redirect_uri(): string
{
    return wd_site_url() . '/query/dbbackup-gdrive.php';
}

/** The Drive folder's name: one per site, so staging and production never share one. */
function gdr_folder_name(): string
{
    $host = (string) (parse_url(wd_site_url(), PHP_URL_HOST) ?: 'WeDo');
    return 'WeDo Backups (' . $host . ')';
}

/** The saved connection (email, name, folder, by, at, since, token), or null. */
function gdr_connection(array $settings): ?array
{
    $c = $settings['gdrive'] ?? null;
    return (is_array($c) && !empty($c['token']) && !empty($c['folder'])) ? $c : null;
}

/* ------------------------------------------------------------ the token */

function gdr_key(array $cfg): string
{
    return hash('sha256', 'wedo-gdrive-token|' . $cfg['client_secret'], true);
}

/** Seal the refresh token for settings.json. */
function gdr_seal(string $plain, array $cfg): string
{
    $iv  = random_bytes(12);
    $tag = '';
    $ct  = openssl_encrypt($plain, 'aes-256-gcm', gdr_key($cfg), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}

/** The refresh token again, or null (tampered, or the client secret changed). */
function gdr_open(string $sealed, array $cfg): ?string
{
    $raw = base64_decode($sealed, true);
    if ($raw === false || strlen($raw) < 29) { return null; }
    $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', gdr_key($cfg), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pt === false ? null : $pt;
}

/* ------------------------------------------------------------------ HTTP */

/**
 * One request. $body: a string (sent as is) or null. Returns
 * ['status' => HTTP code (0 = no answer), 'headers' => lower-cased, 'body' => .., 'json' => decoded or null, 'error' => ..].
 */
function gdr_http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 60): array
{
    $got = [];
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => array_merge($headers, ['Expect:']),
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$got) {
            $p = strpos($line, ':');
            if ($p !== false) { $got[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); }
            return strlen($line);
        },
    ]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $resp   = curl_exec($ch);
    $status = $resp === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error  = $resp === false ? curl_error($ch) : '';
    curl_close($ch);
    $resp = $resp === false ? '' : (string) $resp;
    $json = json_decode($resp, true);
    return ['status' => $status, 'headers' => $got, 'body' => $resp, 'json' => is_array($json) ? $json : null, 'error' => $error];
}

/** Google's reason for a failed call, in one line. */
function gdr_reason(array $r): string
{
    if ($r['status'] === 0) { return 'No answer from Google (' . ($r['error'] ?: 'network error') . ')'; }
    $j   = $r['json'] ?? [];
    $msg = is_array($j['error'] ?? null) ? ($j['error']['message'] ?? '') : ($j['error_description'] ?? ($j['error'] ?? ''));
    return 'Google said ' . $r['status'] . ($msg !== '' ? ': ' . $msg : '');
}

/** A Drive API call with the access token; JSON in, JSON out. */
function gdr_api(string $token, string $method, string $path, ?array $json = null, array $query = []): array
{
    $url = gdr_url('drive') . $path . ($query ? '?' . http_build_query($query) : '');
    $h   = ['Authorization: Bearer ' . $token];
    if ($json !== null) { $h[] = 'Content-Type: application/json; charset=UTF-8'; }
    return gdr_http($method, $url, $h, $json !== null ? json_encode($json) : null);
}

/** A fresh access token from the refresh token. Throws; code 401 = the connection no longer works (reconnect). */
function gdr_access_token(array $cfg, string $refresh): string
{
    $r = gdr_http('POST', gdr_url('token'), ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
        'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        'client_id'  => $cfg['client_id'], 'client_secret' => $cfg['client_secret'],
    ]), 30);
    $token = (string) ($r['json']['access_token'] ?? '');
    if ($r['status'] === 200 && $token !== '') { return $token; }
    $lost = in_array($r['json']['error'] ?? '', ['invalid_grant', 'invalid_client', 'unauthorized_client'], true);
    throw new RuntimeException(gdr_reason($r), $lost ? 401 : 0);
}

/* -------------------------------------------------------------- connect */

/** The Google sign-in address to send the browser to. */
function gdr_auth_url(array $cfg, string $state): string
{
    return gdr_url('auth') . '?' . http_build_query([
        'client_id'     => $cfg['client_id'],
        'redirect_uri'  => gdr_redirect_uri(),
        'response_type' => 'code',
        'scope'         => GDR_SCOPE,
        'access_type'   => 'offline',   // a refresh token, so backups upload with nobody signed in
        'prompt'        => 'consent',   // ... every time, also when reconnecting
        'state'         => $state,
    ]);
}

/** The folder this site's backups go to: the one WeDo made before (same name), else a new one. Throws. */
function gdr_folder(string $token): string
{
    $name = gdr_folder_name();
    $q    = "mimeType = '" . GDR_FOLDER_MIME . "' and name = '" . str_replace(["\\", "'"], ["\\\\", "\\'"], $name) . "' and trashed = false";
    $r    = gdr_api($token, 'GET', '/files', null, ['q' => $q, 'fields' => 'files(id,name)', 'pageSize' => 10, 'spaces' => 'drive']);
    if ($r['status'] === 200 && !empty($r['json']['files'][0]['id'])) { return (string) $r['json']['files'][0]['id']; }
    $r = gdr_api($token, 'POST', '/files', ['name' => $name, 'mimeType' => GDR_FOLDER_MIME], ['fields' => 'id']);
    if ($r['status'] !== 200 || empty($r['json']['id'])) { throw new RuntimeException('Could not make the backup folder. ' . gdr_reason($r)); }
    return (string) $r['json']['id'];
}

/**
 * Finish the sign-in: trade Google's one-time code for a refresh token, find the
 * account and the folder, save the connection. Returns ['ok' => bool, 'msg' => ..].
 * The newest backup already kept is uploaded on the next sync; older ones are not.
 */
function gdr_connect(PDO $pdo, string $me, string $code, ?string $dir = null): array
{
    $cfg = gdr_config();
    if ($cfg === null) { return ['ok' => false, 'msg' => 'Google Drive is not set up on this server.']; }
    $r = gdr_http('POST', gdr_url('token'), ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
        'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => gdr_redirect_uri(),
        'client_id'  => $cfg['client_id'], 'client_secret' => $cfg['client_secret'],
    ]), 30);
    if ($r['status'] !== 200 || empty($r['json']['access_token'])) {
        return ['ok' => false, 'msg' => 'Google did not accept the sign-in. ' . gdr_reason($r)];
    }
    $access  = (string) $r['json']['access_token'];
    $refresh = (string) ($r['json']['refresh_token'] ?? '');
    $scopes  = explode(' ', (string) ($r['json']['scope'] ?? GDR_SCOPE));
    if (!in_array(GDR_SCOPE, $scopes, true)) {
        return ['ok' => false, 'msg' => 'WeDo was not allowed to save files to Google Drive. Connect again and tick the Google Drive box on Google\'s page.'];
    }
    if ($refresh === '') {
        return ['ok' => false, 'msg' => 'Google gave no lasting access. In that Google account, remove WeDo under Security > Third-party connections, then connect again.'];
    }

    try {
        $about  = gdr_api($access, 'GET', '/about', null, ['fields' => 'user(emailAddress,displayName)']);
        $email  = (string) ($about['json']['user']['emailAddress'] ?? '');
        $name   = (string) ($about['json']['user']['displayName'] ?? '');
        $folder = gdr_folder($access);
    } catch (Throwable $e) {
        return ['ok' => false, 'msg' => $e->getMessage()];
    }

    $dir    = $dir ?? dbb_dir();
    $newest = dbb_kept($dir)[0]['mtime'] ?? time();
    dbb_settings_update(function ($s) use ($cfg, $refresh, $email, $name, $folder, $me, $newest) {
        $s['gdrive'] = [
            'email' => $email, 'name' => $name, 'folder' => $folder, 'folder_name' => gdr_folder_name(),
            'by' => $me, 'at' => date('Y-m-d H:i:s'), 'since' => $newest,
            'token' => gdr_seal($refresh, $cfg), 'error' => null,
        ];
        $s['uploads'] = [];
        return $s;
    }, $dir);
    dbb_log($pdo, $me, DBB_LOG_PREFIX . ': Google Drive connected (' . ($email !== '' ? $email : 'unknown account') . ')');
    return ['ok' => true, 'msg' => 'Google Drive is connected' . ($email !== '' ? " ($email)" : '') . '. Backups will be saved to the folder "' . gdr_folder_name() . '".'];
}

/** Forget the connection (and tell Google to drop WeDo's access). Files already on Drive stay there. */
function gdr_disconnect(PDO $pdo, string $me, ?string $dir = null): void
{
    $dir = $dir ?? dbb_dir();
    $c   = gdr_connection(dbb_settings($dir));
    $cfg = gdr_config();
    if ($c && $cfg && ($refresh = gdr_open($c['token'], $cfg)) !== null) {
        gdr_http('POST', gdr_url('revoke'), ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['token' => $refresh]), 15);
    }
    dbb_settings_update(function ($s) { unset($s['gdrive'], $s['uploads']); return $s; }, $dir);
    dbb_log($pdo, $me, DBB_LOG_PREFIX . ': Google Drive disconnected' . ($c && $c['email'] !== '' ? ' (' . $c['email'] . ')' : ''));
}

/* --------------------------------------------------------------- upload */

/** Upload one file into the folder (resumable, in GDR_CHUNK pieces). Returns its Drive id. Throws; code 404 = the folder is gone. */
function gdr_upload(string $token, string $folder, string $path, string $name): string
{
    $size = (int) filesize($path);
    $init = gdr_http('POST', gdr_url('upload') . '/files?uploadType=resumable&fields=id', [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json; charset=UTF-8',
        'X-Upload-Content-Type: application/gzip',
        'X-Upload-Content-Length: ' . $size,
    ], json_encode(['name' => $name, 'parents' => [$folder], 'mimeType' => 'application/gzip']), 30);
    $session = (string) ($init['headers']['location'] ?? '');
    if ($init['status'] !== 200 || $session === '') {
        throw new RuntimeException(gdr_reason($init), $init['status'] === 404 ? 404 : 0);
    }

    $fh = fopen($path, 'rb');
    if (!$fh) { throw new RuntimeException('Could not read the backup file on the server.'); }
    try {
        $offset = 0; $retries = 0; $piece = gdr_chunk();
        while (true) {
            fseek($fh, $offset);
            $chunk = '';
            while (strlen($chunk) < $piece && !feof($fh)) {
                $more = fread($fh, $piece - strlen($chunk));
                if ($more === false || $more === '') { break; }
                $chunk .= $more;
            }
            $end = $offset + strlen($chunk) - 1;
            $r = gdr_http('PUT', $session, [
                'Content-Length: ' . strlen($chunk),
                'Content-Range: bytes ' . ($chunk === '' ? '*' : "$offset-$end") . '/' . $size,
            ], $chunk, 300);

            if (in_array($r['status'], [200, 201], true)) {
                $id = (string) ($r['json']['id'] ?? '');
                if ($id === '') { throw new RuntimeException('Google did not say where the file was saved.'); }
                return $id;
            }
            if ($r['status'] === 308) {   // piece received: carry on from what Google has
                $offset  = preg_match('/bytes=\d+-(\d+)/', (string) ($r['headers']['range'] ?? ''), $m) ? (int) $m[1] + 1 : 0;
                $retries = 0;
                continue;
            }
            if (($r['status'] === 0 || $r['status'] >= 500 || $r['status'] === 429) && $retries < 4) {
                $retries++;
                sleep(min(16, 2 ** $retries));
                // ask how much arrived, then go on from there
                $q = gdr_http('PUT', $session, ['Content-Length: 0', 'Content-Range: bytes */' . $size], '', 30);
                if (in_array($q['status'], [200, 201], true) && !empty($q['json']['id'])) { return (string) $q['json']['id']; }
                if ($q['status'] === 308) {
                    $offset = preg_match('/bytes=\d+-(\d+)/', (string) ($q['headers']['range'] ?? ''), $m) ? (int) $m[1] + 1 : 0;
                }
                continue;
            }
            throw new RuntimeException(gdr_reason($r));
        }
    } finally {
        fclose($fh);
    }
}

/** Trash this site's backups on Drive beyond the newest $keep (by the date in the name). Returns the names trashed. */
function gdr_prune(string $token, string $folder, int $keep): array
{
    $files = []; $page = null;
    do {
        $q = ['q' => "'" . $folder . "' in parents and trashed = false", 'fields' => 'nextPageToken,files(id,name)', 'pageSize' => 200];
        if ($page) { $q['pageToken'] = $page; }
        $r = gdr_api($token, 'GET', '/files', null, $q);
        if ($r['status'] !== 200) { return []; }
        foreach ($r['json']['files'] ?? [] as $f) {
            if (dbb_valid_name((string) ($f['name'] ?? ''))) { $files[] = $f; }
        }
        $page = $r['json']['nextPageToken'] ?? null;
    } while ($page);

    // newest first by the date and time in the name (…-backup-YYYY-MM-DD_HHMMSS[-n].sql.gz)
    $stamp = fn($n) => preg_match('/-backup-(\d{4}-\d\d-\d\d_\d{6})(?:-(\d+))?\.sql\.gz$/', $n, $m) ? $m[1] . sprintf('%04d', (int) ($m[2] ?? 0)) : '';
    usort($files, fn($a, $b) => strcmp($stamp($b['name']), $stamp($a['name'])));
    $gone = [];
    foreach (array_slice($files, $keep) as $old) {
        $r = gdr_api($token, 'PATCH', '/files/' . rawurlencode($old['id']), ['trashed' => true]);
        if ($r['status'] === 200) { $gone[] = $old['name']; }
    }
    return $gone;
}

/** Kept copies not yet on Drive (and not given up on), newest first. */
function gdr_pending(array $settings, ?string $dir = null): array
{
    $c = gdr_connection($settings);
    if (!$c) { return []; }
    $out = [];
    foreach (dbb_kept($dir) as $k) {
        $u = $settings['uploads'][$k['name']] ?? [];
        if ($k['mtime'] < (int) ($c['since'] ?? 0) || !empty($u['id']) || (int) ($u['tries'] ?? 0) >= GDR_MAX_TRIES) { continue; }
        $out[] = $k;
    }
    return $out;
}

/**
 * Upload the backups not yet on Drive (up to $max, newest first), then trash
 * the old ones there. Safe to call any time: one sync at a time, others return
 * 'busy'. Returns ['status' => off|busy|auth|ok, 'uploaded' => [names],
 * 'failed' => [name => reason], 'pending' => how many are still waiting, 'msg' => ..].
 */
function gdr_sync(PDO $pdo, ?string $dir = null, int $max = GDR_PER_RUN): array
{
    $dir    = $dir ?? dbb_dir();
    $result = ['status' => 'off', 'uploaded' => [], 'failed' => [], 'pending' => 0, 'msg' => ''];
    $cfg    = gdr_config();
    $c      = gdr_connection(dbb_settings($dir));
    if (!$cfg || !$c) { return $result; }

    $lock = @fopen($dir . '/gdrive.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock) { fclose($lock); }
        return ['status' => 'busy'] + $result;
    }
    try {
        @set_time_limit(0);
        $todo = gdr_pending(dbb_settings($dir), $dir);
        if (!$todo) { return ['status' => 'ok'] + $result; }

        $refresh = gdr_open((string) $c['token'], $cfg);
        try {
            if ($refresh === null) { throw new RuntimeException('The saved sign-in cannot be read (the client secret changed).', 401); }
            $token = gdr_access_token($cfg, $refresh);
        } catch (RuntimeException $e) {
            if ($e->getCode() === 401) {
                $msg = 'Google no longer accepts WeDo\'s access (' . $e->getMessage() . '). Disconnect and connect Google Drive again.';
                dbb_settings_update(function ($s) use ($msg) { if (isset($s['gdrive'])) { $s['gdrive']['error'] = $msg; } return $s; }, $dir);
                return ['status' => 'auth', 'pending' => count($todo), 'msg' => $msg] + $result;
            }
            return ['status' => 'ok', 'pending' => count($todo), 'msg' => $e->getMessage()] + $result;
        }

        $folder = (string) $c['folder'];
        foreach (array_slice($todo, 0, max(1, $max)) as $k) {
            $path = $dir . '/' . $k['name'];
            $err  = '';
            try {
                try {
                    $id = gdr_upload($token, $folder, $path, $k['name']);
                } catch (RuntimeException $e) {
                    if ($e->getCode() !== 404) { throw $e; }
                    // the folder was deleted on Drive: make it again, once
                    $folder = gdr_folder($token);
                    dbb_settings_update(function ($s) use ($folder) { if (isset($s['gdrive'])) { $s['gdrive']['folder'] = $folder; } return $s; }, $dir);
                    $id = gdr_upload($token, $folder, $path, $k['name']);
                }
                $result['uploaded'][] = $k['name'];
                $rec = ['id' => $id, 'at' => date('Y-m-d H:i:s')];
            } catch (Throwable $e) {
                $result['failed'][$k['name']] = $e->getMessage();
                $rec = null;
                $err = mb_substr($e->getMessage(), 0, 300);
            }
            $name = $k['name'];
            dbb_settings_update(function ($s) use ($name, $rec, $err) {
                $prev = $s['uploads'][$name] ?? [];
                $s['uploads'][$name] = $rec ?? ['error' => $err, 'at' => date('Y-m-d H:i:s'), 'tries' => (int) ($prev['tries'] ?? 0) + 1];
                if (isset($s['gdrive'])) { $s['gdrive']['error'] = null; }
                return $s;
            }, $dir);
        }

        if ($result['uploaded']) {
            try { gdr_prune($token, $folder, $cfg['keep']); } catch (Throwable $e) { error_log('[wedo gdrive prune] ' . $e->getMessage()); }
        }
        // forget results for files no longer kept on the server
        $keptNames = array_column(dbb_kept($dir), 'name');
        dbb_settings_update(function ($s) use ($keptNames) {
            $s['uploads'] = array_intersect_key($s['uploads'] ?? [], array_flip($keptNames));
            return $s;
        }, $dir);
        $result['pending'] = count(gdr_pending(dbb_settings($dir), $dir));
        $result['status']  = 'ok';
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** One backup's Drive state for the page: 'done' | 'failed' | 'pending' | 'skip' (made before the connection) | '' (no Drive). */
function gdr_file_state(array $settings, string $name, int $mtime): string
{
    $c = gdr_connection($settings);
    if (!$c) { return ''; }
    $u = $settings['uploads'][$name] ?? [];
    if (!empty($u['id'])) { return 'done'; }
    if ($mtime < (int) ($c['since'] ?? 0)) { return 'skip'; }
    if ((int) ($u['tries'] ?? 0) >= GDR_MAX_TRIES) { return 'failed'; }
    return 'pending';
}
