# Database Backup: daily backup and Google Drive copies

Database Backup (Maintenance) can:

- make a backup **every day by itself** (switched on from the page), and
- save a copy of **every backup** (automatic or "Back up now") to a Google Drive folder.

Set this up once on **each** server (staging and production). There's no SQL migration.

## 1. Google Cloud: an OAuth client (once, about 10 minutes)

Use the Google account that should own the setup. It doesn't have to be the account the backups go to.

1. Open <https://console.cloud.google.com/> and create a project, e.g. **WeDo Backups**.
2. **APIs & Services → Library**: search for **Google Drive API** and click **Enable**.
3. **APIs & Services → OAuth consent screen** (also called "Google Auth Platform"):
   - User type **External** (or **Internal** if every backup account is in your Google Workspace).
   - App name **WeDo Backups**, plus a support email and a developer contact email.
   - Scopes: add **`.../auth/drive.file`** ("See, edit, create and delete only the specific Google Drive files you use with this app"). This is the only scope WeDo asks for. It is a *non-sensitive* scope, so Google does not need to review the app.
   - **Publishing status: click "Publish app" (In production).** Don't skip this. While an External app is still "Testing", Google expires its sign-ins after 7 days, and the uploads stop.
4. **APIs & Services → Credentials → Create credentials → OAuth client ID**:
   - Application type **Web application**, name e.g. **WeDo**.
   - **Authorized redirect URIs**: add the exact address shown on the Database Backup page under *Google Drive → Not set up*. It looks like this:
     - production: `https://<prod-domain>/<folder>/query/dbbackup-gdrive.php`
     - staging: `https://<staging-domain>/<folder>/query/dbbackup-gdrive.php`

     One client can list both servers' addresses.
   - Click **Create**, then copy the **Client ID** and the **Client secret**.

## 2. The server: `config.local.php`

Add this on each server (never commit it):

```php
'gdrive' => [
    'client_id'     => '1234567890-abc….apps.googleusercontent.com',
    'client_secret' => 'GOCSPX-…',          // secret
    'keep'          => 30,                  // backups kept on Drive (older ones go to Drive's trash)
],
// 'backup_auto_hour' => 1,                 // the daily backup is due from this hour, Manila (default 1 = 1:00 AM)
```

If `site_url` is set in `config.local.php`, the redirect URI starts with that address. Otherwise it starts with the address the page was opened from. Either way, the page shows the exact value to register.

## 3. The Database Backup page

1. **Google Drive → Connect Google Drive.** Sign in to the account that should hold the backups. On Google's page, allow WeDo to save files to Google Drive. You come back to the page connected. The folder **WeDo Backups (&lt;site&gt;)** is created in that Drive, and the newest backup already on the server is uploaded.
2. **Daily automatic backup → Turn on.**

Each row in *Recent backups* shows whether that backup is on Google Drive: **Saved**, **Waiting**, **Retrying** (hover to see why) or **Failed** (gave up after 5 tries).

## 4. cPanel cron (recommended)

The daily backup runs on time with a cron job. Without one, the first WeDo page that anyone opens after 1:00 AM starts it in the background. On a quiet day (a weekend with no visits) it then waits until someone opens WeDo.

1. cPanel → **Advanced** → **Cron Jobs**.
2. Check the server's time zone (see `tools/subscriptions-cron.md`). For 1:00 AM Manila, use:
   - server on Manila time: minute `0`, hour `1`
   - server on UTC: minute `0`, hour `17` (17:00 UTC is 1:00 AM Manila the next day)
   - server on US Arizona time (MST, common on GoDaddy): minute `0`, hour `10`
3. Command (change the path to the site's folder):

```
/usr/local/bin/php /home/ACCOUNT/public_html/tools/dbbackup-daily.php >> /home/ACCOUNT/dbbackup-daily.log 2>&1
```

The cron also uploads any backup still waiting for Google Drive. This includes a "Back up now" backup on a server that can't upload after the download has finished.

## Checking it

- `php tools/dbbackup-daily.php`: makes today's backup if it's due, then uploads. Running it twice is harmless, because the second run says "today's backup was already made".
- `php tools/dbbackup-daily.php --upload`: only uploads what isn't on Google Drive yet.
- Every connect, disconnect and on/off switch is written to the activity log (dars) with the person's name. Automatic backups are logged under `auto`.

## Good to know

- The backups contain everything (salaries, government IDs, password hashes). Don't share the Drive folder.
- WeDo sees only the files it creates in that Drive. It can't read anything else there.
- **Disconnect** removes WeDo's access in Google. Backups already in the Drive stay there.
- If someone removes WeDo's access from the Google account (Security → Third-party connections), the page shows **Needs reconnecting**. Click Disconnect, then Connect Google Drive again.
- Changing the client secret makes the saved sign-in unreadable, so connect again afterwards.
- Large databases: uploads go in 8 MB pieces and resume after a network error. If PHP's time limit on the server stops a long upload, the next sync starts that file again.
