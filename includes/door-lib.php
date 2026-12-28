<?php
/* =============================================================================
 * includes/door-lib.php — Management > Door Control.
 *
 * The office door's magnetic lock hangs off the ZKTeco biometric device. People
 * holding the `doorctl` access right (accessrights.doorctl = 2,
 * sql/2026-11-11-add-door-control.sql; nobody gets it by default) can see
 * whether the device is online and release the lock for a few seconds — for
 * the days someone's fingerprint won't read. Every try, opened or not, is
 * written to door_log with who, when and from which address.
 *
 * WeDo talks to the device itself over the ZK protocol (TCP, port 4370): pure
 * PHP sockets, no vendor SDK. The device's address, Comm Key, open time and
 * name are set on the page's Settings tab, by people who also hold the
 * `doorset` right (sql/2026-12-28-add-door-settings.sql), and saved on this
 * server in uploads/door/settings.php: never in git or the database, so the
 * Comm Key is not in the database backups either. Until something is saved
 * there, the 'door' entry of config.local.php is used. Env WEDO_DOOR_HOST /
 * WEDO_DOOR_PORT / WEDO_DOOR_KEY / WEDO_DOOR_SECONDS win over both (tests
 * point them at a fake device); WEDO_DOOR_DIR moves the folder (tests).
 *
 * Six things are asked of the device: "who are you" (serial, name, clock),
 * "who is enrolled" (ID number, name, role — never their device passwords,
 * cards or fingerprints), "release the lock for N seconds", "correct this
 * person's name", "add this person" (ID + name; the fingerprint is scanned
 * at the device) and "restart yourself" (a reboot: nothing on it is erased;
 * only for people who also hold the `doorrst` right).
 * Nothing else is written to the device, nobody is removed from it, and its
 * attendance logs are not read.
 *
 * Used by: door.php (the page), query/door-action.php (status + unlock + restart + settings),
 *          includes/door-alert-lib.php (phone alerts when the device stops working)
 * ========================================================================== */

require_once __DIR__ . '/bot-guard.php';   // wd_local_config(), wd_client_ip()

const DOOR_SQL          = 'sql/2026-11-11-add-door-control.sql';
const DOOR_PORT         = 4370;
const DOOR_SECONDS      = 5;     // how long the lock stays released
const DOOR_SECONDS_MAX  = 15;
const DOOR_TIMEOUT      = 4;     // seconds to wait for the device before calling it offline
const DOOR_UNLOCK_GAP   = 3;     // seconds between two unlocks by the same person (double taps)
const DOOR_RESTART_GAP  = 120;   // seconds between two restarts, whoever asks: it is still starting up

/* ZK protocol */
const ZK_CMD_CONNECT     = 1000;
const ZK_CMD_EXIT        = 1001;
const ZK_CMD_RESTART     = 1004;
const ZK_CMD_AUTH        = 1102;
const ZK_CMD_OPTIONS_RRQ = 11;
const ZK_CMD_UNLOCK      = 31;
const ZK_CMD_GET_TIME    = 201;
const ZK_CMD_USER_WRQ       = 8;
const ZK_CMD_REFRESHDATA    = 1013;
const ZK_CMD_GET_FREE_SIZES = 50;
const ZK_CMD_USERTEMP_RRQ   = 9;
const ZK_FCT_USER           = 5;
const ZK_CMD_PREPARE_DATA   = 1500;
const ZK_CMD_DATA           = 1501;
const ZK_CMD_FREE_DATA      = 1502;
const ZK_CMD_PREPARE_BUFFER = 1503;
const ZK_CMD_READ_BUFFER    = 1504;
const ZK_CHUNK              = 0xFFC0;    // most the device hands over in one piece
const ZK_LIST_MAX           = 2097152;   // 2 MB: far more than a full device's user list
const ZK_ACK_OK          = 2000;
const ZK_ACK_UNAUTH      = 2005;
const ZK_USHRT_MAX       = 65535;
const ZK_TCP_MAGIC       = "\x50\x50\x82\x7d";

/* ------------------------------------------------------------------ access */

/** Whether the signed-in user holds the `doorctl` right. False until the migration has run. */
function door_can(PDO $pdo, ?string $me = null): bool
{
    $me = $me ?? (string) ($_SESSION['id'] ?? '');
    if ($me === '' || $me === '0') { return false; }
    try {
        $st = $pdo->prepare("SELECT doorctl FROM accessrights WHERE EmpID = :id");
        $st->execute([':id' => $me]);
        return (int) $st->fetchColumn() === 2;
    } catch (Throwable $e) {
        return false;   // column not there yet
    }
}

/**
 * Whether the signed-in user may also restart the device: its own right,
 * `doorrst` (sql/2026-12-10-add-door-restart.sql; nobody by default), on top
 * of `doorctl`. False until that migration has run.
 */
function door_can_restart(PDO $pdo, ?string $me = null): bool
{
    $me = $me ?? (string) ($_SESSION['id'] ?? '');
    if (!door_can($pdo, $me)) { return false; }
    try {
        $st = $pdo->prepare("SELECT doorrst FROM accessrights WHERE EmpID = :id");
        $st->execute([':id' => $me]);
        return (int) $st->fetchColumn() === 2;
    } catch (Throwable $e) {
        return false;   // column not there yet
    }
}

