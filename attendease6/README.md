# AttendEase

AttendEase is an existing PHP and MySQL attendance application for Students, Instructors, and Administrators. It provides role-scoped dashboards, academic setup, attendance reports, notifications, account settings, and instructor-started RFC 6238 TOTP attendance sessions.

## Requirements

- PHP 8.1 or later with PDO MySQL, OpenSSL, Fileinfo, and sessions enabled
- MySQL 8 or MariaDB 10.4 or later
- HTTPS for production

## Configuration

The application reads environment variables; it does not load `.env` files itself. Copy `.env.example` to a private file, edit it, and source it in the shell that starts PHP:

```sh
cp .env.example .env
# Edit .env and replace every replace-* value with a private value.
set -a
. ./.env
set +a
```

Generate `ATTENDEASE_APP_KEY` once with `openssl rand -hex 32`. Keep it stable and out of the repository. It encrypts active TOTP session secrets. Changing it ends the ability to display or verify codes for sessions already in progress; it does not affect user accounts or attendance records. The web process must receive `ATTENDEASE_DB_USER`, `ATTENDEASE_DB_PASS`, and `ATTENDEASE_APP_KEY`. `ATTENDEASE_DB_HOST` defaults to `127.0.0.1`; `ATTENDEASE_DB_NAME` defaults to `attendease_db`. Use `ATTENDEASE_DB_SOCKET` instead of the host when connecting through a local Unix socket. `ATTENDEASE_TIMEZONE` and `ATTENDEASE_BASE_URL` should be set for the installation; SMTP variables are needed for password-reset email. See `.env.example` for all supported names and placeholders.

For a local MySQL socket connection, set `ATTENDEASE_DB_SOCKET` and omit `ATTENDEASE_DB_HOST`. `ATTENDEASE_TIMEZONE` must be a PHP timezone identifier. Set `ATTENDEASE_BASE_URL` to the canonical application URL. In production, password-reset links require an HTTPS base URL.

Password reset mail uses authenticated SMTP. Configure `ATTENDEASE_SMTP_HOST`, `ATTENDEASE_SMTP_PORT`, `ATTENDEASE_SMTP_ENCRYPTION` (`tls` for STARTTLS or `ssl` for implicit TLS), `ATTENDEASE_SMTP_USERNAME`, `ATTENDEASE_SMTP_PASSWORD`, and `ATTENDEASE_MAIL_FROM`. Keep the SMTP password in the web server environment, never in Git. Without these settings, AttendEase shows a development-mode setup message and does not pretend to send mail. `ATTENDEASE_EMAIL_DOMAIN` is optional; set it to restrict public Student registration to one email domain.

## Fresh database setup

`schema.sql` creates the `attendease_db` database and all current tables without adding sample users, classes, or attendance. Import it with a database administrator account, then configure a restricted application account with access to `attendease_db`.

```sh
mariadb -u root -p < schema.sql
```

Provision the first Administrator from the repository root after loading the database and application environment:

```sh
php bin/provision_admin.php --name="Campus Administrator" --email=admin@example.edu
```

The CLI command generates and prints a random one-time initial password. Store it securely, sign in, and change it in **Profile & security**. The command is available only from the CLI and refuses to create an Administrator if an active Administrator already exists. Public registration creates Student accounts only. An Administrator creates Instructor accounts from **Students & classes**. Login accepts an email address for any role, a Student number for Students, or an employee ID for Instructors. The selected role is checked against the database account before a session is created. Student registration does not require class enrollment and returns to the sign-in page after saving; it never creates an Administrator or Instructor account.

## Existing database migration

Back up and verify the backup before changing a populated database. Do not import `schema.sql` into an existing installation. From the repository root, apply all incremental migrations in order:

```sh
mariadb -u "$ATTENDEASE_DB_USER" -p "$ATTENDEASE_DB_NAME" < migrations/001_totp_attendance.sql
mariadb -u "$ATTENDEASE_DB_USER" -p "$ATTENDEASE_DB_NAME" < migrations/002_workflows.sql
mariadb -u "$ATTENDEASE_DB_USER" -p "$ATTENDEASE_DB_NAME" < migrations/003_subject_catalog.sql
mariadb -u "$ATTENDEASE_DB_USER" -p "$ATTENDEASE_DB_NAME" < migrations/004_student_self_enrollment.sql
```

The migrations are tracked in `schema_migrations` and retain users, student profiles, classes, enrollments, attendance rows, and notifications. They add TOTP session data, server-side finalization, Instructor profiles, reset tokens, audit records, rate-limit tables, and a subject catalog. Existing class records are linked to subjects using their current class codes. Historical face/PIN/QR columns are retained without application access so migrations do not erase old data; old face-verified attendance rows are labeled `Legacy`. Existing attendance rows remain attached to their students and classes with `session_id` unset. Do not remove legacy columns until after a verified backup and a separate approved data-retirement step.

## Run locally

From the project root, load the environment and start the PHP server with the repository root as its document root:

```sh
php -S 127.0.0.1:8000 -t .
```

Open `http://127.0.0.1:8000/`. The root is the correct document root; PHP routes such as `index.php`, `dashboard.php`, and `attendance_logs.php` live there.

