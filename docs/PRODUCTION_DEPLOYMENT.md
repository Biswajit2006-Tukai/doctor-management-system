# MedCore Practice — Production Deployment Checklist

## 1. Local vs Production Configuration (`config/config.local.php`)
- **Never commit** `config/config.local.php` to Git (excluded in `.gitignore`).
- Keep `APP_ENV` as `'development'` on local developer workstations.
- On the production server, copy `config/config.local.php.example` to `config/config.local.php` (or run `setup.php` once) and set:
  ```php
  define('APP_ENV', 'production');
  define('APP_TIMEZONE', 'Asia/Kolkata'); // Set to your clinic's local timezone
  define('APP_CURRENCY_SYMBOL', '₹');
  ```
- Verify `APP_ENV === 'production'` disables `display_errors` (`0`) and hides detailed database error strings from end users while recording details in `logs/app.log`.

## 2. HTTPS / TLS & Session Security
- Serve the application exclusively over **HTTPS** in production so PHP sets the `Secure` attribute on `dpms_session` cookies (`includes/session.php`).
- Configure Apache virtual host redirect from HTTP (80) to HTTPS (443).
- Verify `session.save_path` in `php.ini` points to a private, writable directory.

## 3. Apache & `.htaccess` Protections
- Ensure Apache loads `mod_headers` and `mod_authz_core` and sets `AllowOverride All` on the project directory (or replicate the rules in `VirtualHost`).
- Verify HTTP `403 Forbidden` responses for:
  - `config/config.local.php`
  - `database/schema.sql` & `database/migrate.php`
  - `logs/app.log`
  - `includes/bootstrap.php`
  - `docs/BACKUP_AND_RESTORE.md`

## 4. PHP 8.3 Extensions & MySQL 8 Compatibility
- Required PHP 8.1+ / 8.3 extensions: `pdo`, `pdo_mysql`, `openssl`, `mbstring` (plus `iconv` recommended for PDF WinAnsi transliteration).
- MySQL 8.0+ or MariaDB 10.4+ with `utf8mb4_unicode_ci` / `InnoDB`.
- **Backup tool note**: If running MySQL 8.0 with `caching_sha2_password`, use the MySQL 8 `mysqldump.exe` binary (`C:\Program Files\MySQL\MySQL Server 8.0\bin\mysqldump.exe`), as XAMPP's older MariaDB `mysqldump.exe` may lack `caching_sha2_password.dll`.

## 5. External CDN Dependencies
- `includes/header.php`, `includes/footer.php`, and `includes/bootstrap.php` load Bootstrap 5.3.3, Bootstrap Icons 1.11.3, Chart.js 4.4.4, and Google Fonts from external CDNs.
- For offline or air-gapped clinic LAN deployments, download and host those CSS/JS/font assets locally under `assets/vendor/` and update the `<link>` / `<script>` paths.

## 6. Login Rate Limiting
- Failed logins are throttled in `includes/auth.php` (`is_login_rate_limited()`):
  - **5 failed attempts per username/email** within `15` minutes locks that identifier.
  - **20 failed attempts per IP address** within `15` minutes blocks IP-wide password spraying without locking out an entire clinic behind shared NAT on a single user's typos.
- If behind a trusted reverse proxy, configure `REMOTE_ADDR` forwarding carefully (never trust spoofable `X-Forwarded-For` headers directly).