/**
 * Whether the signed-in user may also change the device's settings: its own
 * right, `doorset` (sql/2026-12-28-add-door-settings.sql; nobody by default),
 * on top of `doorctl`. False until that migration has run.
 */
function door_can_settings(PDO $pdo, ?string $me = null): bool
{
    $me = $me ?? (string) ($_SESSION['id'] ?? '');
    if (!door_can($pdo, $me)) { return false; }
    try {
        $st = $pdo->prepare("SELECT doorset FROM accessrights WHERE EmpID = :id");
        $st->execute([':id' => $me]);
        return (int) $st->fetchColumn() === 2;
    } catch (Throwable $e) {
        return false;   // column not there yet
    }
}

/** Whether the door_log table exists (the migration has run on this server). */
function door_ready(PDO $pdo): bool
{
    try { $pdo->query("SELECT 1 FROM door_log LIMIT 1"); return true; } catch (Throwable $e) { return false; }
}

/** Per-session token for the page's requests. */
function door_csrf_token(): string
{
    if (empty($_SESSION['door_csrf'])) { $_SESSION['door_csrf'] = bin2hex(random_bytes(16)); }
    return $_SESSION['door_csrf'];
}

/* ------------------------------------------------------------------ config */

const DOOR_SETTINGS_GUARD = "<?php http_response_code(404); exit; ?>\n";   // opened in a browser, the file shows nothing

/** An address or a host name, nothing else (it goes into a socket address). */
function door_valid_host(string $host): bool
{
    return (bool) preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/D', $host);
}

/** uploads/door/ (env WEDO_DOOR_DIR wins). */
function door_settings_dir(): string
{
    $env = getenv('WEDO_DOOR_DIR');
    return ($env !== false && $env !== '') ? $env : dirname(__DIR__) . '/uploads/door';
}

/** What was saved on the Settings tab (host, port, comm_key, open_seconds, name), or null when nothing was. */
function door_saved(): ?array
{
    $raw = @file_get_contents(door_settings_dir() . '/settings.php');
    if (!is_string($raw) || strncmp($raw, DOOR_SETTINGS_GUARD, strlen(DOOR_SETTINGS_GUARD)) !== 0) { return null; }
    $v = json_decode(substr($raw, strlen(DOOR_SETTINGS_GUARD)), true);
    return is_array($v) ? $v : null;
}

/** The device's settings as saved on the page, else config.local.php's 'door' entry, else []. */
function door_raw_settings(): array
{
    $c = door_saved() ?? (wd_local_config()['door'] ?? []);
    return is_array($c) ? $c : [];
}

