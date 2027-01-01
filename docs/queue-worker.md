# Queue worker (ai.nammoai.com)

The site shipped with `QUEUE_CONNECTION=sync`, so scheduled publishing and
bot jobs ran inside the web request. Switch to the database queue:

1. In the live `.env` set `QUEUE_CONNECTION=database`
   (the `jobs` / `failed_jobs` tables already exist; no migration needed).
2. Install the systemd unit below as
   `/etc/systemd/system/ai-nammoai-queue.service`, then
   `systemctl daemon-reload && systemctl enable --now ai-nammoai-queue`.
3. Verify: `systemctl status ai-nammoai-queue` and
   `php artisan queue:monitor database:default`.

```ini
[Unit]
Description=ai.nammoai.com Laravel queue worker
After=network.target mysql.service mariadb.service

[Service]
User=nammoai-magicai
Group=nammoai-magicai
WorkingDirectory=/home/nammoai-magicai/htdocs/magicai.nammoai.com
ExecStart=/usr/bin/php artisan queue:work database --sleep=3 --tries=3 --max-time=3600 --timeout=600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

`deploy.sh` restarts this unit after a pull when it is installed.
