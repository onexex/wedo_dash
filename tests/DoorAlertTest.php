<?php
namespace Wedo\Tests;

use Wedo\Tests\Support\AppTestCase;

/**
 * Door Control > Alerts: the chosen people get a phone notification when the
 * biometric can't be reached or rejects the Comm Key.
 *
 *   includes/door-alert-lib.php   who, when, what it says
 *   query/door-action.php         alerts (save the list) + alerttest
 *   query/door-watch.php          page-load fallback
 *   tools/door-check.php          the cron job
 *
 * Nothing is sent: WEDO_PUSH_LOG collects the notifications in a file. The
 * device is tests/Support/fake-zk-device.php, or a port nobody listens on.
 */
final class DoorAlertTest extends AppTestCase
{
    private const TOKEN = 'door-test-token';
    private const KEY   = 4321;
    private const T0    = 1798423200;   // 2026-12-28 10:00:00 Manila

    /** @var resource|null */
    private $device = null;
    private string $tmp = '';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/includes/door-alert-lib.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wedo-test-dooralert-' . bin2hex(random_bytes(4));
        putenv('WEDO_DOOR_DIR=' . $this->tmp . '.settings');   // never this machine's own uploads/door/
        putenv('WEDO_DOOR_HOST=127.0.0.1');
        putenv('WEDO_DOOR_PORT=1');                            // nobody there: offline
        putenv('WEDO_PUSH_LOG=' . $this->tmp . '.push');
        $c = $GLOBALS['WEDO_TEST_DB'];
        foreach (['DB_HOST' => 'host', 'DB_USER' => 'user', 'DB_PASS' => 'pass', 'DB_NAME' => 'name'] as $env => $k) { putenv($env . '=' . $c[$k]); }
    }

    protected function tearDown(): void
    {
        if ($this->device) { proc_terminate($this->device); proc_close($this->device); $this->device = null; }
        foreach (['.push', '.seen', '.err'] as $f) { @unlink($this->tmp . $f); }
        foreach (['WEDO_DOOR_DIR', 'WEDO_DOOR_HOST', 'WEDO_DOOR_PORT', 'WEDO_DOOR_KEY', 'WEDO_PUSH_LOG', 'DB_HOST', 'DB_USER', 'DB_PASS', 'DB_NAME'] as $v) { putenv($v); }
        parent::tearDown();
    }

    private function startDevice(int $ourKey): void
    {
        $cmd = [PHP_BINARY, dirname(__DIR__) . '/tests/Support/fake-zk-device.php', (string) self::KEY, $this->tmp . '.seen'];
        $this->device = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $this->tmp . '.err', 'a']], $pipes);
        $port = (int) fgets($pipes[1]);
        $this->assertGreaterThan(0, $port, 'the fake device started');
        putenv('WEDO_DOOR_PORT=' . $port);
        putenv('WEDO_DOOR_KEY=' . $ourKey);
    }

    /** The notifications "sent" so far. */
    private function pushes(): array
    {
        return is_file($this->tmp . '.push') ? array_map(fn($l) => json_decode($l, true), file($this->tmp . '.push', FILE_IGNORE_NEW_LINES)) : [];
    }

    private function choose(string ...$ids): void
    {
        $this->assertTrue(door_alert_save(self::db(), self::ADMIN, $ids)['ok']);
        foreach ($ids as $id) { push_register(self::db(), $id, 'phone-of-' . $id); }
    }

    private function grant(string $emp, string ...$rights): void
    {
        foreach ($rights as $r) { self::db()->prepare("UPDATE accessrights SET `$r` = 2 WHERE EmpID = ?")->execute([$emp]); }
    }

    private function see(string $state, int $after): string
    {
        return door_alert_observe(self::db(), ['state' => $state, 'name' => 'Front door'], self::T0 + $after);
    }

    private function as(string $id): array
    {
        return ['id' => $id, 'UserType' => 3, 'CompanyName' => 'TestCo', 'CompanyColor' => '#f93627', 'CompID' => 'TC', 'door_csrf' => self::TOKEN];
    }

    private function act(?array $session, array $post, string $token = self::TOKEN): array
    {
        $res = $this->request('query/door-action.php', [], $post + ['token' => $token], $session);
        $this->assertNoPhpErrors($res['body']);
        return [$res['status'], json_decode($res['body'], true) ?? []];
    }

    // ------------------------------------------------------------------ when

    public function testOneAlertPerOutageThenADailyReminderThenWorkingAgain(): void
    {
        $this->choose(self::EMP);
        $this->assertSame('none', $this->see('online', 0));
        $this->assertSame('waiting', $this->see('offline', 300));
        $this->assertSame('waiting', $this->see('offline', 330), 'a second look right after proves nothing');
        $this->assertSame([], $this->pushes());

        $this->assertSame('alert', $this->see('offline', 600));
        $this->assertSame('none', $this->see('offline', 900));
        $this->assertSame('none', $this->see('auth', 1200), 'another reason, still the same outage');
        $this->assertCount(1, $this->pushes());
        $p = $this->pushes()[0];
        $this->assertSame([[self::EMP], 'Front door: biometric offline'], [$p['to'], $p['title']]);
        $this->assertStringContainsString('since Dec 28, 10:05 AM', $p['body']);
        $this->assertStringNotContainsString('127.0.0.1', json_encode($p));

        $this->assertSame('reminder', $this->see('offline', 600 + DOOR_ALERT_REPEAT));
        $this->assertSame('recovered', $this->see('online', 700 + DOOR_ALERT_REPEAT));
        $this->assertSame('none', $this->see('online', 1000 + DOOR_ALERT_REPEAT));
        $this->assertSame(['Front door: biometric offline', 'Front door: biometric still offline', 'Front door: working again'], array_column($this->pushes(), 'title'));

        $log = $this->rows("SELECT EmpID, Action, Detail FROM door_log WHERE Action = 'alert' ORDER BY id");
        $this->assertSame(['Device offline: sent to 1 phone', 'Device offline: sent to 1 phone', 'Working again: sent to 1 phone'], array_column($log, 'Detail'));
        $this->assertSame(['WeDo', 'alert'], [door_log_rows(self::db())[0]['who'], door_log_rows(self::db())[0]['action']]);
    }

    public function testARestartOrAShortDropAlertsNobody(): void
    {
        $this->choose(self::EMP);
        $this->see('online', 0);
        $this->assertSame('waiting', $this->see('offline', 300));
        $this->assertSame('none', $this->see('online', 600));
        $this->assertSame('waiting', $this->see('offline', 900), 'the wait starts over');
        $this->assertSame([], $this->pushes());
    }

    public function testARejectedCommKeySaysSo(): void
    {
        $this->choose(self::EMP);
        $this->see('auth', 0);
        $this->assertSame('alert', $this->see('auth', 300));
        $this->assertSame('Front door: Comm Key rejected', $this->pushes()[0]['title']);
        $this->assertStringContainsString('Door Control > Settings', $this->pushes()[0]['body']);
    }

    public function testAnAlertNoPhoneTookIsTriedAgain(): void
    {
        $this->assertTrue(door_alert_save(self::db(), self::ADMIN, [self::EMP])['ok']);   // no app yet
        $this->see('offline', 0);
        $this->assertSame('unsent', $this->see('offline', 300));
        push_register(self::db(), self::EMP, 'phone');
        $this->assertSame('alert', $this->see('offline', 600));
        $this->assertCount(1, $this->pushes());
    }

    public function testNoDeviceSetUpIsNotAnOutage(): void
    {
        $this->choose(self::EMP);
        $this->assertSame('none', door_alert_observe(self::db(), ['state' => 'unset'], self::T0));
        putenv('WEDO_DOOR_HOST=-');
        $this->assertSame(['status' => 'unset'], door_alert_check(self::db()));
        $this->assertSame([], $this->rows('SELECT * FROM door_alert_state'));
    }

    public function testTappingItOpensDoorControlOnlyForThoseWhoMay(): void
    {
        $this->grant(self::ADMIN, 'doorctl');
        $this->choose(self::ADMIN, self::EMP);
        $this->see('offline', 0);
        $this->see('offline', 300);
        $urls = [];
        foreach ($this->pushes() as $p) { foreach ($p['to'] as $id) { $urls[$id] = $p['data']['url']; } }
        $this->assertSame([self::ADMIN => 'door', self::EMP => 'notifications.php'], $urls);
    }

    public function testSomeoneWhoLeftIsNoLongerNotified(): void
    {
        $this->choose(self::ADMIN, self::EMP);
        self::db()->prepare("UPDATE employees SET EmpStatusID = 2 WHERE EmpID = ?")->execute([self::EMP]);
        $this->see('offline', 0);
        $this->see('offline', 300);
        $this->assertSame([[self::ADMIN]], array_column($this->pushes(), 'to'));
    }

    // ------------------------------------------------------------------ the list and the test

    public function testTheListNeedsTheSettingsRight(): void
    {
        $save = ['action' => 'alerts', 'people' => json_encode([self::EMP])];
        $this->assertSame(401, $this->act(null, $save)[0]);
        $this->grant(self::ADMIN, 'doorctl');   // Door Control only
        foreach ([$save, ['action' => 'alerttest']] as $post) { $this->assertSame(403, $this->act($this->as(self::ADMIN), $post)[0]); }
        $body = $this->request('door.php', [], [], $this->as(self::ADMIN))['body'];
        $this->assertNull($this->dom($body)->query("//*[@id='doorTabAlert' or @id='doorAl']")->item(0));

        $this->grant(self::ADMIN, 'doorset');
        $this->assertSame(419, $this->act($this->as(self::ADMIN), $save, 'not-the-token')[0]);
        $this->assertSame([], door_alert_people(self::db()));

        [$code, $j] = $this->act($this->as(self::ADMIN), $save);
        $this->assertSame([200, [self::EMP]], [$code, $j['chosen']]);
        $this->assertSame('Changed: who is alerted (1 person)', $j['log'][0]['detail']);
        $body = $this->request('door.php', [], [], $this->as(self::ADMIN))['body'];
        $this->assertNoPhpErrors($body);
        $this->assertNotNull($this->dom($body)->query("//form[@id='doorAl']")->item(0));

        // nobody again; and only employed people, as a list
        $this->assertSame([], $this->act($this->as(self::ADMIN), ['action' => 'alerts', 'people' => '[]'])[1]['chosen']);
        foreach (['["NOPE-1"]', 'x', '', '[["a"]]extra'] as $bad) {
            $this->assertSame(422, $this->act($this->as(self::ADMIN), ['action' => 'alerts', 'people' => $bad])[0], $bad);
        }
    }

    public function testSendATestGoesToTheChosenPeopleAndSaysItIsATest(): void
    {
        $this->grant(self::ADMIN, 'doorctl', 'doorset');
        $me = $this->as(self::ADMIN);
        $this->assertSame(422, $this->act($me, ['action' => 'alerttest'])[0], 'nobody chosen');
        door_alert_save(self::db(), self::ADMIN, [self::EMP]);
        [$code, $j] = $this->act($me, ['action' => 'alerttest']);
        $this->assertSame(422, $code, 'no phone');
        $this->assertStringContainsString('WeDo app', $j['msg']);

        push_register(self::db(), self::EMP, 'phone');
        [$code, $j] = $this->act($me, ['action' => 'alerttest']);
        $this->assertSame([200, 'Test sent to 1 phone.', 'alert'], [$code, $j['msg'], $j['log'][0]['action']]);
        $this->assertStringStartsWith('TEST', $this->pushes()[0]['title']);
        $this->assertSame([self::EMP], $this->pushes()[0]['to']);
        $this->assertSame([], $this->rows('SELECT * FROM door_alert_state'), 'a test is not an outage');

        putenv('WEDO_PUSH_LOG');   // a server without the Firebase key says so
        [$code, $j] = $this->act($me, ['action' => 'alerttest']);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('not set up', $j['msg']);
    }

    // ------------------------------------------------------------------ who looks

    private function cron(): string
    {
        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/door-check.php'));
    }

    public function testTheCronJobAsksTheRealDeviceAndAlerts(): void
    {
        $this->assertStringContainsString('nobody is chosen', $this->cron());
        $this->choose(self::EMP);
        $this->startDevice(self::KEY + 1);   // the wrong Comm Key
        $this->assertStringContainsString('auth, alert if it is still down', $this->cron());
        self::db()->exec("UPDATE door_alert_state SET Since = Since - INTERVAL 5 MINUTE");
        $this->assertStringContainsString('ALERT SENT', $this->cron());
        $this->assertStringContainsString('Comm Key rejected', $this->pushes()[0]['title']);

        putenv('WEDO_DOOR_KEY=' . self::KEY);
        $this->assertStringContainsString('"working again" sent', $this->cron());
        $this->assertFileDoesNotExist($this->tmp . '.seen', 'the door was never unlocked');
    }

    public function testAPageLoadChecksOnlyWhenTheCronHasNot(): void
    {
        $this->startDevice(self::KEY);
        $asked = fn() => str_contains($this->request('idcard.php', [], [], $this->asAdmin())['body'], 'query/door-watch.php');
        $watch = fn(?array $s) => $this->request('query/door-watch.php', [], ['x' => 1], $s);
        $checked = fn() => $this->row('SELECT State, CheckedAt FROM door_alert_state');

        $this->assertFalse($asked(), 'nobody wants alerts');
        $this->choose(self::EMP);
        $this->assertTrue($asked());
        $watch(null);
        $this->assertNull($checked(), 'not signed in: nothing');
        $res = $watch($this->asEmployee());
        $this->assertSame('', trim($res['body']));
        $this->assertSame('online', $checked()['State']);

        $this->assertFalse($asked(), 'just checked');
        self::db()->exec("UPDATE door_alert_state SET CheckedAt = CheckedAt - INTERVAL 11 MINUTE, State = 'offline'");
        $this->assertTrue($asked());
    }

    public function testOpeningDoorControlCountsAsACheck(): void
    {
        $this->grant(self::ADMIN, 'doorctl');
        $this->choose(self::EMP);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'status']);
        $this->assertSame([200, 'offline'], [$code, $j['device']['state']]);
        $this->assertSame('offline', $this->row('SELECT State FROM door_alert_state')['State']);
    }

    public function testEverythingStaysQuietBeforeTheMigration(): void
    {
        $db = self::db();
        $db->exec('RENAME TABLE door_alert_people TO door_alert_people_x');
        try {
            $this->grant(self::ADMIN, 'doorctl', 'doorset');
            $body = $this->request('door.php', [], [], $this->as(self::ADMIN))['body'];
            $this->assertNoPhpErrors($body);
            $this->assertNull($this->dom($body)->query("//*[@id='doorTabAlert']")->item(0));
            $this->assertSame(200, $this->act($this->as(self::ADMIN), ['action' => 'status'])[0]);
            $this->assertSame(503, $this->act($this->as(self::ADMIN), ['action' => 'alerttest'])[0]);
            $this->assertSame(['status' => 'off'], door_alert_check($db));
        } finally {
            $db->exec('RENAME TABLE door_alert_people_x TO door_alert_people');
        }
    }
}
