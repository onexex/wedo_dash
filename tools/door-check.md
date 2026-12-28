# Door Control: the device check behind the alerts

WeDo checks the office biometric every 5 minutes. If it can't be reached, or it rejects the Comm Key, the people chosen in **Door Control > Alerts** get a phone notification.

| What happened | Who is told, and when |
|---|---|
| Offline, or Comm Key rejected | Everyone chosen, once it has lasted 4 minutes: with the cron, at the second check that sees it. A restart or a short network drop alerts nobody |
| Still down | A reminder once a day |
| Working again | Everyone chosen, once, if an alert went out |

## Set it up (each server)

1. Run `sql/2026-12-28-add-door-alerts.sql`.
2. In **Door Control > Alerts** (needs the "Door device settings" right), tick who to notify, save, and press **Send a test**.
3. cPanel → **Advanced** → **Cron Jobs**: minute `*/5`, everything else `*`, with this command (change the path to the site's folder):

```
/usr/local/bin/php /home/ACCOUNT/public_html/tools/door-check.php >> /home/ACCOUNT/door-check.log 2>&1
```

`which php` in Terminal gives the right PHP path. If cPanel lists several PHP versions, use the same one as the site.

Without the cron, WeDo's own pages check the device every 10 minutes, but only while someone has WeDo open, so an outage at night is noticed in the morning.

## If no notification arrives

- The person needs the WeDo app installed and signed in. The Alerts tab marks who doesn't have it.
- The server needs the Firebase key (`fcm_key` in `config.local.php`, see `includes/push-lib.php`). The Alerts tab says so when it is missing.
- An alert that no phone accepted is tried again at the next check.
- `php tools/door-check.php` prints what it found and what it sent. Sent alerts are also in **Door Control > Activity**.
