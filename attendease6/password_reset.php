<?php
declare(strict_types=1);
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/includes/mailer.php';
header('Cache-Control: no-store, private');

if (current_user()) {
    header('Location: ' . safe_destination_for_role('dashboard.php', (string)current_user()['role']));
    exit;
}

function password_reset_base_url(): ?string
{
    $baseUrl = rtrim(trim((string)(getenv('ATTENDEASE_BASE_URL') ?: '')), '/');
    $parts = parse_url($baseUrl);
    $isProduction = strtolower(trim((string)(getenv('ATTENDEASE_ENV') ?: 'development'))) === 'production';
    if ($baseUrl === '' || !is_array($parts) || !isset($parts['scheme'], $parts['host'])
        || !in_array(strtolower((string)$parts['scheme']), $isProduction ? ['https'] : ['http', 'https'], true)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || preg_match('/[\r\n]/', $baseUrl) === 1) {
        return null;
    }
    return $baseUrl;
}

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$error = '';
$notice = '';
$pdo = null;
try {
    $pdo = db();
} catch (Throwable $exception) {
    error_log('AttendEase password reset database unavailable: ' . $exception->getMessage());
    $error = 'Password recovery is temporarily unavailable. Try again later.';
}
$baseUrl = password_reset_base_url();
$appKeyConfigured = strlen((string)(getenv('ATTENDEASE_APP_KEY') ?: '')) >= 32;
$mailConfigured = $baseUrl !== null && $appKeyConfigured && attendease_mail_configured();
$isDevelopment = strtolower(trim((string)(getenv('ATTENDEASE_ENV') ?: 'development'))) !== 'production';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'request');
    if ($action === 'reset') {
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (!$pdo instanceof PDO) {
            $error = 'Password recovery is temporarily unavailable. Try again later.';
        } elseif (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            $error = 'This reset link is invalid or has expired. Request a new one.';
        } elseif (text_length($password) < 10 || $password !== $confirm) {
            $error = $password !== $confirm ? 'The passwords do not match.' : 'Use at least 10 characters for your new password.';
        } else {
            try {
                $pdo->beginTransaction();
                $query = $pdo->prepare('SELECT r.id,r.user_id FROM password_resets r JOIN users u ON u.id=r.user_id WHERE r.token_hash=? AND r.used_at IS NULL AND r.expires_at>NOW() AND u.is_active=1 FOR UPDATE');
                $query->execute([hash('sha256', $token)]);
                $reset = $query->fetch();
                if (!$reset) {
                    $pdo->rollBack();
                    $error = 'This reset link is invalid or has expired. Request a new one.';
                } else {
                    $pdo->prepare('UPDATE users SET password_hash=?,auth_version=auth_version+1 WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT),$reset['user_id']]);
                    $pdo->prepare('UPDATE password_resets SET used_at=NOW() WHERE user_id=? AND used_at IS NULL')->execute([$reset['user_id']]);
                    $pdo->commit();
                    $notice = 'Your password has been reset. You can now sign in.';
                    $token = '';
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                error_log('AttendEase password reset error: ' . $exception->getMessage());
                $error = 'The password could not be reset. Request a new link and try again.';
            }
        }
    } else {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if (!$pdo instanceof PDO) {
            $error = 'Password recovery is temporarily unavailable. Try again later.';
        } else {
            try {
                $appKey = app_key();
                $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
                $ipHash = hash_hmac('sha256', $ip, $appKey);
                $emailHash = hash_hmac('sha256', $email, $appKey);
                $rate = $pdo->prepare('SELECT COUNT(*) FROM password_reset_attempts WHERE (ip_hash=? OR email_hash=?) AND attempted_at>=NOW()-INTERVAL 1 HOUR');
                $rate->execute([$ipHash,$emailHash]);
                if ((int)$rate->fetchColumn() < 5) {
                    $pdo->prepare('INSERT INTO password_reset_attempts (email_hash,ip_hash) VALUES (?,?)')->execute([$emailHash,$ipHash]);
                    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $accountQuery = $pdo->prepare('SELECT id FROM users WHERE email=? AND is_active=1 LIMIT 1');
                        $accountQuery->execute([$email]);
                        $userId = $accountQuery->fetchColumn();
                        if ($userId && $mailConfigured) {
                            $rawToken = bin2hex(random_bytes(32));
                            $tokenHash = hash('sha256', $rawToken);
                            $pdo->beginTransaction();
                            $pdo->prepare('UPDATE password_resets SET used_at=COALESCE(used_at,NOW()) WHERE user_id=? AND used_at IS NULL')->execute([$userId]);
                            $pdo->prepare('INSERT INTO password_resets (user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(),INTERVAL 1 HOUR))')->execute([$userId,$tokenHash]);
                            $pdo->commit();
                            $url = $baseUrl . '/password_reset.php?token=' . rawurlencode($rawToken);
                            $body = "Use this link within one hour to reset your AttendEase password:\n\n" . $url . "\n\nIf you did not request this, you can ignore this email.";
                            try {
                                send_attendease_email($email, 'Reset your AttendEase password', $body);
                            } catch (Throwable $mailError) {
                                $pdo->prepare('UPDATE password_resets SET used_at=NOW() WHERE token_hash=? AND used_at IS NULL')->execute([$tokenHash]);
                                error_log('AttendEase password reset email delivery failed. Check SMTP configuration and the PHP error log.');
                            }
                        } elseif ($userId) {
                            error_log('AttendEase password reset delivery is not configured. Set the SMTP, application key, and base URL environment variables.');
                        }
                    }
                }
                $notice = 'If an active account uses that email address, a password reset link will arrive shortly.';
            } catch (Throwable $exception) {
                error_log('AttendEase password reset request error: ' . $exception->getMessage());
                $notice = 'If an active account uses that email address, a password reset link will arrive shortly.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Password recovery · AttendEase</title>
  <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"><link href="assets/css/app.css?v=<?= e((string)filemtime(__DIR__ . '/assets/css/app.css')) ?>" rel="stylesheet">
</head>
<body class="login-page">
  <section class="login-brand-panel"><a class="brand login-brand" href="index.php"><span class="brand-mark"><i class="bi bi-check2-circle"></i></span><span>Attend<span class="brand-light">Ease</span></span></a><div class="login-brand-content"><div class="eyebrow-light"><span></span> ACCOUNT RECOVERY</div><h1>Get back to your classes.</h1><p>Reset your password securely with a one-time link sent to your account email.</p></div></section>
  <section class="login-form-panel"><div class="login-form-wrap"><div class="login-welcome"><div class="welcome-icon"><i class="bi bi-key"></i></div><p class="overline">PASSWORD HELP</p><h2><?= $token !== '' ? 'Choose a new password' : 'Reset your password' ?></h2><p class="muted-copy"><?= $token !== '' ? 'The link is valid for one hour and can only be used once.' : 'Enter your account email and we’ll send a reset link if it matches an active account.' ?></p></div>
    <?php if ($isDevelopment && !$mailConfigured): ?><div class="alert alert-warning py-2 app-alert">Development mode: password reset email is not configured. Set ATTENDEASE_BASE_URL, ATTENDEASE_APP_KEY, and the ATTENDEASE_SMTP_* variables to deliver reset links.</div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger py-2 app-alert"><?= e($error) ?></div><?php endif; ?><?php if ($notice): ?><div class="alert alert-success py-2 app-alert"><?= e($notice) ?></div><?php endif; ?>
    <?php if ($token !== '' && $notice === ''): ?><form method="post" class="login-form"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="token" value="<?= e($token) ?>"><label class="form-label" for="password">New password</label><input class="form-control mb-3" id="password" name="password" type="password" minlength="10" autocomplete="new-password" required><label class="form-label" for="confirmPassword">Confirm new password</label><input class="form-control mb-3" id="confirmPassword" name="confirm_password" type="password" minlength="10" autocomplete="new-password" required><button class="btn btn-primary w-100 sign-in-btn" type="submit">Save new password <span>→</span></button></form>
    <?php elseif ($notice === ''): ?><form method="post" class="login-form"><?= csrf_field() ?><input type="hidden" name="action" value="request"><label class="form-label" for="email">Account email</label><input class="form-control mb-3" id="email" name="email" type="email" autocomplete="email" required><button class="btn btn-primary w-100 sign-in-btn" type="submit">Send reset link <span>→</span></button></form><?php endif; ?>
    <p class="signup-prompt"><a href="index.php">Return to sign in</a></p></div></section>
</body>
</html>
