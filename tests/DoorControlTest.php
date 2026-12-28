<?php
namespace Wedo\Tests;

use Wedo\Tests\Support\AppTestCase;

/**
 * Management > Door Control: holders of the `doorctl` access right see whether
 * the biometric device is online and release the door's lock for a few seconds.
 *
 *   door.php                 the page (redirects away without the right)
 *   query/door-action.php    status + unlock (401 / 405 / 419 / 403 / JSON)
 *   includes/door-lib.php    the ZK protocol, who may unlock, the log
 *
 * No test ever talks to a real device: every test points WEDO_DOOR_HOST at
 * tests/Support/fake-zk-device.php on 127.0.0.1 (or at nothing at all).
 */
final class DoorControlTest extends AppTestCase
{
    private const TOKEN = 'door-test-token';
    private const KEY   = 4321;

    /** @var resource|null */
    private $device = null;
    private string $seen = '';
    private string $dir = '';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/includes/door-lib.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seen = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wedo-test-door-' . bin2hex(random_bytes(4)) . '.log';
        putenv('WEDO_DOOR_HOST=-');   // not an address: "no device" until a test starts the fake one
        putenv('WEDO_DOOR_PORT');
        putenv('WEDO_DOOR_KEY');
        putenv('WEDO_DOOR_SECONDS=5');
        $this->dir = $this->seen . '.settings';   // never this machine's own uploads/door/
        putenv('WEDO_DOOR_DIR=' . $this->dir);
    }

    protected function tearDown(): void
    {
        if ($this->device) { proc_terminate($this->device); proc_close($this->device); $this->device = null; }
        @unlink($this->seen);
        foreach (['settings.php', '.htaccess'] as $f) { @unlink($this->dir . '/' . $f); }
        @rmdir($this->dir);
        foreach (['WEDO_DOOR_HOST', 'WEDO_DOOR_PORT', 'WEDO_DOOR_KEY', 'WEDO_DOOR_SECONDS', 'WEDO_DOOR_DIR'] as $v) { putenv($v); }
        parent::tearDown();
    }

    /** Start the pretend device and point WeDo at it; $ourKey is the Comm Key WeDo will use. */
    private function device(int $ourKey = self::KEY, string $mode = ''): void
    {
        $cmd = [PHP_BINARY, dirname(__DIR__) . '/tests/Support/fake-zk-device.php', (string) self::KEY, $this->seen, $mode];
        $this->device = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $this->seen . '.err', 'a']], $pipes);
        $port = (int) fgets($pipes[1]);
        $this->assertGreaterThan(0, $port, 'the fake device started');
        putenv('WEDO_DOOR_HOST=127.0.0.1');
        putenv('WEDO_DOOR_PORT=' . $port);
        putenv('WEDO_DOOR_KEY=' . $ourKey);
        @unlink($this->seen . '.err');
    }

    /** What the pretend door was told, one line per lock release. */
    private function released(): array
    {
        return is_file($this->seen) ? file($this->seen, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    }

    private function as(string $id): array
    {
        return ['id' => $id, 'UserType' => $id === self::ADMIN ? 1 : 3, 'CompanyName' => 'TestCo', 'CompanyColor' => '#f93627',
                'CompID' => 'TC', 'door_csrf' => self::TOKEN];
    }

    private function grant(string $emp): void
    {
        self::db()->prepare("UPDATE accessrights SET doorctl = 2 WHERE EmpID = ?")->execute([$emp]);
    }

    /** @return array{0:int, 1:array} status code + decoded JSON */
    private function act(?array $session, array $post, string $token = self::TOKEN): array
    {
        $res = $this->request('query/door-action.php', [], $post + ['token' => $token], $session, [], ['REMOTE_ADDR' => '198.51.100.7']);
        $this->assertNoPhpErrors($res['body']);
        return [$res['status'], json_decode($res['body'], true) ?? []];
    }

    private function grantRestart(string $emp): void
    {
        $this->grant($emp);
        self::db()->prepare("UPDATE accessrights SET doorrst = 2 WHERE EmpID = ?")->execute([$emp]);
    }

    private function log(): array
    {
        return $this->rows("SELECT EmpID, Result, Detail, Note, Seconds, IP FROM door_log ORDER BY id");
    }

    // ------------------------------------------------------------------ who may

    public function testRefusedWhenNotSignedIn(): void
    {
        $this->device();
        $this->assertSame(401, $this->act(null, ['action' => 'unlock'])[0]);
        $this->assertSame(302, $this->request('door.php')['status']);
        $this->assertSame([], $this->released());
        $this->assertSame([], $this->log());
    }

    public function testRefusedWithoutTheRight(): void
    {
        $this->device();
        // a super user without the right: still no
        foreach ([self::ADMIN, self::EMP] as $who) {
            $this->assertSame(403, $this->act($this->as($who), ['action' => 'unlock'])[0], $who);
            $this->assertSame(403, $this->act($this->as($who), ['action' => 'status'])[0], $who);
            $this->assertSame(302, $this->request('door.php', [], [], $this->as($who))['status'], $who);
        }
        $this->assertSame([], $this->released());
        $this->assertSame([], $this->log());

        // and the menu doesn't offer it
        $menu = $this->request('idcard.php', [], [], $this->as(self::ADMIN))['body'];
        $this->assertNull($this->dom($menu)->query("//a[@href='door']")->item(0));
    }

    public function testRefusesAForgedRequest(): void
    {
        $this->device();
        $this->grant(self::ADMIN);
        $this->assertSame(419, $this->act($this->as(self::ADMIN), ['action' => 'unlock'], 'not-the-token')[0]);
        $get = $this->request('query/door-action.php', ['action' => 'unlock', 'token' => self::TOKEN], [], $this->as(self::ADMIN));
        $this->assertSame(405, $get['status']);
        $this->assertSame([], $this->released());
    }

    public function testThePageOpensWithTheRightAndIsInTheManagementMenu(): void
    {
        $this->grant(self::ADMIN);
        $res = $this->request('door.php', [], [], $this->as(self::ADMIN));
        $this->assertSame(200, $res['status']);
        $this->assertNoPhpErrors($res['body']);
        $x = $this->dom($res['body']);
        $this->assertNotNull($x->query("//div[@data-sec='management']//a[@href='door' and contains(@class,'is-active')]")->item(0));
        $this->assertNotNull($x->query("//button[@id='doorUnlock' and @disabled]")->item(0), 'Unlock starts disabled until the device answers');
        $this->assertStringContainsString(self::TOKEN, $res['body']);
        // the Comm Key never reaches the browser
        putenv('WEDO_DOOR_KEY=987654');
        $this->assertStringNotContainsString('987654', $this->request('door.php', [], [], $this->as(self::ADMIN))['body']);
    }

    /** It is switched on like any other right (Access Rights > Management), and asks first: it opens a door. */
    public function testGrantedFromAccessRightsAsASensitiveRight(): void
    {
        $body = $this->request('searchaccessrights.php', ['q' => self::EMP], [], $this->asAdmin())['body'];
        $this->assertNoPhpErrors($body);
        $switch = $this->dom($body)->query("//*[@id='doorctl']")->item(0);
        $this->assertNotNull($switch, 'Door Control switch');
        $this->assertNotNull($this->dom($body)->query("//*[@data-sensitive='1' and (@id='doorctl' or .//*[@id='doorctl'])]")->item(0), 'marked sensitive');

        $this->assertSame(200, $this->request('updateaccess.php', ['empid' => self::EMP, 'mponoff' => 'ON', 'term' => 'doorctl'], [], $this->asAdmin())['status']);
        $this->assertSame(2, (int) $this->row("SELECT doorctl FROM accessrights WHERE EmpID = ?", [self::EMP])['doorctl']);
        $this->device();
        $this->assertSame(200, $this->act($this->as(self::EMP), ['action' => 'status'])[0]);
    }

    // ------------------------------------------------------------------ status

    public function testStatusOnlineWithTheRightCommKey(): void
    {
        $this->device();
        $this->grant(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'status']);
        $this->assertSame(200, $code);
        $this->assertSame('online', $j['device']['state']);
        $this->assertSame('FAKE0001', $j['device']['serial']);
        $this->assertSame('F04', $j['device']['model']);
        $this->assertSame('2026-11-11 08:30:15', $j['device']['clock']);
        $this->assertSame([], $j['log']);
        $this->assertSame([], $this->released(), 'checking never opens the door');
        $this->assertStringNotContainsString((string) self::KEY, json_encode($j));
    }

    public function testStatusSaysWhenTheCommKeyIsWrong(): void
    {
        $this->device(1111);
        $this->grant(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'status']);
        $this->assertSame(200, $code);
        $this->assertSame('auth', $j['device']['state']);
    }

    public function testStatusOfflineAndNotSetUp(): void
    {
        $this->grant(self::ADMIN);
        [, $j] = $this->act($this->as(self::ADMIN), ['action' => 'status']);
        $this->assertSame('unset', $j['device']['state']);

        // a local port nothing listens on
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        putenv('WEDO_DOOR_HOST=127.0.0.1');
        putenv('WEDO_DOOR_PORT=' . $port);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'status']);
        $this->assertSame(200, $code);
        $this->assertSame('offline', $j['device']['state']);
    }

    // ------------------------------------------------------------------ enrolled people

    public function testEnrolledPeopleAreListedWithoutTheirDevicePasswords(): void
    {
        $this->device();
        $this->grant(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'enrolled']);
        $this->assertSame(200, $code);
        $this->assertSame(5, $j['fingers']);
        // sorted by name; the one without a name sorts first
        $this->assertSame([
            ['uid' => 3, 'userId' => '1003', 'name' => '', 'role' => 'User'],
            ['uid' => 1, 'userId' => '1001', 'name' => 'Ada Admin', 'role' => 'Admin'],
            ['uid' => 2, 'userId' => '1002', 'name' => 'Juan Dela Cruz', 'role' => 'User'],
        ], $j['users']);
        $raw = json_encode($j);
        $this->assertStringNotContainsString('SECRET', $raw);
        $this->assertStringNotContainsString('5550001', $raw, 'card numbers stay on the device');
        $this->assertSame([], $this->released(), 'looking never opens the door');
    }

    public function testEnrolledPeopleFromAnOldFirmwareDevice(): void
    {
        $this->device(self::KEY, 'old');
        $this->grant(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'enrolled']);
        $this->assertSame(200, $code);
        $this->assertSame(['1003', '1001', '1002'], array_column($j['users'], 'userId'));
        $this->assertSame(['', 'Ada Admi', 'Juan Del'], array_column($j['users'], 'name'), 'old devices keep 8 letters');
        $this->assertStringNotContainsString('SECRE', json_encode($j));
    }

    public function testEnrolledPeopleNeedTheRightAndAWorkingDevice(): void
    {
        $this->device(1111);   // wrong Comm Key
        $this->assertSame(403, $this->act($this->as(self::ADMIN), ['action' => 'enrolled'])[0]);
        $this->grant(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'enrolled']);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('Comm Key', $j['msg']);
        $this->assertArrayNotHasKey('users', $j);
    }

    // ------------------------------------------------------------------ adding a person

    public function testAddPutsANewPersonOnTheDeviceWithoutTouchingAnyoneElse(): void
    {
        $this->device();
        $this->grant(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'add', 'userId' => ' 1004 ', 'name' => ' Maria   Santos ']);
        $this->assertSame(200, $code);
        $this->assertSame(['uid' => 4, 'userId' => '1004', 'name' => 'Maria Santos', 'role' => 'User'], $j['user']);
        $this->assertStringContainsString('fingerprint still has to be enrolled', $j['msg']);

        // one record written: the next free slot, an ordinary user with no device password or card
        $written = $this->released();
        $this->assertCount(1, $written);
        $rec = hex2bin(substr($written[0], strlen('write ')));
        $this->assertSame(72, strlen($rec));
        $this->assertSame(['uid' => 4, 'priv' => 0], unpack('vuid/Cpriv', $rec));
        $this->assertSame(str_repeat("\0", 8), substr($rec, 3, 8), 'no device password');
        $this->assertSame(str_pad('Maria Santos', 24, "\0"), substr($rec, 11, 24));
        $this->assertSame(0, unpack('V', substr($rec, 35, 4))[1], 'no card');
        $this->assertSame(str_pad('1', 7, "\0"), substr($rec, 40, 7), 'same group as the other ordinary users');
        $this->assertSame('1004', rtrim(substr($rec, 48, 24), "\0"));

        // everyone who was there is still there, unchanged, plus the new person
        [, $list] = $this->act($this->as(self::ADMIN), ['action' => 'enrolled']);
        $this->assertSame(['1003' => '', '1001' => 'Ada Admin', '1002' => 'Juan Dela Cruz', '1004' => 'Maria Santos'],
                          array_column($list['users'], 'name', 'userId'));
        $this->assertSame([['EmpID' => self::ADMIN, 'Action' => 'add', 'Result' => 'ok', 'Detail' => 'ID 1004: Maria Santos']],
                          $this->rows("SELECT EmpID, Action, Result, Detail FROM door_log"));
        $this->assertSame('add', $j['log'][0]['action']);
    }

    public function testAddRefusesATakenIdBadInputAndPeopleWithoutTheRight(): void
    {
        $this->device();
        $this->assertSame(403, $this->act($this->as(self::EMP), ['action' => 'add', 'userId' => '1004', 'name' => 'Maria Santos'])[0]);

        $this->grant(self::EMP);
        foreach ([['1002', 'Maria Santos', 'already on the device (Juan Dela Cruz)'], ['0', 'Maria Santos', 'ID is a number'],
                  ['12a', 'Maria Santos', 'ID is a number'], ['1234567890', 'Maria Santos', 'ID is a number'], ['', 'Maria Santos', 'ID is a number'],
                  ['1004', '', 'Type the name'], ['1004', 'Niño', 'plain letters'], ['1004', str_repeat('A', 24), '23 characters']] as [$id, $name, $why]) {
            [$code, $j] = $this->act($this->as(self::EMP), ['action' => 'add', 'userId' => $id, 'name' => $name]);
            $this->assertSame(422, $code, "$id / $name");
            $this->assertStringContainsString($why, $j['msg'], "$id / $name");
        }
        $this->assertSame([], $this->released(), 'nothing was written');
        // only the try that reached the device is on record
        $this->assertSame(['failed'], array_column($this->rows("SELECT Result FROM door_log WHERE Action = 'add'"), 'Result'));
    }

    public function testAddOnAnOldFirmwareDevice(): void
    {
        $this->device(self::KEY, 'old');
        $this->grant(self::ADMIN);
        $this->assertSame(422, $this->act($this->as(self::ADMIN), ['action' => 'add', 'userId' => '1004', 'name' => 'Maria Santos'])[0]);
        $this->assertSame(200, $this->act($this->as(self::ADMIN), ['action' => 'add', 'userId' => '1004', 'name' => 'Maria S'])[0]);
        $rec = hex2bin(substr($this->released()[0], strlen('write ')));
        $this->assertSame(28, strlen($rec));
        $this->assertSame(['uid' => 4, 'priv' => 0], unpack('vuid/Cpriv', $rec));
        $this->assertSame("Maria S\0", substr($rec, 8, 8));
        $this->assertSame(1004, unpack('V', substr($rec, 24, 4))[1]);
        [, $list] = $this->act($this->as(self::ADMIN), ['action' => 'enrolled']);
        $this->assertCount(4, $list['users']);
    }

    public function testThePageOffersEmployedPeoplesNamesForAdding(): void
    {
        $this->grant(self::ADMIN);
        $body = $this->request('door.php', [], [], $this->as(self::ADMIN))['body'];
        $this->assertNoPhpErrors($body);
        $this->assertStringContainsString('Juan Dela Cruz', $body);
        $x = $this->dom($body);
        $this->assertNotNull($x->query("//form[@id='doorAdd' and @hidden]//input[@id='doorAddId']")->item(0));
        $this->assertNotNull($x->query("//button[@id='doorAddOpen' and @disabled]")->item(0), 'Add waits for the device');
        $this->assertSame(2, $x->query("//div[contains(@class,'door-tabs')]//*[@role='tab']")->length);
    }

    // ------------------------------------------------------------------ correcting a name

    public function testRenameChangesOnlyTheNameOnTheDevice(): void
    {
        $this->device();
        $this->grant(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'rename', 'uid' => 1, 'userId' => '1001', 'name' => '  Ada   Lovelace ']);
        $this->assertSame(200, $code);
        $this->assertSame('Ada Lovelace', $j['name']);

        // the record written back is the device's own, with just the name replaced
        $written = $this->released();
        $this->assertCount(1, $written);
        $rec = hex2bin(substr($written[0], strlen('write ')));
        $this->assertSame(72, strlen($rec));
        $this->assertSame(['uid' => 1, 'priv' => 14], unpack('vuid/Cpriv', $rec), 'still a device admin');
        $this->assertSame('SECRETPW', substr($rec, 3, 8), 'device password untouched');
        $this->assertSame(str_pad('Ada Lovelace', 24, "\0"), substr($rec, 11, 24));
        $this->assertSame(5550001, unpack('V', substr($rec, 35, 4))[1], 'card untouched');
        $this->assertSame('1001', rtrim(substr($rec, 48, 24), "\0"), 'ID untouched');

        // the device now lists the new name, and the change is on record
        [, $list] = $this->act($this->as(self::ADMIN), ['action' => 'enrolled']);
        $this->assertSame(['', 'Ada Lovelace', 'Juan Dela Cruz'], array_column($list['users'], 'name'));
        $log = $this->rows("SELECT EmpID, Action, Result, Detail FROM door_log");
        $this->assertSame([['EmpID' => self::ADMIN, 'Action' => 'rename', 'Result' => 'ok', 'Detail' => 'ID 1001: Ada Admin → Ada Lovelace']], $log);
        $this->assertSame('rename', $j['log'][0]['action']);
        $this->assertStringNotContainsString('SECRET', json_encode($j));

        // a name change is not an unlock: the door can still be opened straight after
        $this->assertSame(200, $this->act($this->as(self::ADMIN), ['action' => 'unlock'])[0]);
    }

    public function testRenameRefusesNamesTheDeviceCannotHold(): void
    {
        $this->device();
        $this->grant(self::ADMIN);
        foreach (['' => 'Type the name', '   ' => 'Type the name', 'Niño Peña' => 'plain letters', '<b>x</b>' => 'plain letters',
                  str_repeat('A', 24) => '23 characters'] as $name => $why) {
            [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'rename', 'uid' => 2, 'userId' => '1002', 'name' => $name]);
            $this->assertSame(422, $code, "'$name'");
            $this->assertStringContainsString($why, $j['msg'], "'$name'");
        }
        $this->assertSame([], $this->released(), 'nothing was written');
        $this->assertSame(200, $this->act($this->as(self::ADMIN), ['action' => 'rename', 'uid' => 2, 'userId' => '1002', 'name' => str_repeat('A', 23)])[0]);
    }

    public function testRenameRefusesAStaleRowAndPeopleWithoutTheRight(): void
    {
        $this->device();
        $post = ['action' => 'rename', 'uid' => 2, 'userId' => '1002', 'name' => 'Juan D. Cruz'];
        $this->assertSame(403, $this->act($this->as(self::EMP), $post)[0]);

        $this->grant(self::EMP);
        // uid 2 is no longer ID 1001 / uid 9 is not on the device
        foreach ([['uid' => 2, 'userId' => '1001'], ['uid' => 9, 'userId' => '1002']] as $stale) {
            [$code, $j] = $this->act($this->as(self::EMP), $stale + $post);
            $this->assertSame(422, $code);
            $this->assertStringContainsString('NOT changed', $j['msg']);
        }
        $this->assertSame([], $this->released());
        $this->assertSame(['failed', 'failed'], array_column($this->rows("SELECT Result FROM door_log WHERE Action = 'rename'"), 'Result'));
    }

    public function testRenameOnAnOldFirmwareDeviceKeepsEightLetters(): void
    {
        $this->device(self::KEY, 'old');
        $this->grant(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'rename', 'uid' => 2, 'userId' => '1002', 'name' => 'Juan Dela Cruz']);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('too long for this device', $j['msg']);

        $this->assertSame(200, $this->act($this->as(self::ADMIN), ['action' => 'rename', 'uid' => 2, 'userId' => '1002', 'name' => 'Juan DC'])[0]);
        $rec = hex2bin(substr($this->released()[0], strlen('write ')));
        $this->assertSame(28, strlen($rec));
        $this->assertSame("Juan DC\0", substr($rec, 8, 8));
        $this->assertSame(1002, unpack('V', substr($rec, 24, 4))[1], 'ID untouched');
    }

    // ------------------------------------------------------------------ unlock

    public function testUnlockReleasesTheLockAndLogsWho(): void
    {
        $this->device();
        $this->grant(self::EMP);
        [$code, $j] = $this->act($this->as(self::EMP), ['action' => 'unlock', 'note' => "  fingerprint   not reading \n"]);
        $this->assertSame(200, $code);
        $this->assertSame('ok', $j['status']);
        $this->assertSame(['unlock 50'], $this->released(), '5 seconds, in the device\'s tenths');
        $this->assertSame([['EmpID' => self::EMP, 'Result' => 'ok', 'Detail' => null, 'Note' => 'fingerprint not reading', 'Seconds' => 5, 'IP' => '198.51.100.7']],
                          $this->log());
        $this->assertSame('Juan Dela Cruz', $j['log'][0]['who']);
        $this->assertTrue($j['log'][0]['ok']);

        // a double tap doesn't fire the lock again
        [$code, $j] = $this->act($this->as(self::EMP), ['action' => 'unlock']);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('just unlocked', $j['msg']);
        $this->assertCount(1, $this->released());
    }

    public function testUnlockSecondsComeFromConfigAndAreCapped(): void
    {
        $this->device();
        $this->grant(self::ADMIN);
        putenv('WEDO_DOOR_SECONDS=600');
        $this->assertSame(200, $this->act($this->as(self::ADMIN), ['action' => 'unlock'])[0]);
        $this->assertSame(['unlock 150'], $this->released());
    }

    public function testAFailedUnlockIsLoggedAndSaysTheDoorStayedLocked(): void
    {
        $this->grant(self::ADMIN);

        $this->device(1111);   // wrong Comm Key
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'unlock']);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('NOT unlocked', $j['msg']);
        $this->assertSame([], $this->released());
        proc_terminate($this->device); proc_close($this->device); $this->device = null;

        $this->device(self::KEY, 'refuse');   // the device itself says no
        [$code] = $this->act($this->as(self::ADMIN), ['action' => 'unlock']);
        $this->assertSame(422, $code);
        $this->assertSame([], $this->released());

        $log = $this->log();
        $this->assertSame(['failed', 'failed'], array_column($log, 'Result'));
        $this->assertStringContainsString('Comm Key', $log[0]['Detail']);
        $this->assertStringContainsString('refused', $log[1]['Detail']);
    }

    // ------------------------------------------------------------------ restart

    public function testRestartRebootsTheDeviceAndLogsWho(): void
    {
        $this->device();
        $this->grantRestart(self::EMP);
        $body = $this->request('door.php', [], [], $this->as(self::EMP))['body'];
        $this->assertNotNull($this->dom($body)->query("//button[@id='doorRestart' and @disabled]")->item(0), 'Restart waits for the device');
        $this->assertNotNull($this->dom($body)->query("//div[@id='doorRestartAsk' and @hidden]//button[@id='doorRestartYes']")->item(0), 'and asks first');

        [$code, $j] = $this->act($this->as(self::EMP), ['action' => 'restart']);
        $this->assertSame(200, $code);
        $this->assertStringContainsString('is restarting', $j['msg']);
        $this->assertSame(['restart'], $this->released(), 'a restart, and no lock release');
        $this->assertSame([['EmpID' => self::EMP, 'Action' => 'restart', 'Result' => 'ok', 'Detail' => null, 'IP' => '198.51.100.7']],
                          $this->rows("SELECT EmpID, Action, Result, Detail, IP FROM door_log"));
        $this->assertSame('restart', $j['log'][0]['action']);
        $this->assertSame('Juan Dela Cruz', $j['log'][0]['who']);

        // it is still starting up: nobody restarts it again straight away
        $this->grantRestart(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'restart']);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('restarted a moment ago', $j['msg']);
        $this->assertCount(1, $this->released());

        // a restart is not an unlock: the door can still be opened once it is back
        $this->assertSame(200, $this->act($this->as(self::EMP), ['action' => 'unlock'])[0]);
    }

    public function testRestartNeedsTheRightAndSaysWhenItDidNotHappen(): void
    {
        $this->device(1111);   // wrong Comm Key
        $this->assertSame(401, $this->act(null, ['action' => 'restart'])[0]);
        $this->assertSame(403, $this->act($this->as(self::ADMIN), ['action' => 'restart'])[0]);
        $this->grantRestart(self::ADMIN);
        $this->assertSame(419, $this->act($this->as(self::ADMIN), ['action' => 'restart'], 'not-the-token')[0]);

        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'restart']);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('NOT restarted', $j['msg']);
        proc_terminate($this->device); proc_close($this->device); $this->device = null;

        $this->device(self::KEY, 'refuse');   // the device itself says no
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'restart']);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('NOT restarted', $j['msg']);
        $this->assertSame([], $this->released());

        $log = $this->rows("SELECT Action, Result, Detail FROM door_log ORDER BY id");
        $this->assertSame(['restart', 'restart'], array_column($log, 'Action'));
        $this->assertSame(['failed', 'failed'], array_column($log, 'Result'));
        $this->assertStringContainsString('Comm Key', $log[0]['Detail']);
        $this->assertStringContainsString('refused', $log[1]['Detail']);
    }

    /** Restart is its own right: Door Control alone unlocks but cannot restart, and the restart right alone opens nothing. */
    public function testRestartHasItsOwnRightOnTopOfDoorControl(): void
    {
        $this->device();
        $this->grant(self::ADMIN);   // Door Control only
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'restart']);
        $this->assertSame(403, $code);
        $this->assertStringContainsString('restart', $j['msg']);
        $body = $this->request('door.php', [], [], $this->as(self::ADMIN))['body'];
        $this->assertNoPhpErrors($body);
        $this->assertNull($this->dom($body)->query("//*[@id='doorRestart' or @id='doorRestartYes']")->item(0), 'no Restart button without the right');
        $this->assertSame(200, $this->act($this->as(self::ADMIN), ['action' => 'unlock'])[0], 'unlocking still works');

        // the restart right without Door Control: the page and every action stay closed
        self::db()->prepare("UPDATE accessrights SET doorrst = 2 WHERE EmpID = ?")->execute([self::EMP]);
        $this->assertSame(403, $this->act($this->as(self::EMP), ['action' => 'restart'])[0]);
        $this->assertSame(302, $this->request('door.php', [], [], $this->as(self::EMP))['status']);
        $this->assertSame(['unlock 50'], $this->released(), 'no restart reached the device');
        $this->assertSame([], $this->rows("SELECT id FROM door_log WHERE Action = 'restart'"));

        // switched on like any other right, and marked sensitive
        $rights = $this->request('searchaccessrights.php', ['q' => self::EMP], [], $this->asAdmin())['body'];
        $this->assertNotNull($this->dom($rights)->query("//*[@data-sensitive='1' and (@id='doorrst' or .//*[@id='doorrst'])]")->item(0));
    }

    public function testRestartCountsWhenTheDeviceGoesDownWithoutConfirming(): void
    {
        $this->device(self::KEY, 'silent');
        $this->grantRestart(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['action' => 'restart']);
        $this->assertSame(200, $code);
        $this->assertStringContainsString('without confirming', $j['msg']);
        $this->assertSame(['restart'], $this->released());
        $row = $this->row("SELECT Result, Detail FROM door_log WHERE Action = 'restart'");
        $this->assertSame('ok', $row['Result']);
        $this->assertStringContainsString('without confirming', $row['Detail']);
    }

    // ------------------------------------------------------------------ settings

    private const SETTINGS = ['action' => 'settings', 'host' => '127.0.0.1', 'port' => '4370', 'comm_key' => '765432', 'seconds' => '7', 'name' => 'Front door'];

    private function grantSettings(string $emp): void
    {
        $this->grant($emp);
        self::db()->prepare("UPDATE accessrights SET doorset = 2 WHERE EmpID = ?")->execute([$emp]);
    }

    /** Let the saved settings decide, not the test's env. */
    private function noEnv(): void
    {
        foreach (['WEDO_DOOR_HOST', 'WEDO_DOOR_PORT', 'WEDO_DOOR_KEY', 'WEDO_DOOR_SECONDS'] as $v) { putenv($v); }
    }

    public function testSettingsNeedTheirOwnRightOnTopOfDoorControl(): void
    {
        $this->assertSame(401, $this->act(null, self::SETTINGS)[0]);
        $this->grant(self::ADMIN);   // Door Control only
        $this->assertSame(403, $this->act($this->as(self::ADMIN), self::SETTINGS)[0]);
        $body = $this->request('door.php', [], [], $this->as(self::ADMIN))['body'];
        $this->assertNoPhpErrors($body);
        $this->assertNull($this->dom($body)->query("//*[@id='doorTabSet' or @id='doorSet']")->item(0), 'no Settings tab without the right');

        // the settings right without Door Control opens nothing
        self::db()->prepare("UPDATE accessrights SET doorset = 2 WHERE EmpID = ?")->execute([self::EMP]);
        $this->assertSame(403, $this->act($this->as(self::EMP), self::SETTINGS)[0]);

        $this->grantSettings(self::ADMIN);
        $this->assertSame(419, $this->act($this->as(self::ADMIN), self::SETTINGS, 'not-the-token')[0]);
        $this->assertFileDoesNotExist($this->dir . '/settings.php');
        $this->assertSame([], $this->log());

        $rights = $this->request('searchaccessrights.php', ['q' => self::EMP], [], $this->asAdmin())['body'];
        $this->assertNotNull($this->dom($rights)->query("//*[@data-sensitive='1' and (@id='doorset' or .//*[@id='doorset'])]")->item(0));
    }

    public function testSavedSettingsAreTheOnesUsedToOpenTheDoor(): void
    {
        $this->device();
        $port = getenv('WEDO_DOOR_PORT');
        $this->noEnv();
        $this->grantSettings(self::ADMIN);
        [$code, $j] = $this->act($this->as(self::ADMIN), ['port' => $port, 'comm_key' => (string) self::KEY] + self::SETTINGS);
        $this->assertSame(200, $code, json_encode($j));
        $this->assertSame(['host' => '127.0.0.1', 'port' => (int) $port, 'hasKey' => true, 'seconds' => 7, 'name' => 'Front door'], $j['settings']);

        [, $j] = $this->act($this->as(self::ADMIN), ['action' => 'status']);
        $this->assertSame(['online', 'Front door', 7], [$j['device']['state'], $j['device']['name'], $j['device']['seconds']]);
        $this->assertSame(200, $this->act($this->as(self::ADMIN), ['action' => 'unlock'])[0]);
        $this->assertSame(['unlock 70'], $this->released());
    }

    public function testTheCommKeyIsKeptWhenLeftBlankAndNeverShown(): void
    {
        $this->noEnv();
        $this->grantSettings(self::ADMIN);
        $me = $this->as(self::ADMIN);
        [$code, $j] = $this->act($me, self::SETTINGS);
        $this->assertSame(200, $code);
        $this->assertStringNotContainsString('765432', json_encode($j));

        [$code, $j] = $this->act($me, ['comm_key' => '', 'host' => 'door.example.net', 'seconds' => '5'] + self::SETTINGS);
        $this->assertSame(200, $code);
        $c = door_config();
        $this->assertSame(['door.example.net', 765432, 5], [$c['host'], $c['key'], $c['seconds']]);

        $body = $this->request('door.php', [], [], $me)['body'];
        $this->assertNoPhpErrors($body);
        $this->assertStringNotContainsString('765432', $body);
        $x = $this->dom($body);
        $this->assertSame('door.example.net', $x->query("//input[@id='doorSetHost']")->item(0)->getAttribute('value'));
        $this->assertFalse($x->query("//input[@id='doorSetKey']")->item(0)->hasAttribute('value'));

        // saving the same again changes and logs nothing
        [$code, $j] = $this->act($me, ['comm_key' => '', 'host' => 'door.example.net', 'seconds' => '5'] + self::SETTINGS);
        $this->assertSame(200, $code);
        $this->assertStringContainsString('Nothing to save', $j['msg']);

        [$code, $j] = $this->act($me, ['comm_key' => '0', 'host' => 'door.example.net', 'seconds' => '5'] + self::SETTINGS);
        $this->assertSame([200, false, 0], [$code, $j['settings']['hasKey'], door_config()['key']]);

        // the log says what changed, not the address or the key
        $log = $this->rows("SELECT EmpID, Action, Result, Detail FROM door_log ORDER BY id");
        $this->assertCount(3, $log);
        $this->assertSame([self::ADMIN, 'settings', 'ok', 'Changed: address, unlock time 7s → 5s'], array_values($log[1]));
        $this->assertSame('Changed: Comm Key', $log[2]['Detail']);
        $this->assertSame('settings', $j['log'][0]['action']);
        $this->assertStringNotContainsString('765432', json_encode($log));
    }

    public function testBadSettingsAreRefusedAndTheOldOnesStay(): void
    {
        $this->noEnv();
        $this->grantSettings(self::ADMIN);
        $this->assertSame(200, $this->act($this->as(self::ADMIN), self::SETTINGS)[0]);
        $before = file_get_contents($this->dir . '/settings.php');
        foreach ([['host' => ''], ['host' => 'http://1.2.3.4'], ['host' => '1.2.3.4:4370'], ['host' => 'a b'], ['port' => '0'], ['port' => '70000'], ['port' => 'x'],
                  ['seconds' => '0'], ['seconds' => '16'], ['comm_key' => 'abc'], ['comm_key' => '-1'], ['name' => ' '], ['name' => str_repeat('x', 61)]] as $bad) {
            [$code, $j] = $this->act($this->as(self::ADMIN), $bad + self::SETTINGS);
            $this->assertSame(422, $code, json_encode($bad));
            $this->assertNotSame('', $j['msg']);
        }
        $this->assertSame($before, file_get_contents($this->dir . '/settings.php'));
        $this->assertCount(1, $this->log());
    }

    /** The file sits under the web root: even where .htaccess is ignored, opening it runs PHP that shows nothing. */
    public function testTheSettingsFileShowsNothingWhenOpened(): void
    {
        door_settings_write(['host' => '10.0.0.9', 'port' => 4370, 'comm_key' => 765432, 'open_seconds' => 5, 'name' => 'x <?php echo 1; ?>']);
        $this->assertSame('x <?php echo 1; ?>', door_saved()['name']);
        $this->assertStringContainsString('denied', file_get_contents($this->dir . '/.htaccess'));
        $this->assertSame('', trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->dir . '/settings.php'))));
    }

    // ------------------------------------------------------------------ protocol

    public function testCommKeyAndChecksumMatchTheReferenceImplementation(): void
    {
        // values from the open-source pyzk implementation of the same protocol
        $this->assertSame('617d3279', bin2hex(zk_commkey(0, 0)));
        $this->assertSame('267f32eb', bin2hex(zk_commkey(123456, 4660)));
        $this->assertSame('22813296', bin2hex(zk_commkey(999999, 65535)));
        $this->assertSame('61fd32ad', bin2hex(zk_commkey(1, 54321)));
        $this->assertSame(64535, zk_checksum(pack('v4', 1000, 0, 0, 65534)));
        $this->assertSame(42169, zk_checksum(pack('v4', 11, 0, 4660, 3) . "~SerialNumber\0"));
        $this->assertSame(60786, zk_checksum(pack('v4', 31, 0, 4660, 7) . pack('V', 50)));
    }

    public function testConfigRefusesAnythingThatIsNotAnAddress(): void
    {
        foreach (['-', '', '10.0.0.1/../x', 'host name', 'a:b', 'tcp://x'] as $bad) {
            putenv('WEDO_DOOR_HOST=' . $bad);
            if ($bad === '' && is_file(dirname(__DIR__) . '/config.local.php')) { continue; }   // falls back to the developer's own file
            $this->assertNull(door_config(), "'$bad'");
        }
        putenv('WEDO_DOOR_HOST=door.example.net');
        putenv('WEDO_DOOR_PORT=99999');
        $c = door_config();
        $this->assertSame(['door.example.net', 4370, 5], [$c['host'], $c['port'], $c['seconds']]);
    }
}
