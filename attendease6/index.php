<?php
declare(strict_types=1);
require_once __DIR__ . '/functions.php';

$appStylesheetVersion = is_file(__DIR__ . '/assets/css/app.css') ? (string)filemtime(__DIR__ . '/assets/css/app.css') : '1';
$next = safe_next_url((string)($_GET['next'] ?? $_POST['next'] ?? 'dashboard.php'));
if (current_user()) {
    header('Location: ' . safe_destination_for_role($next, (string)current_user()['role']));
    exit;
}
$mode = (string)($_GET['mode'] ?? $_POST['mode'] ?? 'login');
$mode = in_array($mode, ['login', 'signup'], true) ? $mode : 'login';
$allowedRoles = ['admin', 'teacher', 'student'];
$requestedRole = (string)($_GET['role'] ?? $_POST['role'] ?? 'student');
$selectedRole = in_array($requestedRole, $allowedRoles, true) ? $requestedRole : 'student';
$notice = flash('registration_notice');
$error = match ((string)($_GET['error'] ?? '')) {
    'inactive' => 'This account is inactive. Contact an administrator.',
    'reauthenticate' => 'Your account security details changed. Sign in again.',
    'password_updated' => 'Your password was updated. Sign in with your new password.',
    default => '',
};
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'login');
    if ($action === 'signup') {
        $mode = 'signup';
        $name = trim((string)($_POST['full_name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $passwordConfirm = (string)($_POST['password_confirm'] ?? '');
        $studentNumber = strtoupper(trim((string)($_POST['student_number'] ?? '')));
        $programYear = trim((string)($_POST['program_year'] ?? ''));
        $section = strtoupper(trim((string)($_POST['section'] ?? '')));
        $emailDomain = strtolower(trim((string)(getenv('ATTENDEASE_EMAIL_DOMAIN') ?: '')));
        $emailMatchesInstitution = $emailDomain === '' || strtolower((string)substr(strrchr($email, '@') ?: '', 1)) === ltrim($emailDomain, '@');

        if (text_length($name) < 2 || text_length($name) > 120) {
            $error = 'Enter your full name using 2 to 120 characters.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || text_length($email) > 190) {
            $error = 'Enter a valid email address.';
        } elseif (!$emailMatchesInstitution) {
            $error = 'Use your institutional email address.';
        } elseif ($studentNumber === '' || text_length($studentNumber) > 32) {
            $error = 'Enter a student number using no more than 32 characters.';
        } elseif ($section === '' || text_length($section) > 40) {
            $error = 'Enter your section using no more than 40 characters.';
        } elseif ($programYear === '' || text_length($programYear) > 80) {
            $error = 'Enter your program and year using no more than 80 characters.';
        } elseif (text_length($password) < 10) {
            $error = 'Choose a password with at least 10 characters.';
        } elseif ($password !== $passwordConfirm) {
            $error = 'The password and confirmation do not match.';
        } else {
            try {
                $pdo = db();
                $emailCheck = $pdo->prepare('SELECT 1 FROM users WHERE email=? LIMIT 1');
                $emailCheck->execute([$email]);
                $studentNumberCheck = $pdo->prepare('SELECT 1 FROM students WHERE student_number=? LIMIT 1');
                $studentNumberCheck->execute([$studentNumber]);
                if ($emailCheck->fetchColumn()) {
                    $error = 'An account already uses this email address.';
                } elseif ($studentNumberCheck->fetchColumn()) {
                    $error = 'That student number is already registered.';
                } else {
                    $pdo->beginTransaction();
                    create_student_account($pdo, $name, $email, $password, $studentNumber, $programYear, $section);
                    $pdo->commit();
                    flash('registration_notice', 'Your Student account is ready. Sign in using your email or student number and the Student role.');
                    header('Location: index.php?role=student&registered=1');
                    exit;
                }
            } catch (PDOException $exception) {
                if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $driverMessage = strtolower((string)($exception->errorInfo[2] ?? ''));
                $driverCode = $exception->errorInfo[1] ?? 'unknown';
                error_log('AttendEase student registration database error (SQLSTATE ' . $exception->getCode() . ', driver ' . $driverCode . ').');
                if ((string)$exception->getCode() === '23000' && str_contains($driverMessage, 'email')) {
                    $error = 'An account already uses this email address.';
                } elseif ((string)$exception->getCode() === '23000' && (str_contains($driverMessage, 'student_number') || str_contains($driverMessage, 'student number'))) {
                    $error = 'That student number is already registered.';
                } elseif ((string)$exception->getCode() === '23000') {
                    $error = 'One of these details is already registered. Check the email address and student number.';
                } else {
                    $error = 'Registration is temporarily unavailable. No account was created. Please contact an administrator.';
                }
            } catch (Throwable $exception) {
                if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('AttendEase student registration error (' . get_class($exception) . ', code ' . $exception->getCode() . '): ' . $exception->getMessage());
                $error = 'Registration is temporarily unavailable. No account was created. Please contact an administrator.';
            }
        }
    } else {
        $identifier = trim((string)($_POST['identifier'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $roleInput = (string)($_POST['role'] ?? '');
        $roleIsValid = in_array($roleInput, $allowedRoles, true);
        if ($roleIsValid) {
            $selectedRole = $roleInput;
        }
        $safeLoginError = 'We could not sign you in with those details. Check the email or account ID, password, and selected role. Contact an administrator if you need an account.';
        if (!$roleIsValid || $identifier === '' || text_length($identifier) > 190 || preg_match('/[\\x00-\\x1F\\x7F]/', $identifier) === 1 || $password === '') {
            $error = $safeLoginError;
        } else {
            try {
                $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
                $ipHash = hash_hmac('sha256', $ip, app_key());
                $pdo = db();
                $attemptIdentifier = strtolower($identifier);
                $rate = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE email=? AND ip_hash=? AND attempted_at>=NOW()-INTERVAL 15 MINUTE');
                $rate->execute([$attemptIdentifier, $ipHash]);
                if ((int)$rate->fetchColumn() >= 8) {
                    $error = 'Too many sign-in attempts. Try again in 15 minutes.';
                } else {
                    $account = authenticate_account($pdo, $identifier, $selectedRole, $password);
                    if ($account) {
                        $pdo->prepare('DELETE FROM login_attempts WHERE email=? AND ip_hash=?')->execute([$attemptIdentifier, $ipHash]);
                        if (password_needs_rehash((string)$account['password_hash'], PASSWORD_DEFAULT)) {
                            $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $account['id']]);
                        }
                        unset($account['password_hash']);
                        rotate_session_after_login($account);
                        header('Location: ' . safe_destination_for_role($next, (string)$account['role']));
                        exit;
                    }
                    $pdo->prepare('INSERT INTO login_attempts (email,ip_hash) VALUES (?,?)')->execute([$attemptIdentifier, $ipHash]);
                    $error = $safeLoginError;
                }
            } catch (Throwable $exception) {
                error_log('AttendEase sign-in error (' . get_class($exception) . ', code ' . $exception->getCode() . '): ' . $exception->getMessage());
                $error = $exception instanceof RuntimeException && str_contains($exception->getMessage(), 'ATTENDEASE_APP_KEY')
                    ? 'Sign-in is not configured yet. Ask the administrator to set the application key.'
                    : 'We could not sign you in right now. Contact an administrator for help.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $mode === 'signup' ? 'Create Student Account' : 'Sign in' ?> · AttendEase</title>
  <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"><link href="assets/css/app.css?v=<?= e($appStylesheetVersion) ?>" rel="stylesheet">
</head>
<body class="login-page">
  <section class="login-brand-panel">
    <a class="brand login-brand" href="index.php"><span class="brand-mark"><i class="bi bi-check2-circle"></i></span><span>Attend<span class="brand-light">Ease</span></span></a>
    <div class="login-brand-content">
      <div class="eyebrow-light"><span></span> SMART ATTENDANCE PLATFORM</div>
      <h1>Attendance made simple and reliable.</h1>
      <p>Spend less time tracking check-ins and more time focused on learning. Your classes, attendance, and updates stay in sync.</p>
      <div class="login-feature-list">
        <div class="login-feature"><i class="bi bi-clock-history"></i> Current six-digit attendance codes</div>
        <div class="login-feature"><i class="bi bi-graph-up-arrow"></i> Clear attendance trends for every class</div>
        <div class="login-feature"><i class="bi bi-shield-check"></i> Role-based access for students and staff</div>
      </div>
    </div>
    <div class="login-panel-footer"><span>Simple, secure, seamless.</span><span><i class="bi bi-stars"></i></span></div>
  </section>
  <section class="login-form-panel">
    <div class="login-form-wrap">
      <a class="mobile-login-brand brand" href="index.php"><span class="brand-mark"><i class="bi bi-check2-circle"></i></span><span>Attend<span class="brand-light">Ease</span></span></a>
      <div class="login-welcome"><div class="welcome-icon"><i class="bi <?= $mode === 'signup' ? 'bi-person-plus' : 'bi-stars' ?>"></i></div><p class="overline"><?= $mode === 'signup' ? 'GET STARTED' : 'WELCOME BACK' ?></p><h2><?= $mode === 'signup' ? 'Create your student account' : 'Sign in to AttendEase' ?></h2><p class="muted-copy"><?= $mode === 'signup' ? 'Join your classes and keep your attendance in view.' : 'Your classroom, all in one place.' ?></p></div>
      <?php if ($notice): ?><div class="alert alert-success py-2 app-alert"><?= e($notice) ?></div><?php endif; ?>
      <?php if ($error): ?><div class="alert alert-danger py-2 app-alert"><?= e($error) ?></div><?php endif; ?>
      <?php if ($mode === 'signup'): ?>
        <form method="post" class="login-form"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="signup"><input type="hidden" name="next" value="<?= e($next) ?>">
          <label class="form-label" for="full_name">Full name</label><div class="input-with-icon"><i class="bi bi-person"></i><input class="form-control" id="full_name" name="full_name" value="<?= e($_POST['full_name'] ?? '') ?>" autocomplete="name" placeholder="Your full name" maxlength="120" required></div>
          <label class="form-label" for="email">School email</label><div class="input-with-icon"><i class="bi bi-envelope"></i><input class="form-control" id="email" name="email" type="email" maxlength="190" value="<?= e($_POST['email'] ?? '') ?>" autocomplete="email" placeholder="you@school.edu" required></div>
          <div class="row g-2"><div class="col-7"><label class="form-label" for="student_number">Student number</label><input class="form-control mb-3" id="student_number" name="student_number" maxlength="32" value="<?= e($_POST['student_number'] ?? '') ?>" placeholder="2026-00123" required></div><div class="col-5"><label class="form-label" for="section">Section</label><input class="form-control mb-3" id="section" name="section" maxlength="40" value="<?= e($_POST['section'] ?? '') ?>" placeholder="IT-2A" required></div></div>
          <label class="form-label" for="program_year">Program and year</label><input class="form-control mb-3" id="program_year" name="program_year" maxlength="80" value="<?= e($_POST['program_year'] ?? '') ?>" placeholder="BSIT · Year 2" required>
          <label class="form-label" for="password">Create password</label><div class="input-with-icon"><i class="bi bi-lock"></i><input class="form-control" id="password" name="password" type="password" minlength="10" autocomplete="new-password" placeholder="At least 10 characters" required></div>
          <label class="form-label" for="password_confirm">Confirm password</label><div class="input-with-icon mb-3"><i class="bi bi-lock-fill"></i><input class="form-control" id="password_confirm" name="password_confirm" type="password" minlength="10" autocomplete="new-password" placeholder="Enter the same password" required></div>
          <button class="btn btn-primary w-100 sign-in-btn" type="submit">Create student account <span>→</span></button>
        </form>
        <p class="signup-prompt">Instructor? Ask an Administrator to create or approve your account. <br>Already have an account? <a href="index.php?role=student">Sign in</a></p>
      <?php else: ?>
        <form method="post" class="login-form"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="login"><input type="hidden" name="next" value="<?= e($next) ?>">
          <fieldset class="role-selector"><legend>Sign in as:</legend><div class="role-options">
            <label class="role-option"><input id="role-admin" type="radio" name="role" value="admin" <?= $selectedRole === 'admin' ? 'checked' : '' ?> required><span><i class="bi bi-shield-lock"></i><strong>Administrator</strong></span></label>
            <label class="role-option"><input id="role-teacher" type="radio" name="role" value="teacher" <?= $selectedRole === 'teacher' ? 'checked' : '' ?> required><span><i class="bi bi-person-workspace"></i><strong>Instructor</strong></span></label>
            <label class="role-option"><input id="role-student" type="radio" name="role" value="student" <?= $selectedRole === 'student' ? 'checked' : '' ?> required><span><i class="bi bi-mortarboard"></i><strong>Student</strong></span></label>
          </div></fieldset>
          <p class="role-guidance">Students can register here. Instructors need an account created or approved by an Administrator. Administrator access is set up securely by the system operator.</p>
          <label for="identifier" class="form-label">Email or Account ID</label><div class="input-with-icon"><i class="bi bi-envelope"></i><input id="identifier" name="identifier" type="text" class="form-control" placeholder="Email, student number, or employee ID" autocomplete="username" maxlength="190" required value="<?= e($_POST['identifier'] ?? '') ?>"></div>
          <label for="password" class="form-label">Password</label><div class="input-with-icon"><i class="bi bi-lock"></i><input id="password" name="password" type="password" class="form-control" placeholder="Enter your password" autocomplete="current-password" required></div>
          <div class="remember-row"><span>Secure sign-in</span><a href="password_reset.php">Forgot Password?</a></div>
          <button class="btn btn-primary w-100 sign-in-btn" type="submit">Sign In <span>→</span></button>
        </form>
        <div class="login-secure"><i class="bi bi-shield-lock"></i> Your information is protected and secure</div>
        <p class="signup-prompt">New student? <a href="index.php?mode=signup&role=student">Create an Account</a></p>
      <?php endif; ?>
    </div>
    <div class="login-copyright">© <?= date('Y') ?> AttendEase. All rights reserved.</div>
  </section>
</body>
</html>