/** Write the settings file whole or not at all. Throws RuntimeException when the folder is not writable. */
function door_settings_write(array $s): void
{
    $dir = door_settings_dir();
    if (!is_dir($dir)) { @mkdir($dir, 0770, true); }
    if (is_dir($dir) && !is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess',
            "# Door Control settings: never served, only read by includes/door-lib.php\n"
            . "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
    $json = json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
    $tmp  = $dir . '/settings-' . bin2hex(random_bytes(4)) . '.php';
    $body = DOOR_SETTINGS_GUARD . $json . "\n";
    if (@file_put_contents($tmp, $body) !== strlen($body) || !@rename($tmp, $dir . '/settings.php')) {
        @unlink($tmp);
        throw new RuntimeException('The uploads/door folder is not writable.');
    }
}

/** What the Settings tab shows. The Comm Key itself is never sent, only whether there is one. */
function door_settings_form(): array
{
    $c = door_raw_settings();
    return ['host' => (string) ($c['host'] ?? ''), 'port' => (int) ($c['port'] ?? DOOR_PORT), 'hasKey' => (int) ($c['comm_key'] ?? 0) !== 0,
            'seconds' => max(1, min(DOOR_SECONDS_MAX, (int) ($c['open_seconds'] ?? DOOR_SECONDS) ?: DOOR_SECONDS)),
            'name' => trim((string) ($c['name'] ?? '')) ?: 'Office door'];
}

/**
 * Save the Settings tab and log what changed (never the address or the key
 * itself: everyone with Door Control reads the log). An empty Comm Key keeps
 * the current one, 0 removes it. ['ok' => bool, 'msg', 'settings']
 */
function door_settings_save(PDO $pdo, string $actor, array $in): array
{
    $bad  = fn(string $m) => ['ok' => false, 'msg' => $m];
    $text = fn(string $k) => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    $num  = fn(string $v, int $min, int $max) => preg_match('/^[0-9]{1,9}$/D', $v) && (int) $v >= $min && (int) $v <= $max;

    $host = $text('host');
    if ($host === '') { return $bad('Type the device\'s address first.'); }
    if (!door_valid_host($host)) { return $bad('The address is an IP address or host name only, such as 203.0.113.10: no http://, spaces or port.'); }
    if (!$num($text('port'), 1, 65535)) { return $bad('The port is a number from 1 to 65535 (usually ' . DOOR_PORT . ').'); }
    if (!$num($text('seconds'), 1, DOOR_SECONDS_MAX)) { return $bad('The door can stay unlocked for 1 to ' . DOOR_SECONDS_MAX . ' seconds.'); }
    $key = $text('comm_key');
    if ($key !== '' && !$num($key, 0, 999999999)) { return $bad('The Comm Key is a number, as shown in the device menu.'); }
    $name = trim((string) preg_replace('/\s+/u', ' ', $text('name')));
    if ($name === '') { return $bad('Give the door a name.'); }
    if (mb_strlen($name) > 60) { return $bad('Keep the name to 60 characters.'); }

    $was = door_raw_settings();
    $old = door_settings_form();
    $new = ['host' => $host, 'port' => (int) $text('port'), 'comm_key' => $key === '' ? (int) ($was['comm_key'] ?? 0) : (int) $key,
            'open_seconds' => (int) $text('seconds'), 'name' => $name];

    $changed = [];
    if ($new['host'] !== $old['host']) { $changed[] = 'address'; }
    if ($new['port'] !== $old['port']) { $changed[] = 'port'; }
    if ($new['comm_key'] !== (int) ($was['comm_key'] ?? 0)) { $changed[] = 'Comm Key'; }
    if ($new['open_seconds'] !== $old['seconds']) { $changed[] = 'unlock time ' . $old['seconds'] . 's → ' . $new['open_seconds'] . 's'; }
    if ($new['name'] !== $old['name']) { $changed[] = 'name'; }
    if (!$changed && door_saved() !== null) { return ['ok' => true, 'msg' => 'Nothing to save: the settings are already like that.', 'settings' => $old]; }

    try {
        door_settings_write($new);
    } catch (RuntimeException $e) {
        error_log('[wedo door] ' . $e->getMessage());
        return $bad('The settings were NOT saved: this server could not write to the uploads/door folder.');
    }
    door_log_add($pdo, $actor, 'ok', $changed ? 'Changed: ' . implode(', ', $changed) : 'Copied from config.local.php', '', 0, 'settings');
    return ['ok' => true, 'msg' => 'Settings saved.', 'settings' => door_settings_form()];
}

/**
 * The device this server controls, or null when none is set up here:
 * ['host', 'port', 'key' (Comm Key, 0 = none), 'seconds', 'name'].
 */
function door_config(): ?array
{
    $c = door_raw_settings();
    $env = function ($name, $fallback) {
        $v = getenv($name);
        return ($v === false || $v === '') ? $fallback : $v;
    };
    $host = trim((string) $env('WEDO_DOOR_HOST', $c['host'] ?? ''));
    if (!door_valid_host($host)) { return null; }
    $port = (int) $env('WEDO_DOOR_PORT', $c['port'] ?? DOOR_PORT);
    if ($port < 1 || $port > 65535) { $port = DOOR_PORT; }
    $secs = (int) $env('WEDO_DOOR_SECONDS', $c['open_seconds'] ?? DOOR_SECONDS);
    $name = trim((string) ($c['name'] ?? ''));
    return [
        'host'    => $host,
        'port'    => $port,
        'key'     => (int) $env('WEDO_DOOR_KEY', $c['comm_key'] ?? 0),
        'seconds' => max(1, min(DOOR_SECONDS_MAX, $secs ?: DOOR_SECONDS)),
        'name'    => $name !== '' ? mb_substr($name, 0, 60) : 'Office door',
    ];
}

/* ------------------------------------------------------------- ZK protocol */

/** A reply the device gave that WeDo can't continue from. */
final class DoorException extends RuntimeException
{
    /** offline | auth | refused */
    public string $kind;
    public function __construct(string $kind, string $message) { parent::__construct($message); $this->kind = $kind; }
}

/** The 16-bit checksum the ZK protocol puts in every packet header. */
function zk_checksum(string $buf): int
{
    $sum = 0;
    $n = strlen($buf);
    for ($i = 0; $i + 1 < $n; $i += 2) {
        $sum += ord($buf[$i]) | (ord($buf[$i + 1]) << 8);
        if ($sum > ZK_USHRT_MAX) { $sum -= ZK_USHRT_MAX; }
    }
    if ($n % 2 === 1) { $sum += ord($buf[$n - 1]); }
    while ($sum > ZK_USHRT_MAX) { $sum -= ZK_USHRT_MAX; }
    $sum = ~$sum;
    while ($sum < 0) { $sum += ZK_USHRT_MAX; }
    return $sum & 0xFFFF;
}

/** The 4 bytes that answer the device's "not authorised": the Comm Key scrambled with the session id. */
function zk_commkey(int $key, int $sessionId, int $ticks = 50): string
{
    $k = 0;
    for ($i = 0; $i < 32; $i++) {
        $k = (($k << 1) | (($key >> $i) & 1)) & 0xFFFFFFFF;   // the key's 32 bits, reversed
    }
    $k = ($k + $sessionId) & 0xFFFFFFFF;
    $b = array_values(unpack('C4', pack('V', $k)));
    $b = [$b[0] ^ ord('Z'), $b[1] ^ ord('K'), $b[2] ^ ord('S'), $b[3] ^ ord('O')];
    $b = [$b[2], $b[3], $b[0], $b[1]];                         // swap the two 16-bit halves
    $t = $ticks & 0xFF;
    return pack('C4', $b[0] ^ $t, $b[1] ^ $t, $t, $b[3] ^ $t);
}

/** The device's clock value as 'Y-m-d H:i:s'. */
function zk_decode_time(int $t): string
{
    $s = $t % 60; $t = intdiv($t, 60);
    $m = $t % 60; $t = intdiv($t, 60);
    $h = $t % 24; $t = intdiv($t, 24);
    $d = $t % 31 + 1; $t = intdiv($t, 31);
    $mo = $t % 12 + 1; $t = intdiv($t, 12);
    return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $t + 2000, $mo, $d, $h, $m, $s);
}

