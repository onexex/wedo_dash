<?php
/* =============================================================================
 * includes/door-alert-lib.php — Door Control > Alerts.
 *
 * Tells the chosen people on their phones (WeDo app, includes/push-lib.php)
 * when the office biometric cannot be reached or rejects WeDo's Comm Key, and
 * again when it works. Tables: sql/2026-12-28-add-door-alerts.sql.
 *
 * The device is looked at by:
 *   - tools/door-check.php, a cron job every 5 minutes (tools/door-check.md)
 *   - query/door-watch.php, asked for by any open WeDo page when the cron has
 *     not looked for DOOR_ALERT_PAGE_GAP seconds
 *   - Door Control itself, whenever it checks the device
 *
 * One outage = one alert, a reminder every DOOR_ALERT_REPEAT while it lasts,
 * and one "working again". People are told once it has been down for
 * DOOR_ALERT_GRACE, so a restart, a network hiccup or a Comm Key mistyped on
 * the Settings tab and corrected right away wakes nobody up.
 * ========================================================================== */

require_once __DIR__ . '/door-lib.php';
require_once __DIR__ . '/push-lib.php';

const DOOR_ALERT_GRACE    = 240;     // seconds down before anyone is told (a restart takes about a minute)
const DOOR_ALERT_REPEAT   = 86400;   // seconds between reminders while it is still down
const DOOR_ALERT_PAGE_GAP = 600;     // a page load only checks when nothing else did for this long
const DOOR_ALERT_MAX      = 20;      // most people on the list

