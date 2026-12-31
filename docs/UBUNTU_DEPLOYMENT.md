# Custom Dialer on Ubuntu via SSH

This checkout supports a private staging deployment for the synthetic dialer. Laravel allows `APP_ENV=local` or `testing`, the workspace API client requires a loopback browser address, and Reverb uses loopback hosts and origins. Nginx serves the app on the VPS loopback interface. The operator opens it through SSH port forwarding. Public access requires a reviewed application configuration for the HTTPS domain, sessions and CSRF, and secure Reverb. [Operations and release gates](OPERATIONS_AND_RELEASE.md)

## 1. Connect and check the VPS

From your workstation, connect over SSH. Substitute `SERVER_IP` with the VPS address. Verify the server host key using its trusted fingerprint. Authenticate with an authorized SSH key or enter the current password at the prompt.

```text
ssh -p 60337 ubuntu@SERVER_IP
```

From the Ubuntu shell, check the OS version, ports and installed runtimes. The current repository requires PHP 8.4 or 8.5, Composer 2 and Node.js 24. Use the same PHP version for CLI and FPM. `composer check-platform-reqs` checks the actual PHP extensions. Use PostgreSQL and a dedicated loopback Redis instance for this staging site. Redis allocations 0 and 1 are used by the queue and cache. [Laravel deployment](https://laravel.com/docs/13.x/deployment) · [Node.js downloads](https://nodejs.org/en/download)

```bash
cat /etc/os-release
php -v
composer --version
node -v
psql --version
nginx -v
ls -l /run/php/*fpm.sock
sudo ss -ltn | grep -E ':(8081|18085|5432|6379)\b'
```

Install missing dependencies through the approved package sources for that Ubuntu release. The PHP packages for an available 8.4 stack typically include `php8.4-cli`, `php8.4-fpm`, `php8.4-pgsql`, `php8.4-mbstring`, `php8.4-xml` and `php8.4-curl`. `apt-cache policy php8.4-fpm php8.5-fpm nodejs` shows what the currently configured repositories offer. For the example below, reserve loopback ports 8081 and 18085. Check the advertised sockets and assigned ports before enabling the site.

## 2. Check out and build the release

Use an authorized GitHub identity or a read-only deploy key on the VPS. The commands assume a fresh checkout and the standard Ubuntu Nginx/PHP-FPM group `www-data`. If the path already hosts a deployment, prepare a separate release directory and review its database compatibility before switching traffic.

```bash
sudo install -d -m 2750 -o "$USER" -g www-data /srv/custom-dialer
umask 027
git clone --branch codex/custom-dialer-audit-fixes \
  git@github.com:shabbir28/dialer.git /srv/custom-dialer
cd /srv/custom-dialer
git rev-parse HEAD
(cd frontend && npm ci && npm run build)
```

Compare the checked-out commit with the reviewed GitHub commit for the release. The frontend build output is `/srv/custom-dialer/frontend/dist`.

## 3. Prepare PostgreSQL and Laravel

For a fresh staging site, create a dedicated database and login. The login owns this staging database and has no cluster administrator privileges. Enter a new database password at the prompt. For an existing staging database, verify its identity and ownership and use its current profile. [PostgreSQL role creation](https://www.postgresql.org/docs/current/app-createuser.html) · [Database creation](https://www.postgresql.org/docs/current/app-createdb.html)

```bash
sudo -u postgres createuser --no-superuser --no-createdb --no-createrole --pwprompt dialer_stage
sudo -u postgres createdb --owner=dialer_stage dialer_stage
```

From the backend directory, create `.env` only if needed. Keep that file readable by the deployment user and PHP-FPM group. Enter secrets in the editor. Set `REDIS_USERNAME` and `REDIS_PASSWORD` if the dedicated Redis instance uses them. Generate independent new values for the Reverb ID, key and secret.

```bash
cd /srv/custom-dialer/backend
test -f .env || cp .env.example .env
chmod 640 .env
nano .env
```

Use these values as a starting point. Replace the placeholders privately and retain the existing `APP_KEY` for an existing deployment.

```dotenv
APP_ENV=local
APP_URL=http://127.0.0.1:8081
APP_DEBUG=false
APP_KEY=
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=dialer_stage
DB_USERNAME=dialer_stage
DB_PASSWORD=<staging-database-password>
REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
CACHE_STORE=redis
QUEUE_CONNECTION=redis
TELEPHONY_PROVIDER=mock
REVERB_PORT=18085
REVERB_APP_ID=<new-reverb-id>
REVERB_APP_KEY=<new-reverb-key>
REVERB_APP_SECRET=<new-reverb-secret>
```

Install the locked dependencies and allow PHP-FPM and the staging workers to write to Laravel's two runtime directories. Generate an application key for a fresh environment with a blank key.

```bash
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
if grep -qx 'APP_KEY=' .env; then php artisan key:generate; fi
sudo chgrp -R www-data storage bootstrap/cache
sudo chmod -R g+rwX storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod g+s {} +
```

Verify the target database. For an existing database, back it up to private storage, verify the archive and inspect the migration ledger. If rows use the old December 5 migration names, reconcile those rows using the migration guide before running Laravel migrations. A fresh database can run the current migrations directly. [Migration ledger guide](MIGRATION_NAMES.md) · [PostgreSQL backup](https://www.postgresql.org/docs/current/app-pgdump.html)

```bash
psql -X -h 127.0.0.1 -p 5432 -U dialer_stage -d dialer_stage -W \
  -c 'SELECT current_database(), current_schema(), inet_server_addr(), inet_server_port();'
php artisan migrate:status
php artisan migrate --force --no-interaction
php artisan migrate:status
```

Run the next command interactively for the first staging administrator. Use a synthetic email ending in `.test` and choose the `super_admin` role. Create an organization in the console after signing in.

```bash
php artisan identity:create-lab-user
```

## 4. Serve React and Laravel with Nginx

Apply the Security module migration before switching the application release. Follow the [IP access procedure](SECURITY_IP_ACCESS.md) to connect a public gateway, enable the site-wide policy or recover access.

Create `/etc/nginx/sites-available/custom-dialer-staging` with the following block. Substitute the actual FPM socket. Nginx serves React from `frontend/dist` and passes `/api/v1/` requests to Laravel's `public/index.php`. [Nginx FastCGI reference](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html)

```nginx
server {
    listen 127.0.0.1:8081;
    server_name 127.0.0.1 localhost;
    root /srv/custom-dialer/frontend/dist;
    index index.html;
    include /srv/custom-dialer/infrastructure/nginx/custom-dialer-network-access.conf;
    add_header X-Content-Type-Options nosniff always;

    # Vite gives these static assets content hashes. HTML must revalidate on refresh.
    location ^~ /assets/ {
        try_files $uri =404;
        gzip on;
        gzip_vary on;
        gzip_types application/javascript text/javascript text/css;
        expires 1y;
    }

    location = /index.html {
        expires -1;
    }

    location ^~ /api/v1/ {
        auth_request off; # Laravel enforces the policy here and preserves the two operational probes.
        allow all;        # The allowlist snippet denies at server level; here Laravel decides.
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /srv/custom-dialer/backend/public/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param DOCUMENT_ROOT /srv/custom-dialer/backend/public;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

Enable this site without changing other sites. Validate the configuration before reloading Nginx.

```bash
sudo ln -s /etc/nginx/sites-available/custom-dialer-staging /etc/nginx/sites-enabled/custom-dialer-staging
sudo nginx -t && sudo systemctl reload nginx
```

## 5. Start Reverb and the Redis worker

Verify that the dedicated Redis instance is reachable, including authentication if configured. Create the units below using the same verified PHP binary as the web runtime, and give the service identities access to the app's private configuration and runtime directories. These examples use `www-data` for the staging units. [Laravel Reverb](https://laravel.com/docs/13.x/reverb) · [Laravel queue workers](https://laravel.com/docs/13.x/queues)

`/etc/systemd/system/custom-dialer-reverb.service`

```ini
[Unit]
Description=Custom Dialer staging Reverb
After=network.target

[Service]
User=www-data
Group=www-data
WorkingDirectory=/srv/custom-dialer/backend
ExecStart=/usr/bin/php8.4 artisan reverb:start --host=127.0.0.1 --port=18085 --no-interaction
Restart=on-failure

[Install]
WantedBy=multi-user.target
```

`/etc/systemd/system/custom-dialer-worker.service`

```ini
[Unit]
Description=Custom Dialer staging Redis queue
After=network.target redis-server.service

[Service]
User=www-data
Group=www-data
WorkingDirectory=/srv/custom-dialer/backend
ExecStart=/usr/bin/php8.4 artisan queue:work redis --queue=default --sleep=2 --tries=3 --timeout=60 --no-interaction
Restart=always

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now custom-dialer-reverb custom-dialer-worker
sudo systemctl is-active custom-dialer-reverb custom-dialer-worker
```

## 6. Verify and open the console

From the VPS, check the HTML and API through Nginx. A healthy readiness response requires both PostgreSQL and Redis. Inspect the local application logs and service status if a check fails.

```bash
curl -fsS -o /dev/null http://127.0.0.1:8081/sign-in
curl -fsS http://127.0.0.1:8081/api/v1/health
curl -fsS http://127.0.0.1:8081/api/v1/ready
curl -fsS -o /dev/null http://127.0.0.1:8081/api/v1/openapi.json
```

On your workstation, open a second terminal and keep the tunnel running. Forward Reverb on local port 18085 because the browser obtains that port from Laravel. Check that the selected local ports are available first. [OpenSSH local port forwarding](https://man.openbsd.org/ssh.1#L)

```text
ssh -p 60337 -o ExitOnForwardFailure=yes -N -L 127.0.0.1:8081:127.0.0.1:8081 -L 127.0.0.1:18085:127.0.0.1:18085 ubuntu@SERVER_IP
```

Open [Sign in](http://127.0.0.1:8081/sign-in) on your workstation. Verify that sign-in, organization selection, Reports and Live Monitoring work. Use a synthetic Softphone rehearsal to verify saved history and check that the browser can subscribe to private monitoring over the tunnel. Keep a record of the exact Git commit and migration receipts. [Release and rollback checks](OPERATIONS_AND_RELEASE.md)

## 7. Nginx hardening (applied to the public server on 2026-12-11)

These files close the audit findings "request rate limiting", "connection rate limiting", "Fail2Ban Nginx protection not enabled" and "duplicate server names". They were applied to the public Nginx on 2026-12-11 after a backup (`/root/nginx-hardening-backup-*` on the server). Only Nginx and Fail2Ban configuration changed; the application release was not touched. Executed on the server: `nginx -t` passed with no warnings, reload, site and API answered 200, a sign-in flood returned 429 after the burst, `fail2ban-regex` matched the logged rejections, jails `nginx-dialer-limit-req`, `nginx-botsearch` and `sshd` active. The public server listens directly (no gateway), so no real-IP setting was needed. The duplicate was an identical second `listen 443` block in `custom-dialer-public`, which Nginx was already ignoring; it was removed. Not executed: a ban of a real external address.

| Finding | File | Where it goes |
| --- | --- | --- |
| Request and connection rate limiting (zones) | `infrastructure/nginx/custom-dialer-rate-limit-zones.conf` | `/etc/nginx/conf.d/custom-dialer-rate-limit.conf` (http context) |
| Request and connection rate limiting (use) | `infrastructure/nginx/custom-dialer-rate-limit.conf` | `include` inside the Dialvora server block; sign-in gets 5 requests per minute per address, API 20 per second, 429 on excess |
| Fail2Ban Nginx protection | `infrastructure/fail2ban/nginx-dialer-limit-req.conf`, `infrastructure/fail2ban/jail.dialer.local` | `/etc/fail2ban/filter.d/` and `/etc/fail2ban/jail.d/dialer-nginx.local`; the SSH jail is untouched |
| Duplicate server names | `infrastructure/nginx/check-nginx-security.sh` | Read-only audit that lists each duplicate `server_name` and its file. Remove or merge the extra block by hand after reviewing it |

Apply order: install the zones file, add the include and the two `/api/v1/` lines, run `sudo nginx -t`, reload, then install the Fail2Ban filter and jail, run `sudo fail2ban-regex /var/log/nginx/error.log nginx-dialer-limit-req` and `sudo systemctl reload fail2ban`. Behind a gateway, configure `set_real_ip_from` and `real_ip_header` first, otherwise all visitors share one rate-limit budget and Fail2Ban would ban the gateway. Laravel's `identity-login` throttle remains the per-account limit. Roll back by removing the include and the zones file and reloading Nginx.