/** One conversation with a ZK device over TCP: connect (+ Comm Key), ask, release, hang up. */
final class DoorDevice
{
    /** @var resource|null */
    private $sock = null;
    private int $session = 0;
    private int $reply = ZK_USHRT_MAX - 1;

    public function __construct(private string $host, private int $port, private int $key, private int $timeout = DOOR_TIMEOUT) {}

    public function __destruct() { $this->close(); }

    /** Open the line and sign in. Throws DoorException('offline' | 'auth' | 'refused'). */
    public function connect(): void
    {
        $errno = 0; $errstr = '';
        $sock = @stream_socket_client("tcp://{$this->host}:{$this->port}", $errno, $errstr, $this->timeout);
        if (!$sock) { throw new DoorException('offline', 'The device did not answer.'); }
        stream_set_timeout($sock, $this->timeout);
        $this->sock = $sock;
        $this->session = 0;
        $this->reply = ZK_USHRT_MAX - 1;

        $r = $this->send(ZK_CMD_CONNECT);
        $this->session = $r['session'];
        if ($r['code'] === ZK_ACK_UNAUTH) {
            $r = $this->send(ZK_CMD_AUTH, zk_commkey($this->key, $this->session));
            if ($r['code'] === ZK_ACK_UNAUTH) { throw new DoorException('auth', 'The device rejected the Comm Key.'); }
        }
        if ($r['code'] !== ZK_ACK_OK) { throw new DoorException('refused', 'The device refused the connection (code ' . $r['code'] . ').'); }
    }

    /** One of the device's settings by name (~SerialNumber, ~DeviceName), or '' when it has none. */
    public function option(string $name): string
    {
        $r = $this->send(ZK_CMD_OPTIONS_RRQ, $name . "\0");
        if ($r['code'] !== ZK_ACK_OK) { return ''; }
        $text = explode("\0", $r['data'], 2)[0];
        $at = strpos($text, '=');
        return $at === false ? '' : trim(preg_replace('/[^\x20-\x7E]/', '', substr($text, $at + 1)));
    }

    /** The device's own clock ('Y-m-d H:i:s'), or '' when it won't say. */
    public function time(): string
    {
        $r = $this->send(ZK_CMD_GET_TIME);
        if ($r['code'] !== ZK_ACK_OK || strlen($r['data']) < 4) { return ''; }
        return zk_decode_time(unpack('V', $r['data'])[1]);
    }

    /** Release the lock for $seconds. Throws DoorException('refused') when the device says no. */
    public function unlock(int $seconds): void
    {
        $r = $this->send(ZK_CMD_UNLOCK, pack('V', $seconds * 10));   // the device counts in tenths of a second
        if ($r['code'] !== ZK_ACK_OK) { throw new DoorException('refused', 'The device refused to release the lock (code ' . $r['code'] . ').'); }
    }

    /**
     * Reboot the device (same as switching it off and on: people, fingerprints
     * and settings stay). True when the device confirmed before going down,
     * false when it took the command and hung up without a word. Throws
     * DoorException('refused') when it says no. The line is gone afterwards.
     */
    public function restart(): bool
    {
        $this->write(ZK_CMD_RESTART);
        try {
            $r = $this->receive();
        } catch (DoorException $e) {
            $r = null;   // already rebooting
        }
        if ($r && $r['code'] !== ZK_ACK_OK) { throw new DoorException('refused', 'The device refused to restart (code ' . $r['code'] . ').'); }
        @fclose($this->sock);   // no goodbye: it is no longer listening
        $this->sock = null;
        return $r !== null;
    }

    public function close(): void
    {
        if (!$this->sock) { return; }
        try { $this->send(ZK_CMD_EXIT); } catch (Throwable $e) { /* already gone */ }
        @fclose($this->sock);
        $this->sock = null;
    }

    /** How full the device is: ['users', 'fingers', 'userCap'], or null when it won't say. */
    public function sizes(): ?array
    {
        $r = $this->send(ZK_CMD_GET_FREE_SIZES);
        if ($r['code'] !== ZK_ACK_OK || strlen($r['data']) < 80) { return null; }
        $f = array_values(unpack('V20', $r['data']));
        return ['users' => $f[4], 'fingers' => $f[6], 'userCap' => $f[15]];
    }

    /**
     * Everyone enrolled on the device: [['uid', 'userId', 'name', 'role'], ...].
     * Their device passwords and card numbers are read past, never returned.
     */
    public function users(): array
    {
        return array_map(function ($u) { unset($u['raw']); return $u; }, $this->userRecords());
    }

