<?php
namespace Wedo\Tests;

use Wedo\Tests\Support\AppTestCase;

/**
 * Database Backup > the daily automatic backup and copies on Google Drive.
 *
 *   query/dbbackup-gdrive.php   connect (back from Google) / disconnect / daily on-off / sync (upload)
 *   query/dbbackup-auto.php     the daily backup, page-load fallback (wd-header.php asks for it)
 *   tools/dbbackup-daily.php    the daily backup, cron
 *   includes/gdrive-lib.php     OAuth, sealed token, resumable uploads in pieces, pruning on Drive
 *
 * Google is tests/Support/fake-gdrive.php on PHP's built-in server (env
 * WEDO_GDRIVE_API); the backups go to a throwaway folder (env WEDO_BACKUP_DIR).
 */
final class DatabaseBackupDriveTest extends AppTestCase
{
    private const TOKEN = 'backup-test-token';

    private string $dir = '';
    private string $state = '';
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wedo-test-gdrive-' . bin2hex(random_bytes(4));
        $this->dir   = $tmp . DIRECTORY_SEPARATOR . 'backups';
        $this->state = $tmp . DIRECTORY_SEPARATOR . 'google.json';
        mkdir($this->dir, 0777, true);
        file_put_contents($this->state, '{}');

        // the pretend Google, on a free local port
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port  = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", dirname(__FILE__) . '/Support/fake-gdrive.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $tmp . DIRECTORY_SEPARATOR . 'server.log', 'a'], 2 => ['file', $tmp . DIRECTORY_SEPARATOR . 'server.log', 'a']],
            $pipes, null, array_merge(getenv(), ['FAKE_GDRIVE_STATE' => $this->state]));
        for ($i = 0; $i < 100; $i++) {
            $c = @fsockopen('127.0.0.1', $port, $no, $str, 0.1);
            if ($c) { fclose($c); break; }
            usleep(50000);
        }

        foreach (['WEDO_BACKUP_DIR' => $this->dir, 'WEDO_GDRIVE_API' => "http://127.0.0.1:$port",
                  'GDRIVE_CLIENT_ID' => 'test-client', 'GDRIVE_CLIENT_SECRET' => 'test-secret',
                  'SITE_URL' => 'https://wedo.test/dash'] as $k => $v) { putenv("$k=$v"); }
        foreach (['WEDO_BACKUP_KEEP', 'WEDO_GDRIVE_KEEP', 'WEDO_GDRIVE_CHUNK', 'WEDO_BACKUP_AUTO_HOUR'] as $k) { putenv($k); }
        $this->grant(self::ADMIN);
    }

    protected function tearDown(): void
    {
        if ($this->server) { proc_terminate($this->server); proc_close($this->server); }
        $tmp = dirname($this->dir);
        foreach ([$this->dir, $tmp] as $d) {
            foreach (is_dir($d) ? scandir($d) : [] as $f) { if (is_file("$d/$f")) { @unlink("$d/$f"); } }
        }
        @rmdir($this->dir); @rmdir($tmp);
        foreach (['WEDO_BACKUP_DIR', 'WEDO_GDRIVE_API', 'GDRIVE_CLIENT_ID', 'GDRIVE_CLIENT_SECRET', 'SITE_URL',
                  'WEDO_BACKUP_KEEP', 'WEDO_GDRIVE_KEEP', 'WEDO_GDRIVE_CHUNK', 'WEDO_BACKUP_AUTO_HOUR'] as $k) { putenv($k); }
        parent::tearDown();
    }

    /* ---------------------------------------------------------------- helpers */

    private function as(string $id, array $extra = []): array
    {
        return ['id' => $id, 'UserType' => $id === self::ADMIN ? 1 : 3, 'CompanyName' => 'TestCo', 'CompanyColor' => '#f93627',
                'CompID' => 'TC', 'dbb_csrf' => self::TOKEN] + $extra;
    }

    private function grant(string $emp): void
    {
        self::db()->prepare("UPDATE accessrights SET dbbackup = 2 WHERE EmpID = ?")->execute([$emp]);
    }

    private function google(): array
    {
        return json_decode((string) file_get_contents($this->state), true) ?: [];
    }

    private function settings(): array
    {
        return json_decode((string) @file_get_contents($this->dir . '/settings.json'), true) ?: [];
    }

    private function post(array $post, string $who = self::ADMIN): array
    {
        return $this->request('query/dbbackup-gdrive.php', [], ['token' => self::TOKEN] + $post, $this->as($who));
    }

    /** Come back from Google's sign-in page with $code. */
    private function connect(string $code = 'good-code', string $state = 'st-1', string $sent = 'st-1'): array
    {
        return $this->request('query/dbbackup-gdrive.php', ['code' => $code, 'state' => $sent], [], $this->as(self::ADMIN, ['gdr_state' => $state]));
    }

    private function sync(): array
    {
        $res = $this->post(['do' => 'sync']);
        $this->assertSame(200, $res['status'], $res['body']);
        return json_decode($res['body'], true);
    }

    /** Files "on Drive" (not trashed) in the backup folder: name => file. */
    private function onDrive(): array
    {
        $g = $this->google();
        $folder = $this->settings()['gdrive']['folder'] ?? '';
        $out = [];
        foreach ($g['files'] ?? [] as $f) {
            if (empty($f['trashed']) && in_array($folder, $f['parents'] ?? [], true)) { $out[$f['name']] = $f; }
        }
        ksort($out);
        return $out;
    }

    /** A kept backup of $bytes random bytes, $minutesAgo old. */
    private function keptFile(int $minutesAgo, int $bytes = 2000): string
    {
        $at   = new \DateTimeImmutable("-$minutesAgo minutes", new \DateTimeZone('Asia/Manila'));
        $name = 'wedo_test-backup-' . $at->format('Y-m-d_His') . '.sql.gz';
        file_put_contents($this->dir . '/' . $name, random_bytes($bytes));
        touch($this->dir . '/' . $name, $at->getTimestamp());
        return $name;
    }

    private function page(): string
    {
        $res = $this->request('dbbackup.php', [], [], $this->as(self::ADMIN));
        $this->assertSame(200, $res['status']);
        $this->assertNoPhpErrors($res['body']);
        return $res['body'];
    }

    private function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
    }

    private function log(): array
    {
        return array_column($this->rows("SELECT EmpActivity FROM dars WHERE EmpActivity LIKE 'Database backup%' ORDER BY DARSID"), 'EmpActivity');
    }

    /* ------------------------------------------------------------------ tests */

    public function testThePageExplainsHowToSetUpGoogleDrive(): void
    {
        putenv('GDRIVE_CLIENT_ID');
        $page = $this->page();
        $this->assertStringContainsString('Not set up', $page);
        $this->assertStringContainsString('https://wedo.test/dash/query/dbbackup-gdrive.php', $page, 'the redirect URI to register');
        $this->assertStringNotContainsString('Connect Google Drive</button>', $page);

        // the daily switch is there, off
        $x = $this->dom($page);
        $this->assertNotNull($x->query("//form[@action='query/dbbackup-gdrive.php']//input[@name='do' and @value='auto']")->item(0));
        $this->assertStringContainsString('Turn on', $page);

        // and Connect refuses
        $this->assertSame(302, $this->post(['do' => 'connect'])['status']);
        $this->assertSame([], $this->google()['calls'] ?? []);
    }

    public function testTheSignInAddressAsksOnlyForItsOwnFiles(): void
    {
        require_once dirname(__DIR__) . '/includes/gdrive-lib.php';
        $url = gdr_auth_url(gdr_config(), 'the-state');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('test-client', $q['client_id']);
        $this->assertSame('https://wedo.test/dash/query/dbbackup-gdrive.php', $q['redirect_uri']);
        $this->assertSame('https://www.googleapis.com/auth/drive.file', $q['scope']);
        $this->assertSame('offline', $q['access_type']);
        $this->assertSame('consent', $q['prompt']);
        $this->assertSame('the-state', $q['state']);

        $this->assertSame(302, $this->post(['do' => 'connect'])['status']);   // off to Google
    }

    public function testConnectsAndKeepsTheTokenSealed(): void
    {
        $this->assertSame(302, $this->connect()['status']);
        $s = $this->settings();
        $this->assertSame('backups@example.com', $s['gdrive']['email']);
        $this->assertSame('WeDo Backups (wedo.test)', $s['gdrive']['folder_name']);
        $this->assertSame(self::ADMIN, $s['gdrive']['by']);
        $g = $this->google();
        $this->assertSame('https://wedo.test/dash/query/dbbackup-gdrive.php', $g['redirect_uri']);
        $this->assertSame('WeDo Backups (wedo.test)', $g['files'][$s['gdrive']['folder']]['name']);
        // the refresh token is not readable in the file
        $this->assertStringNotContainsString($g['refresh'][0], (string) file_get_contents($this->dir . '/settings.json'));
        $this->assertSame(['Database backup: Google Drive connected (backups@example.com)'], $this->log());

        $page = $this->page();
        $this->assertStringContainsString('Connected', $page);
        $this->assertStringContainsString('backups@example.com', $page);

        // connecting again reuses the folder WeDo made
        $this->post(['do' => 'disconnect']);
        $this->connect();
        $folders = array_filter($this->google()['files'], fn($f) => $f['mimeType'] === 'application/vnd.google-apps.folder');
        $this->assertCount(1, $folders);
    }

    public function testRefusesABadReturnFromGoogle(): void
    {
        $this->connect('good-code', 'st-1', 'forged');                 // state doesn't match
        $this->assertArrayNotHasKey('gdrive', $this->settings());
        $this->connect('no-refresh');                                   // no lasting access
        $this->assertArrayNotHasKey('gdrive', $this->settings());
        $this->connect('no-scope');                                     // Drive box not ticked
        $this->assertArrayNotHasKey('gdrive', $this->settings());
        $this->connect('wrong-code');                                   // Google says no
        $this->assertArrayNotHasKey('gdrive', $this->settings());
        $this->request('query/dbbackup-gdrive.php', ['error' => 'access_denied', 'state' => 'st-1'], [], $this->as(self::ADMIN, ['gdr_state' => 'st-1']));
        $this->assertArrayNotHasKey('gdrive', $this->settings());
        $this->assertSame([], $this->log());
    }

    public function testOnlyHoldersOfTheRight(): void
    {
        $this->assertSame(401, $this->request('query/dbbackup-gdrive.php', [], ['token' => self::TOKEN, 'do' => 'sync'])['status']);
        $this->assertSame(403, $this->post(['do' => 'sync'], self::EMP)['status']);
        $this->post(['do' => 'auto', 'on' => '1'], self::EMP);
        $this->request('query/dbbackup-gdrive.php', ['code' => 'good-code', 'state' => 's'], [], $this->as(self::EMP, ['gdr_state' => 's']));
        $this->assertSame([], $this->settings());
        // and the right token
        $this->assertSame(400, $this->request('query/dbbackup-gdrive.php', [], ['token' => 'nope', 'do' => 'sync'], $this->as(self::ADMIN))['status']);
        $this->request('query/dbbackup-gdrive.php', [], ['token' => 'nope', 'do' => 'auto', 'on' => '1'], $this->as(self::ADMIN));
        $this->assertSame([], $this->settings());
    }

    /** Back up now: kept on the server, then uploaded (here by the page's sync, as on a server without finish_request). */
    public function testBackUpNowGoesToDrive(): void
    {
        $old = $this->keptFile(60);   // made before connecting: only the newest of those goes up
        $older = $this->keptFile(120);
        $this->connect();

        $res = $this->request('query/dbbackup-download.php', [], ['token' => self::TOKEN], $this->as(self::ADMIN));
        $this->assertSame(200, $res['status']);
        $made = substr((string) $this->row("SELECT EmpActivity FROM dars WHERE EmpActivity LIKE 'Database backup downloaded:%'")['EmpActivity'], 28);

        $page = $this->page();
        $this->assertStringContainsString('2 backups waiting to upload', $page);
        $this->assertNotNull($this->dom($page)->query("//button[@id='dbbSyncBtn']")->item(0));

        $r = $this->sync();
        $this->assertSame('ok', $r['status']);
        $this->assertSame([$made, $old], $r['uploaded'], 'newest first; the older one from before connecting is left');
        $this->assertSame(0, $r['pending']);
        $drive = $this->onDrive();
        $this->assertSame([$old, $made], array_keys($drive));
        $this->assertSame(sha1($res['body']), $drive[$made]['sha1'], 'the same bytes as downloaded');
        $this->assertSame('application/gzip', $drive[$made]['mimeType']);
        $this->assertArrayNotHasKey($older, $drive);

        $page = $this->page();
        $this->assertStringContainsString('Saved', $page);
        $this->assertNull($this->dom($page)->query("//button[@id='dbbSyncBtn']")->item(0));
        $this->assertSame([], $this->sync()['uploaded'], 'nothing twice');
    }

    /** Big files go up in pieces; only the newest N stay on Drive (older ones to its trash). */
    public function testUploadsInPiecesAndKeepsTheNewestOnDrive(): void
    {
        putenv('WEDO_GDRIVE_CHUNK=262144');
        putenv('WEDO_GDRIVE_KEEP=2');
        $this->connect();
        $names = [$this->keptFile(-1, 700000), $this->keptFile(-2, 300), $this->keptFile(-3, 300)];   // oldest first
        $big = sha1_file($this->dir . '/' . $names[0]);

        $r = $this->sync();
        $this->assertSame([$names[2], $names[1], $names[0]], $r['uploaded'], json_encode($r));
        $this->assertSame([$names[1], $names[2]], array_keys($this->onDrive()), 'the oldest went to the trash');
        $trashed = array_values(array_filter($this->google()['files'], fn($f) => !empty($f['trashed'])));
        $this->assertSame($names[0], $trashed[0]['name']);
        $this->assertSame($big, $trashed[0]['sha1'], 'all pieces arrived in order');
        $this->assertGreaterThanOrEqual(5, $this->google()['puts'], '700 KB in 256 KB pieces + the small ones');
    }

    /** If the folder was deleted on Drive, the next upload makes it again. */
    public function testMakesTheFolderAgainIfItWasDeleted(): void
    {
        $this->connect();
        $first = $this->settings()['gdrive']['folder'];
        $g = $this->google();
        $g['files'][$first]['trashed'] = true;
        file_put_contents($this->state, json_encode($g));

        $name = $this->keptFile(-1);
        $this->assertSame([$name], $this->sync()['uploaded']);
        $this->assertNotSame($first, $this->settings()['gdrive']['folder']);
        $this->assertSame([$name], array_keys($this->onDrive()));
    }

    /** Access removed on Google's side: the page says to reconnect; the backup stays waiting. */
    public function testLostAccessAsksToReconnect(): void
    {
        $this->connect();
        $g = $this->google();
        $g['revoked'][] = $g['refresh'][0];
        file_put_contents($this->state, json_encode($g));
        $this->keptFile(-1);

        $r = $this->sync();
        $this->assertSame('auth', $r['status']);
        $this->assertFalse($r['ok']);
        $this->assertSame(1, $r['pending']);
        $this->assertStringContainsString('Needs reconnecting', $this->page());
    }

    public function testDisconnectRevokesAccessAndForgetsIt(): void
    {
        $this->connect();
        $rt = $this->google()['refresh'][0];
        $this->assertSame(302, $this->post(['do' => 'disconnect'])['status']);
        $this->assertArrayNotHasKey('gdrive', $this->settings());
        $this->assertContains($rt, $this->google()['revoked']);
        $this->assertStringContainsString('Database backup: Google Drive disconnected (backups@example.com)', implode("\n", $this->log()));
        $this->assertStringContainsString('Connect Google Drive', $this->page());
        $this->assertSame('off', $this->sync()['status']);
    }

    /** Switched on from the page; cron makes it once a day, logged as automatic, and uploads it. */
    public function testTheDailyBackupByCron(): void
    {
        $out = $this->request('tools/dbbackup-daily.php')['body'];
        $this->assertStringContainsString('the daily backup is switched off', $out);
        $this->assertSame([], glob($this->dir . '/*.sql.gz'));

        $this->assertSame(302, $this->post(['do' => 'auto', 'on' => '1'])['status']);
        $this->assertTrue($this->settings()['auto']['on']);
        $this->assertSame(['Database backup: daily automatic backup switched on'], $this->log());
        $this->connect();

        $out = $this->request('tools/dbbackup-daily.php')['body'];
        $this->assertMatchesRegularExpression('/backup made: (wedo_test-backup-\S+\.sql\.gz)/', $out);
        preg_match('/backup made: (\S+)/', $out, $m);
        $file = $m[1];
        $this->assertFileExists($this->dir . '/' . $file);
        $this->assertStringContainsString('-- Dump completed', (string) gzdecode((string) file_get_contents($this->dir . '/' . $file)));
        $this->assertStringContainsString("Google Drive: uploaded $file", $out);
        $this->assertSame([$file], array_keys($this->onDrive()));
        $this->assertSame(['EMPID' => 'auto', 'EmpActivity' => "Database backup automatic: $file"],
            $this->row("SELECT EMPID, EmpActivity FROM dars WHERE EmpActivity LIKE 'Database backup automatic:%'"));
        $this->assertSame($this->today(), $this->settings()['auto']['last']);

        // once a day
        $this->assertStringContainsString("today's backup was already made", $this->request('tools/dbbackup-daily.php')['body']);
        $this->assertCount(1, glob($this->dir . '/*.sql.gz'));

        // listed on the page as automatic, saved on Drive
        $page = $this->page();
        $this->assertStringContainsString('Automatic', $page);
        $this->assertStringContainsString('Saved', $page);
        $this->assertStringContainsString('Turn off', $page);

        $this->post(['do' => 'auto', 'on' => '0']);
        $this->assertFalse($this->settings()['auto']['on']);
    }

    /** No cron: the first page after the hour asks for it in the background, and it is made once. */
    public function testTheDailyBackupFromAPageLoad(): void
    {
        putenv('WEDO_BACKUP_AUTO_HOUR=0');
        $beacon = 'query/dbbackup-auto.php';
        $this->assertStringNotContainsString($beacon, $this->request('idcard.php', [], [], $this->asAdmin())['body'], 'off: nothing asked');

        $this->post(['do' => 'auto', 'on' => '1']);
        $body = $this->request('idcard.php', [], [], $this->asAdmin())['body'];
        $this->assertNoPhpErrors($body);
        $this->assertStringContainsString($beacon, $body);
        // already looked at today in this session: not again
        $this->assertStringNotContainsString($beacon, $this->request('idcard.php', [], [], $this->asAdmin() + ['wd_dbb_day' => $this->today()])['body']);

        $this->assertSame(204, $this->request($beacon, [], ['x' => '1'], $this->asEmployee())['status']);   // anyone signed in may ask
        $files = glob($this->dir . '/*.sql.gz');
        $this->assertCount(1, $files);
        $this->assertSame(204, $this->request($beacon, [], ['x' => '1'], $this->asEmployee())['status']);
        $this->assertCount(1, glob($this->dir . '/*.sql.gz'), 'once a day');
        $this->assertStringNotContainsString($beacon, $this->request('idcard.php', [], [], $this->asAdmin())['body'], 'made today: nothing asked');

        // not signed in, or a GET: nothing
        @unlink($files[0]);
        $s = $this->settings(); unset($s['auto']['last']);
        file_put_contents($this->dir . '/settings.json', json_encode($s));
        $this->request($beacon, [], ['x' => '1']);
        $this->request($beacon, [], [], $this->asEmployee());
        $this->assertSame([], glob($this->dir . '/*.sql.gz'));
    }

    /** Before its hour, a page load doesn't ask (cron still may). */
    public function testNotBeforeItsHour(): void
    {
        putenv('WEDO_BACKUP_AUTO_HOUR=23');
        if ((int) (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('G') >= 23) { $this->markTestSkipped('run after 11 PM Manila'); }
        $this->post(['do' => 'auto', 'on' => '1']);
        $this->assertStringNotContainsString('query/dbbackup-auto.php', $this->request('idcard.php', [], [], $this->asAdmin())['body']);
        $this->request('query/dbbackup-auto.php', [], ['x' => '1'], $this->asEmployee());
        $this->assertSame([], glob($this->dir . '/*.sql.gz'));
    }
}
