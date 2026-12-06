
<?php

require_once __DIR__ . '/functions.php';

// Only students are allowed to submit attendance.
require_role(['student']);

// Make sure the request comes from the attendance submission form.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: attendance_logs.php');
    exit;
}

// Protect the submission against CSRF attacks.
verify_csrf();

// Get the logged-in student's record.
$student = student_record();

if (!$student) {
    flash('error', 'Your student profile is not linked yet. Contact your administrator.');
    header('Location: attendance_logs.php');
    exit;
}

// Get the selected class and six-digit TOTP code.
$classId = (int)($_POST['class_id'] ?? 0);
$code = trim((string)($_POST['code'] ?? ''));

// Validate the selected class and TOTP code format.
if ($classId < 1 || preg_match('/^\d{6}$/D', $code) !== 1) {
    flash('error', 'Choose your enrolled subject and enter the six-digit attendance code.');
    header('Location: attendance_logs.php');
    exit;
}

$pdo = db();

try {

    // Check whether the student is enrolled in the selected subject.
    $enrollment = $pdo->prepare(
        'SELECT 1
         FROM enrollments
         WHERE student_id = ?
           AND class_id = ?
         LIMIT 1'
    );

    $enrollment->execute([$student['id'], $classId]);

    if (!$enrollment->fetchColumn()) {
        flash('error', 'You are not enrolled in the selected subject.');
        header('Location: attendance_logs.php');
        exit;
    }

    // Begin a transaction to prevent duplicate or conflicting attendance records.
    $pdo->beginTransaction();

    // Lock the enrollment record while processing attendance.
    $enrollmentLock = $pdo->prepare(
        'SELECT 1
         FROM enrollments
         WHERE student_id = ?
           AND class_id = ?
         FOR UPDATE'
    );

    $enrollmentLock->execute([$student['id'], $classId]);

    if (!$enrollmentLock->fetchColumn()) {
        $pdo->rollBack();

        flash('error', 'Your enrollment for this subject could not be verified.');
        header('Location: attendance_logs.php');
        exit;
    }

    // Get the latest active attendance session for the selected subject.
    // IMPORTANT:
    // The session remains available until the scheduled class end time.
    // The 30-second TOTP refresh must not end the attendance session.
    $sessionQuery = $pdo->prepare(
        "SELECT
            s.id,
            s.class_id,
            s.secret_ciphertext,
            s.created_at,
            s.ended_at,
            c.subject_name,
            c.class_code,
            c.start_time,
            c.end_time
         FROM attendance_sessions s
         INNER JOIN classes c ON c.id = s.class_id
         WHERE s.class_id = ?
           AND s.secret_ciphertext IS NOT NULL
           AND s.ended_at IS NULL
           AND TIMESTAMP(DATE(s.created_at), c.end_time) > NOW()
         ORDER BY s.id DESC
         LIMIT 1
         FOR UPDATE"
    );

    $sessionQuery->execute([$classId]);
    $session = $sessionQuery->fetch(PDO::FETCH_ASSOC);

    if (!$session) {
        $pdo->rollBack();

        flash(
            'error',
            'There is no active attendance session for this subject, or the scheduled class has already ended.'
        );

        header('Location: attendance_logs.php');
        exit;
    }

    // Check whether the student already has an attendance record for this session.
    $existing = $pdo->prepare(
        'SELECT id
         FROM attendance_logs
         WHERE student_id = ?
           AND session_id = ?
         LIMIT 1'
    );

    $existing->execute([$student['id'], $session['id']]);

    if ($existing->fetchColumn()) {
        $pdo->commit();

        flash('success', 'Your attendance is already recorded for this session.');
        header('Location: attendance_logs.php');
        exit;
    }

    // Limit repeated incorrect code attempts.
    // This security restriction does not affect Present or Late status.
    $attempts = $pdo->prepare(
        'SELECT COUNT(*)
         FROM attendance_attempts
         WHERE student_id = ?
           AND session_id = ?
           AND attempted_at >= NOW() - INTERVAL 1 MINUTE'
    );

    $attempts->execute([$student['id'], $session['id']]);

    if ((int)$attempts->fetchColumn() >= 8) {
        $pdo->rollBack();

        flash('error', 'Too many incorrect attempts. Please wait one minute before trying again.');
        header('Location: attendance_logs.php');
        exit;
    }

    // Decrypt the TOTP secret stored by the instructor's attendance session.
    $secret = decrypt_totp_secret(
        (string)$session['secret_ciphertext']
    );

    // Verify the submitted six-digit TOTP code.
    // The code may refresh every 30 seconds.
    // This refresh does NOT determine whether the student is Late.
    if (!verify_totp($secret, $code)) {

        // Record the unsuccessful attempt for security monitoring.
        $recordAttempt = $pdo->prepare(
            'INSERT INTO attendance_attempts
             (student_id, session_id)
             VALUES (?, ?)'
        );

        $recordAttempt->execute([
            $student['id'],
            $session['id']
        ]);

        $pdo->commit();

        flash(
            'error',
            'Invalid or expired code. Please enter the latest six-digit code displayed by your instructor.'
        );

        header('Location: attendance_logs.php');
        exit;
    }

    // Get the current date and time using the MySQL server clock.
    $clock = $pdo->query(
        'SELECT
            NOW() AS current_datetime,
            CURDATE() AS attendance_date,
            CURTIME() AS attendance_time'
    )->fetch(PDO::FETCH_ASSOC);

    if (!$clock) {
        throw new RuntimeException('Unable to retrieve the server date and time.');
    }

    // Confirm that the scheduled class has not ended.
    // The session's 30-second TOTP refresh is not used as its end time.
    $classEndCheck = $pdo->prepare(
        'SELECT
            NOW() < TIMESTAMP(DATE(?), ?)
         AS is_before_class_end'
    );

    $classEndCheck->execute([
        $session['created_at'],
        $session['end_time']
    ]);

    $beforeClassEnd = (bool)$classEndCheck->fetchColumn();

    if (!$beforeClassEnd) {
        $pdo->rollBack();

        flash(
            'error',
            'The scheduled class has already ended. Attendance can no longer be submitted.'
        );

        header('Location: attendance_logs.php');
        exit;
    }

    // Calculate the 15-minute attendance allowance.
    // Students are Present during the first 15 minutes after class starts.
    // Students become Late only after that 15-minute allowance.
    $statusQuery = $pdo->prepare(
        'SELECT
            CASE
                WHEN NOW() < DATE_ADD(
                    TIMESTAMP(DATE(?), ?),
                    INTERVAL 15 MINUTE
                )
                THEN "Present"
                ELSE "Late"
            END AS attendance_status'
    );

    $statusQuery->execute([
        $session['created_at'],
        $session['start_time']
    ]);

    $status = (string)$statusQuery->fetchColumn();

    // Accept only the expected attendance statuses.
    if (!in_array($status, ['Present', 'Late'], true)) {
        throw new RuntimeException('Invalid attendance status.');
    }

    // Save the student's verified attendance record.
    $saveAttendance = $pdo->prepare(
        "INSERT INTO attendance_logs
        (
            student_id,
            class_id,
            session_id,
            attendance_date,
            time_in,
            status,
            verification_method
        )
        VALUES (?, ?, ?, ?, ?, ?, 'TOTP')"
    );

    $saveAttendance->execute([
        $student['id'],
        $classId,
        $session['id'],
        $clock['attendance_date'],
        $clock['attendance_time'],
        $status
    ]);

    // Notify the student that attendance was successfully recorded.
    $notification = $pdo->prepare(
        "INSERT INTO notifications
        (
            user_id,
            title,
            message,
            type
        )
        VALUES (?, ?, ?, 'success')"
    );

    $notification->execute([
        $student['user_id'],
        'Attendance recorded',
        'Your attendance for ' . $session['subject_name'] .
        ' was successfully recorded as ' . $status . '.'
    ]);

    // Save all database changes.
    $pdo->commit();

    // Display the final attendance result.
    flash(
        'success',
        'Check-in successful! You were marked ' .
        $status . ' for ' . $session['subject_name'] . '.'
    );

} catch (PDOException $error) {

    // Cancel incomplete database changes if an error occurs.
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Handle duplicate attendance records.
    if ((string)$error->getCode() === '23000') {
        flash('success', 'Your attendance is already recorded for this session.');
    } else {
        error_log('AttendEase check-in database error: ' . $error->getMessage());

        flash(
            'error',
            'Attendance could not be recorded. Please try again or contact your administrator.'
        );
    }

} catch (Throwable $error) {

    // Cancel incomplete database changes if an unexpected error occurs.
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('AttendEase check-in error: ' . $error->getMessage());

    flash(
        'error',
        'Attendance verification failed. Please check the system configuration and try again.'
    );
}

// Return the student to the attendance logs page.
header('Location: attendance_logs.php');
exit;