    /**
     * Change one person's name on the device and nothing else: their record is
     * read, only the name bytes are replaced, and the same record goes back, so
     * the ID, role, device password, card and fingerprints stay as they were.
     * $userId must still belong to $uid (the list may have changed since it was
     * shown). Returns the old name. Throws DoorException('refused').
     */
    public function rename(int $uid, string $userId, string $name): string
    {
        $found = null;
        foreach ($this->userRecords() as $u) {
            if ($u['uid'] === $uid) { $found = $u; break; }
        }
        if (!$found || $found['userId'] !== $userId) {
            throw new DoorException('refused', 'That person is no longer on the device as listed. Refresh the list and try again.');
        }
        $old  = strlen($found['raw']) === 28;
        $room = $old ? 8 : 24;
        if (strlen($name) > door_name_max($old)) { throw new DoorException('refused', 'That name is too long for this device.'); }
        $rec = substr_replace($found['raw'], str_pad($name, $room, "\0"), $old ? 8 : 11, $room);
        $r = $this->send(ZK_CMD_USER_WRQ, $rec);
        if ($r['code'] !== ZK_ACK_OK) { throw new DoorException('refused', 'The device refused the change (code ' . $r['code'] . ').'); }
        $this->send(ZK_CMD_REFRESHDATA);
        return $found['name'];
    }

    /**
     * Put a new person on the device: ID number + name, an ordinary user with no
     * device password, card or fingerprint yet (the finger is scanned at the
     * device afterwards). Nobody already there is touched: the ID must be free
     * and the record takes the next unused slot. Returns that slot (uid).
     */
    public function add(string $userId, string $name): int
    {
        $all = $this->userRecords();
        if (!$all) { throw new DoorException('refused', 'The device has nobody enrolled yet, so WeDo cannot tell how it stores people. Add the first person at the device.'); }
        $cap = $this->sizes()['userCap'] ?? 0;
        if ($cap > 0 && count($all) >= $cap) { throw new DoorException('refused', 'The device is full (' . $cap . ' people).'); }
        $uid = 0; $like = null;
        foreach ($all as $u) {
            if ($u['userId'] === $userId) { throw new DoorException('refused', 'ID ' . $userId . ' is already on the device' . ($u['name'] !== '' ? ' (' . $u['name'] . ')' : '') . '.'); }
            $uid = max($uid, $u['uid']);
            if ($like === null && $u['role'] === 'User') { $like = $u['raw']; }   // an ordinary user to take the group from
        }
        $uid++;
        if ($uid > 65534) { throw new DoorException('refused', 'The device has no free slot left.'); }
        $like = $like ?? $all[0]['raw'];
        $old  = strlen($like) === 28;
        if (strlen($name) > door_name_max($old)) { throw new DoorException('refused', 'That name is too long for this device.'); }
        $rec = $old
            ? pack('vC', $uid, 0) . str_repeat("\0", 5) . str_pad($name, 8, "\0") . pack('V', 0) . "\0" . $like[21] . pack('v', 0) . pack('V', (int) $userId)
            : pack('vC', $uid, 0) . str_repeat("\0", 8) . str_pad($name, 24, "\0") . pack('V', 0) . "\0" . substr($like, 40, 7) . "\0" . str_pad($userId, 24, "\0");
        $r = $this->send(ZK_CMD_USER_WRQ, $rec);
        if ($r['code'] !== ZK_ACK_OK) { throw new DoorException('refused', 'The device refused the new person (code ' . $r['code'] . ').'); }
        $this->send(ZK_CMD_REFRESHDATA);
        return $uid;
    }