/** Whether the alert tables exist (the migration has run on this server). */
function door_alert_ready(PDO $pdo): bool
{
    try {
        $pdo->query("SELECT 1 FROM door_alert_people LIMIT 1");
        $pdo->query("SELECT 1 FROM door_alert_state LIMIT 1");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function door_alert_stamp(int $t, string $format = 'Y-m-d H:i:s'): string
{
    return (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone('Asia/Manila'))->format($format);
}

function door_alert_time(string $stamp): int
{
    return (new DateTimeImmutable($stamp, new DateTimeZone('Asia/Manila')))->getTimestamp();
}

/* ------------------------------------------------------------ who is notified */

/** EmpIDs of the chosen people who are still employed. */
function door_alert_people(PDO $pdo): array
{
    return array_map('strval', $pdo->query("SELECT p.EmpID FROM door_alert_people p JOIN employees e ON e.EmpID = p.EmpID
                                             WHERE e.EmpStatusID = 1 ORDER BY p.EmpID")->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * What the Alerts tab shows: everyone employed ('phone' = has the WeDo app
 * signed in, without it nothing can reach them), who is chosen, and whether
 * this server can send phone notifications at all.
 */
function door_alert_form(PDO $pdo): array
{
    $phones = [];
    try {
        $phones = array_flip(array_map('strval', $pdo->query("SELECT DISTINCT EmpID FROM push_devices")->fetchAll(PDO::FETCH_COLUMN)));
    } catch (Throwable $e) { /* sql/2026-10-07-add-push-devices.sql not run: nobody has the app */ }
    $st = $pdo->query("SELECT EmpID, TRIM(CONCAT(COALESCE(EmpFN, ''), ' ', COALESCE(EmpLN, ''))) AS n
                         FROM employees WHERE EmpStatusID = 1 ORDER BY EmpFN, EmpLN LIMIT 3000");
    $staff = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (string) $r['EmpID'];
        $staff[$id] = ['id' => $id, 'name' => $r['n'] !== '' ? $r['n'] : $id, 'phone' => isset($phones[$id])];
    }
    return ['staff' => array_values($staff), 'chosen' => door_alert_people($pdo), 'push' => push_enabled(), 'max' => DOOR_ALERT_MAX];
}

/** Replace the list of people to notify and log it. ['ok' => bool, 'msg', 'chosen'] */
function door_alert_save(PDO $pdo, string $actor, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map(fn($i) => is_scalar($i) ? trim((string) $i) : '', $ids), 'strlen')));
    if (count($ids) > DOOR_ALERT_MAX) { return ['ok' => false, 'msg' => 'Choose at most ' . DOOR_ALERT_MAX . ' people.']; }
    if ($ids) {
        $st = $pdo->prepare("SELECT EmpID FROM employees WHERE EmpStatusID = 1 AND EmpID IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute($ids);
        $found = array_values(array_unique(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN))));
        if (count($found) !== count($ids)) { return ['ok' => false, 'msg' => 'Someone on the list is no longer employed. Reload the page and choose again.']; }
        $ids = $found;
    }
    $was = array_map('strval', $pdo->query("SELECT EmpID FROM door_alert_people")->fetchAll(PDO::FETCH_COLUMN));
    if (!array_diff($ids, $was) && !array_diff($was, $ids)) {
        return ['ok' => true, 'msg' => 'Nothing to save: the list is already like that.', 'chosen' => door_alert_people($pdo)];
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE FROM door_alert_people");
        $add = $pdo->prepare("INSERT INTO door_alert_people (EmpID, AddedBy, AddedAt) VALUES (?, ?, ?)");
        foreach ($ids as $id) { $add->execute([$id, $actor, door_alert_stamp(time())]); }
        $n = count($ids);
        door_log_add($pdo, $actor, 'ok', 'Changed: who is alerted (' . ($n === 0 ? 'nobody' : $n . ($n === 1 ? ' person' : ' people')) . ')', '', 0, 'settings');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['ok' => true, 'msg' => $ids ? 'Saved. They will be notified when the device stops working.' : 'Saved. Nobody will be notified.', 'chosen' => door_alert_people($pdo)];
}

/* -------------------------------------------------------------------- sending */

/** Send to everyone chosen. Returns how many phones it went to. */
function door_alert_send(PDO $pdo, string $title, string $body): int
{
    // tapping it opens Door Control, but only for the people who may open that page
    $may = []; $others = [];
    foreach (door_alert_people($pdo) as $id) {
        if (door_can($pdo, $id)) { $may[] = $id; } else { $others[] = $id; }
    }
    return push_send($pdo, $may, $title, $body, ['url' => 'door', 'tag' => 'door-alert'])
         + push_send($pdo, $others, $title, $body, ['url' => 'notifications.php', 'tag' => 'door-alert']);
}

/** [title, body] of the alert. $state: offline | auth. The device's address and key are never in it. */
function door_alert_text(string $state, string $door, string $since, bool $again = false): array
{
    $still = $again ? 'still ' : '';
    if ($state === 'auth') {
        return [$door . ': Comm Key ' . $still . 'rejected',
                'The biometric answers but does not accept WeDo\'s Comm Key (since ' . $since . '). The door can\'t be unlocked from WeDo until the key in Door Control > Settings matches the device.'];
    }
    return [$door . ': biometric ' . $still . 'offline',
            'WeDo can\'t reach the biometric (since ' . $since . '). The door can\'t be unlocked from WeDo. Check the device\'s power and network.'];
}

/** The example: the same alert, marked as a test, to everyone chosen. ['ok' => bool, 'msg'] */
function door_alert_test(PDO $pdo, string $actor): array
{
    if (!door_alert_people($pdo)) { return ['ok' => false, 'msg' => 'Choose who to notify and save first.']; }
    if (!push_enabled()) { return ['ok' => false, 'msg' => 'Nothing was sent: phone notifications are not set up on this server (no Firebase key).']; }
    $door = door_config()['name'] ?? 'Office door';
    $n = door_alert_send($pdo, 'TEST - ' . $door . ': biometric offline',
        'This is only a test, the door is fine. You will get an alert like this when WeDo can\'t reach the biometric or its Comm Key is rejected.');
    if ($n === 0) { return ['ok' => false, 'msg' => 'Nothing was sent: no phone could be reached. The people chosen need the WeDo app, signed in.']; }
    $phones = $n . ($n === 1 ? ' phone' : ' phones');
    door_log_add($pdo, $actor, 'ok', 'Test sent to ' . $phones, '', 0, 'alert');
    return ['ok' => true, 'msg' => 'Test sent to ' . $phones . '.'];
}

/* ------------------------------------------------------------------- checking */

/**
 * Note how the device was just found (door_status()) and tell people if that
 * calls for it. Returns what it did: none | waiting | alert | reminder |
 * recovered | unsent (due, but no phone took it: tried again at the next check) | busy
 */
function door_alert_observe(PDO $pdo, array $status, ?int $now = null): string
{
    $state = $status['state'] ?? '';
    if (!in_array($state, ['online', 'offline', 'auth'], true)) { return 'none'; }   // no device set up here
    $now = $now ?? time();

    // two checks at the same moment must not both send
    if ((int) $pdo->query("SELECT GET_LOCK(CONCAT(DATABASE(), '.door_alert'), 0)")->fetchColumn() !== 1) { return 'busy'; }
    try {
        $was   = $pdo->query("SELECT State, Since, AlertedAt FROM door_alert_state WHERE id = 1")->fetch(PDO::FETCH_ASSOC) ?: null;
        $up    = $state === 'online';
        $same  = $was && ($was['State'] === 'online') === $up;      // offline <-> Comm Key rejected is still the same outage
        $since = $same ? door_alert_time($was['Since']) : $now;
        $told  = $was && $was['AlertedAt'] !== null ? door_alert_time($was['AlertedAt']) : null;
        $door  = $status['name'] ?? 'Office door';
        $did   = 'none';
        $sent  = 0;

        if ($up) {
            if ($told !== null) {
                $sent = door_alert_send($pdo, $door . ': working again', 'The biometric is back online and WeDo can unlock the door.');
                $did  = 'recovered';
                $told = null;
            }
        } elseif ($told === null ? $now - $since >= DOOR_ALERT_GRACE : $now - $told >= DOOR_ALERT_REPEAT) {
            $again = $told !== null;
            [$title, $body] = door_alert_text($state, $door, door_alert_stamp($since, 'M j, g:i A'), $again);
            $sent = door_alert_send($pdo, $title, $body);
            $did  = $sent ? ($again ? 'reminder' : 'alert') : 'unsent';
            if ($sent) { $told = $now; }
        } elseif ($told === null) {
            $did = 'waiting';
        }

        $pdo->prepare("REPLACE INTO door_alert_state (id, State, Since, CheckedAt, AlertedAt) VALUES (1, ?, ?, ?, ?)")
            ->execute([$state, door_alert_stamp($since), door_alert_stamp($now), $told === null ? null : door_alert_stamp($told)]);
        if ($sent) {
            $what = $up ? 'Working again' : ($state === 'auth' ? 'Comm Key rejected' : 'Device offline');
            door_log_add($pdo, 'WeDo', 'ok', $what . ': sent to ' . $sent . ($sent === 1 ? ' phone' : ' phones'), '', 0, 'alert');
        }
        return $did;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.door_alert'))");
    }
}

/** Is it a page load's turn to check: someone wants alerts, a device is set up, and nothing has looked lately? */
function door_alert_due(PDO $pdo, ?int $now = null): bool
{
    if (!door_alert_ready($pdo) || !door_config() || !door_alert_people($pdo)) { return false; }
    $at = $pdo->query("SELECT CheckedAt FROM door_alert_state WHERE id = 1")->fetchColumn();
    return !$at || ($now ?? time()) - door_alert_time((string) $at) >= DOOR_ALERT_PAGE_GAP;
}

/**
 * Ask the device and tell people if needed. ['status' => off (no migration) |
 * unset (no device) | nobody (no one chosen) | checked, + checked: 'state', 'did']
 */
function door_alert_check(PDO $pdo): array
{
    if (!door_ready($pdo) || !door_alert_ready($pdo)) { return ['status' => 'off']; }
    if (!door_config()) { return ['status' => 'unset']; }
    if (!door_alert_people($pdo)) { return ['status' => 'nobody']; }
    $s = door_status();
    return ['status' => 'checked', 'state' => $s['state'], 'did' => door_alert_observe($pdo, $s)];
}
