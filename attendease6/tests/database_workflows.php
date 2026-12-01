<?php
declare(strict_types=1);
require_once __DIR__ . '/../functions.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expect_duplicate(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (PDOException $error) {
        if ((string)$error->getCode() === '23000') {
            return;
        }
        throw $error;
    }
    throw new RuntimeException($message);
}

$pdo = db();
$pdo->beginTransaction();
try {
    $suffix = bin2hex(random_bytes(5));
    $password = 'workflow-password-' . bin2hex(random_bytes(5));
    $insertUser = $pdo->prepare('INSERT INTO users (full_name,email,password_hash,role) VALUES (?,?,?,?)');
    $insertUser->execute(['Workflow Administrator', 'workflow-admin-' . $suffix . '@attendease.test', password_hash($password, PASSWORD_DEFAULT), 'admin']);
    $adminId = (int)$pdo->lastInsertId();
    $insertUser->execute(['Workflow Instructor', 'workflow-instructor-' . $suffix . '@attendease.test', password_hash($password, PASSWORD_DEFAULT), 'teacher']);
    $teacherId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO instructors (user_id,employee_number,department) VALUES (?,?,?)')->execute([$teacherId,'EMP-' . strtoupper($suffix),'IT Department']);
    $insertUser->execute(['Workflow Student', 'workflow-student-' . $suffix . '@attendease.test', password_hash($password, PASSWORD_DEFAULT), 'student']);
    $studentUserId = (int)$pdo->lastInsertId();
    $studentInsert = $pdo->prepare('INSERT INTO students (user_id,student_number,program_year,section) VALUES (?,?,?,?)');
    $studentInsert->execute([$studentUserId,'TEST-' . strtoupper($suffix),'BSIT · Year 2','TEST-A']);
    $studentId = (int)$pdo->lastInsertId();
    $insertUser->execute(['Second Workflow Student', 'workflow-second-' . $suffix . '@attendease.test', password_hash($password, PASSWORD_DEFAULT), 'student']);
    $secondUserId = (int)$pdo->lastInsertId();
    $studentInsert->execute([$secondUserId,'TEST2-' . strtoupper($suffix),'BSIT · Year 2','TEST-A']);
    $secondStudentId = (int)$pdo->lastInsertId();
    $insertUser->execute(['Unenrolled Workflow Student', 'workflow-outsider-' . $suffix . '@attendease.test', password_hash($password, PASSWORD_DEFAULT), 'student']);
    $outsiderUserId = (int)$pdo->lastInsertId();
    $studentInsert->execute([$outsiderUserId,'TEST3-' . strtoupper($suffix),'BSIT · Year 2','TEST-B']);
    $outsiderStudentId = (int)$pdo->lastInsertId();

    foreach ([$adminId => 'admin', $teacherId => 'teacher', $studentUserId => 'student'] as $accountId => $role) {
        $query = $pdo->prepare('SELECT email,password_hash,role FROM users WHERE id=?');
        $query->execute([$accountId]);
        $account = $query->fetch();
        check($account && $account['role'] === $role, 'A test account was not assigned its intended role.');
        check(password_verify($password, $account['password_hash']), 'Password hashing or verification failed for ' . $role . '.');
        check(!password_verify('wrong-password', $account['password_hash']), 'An incorrect password was accepted.');
    }

    expect_duplicate(fn() => $insertUser->execute(['Duplicate Email', 'workflow-admin-' . $suffix . '@attendease.test', password_hash($password, PASSWORD_DEFAULT), 'student']), 'Duplicate emails must be rejected.');
    expect_duplicate(fn() => $studentInsert->execute([$secondUserId,'TEST-' . strtoupper($suffix),'BSIT · Year 2','TEST-A']), 'Duplicate student numbers must be rejected.');

    $subjectCode = 'WF' . strtoupper(substr($suffix, 0, 8));
    $pdo->prepare('INSERT INTO subjects (subject_code,subject_name) VALUES (?,?)')->execute([$subjectCode,'Workflow Subject']);
    $subjectId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO classes (class_code,subject_id,subject_name,teacher_id,schedule_day,start_time,end_time,room) VALUES (?,?,?,?,?,?,?,?)')
        ->execute(['WF-' . strtoupper(substr($suffix, 0, 8)),$subjectId,'Workflow Subject',$teacherId,'Monday','08:00:00','09:30:00','Test Lab']);
    $classId = (int)$pdo->lastInsertId();
    $enrollment = $pdo->prepare('INSERT INTO enrollments (student_id,class_id) VALUES (?,?)');
    $enrollment->execute([$studentId,$classId]);
    $enrollment->execute([$secondStudentId,$classId]);
    $enrollment->execute([$outsiderStudentId,$classId]);
    expect_duplicate(fn() => $enrollment->execute([$studentId,$classId]), 'The database accepted a duplicate enrollment.');

    $ownership = $pdo->prepare('SELECT 1 FROM classes WHERE id=? AND teacher_id=?');
    $ownership->execute([$classId,$teacherId]);
    check((bool)$ownership->fetchColumn(), 'An assigned instructor could not find their class.');
    $ownership->execute([$classId,$adminId]);
    check(!(bool)$ownership->fetchColumn(), 'An unassigned instructor identity matched another class.');
    $notEnrolled = $pdo->prepare('SELECT 1 FROM enrollments WHERE student_id=? AND class_id=?');
    $notEnrolled->execute([$outsiderStudentId,$classId]);
    check((bool)$notEnrolled->fetchColumn(), 'Enrolled student lookup failed.');

    $rawResetToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawResetToken);
    $pdo->prepare('INSERT INTO password_resets (user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(),INTERVAL 1 HOUR))')->execute([$studentUserId,$tokenHash]);
    $resetQuery = $pdo->prepare('SELECT token_hash FROM password_resets WHERE user_id=? AND used_at IS NULL AND expires_at>NOW()');
    $resetQuery->execute([$studentUserId]);
    check(hash_equals($tokenHash, (string)$resetQuery->fetchColumn()), 'Reset tokens must be stored as a one-way hash.');
    $pdo->prepare('UPDATE password_resets SET used_at=NOW() WHERE token_hash=?')->execute([$tokenHash]);
    $resetQuery->execute([$studentUserId]);
    check($resetQuery->fetchColumn() === false, 'A used password reset token remained valid.');

    $secret = generate_totp_secret();
    $ciphertext = encrypt_totp_secret($secret);
    check(decrypt_totp_secret($ciphertext) === $secret, 'TOTP secret encryption round-trip failed.');
    $sessionInsert = $pdo->prepare('INSERT INTO attendance_sessions (class_id,created_by,secret_ciphertext,expires_at) VALUES (?,?,?,DATE_ADD(NOW(),INTERVAL 15 MINUTE))');
    $sessionInsert->execute([$classId,$teacherId,$ciphertext]);
    $sessionId = (int)$pdo->lastInsertId();
    $expiryCheck = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND,NOW(),expires_at) FROM attendance_sessions WHERE id=?');
    $expiryCheck->execute([$sessionId]);
    check((int)$expiryCheck->fetchColumn() >= 895, 'Attendance session did not receive a server-side 15-minute expiry.');
    $code = totp_code($secret);
    check(preg_match('/^\d{6}$/D', $code) === 1 && verify_totp($secret, $code), 'The current six-digit server TOTP code did not verify.');
    check(!verify_totp($secret, '000000'), 'An invalid TOTP code was accepted.');
    check(verify_totp($secret, $code), 'A successful submission incorrectly consumed the shared code.');

    $log = $pdo->prepare("INSERT INTO attendance_logs (student_id,class_id,session_id,attendance_date,time_in,status,verification_method) VALUES (?,?,?,CURDATE(),CURTIME(),'Present','TOTP')");
    $log->execute([$studentId,$classId,$sessionId]);
    $log->execute([$secondStudentId,$classId,$sessionId]);
    expect_duplicate(fn() => $log->execute([$studentId,$classId,$sessionId]), 'The database accepted duplicate attendance for one student and session.');
    $attendanceCount = $pdo->prepare('SELECT COUNT(*) FROM attendance_logs WHERE session_id=?');
    $attendanceCount->execute([$sessionId]);
    check((int)$attendanceCount->fetchColumn() === 2, 'Multiple students could not use the same current code.');
    audit_admin_action($pdo,$adminId,'attendance.correction','attendance',null,['reason'=>'Workflow audit validation']);
    $audit = $pdo->prepare("SELECT COUNT(*) FROM admin_audit_logs WHERE action='attendance.correction' AND actor_user_id=?");
    $audit->execute([$adminId]);
    check((int)$audit->fetchColumn() === 1, 'Administrative audit logging failed.');

    $attempt = $pdo->prepare('INSERT INTO attendance_attempts (student_id,session_id) VALUES (?,?)');
    for ($i = 0; $i < 8; $i++) { $attempt->execute([$studentId,$sessionId]); }
    $rate = $pdo->prepare('SELECT COUNT(*) FROM attendance_attempts WHERE student_id=? AND session_id=? AND attempted_at>=NOW()-INTERVAL 1 MINUTE');
    $rate->execute([$studentId,$sessionId]);
    check((int)$rate->fetchColumn() === 8, 'Attendance attempt tracking did not record failed attempts.');

    check(finalize_attendance_session($pdo,$sessionId,true), 'Manual attendance session finalization did not run.');
    $active = $pdo->prepare('SELECT 1 FROM attendance_sessions WHERE id=? AND secret_ciphertext IS NOT NULL AND ended_at IS NULL AND expires_at>NOW()');
    $active->execute([$sessionId]);
    check(!(bool)$active->fetchColumn(), 'A manually ended attendance session remained active.');
    $present = $pdo->prepare("SELECT COUNT(*) FROM attendance_logs WHERE session_id=? AND status='Present'");
    $present->execute([$sessionId]);
    check((int)$present->fetchColumn() === 2, 'Session finalization overwrote successful attendance records.');
    $systemAbsent = $pdo->prepare("SELECT COUNT(*) FROM attendance_logs WHERE session_id=? AND status='Absent' AND verification_method='System'");
    $systemAbsent->execute([$sessionId]);
    check((int)$systemAbsent->fetchColumn() === 1, 'Session finalization did not mark only the unverified enrolled student absent.');
    check(!finalize_attendance_session($pdo,$sessionId,true), 'Repeated finalization was not idempotent.');
    $systemAbsent->execute([$sessionId]);
    check((int)$systemAbsent->fetchColumn() === 1, 'Repeated finalization created duplicate absence rows.');

    $expiredInsert = $pdo->prepare('INSERT INTO attendance_sessions (class_id,created_by,secret_ciphertext,expires_at) VALUES (?,?,?,DATE_SUB(NOW(),INTERVAL 1 SECOND))');
    $expiredInsert->execute([$classId,$teacherId,encrypt_totp_secret(generate_totp_secret())]);
    $expiredId = (int)$pdo->lastInsertId();
    $active->execute([$expiredId]);
    check(!(bool)$active->fetchColumn(), 'An automatically expired session remained available.');
    check(finalize_expired_attendance_sessions($pdo) >= 1, 'Expired-session finalization did not run.');
    $systemAbsent->execute([$expiredId]);
    check((int)$systemAbsent->fetchColumn() === 3, 'Expired-session finalization did not persist absence records for the remaining enrolled students.');

    $pdo->rollBack();
    echo "Database workflow checks passed; temporary accounts, classes, sessions, and attendance rows were rolled back.\n";
} catch (Throwable $error) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    throw $error;
}