    /** users() plus each person's record exactly as the device holds it ('raw'). */
    private function userRecords(): array
    {
        $count = $this->sizes()['users'] ?? 0;
        if ($count < 1) { return []; }
        $blob = $this->readBuffer(ZK_CMD_USERTEMP_RRQ, ZK_FCT_USER);
        if (strlen($blob) <= 4) { return []; }
        $total = unpack('V', $blob)[1];
        $blob  = (string) substr($blob, 4);
        $size  = intdiv($total, $count);
        if ($size !== 28 && $size !== 72) { $size = strlen($blob) % 72 === 0 ? 72 : 28; }   // old / new firmware record
        $text = function (string $raw): string {
            $s = explode("\0", $raw, 2)[0];
            if (!mb_check_encoding($s, 'UTF-8')) { $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252'); }
            return trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $s) ?? '');
        };
        $out = [];
        for ($at = 0; $at + $size <= strlen($blob); $at += $size) {
            $rec = substr($blob, $at, $size);
            $h = unpack('vuid/Cpriv', $rec);
            if ($size === 28) {
                $name = $text(substr($rec, 8, 8));
                $userId = (string) unpack('V', substr($rec, 24, 4))[1];
            } else {
                $name = $text(substr($rec, 11, 24));
                $userId = $text(substr($rec, 48, 24));
            }
            $out[] = ['uid' => $h['uid'], 'userId' => $userId, 'name' => $name,
                      'role' => $h['priv'] === 0 ? 'User' : ($h['priv'] === 14 ? 'Admin' : 'Other'), 'raw' => $rec];
        }
        return $out;
    }

    /** One of the device's lists (users ...), fetched in pieces the way the device hands big answers over. */
    private function readBuffer(int $cmd, int $fct): string
    {
        $r = $this->send(ZK_CMD_PREPARE_BUFFER, pack('CvVV', 1, $cmd, $fct, 0));
        if ($r['code'] === ZK_CMD_DATA) { return $r['data']; }   // small enough to come back at once
        if ($r['code'] !== ZK_ACK_OK || strlen($r['data']) < 5) { throw new DoorException('refused', 'The device would not hand over its list (code ' . $r['code'] . ').'); }
        $size = unpack('V', substr($r['data'], 1, 4))[1];
        if ($size > ZK_LIST_MAX) { throw new DoorException('refused', 'The device\'s list is too large to show here.'); }

        $out = '';
        while (strlen($out) < $size) {
            $want = min(ZK_CHUNK, $size - strlen($out));
            $r = $this->send(ZK_CMD_READ_BUFFER, pack('VV', strlen($out), $want));
            if ($r['code'] === ZK_CMD_DATA) {
                $piece = $r['data'];
            } elseif ($r['code'] === ZK_CMD_PREPARE_DATA) {
                // "data follows": one or more data packets, then an OK
                $piece = '';
                while (strlen($piece) < $want) {
                    $f = $this->receive();
                    if ($f['code'] !== ZK_CMD_DATA) { throw new DoorException('refused', 'The device stopped part-way through its list.'); }
                    $piece .= $f['data'];
                }
                $this->receive();
            } else {
                throw new DoorException('refused', 'The device stopped part-way through its list (code ' . $r['code'] . ').');
            }
            if ($piece === '') { throw new DoorException('refused', 'The device stopped part-way through its list.'); }
            $out .= $piece;
        }
        $this->send(ZK_CMD_FREE_DATA);
        return substr($out, 0, $size);
    }

    /** Send one command, wait for its reply: ['code', 'session', 'data']. */
    private function send(int $cmd, string $data = ''): array
    {
        $this->write($cmd, $data);
        return $this->receive();
    }

    /** Send one command without waiting for the reply. */
    private function write(int $cmd, string $data = ''): void
    {
        // the checksum covers the header as it stood BEFORE the reply counter moves on
        $sum = zk_checksum(pack('v4', $cmd, 0, $this->session, $this->reply) . $data);
        $this->reply++;
        if ($this->reply >= ZK_USHRT_MAX) { $this->reply -= ZK_USHRT_MAX; }
        $packet = pack('v4', $cmd, $sum, $this->session, $this->reply) . $data;
        $frame  = ZK_TCP_MAGIC . pack('V', strlen($packet)) . $packet;
        if (@fwrite($this->sock, $frame) !== strlen($frame)) { throw new DoorException('offline', 'The connection to the device dropped.'); }
    }

    /** The next packet from the device: ['code', 'session', 'data']. */
    private function receive(): array
    {
        $top = $this->read(8);
        if (substr($top, 0, 4) !== ZK_TCP_MAGIC) { throw new DoorException('offline', 'That address did not answer like a biometric device.'); }
        $len = unpack('V', substr($top, 4))[1];
        if ($len < 8 || $len > 65536) { throw new DoorException('offline', 'That address did not answer like a biometric device.'); }
        $body = $this->read($len);
        $h = unpack('vcode/vsum/vsession/vreply', $body);
        $this->reply = $h['reply'];
        return ['code' => $h['code'], 'session' => $h['session'], 'data' => (string) substr($body, 8)];
    }

    private function read(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = @fread($this->sock, $n - strlen($buf));
            if ($chunk === false || $chunk === '') { throw new DoorException('offline', 'The device stopped answering.'); }
            $buf .= $chunk;
        }
        return $buf;
    }
}

/* ------------------------------------------------------------ what the page asks */

/**
 * Is the device there, and will it take our Comm Key?
 * ['state' => unset | online | auth | offline, 'msg', 'name', + online: 'serial', 'model', 'clock', 'ms', 'seconds']
 */
function door_status(): array
{
    $c = door_config();
    if (!$c) {
        return ['state' => 'unset', 'msg' => 'No door device is set up on this server yet. Someone with the "Door device settings" right can add it on the Settings tab.'];
    }
    $out = ['name' => $c['name'], 'seconds' => $c['seconds']];
    $t0 = microtime(true);
    try {
        $dev = new DoorDevice($c['host'], $c['port'], $c['key']);
        $dev->connect();
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $out += ['state' => 'online', 'msg' => 'Online and ready.', 'ms' => $ms,
                 'serial' => $dev->option('~SerialNumber'), 'model' => $dev->option('~DeviceName'), 'clock' => $dev->time()];
        $dev->close();
        return $out;
    } catch (DoorException $e) {
        if ($e->kind === 'auth') {
            return $out + ['state' => 'auth', 'msg' => 'The device is online but rejected the Comm Key. Check it on the Settings tab against the device menu (Comm. > PC Connection).'];
        }
        return $out + ['state' => 'offline', 'msg' => $e->getMessage() . ' It may be switched off, off the network, or this server may not be allowed to reach it.'];
    }
}

/**
 * Who is enrolled on the device, by name.
 * ['ok' => bool, 'msg', 'users' => [['userId', 'name', 'role'], ...], 'fingers' => int|null]
 */