### XAMPP on Windows

1. Put the project in `C:\xampp\htdocs\AttendEase` and start MySQL from the XAMPP Control Panel.
2. Import `schema.sql` using phpMyAdmin or the MySQL administrator account. For a populated database, take a backup and apply the three migrations instead.
3. Enable the PHP `pdo_mysql`, `openssl`, `fileinfo`, and `session` extensions in XAMPP. Set `ATTENDEASE_DB_HOST`, `ATTENDEASE_DB_NAME`, `ATTENDEASE_DB_USER`, `ATTENDEASE_DB_PASS`, `ATTENDEASE_APP_KEY`, `ATTENDEASE_TIMEZONE`, and `ATTENDEASE_BASE_URL` in an Apache configuration file outside the public project directory using `SetEnv`. Use a dedicated MySQL account. Generate the key once with `C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`; keep it stable and private.
4. Restart Apache, provision an Administrator using `C:\xampp\php\php.exe C:\xampp\htdocs\AttendEase\bin\provision_admin.php --name="Campus Administrator" --email=admin@example.edu`, then open `http://localhost/AttendEase/` and sign in with the generated one-time password.
5. For unattended session expiry, add a Windows Task Scheduler task to run `C:\xampp\php\php.exe` every minute with argument `C:\xampp\htdocs\AttendEase\expire_attendance_sessions.php`. Give it the same database and application-key environment as Apache.

### Termux on Android

Termux can run AttendEase when PHP is installed with PDO MySQL and MariaDB is available. Install the packages with `pkg install php mariadb openssl`. On a first-time database installation only, initialize MariaDB if `$PREFIX/var/lib/mysql` has not already been initialized, then start `mariadbd-safe --datadir="$PREFIX/var/lib/mysql"`. Do not initialize or replace an existing MariaDB data directory. Import the schema with `mariadb -u root -p < schema.sql`, configure a restricted database user and environment variables, then from the project root run `php -S 127.0.0.1:8000 -t .`. Open `http://127.0.0.1:8000/` on the device. Keep the PHP server on loopback for local use; use HTTPS and a properly configured web server before exposing it to other devices.

## Attendance session expiration

Instructors select an assigned class and click **Start Attendance**. The server creates a unique 20-byte secret for the session, encrypts it using `ATTENDEASE_APP_KEY`, and displays a six-digit RFC 6238 TOTP code. The code changes every 30 seconds. A session expires after 15 minutes and can be ended manually. Only one active TOTP session per class is allowed at a time.

Students see active sessions only for classes in which they are enrolled. A valid current code can be used by every eligible student in its time step. The database enforces one attendance row per student and session. Invalid attempts are rate limited. Ended and expired sessions reject check-ins. Closing a session records enrolled students without an attendance row as `Absent`, preserving existing `Present`, `Late`, or other records. Session finalization is idempotent.

A scheduled task is required to finalize sessions at expiry when there is no web traffic. Authenticated requests also finalize due sessions as a backup. Linux cron example, once per minute:

```cron
* * * * * /usr/bin/php /path/to/AttendEase/expire_attendance_sessions.php
```

The expiry worker is CLI-only. Use the same database, timezone, and application key environment as the web process.

## Password recovery and account management

Reset requests use generic responses regardless of whether an account exists. Tokens are generated from cryptographically secure random bytes, stored as SHA-256 hashes, expire after one hour, are single-use, and are rate limited. Configure the canonical base URL and authenticated SMTP environment variables above to deliver reset messages. Email delivery cannot be considered verified until a real configured test inbox receives and uses a link.

Administrators can create, update, activate, and deactivate Instructor accounts; manage subjects and classes; assign students to classes; review records; and make audited attendance corrections with reasons. Instructors can manage rosters for their assigned classes. Student registration never presents or accepts a privileged role choice.

Profile pictures accept JPEG, PNG, and WebP up to 3 MB. They use generated filenames, are stored under `uploads/avatars`, and remain supported independently of attendance verification.

No biometric attendance, camera scanning, face profile, external authenticator, QR check-in, or static PIN flow is active in the application.

## Checks

```sh
php tests/totp_vectors.php
php tests/legacy_feature_removal.php
php tests/database_workflows.php
php tests/authentication_workflows.php
```

The database workflow and authentication tests use temporary records in transactions and roll them back. They require the current schema, `ATTENDEASE_DB_USER`, `ATTENDEASE_DB_PASS`, a running MySQL or MariaDB service, and `ATTENDEASE_APP_KEY`. Run them against a dedicated test database, never a production database. A fresh test database can be initialized from `schema.sql` and selected with separate `ATTENDEASE_DB_NAME` and database credentials.

## Security notes

- Passwords use PHP `password_hash()` and `password_verify()`.
- Sessions use strict mode, HTTP-only cookies, SameSite Lax, session ID rotation, active-account checks, and CSRF protection on state-changing forms.
- Login and attendance-code attempts are rate limited.
- Instructors can access only assigned classes and their rosters. Students can view their own records and check in only to enrolled classes.
- Uploaded filenames are generated by the application and image MIME types are verified server-side.
- Use a non-root database account, stable secrets, HTTPS, and a protected SMTP credential in production.