function door_enrolled(): array
{
    $c = door_config();
    if (!$c) { return ['ok' => false, 'msg' => 'No door device is set up on this server yet.']; }
    try {
        $dev = new DoorDevice($c['host'], $c['port'], $c['key']);
        $dev->connect();
        $sizes = $dev->sizes();
        $users = $dev->users();
        $dev->close();
    } catch (DoorException $e) {
        return ['ok' => false, 'msg' => $e->kind === 'auth' ? 'The device rejected the Comm Key.' : $e->getMessage()];
    }
    usort($users, function ($a, $b) { return strnatcasecmp($a['name'] . ' ' . $a['userId'], $b['name'] . ' ' . $b['userId']); });
    return ['ok' => true, 'msg' => '', 'users' => $users, 'fingers' => $sizes['fingers'] ?? null];
}

/** Longest name the device keeps: 8 letters on old firmware, 23 on the rest. */
function door_name_max(bool $oldFirmware = false): int { return $oldFirmware ? 8 : 23; }

/** A name as the device can hold it, or the reason it can't: [name, null] | [null, message]. */
function door_name_clean(string $name): array
{
    $name = trim(preg_replace('/\s+/', ' ', $name));
    if ($name === '') { return [null, 'Type the name first.']; }
    // the device's screen only draws plain letters: no ñ, accents or emoji
    if (!preg_match('/^[A-Za-z0-9 .,\'-]+$/', $name)) {
        return [null, 'Use plain letters, numbers, spaces and . , \' - only (N instead of Ñ): the device cannot show other characters.'];
    }
    if (strlen($name) > door_name_max()) { return [null, 'Keep the name to ' . door_name_max() . ' characters: that is all the device stores.']; }
    return [$name, null];
}

/** Names of the people employed now, for the "Add person" picker (the device has no link to WeDo). */
function door_employee_names(PDO $pdo): array
{
    try {
        $st = $pdo->query("SELECT TRIM(CONCAT(COALESCE(EmpFN, ''), ' ', COALESCE(EmpLN, ''))) AS n
                             FROM employees WHERE EmpStatusID = 1 ORDER BY EmpFN, EmpLN LIMIT 3000");
        return array_values(array_unique(array_filter($st->fetchAll(PDO::FETCH_COLUMN), 'strlen')));
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Put a new person on the device (ID number + name; their fingerprint is
 * scanned at the device afterwards) and log it. ['ok' => bool, 'msg', 'user']
 */
function door_add(PDO $pdo, string $actor, string $userId, string $name): array
{
    $userId = trim($userId);
    if (!preg_match('/^[1-9][0-9]{0,8}$/', $userId)) { return ['ok' => false, 'msg' => 'The ID is a number from 1 to 999999999, with no letters or spaces.']; }
    [$name, $bad] = door_name_clean($name);
    if ($bad) { return ['ok' => false, 'msg' => $bad]; }
    $c = door_config();
    if (!$c) { return ['ok' => false, 'msg' => 'No door device is set up on this server yet.']; }

    $what = 'ID ' . $userId . ': ';
    try {
        $dev = new DoorDevice($c['host'], $c['port'], $c['key']);
        $dev->connect();
        $uid = $dev->add($userId, $name);
        $dev->close();
    } catch (DoorException $e) {
        $why = $e->kind === 'auth' ? 'The device rejected the Comm Key.' : $e->getMessage();
        door_log_add($pdo, $actor, 'failed', $what . $why, '', 0, 'add');
        return ['ok' => false, 'msg' => 'Nobody was added. ' . $why];
    }
    door_log_add($pdo, $actor, 'ok', $what . $name, '', 0, 'add');
    return ['ok' => true, 'msg' => $name . ' is on the device as ID ' . $userId . '. Their fingerprint still has to be enrolled at the device.',
            'user' => ['uid' => $uid, 'userId' => $userId, 'name' => $name, 'role' => 'User']];
}

/**
 * Correct one enrolled person's name on the device (nothing else about them
 * changes) and log it. ['ok' => bool, 'msg', 'name']
 */
function door_rename(PDO $pdo, string $actor, int $uid, string $userId, string $name): array
{
    [$name, $bad] = door_name_clean($name);
    if ($bad) { return ['ok' => false, 'msg' => $bad]; }
    $c = door_config();
    if (!$c) { return ['ok' => false, 'msg' => 'No door device is set up on this server yet.']; }

    $what = 'ID ' . $userId . ': ';
    try {
        $dev = new DoorDevice($c['host'], $c['port'], $c['key']);
        $dev->connect();
        $old = $dev->rename($uid, $userId, $name);
        $dev->close();
    } catch (DoorException $e) {
        $why = $e->kind === 'auth' ? 'The device rejected the Comm Key.' : $e->getMessage();
        door_log_add($pdo, $actor, 'failed', $what . $why, '', 0, 'rename');
        return ['ok' => false, 'msg' => 'The name was NOT changed. ' . $why];
    }
    door_log_add($pdo, $actor, 'ok', $what . ($old !== '' ? $old : '(no name)') . ' → ' . $name, '', 0, 'rename');
    return ['ok' => true, 'msg' => 'Name changed on the device.', 'name' => $name];
}

/** Write one try to door_log ($action: unlock | rename | add | restart | settings | alert). */
function door_log_add(PDO $pdo, string $actor, string $result, string $detail, string $note, int $seconds, string $action = 'unlock'): void
{
    $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO door_log (EmpID, Action, Result, Detail, Note, Seconds, IP, CreatedAt)
                   VALUES (:e, :a, :r, :d, :n, :s, :ip, :at)")
        ->execute([':e' => $actor, ':a' => $action, ':r' => $result, ':d' => mb_substr($detail, 0, 200) ?: null, ':n' => $note !== '' ? $note : null,
                   ':s' => $seconds, ':ip' => mb_substr(wd_client_ip(), 0, 45), ':at' => $now]);
}

/**
 * Release the lock for the configured seconds and log it either way.
 * ['ok' => bool, 'msg', 'seconds']
 */
function door_unlock(PDO $pdo, string $actor, string $note = ''): array
{
    $note = mb_substr(trim(preg_replace('/\s+/', ' ', $note)), 0, 150);
    $c = door_config();
    if (!$c) { return ['ok' => false, 'msg' => 'No door device is set up on this server yet.']; }

    // a second tap right after the first: the lock is still released, don't fire again
    $last = $pdo->prepare("SELECT CreatedAt FROM door_log WHERE EmpID = :e AND Action = 'unlock' AND Result = 'ok' ORDER BY id DESC LIMIT 1");
    $last->execute([':e' => $actor]);
    $at = $last->fetchColumn();
    $tz = new DateTimeZone('Asia/Manila');
    if ($at && (new DateTimeImmutable('now', $tz))->getTimestamp() - (new DateTimeImmutable($at, $tz))->getTimestamp() < DOOR_UNLOCK_GAP) {
        return ['ok' => false, 'msg' => 'The door was just unlocked. Give it a moment.'];
    }

    try {
        $dev = new DoorDevice($c['host'], $c['port'], $c['key']);
        $dev->connect();
        $dev->unlock($c['seconds']);
        $dev->close();
    } catch (DoorException $e) {
        $why = $e->kind === 'auth' ? 'The device rejected the Comm Key.' : $e->getMessage();
        door_log_add($pdo, $actor, 'failed', $why, $note, $c['seconds']);
        return ['ok' => false, 'msg' => 'The door was NOT unlocked. ' . $why];
    }
    door_log_add($pdo, $actor, 'ok', '', $note, $c['seconds']);
    return ['ok' => true, 'msg' => 'Unlocked for ' . $c['seconds'] . ' seconds.', 'seconds' => $c['seconds']];
}

/**
 * Reboot the device and log it either way. Nothing on the device is erased,
 * but nobody can scan a finger (or unlock from here) until it is back up,
 * about a minute. ['ok' => bool, 'msg']
 */
function door_restart(PDO $pdo, string $actor): array
{
    $c = door_config();
    if (!$c) { return ['ok' => false, 'msg' => 'No door device is set up on this server yet.']; }

    // it is still starting up from the last one: a second restart only makes the wait longer
    $at = $pdo->query("SELECT CreatedAt FROM door_log WHERE Action = 'restart' AND Result = 'ok' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $tz = new DateTimeZone('Asia/Manila');
    if ($at && (new DateTimeImmutable('now', $tz))->getTimestamp() - (new DateTimeImmutable($at, $tz))->getTimestamp() < DOOR_RESTART_GAP) {
        return ['ok' => false, 'msg' => 'The device was restarted a moment ago and is still starting up. Give it two minutes.'];
    }

    try {
        $dev = new DoorDevice($c['host'], $c['port'], $c['key']);
        $dev->connect();
        $confirmed = $dev->restart();
    } catch (DoorException $e) {
        $why = $e->kind === 'auth' ? 'The device rejected the Comm Key.' : $e->getMessage();
        door_log_add($pdo, $actor, 'failed', $why, '', 0, 'restart');
        return ['ok' => false, 'msg' => 'The device was NOT restarted. ' . $why];
    }
    door_log_add($pdo, $actor, 'ok', $confirmed ? '' : 'Sent; the device hung up without confirming', '', 0, 'restart');
    return ['ok' => true, 'msg' => $confirmed
        ? 'The device is restarting. It should be back in about a minute.'
        : 'The restart was sent, but the device hung up without confirming. It should be back in about a minute.'];
}

/** The latest tries, newest first, with the person's name. */
function door_log_rows(PDO $pdo, int $limit = 30): array
{
    $st = $pdo->query("SELECT l.id, l.EmpID, l.Action, l.Result, l.Detail, l.Note, l.Seconds, l.CreatedAt,
                              TRIM(CONCAT(COALESCE(e.EmpFN, ''), ' ', COALESCE(e.EmpLN, ''))) AS name
                         FROM door_log l LEFT JOIN employees e ON e.EmpID = l.EmpID
                        ORDER BY l.id DESC LIMIT " . max(1, min(200, $limit)));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['id' => (int) $r['id'], 'who' => $r['name'] !== '' ? $r['name'] : $r['EmpID'], 'ok' => $r['Result'] === 'ok',
                  'action' => in_array($r['Action'], ['rename', 'add', 'restart', 'settings', 'alert'], true) ? $r['Action'] : 'unlock', 'detail' => (string) $r['Detail'], 'note' => (string) $r['Note'], 'seconds' => (int) $r['Seconds'],
                  'at' => date('M j, Y g:i:s A', strtotime($r['CreatedAt']))];
    }
    return $out;
}
