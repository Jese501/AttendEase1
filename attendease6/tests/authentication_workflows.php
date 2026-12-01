<?php
declare(strict_types=1);
require_once __DIR__ . '/../functions.php';

function auth_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function auth_expect_duplicate(callable $operation, string $message): void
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
    $suffix = strtoupper(bin2hex(random_bytes(5)));
    $password = 'Auth-workflow-' . bin2hex(random_bytes(6));
    $emailStem = strtolower($suffix);

    $studentUserId = create_student_account(
        $pdo,
        'Authentication Workflow Student',
        'student-' . $emailStem . '@attendease.test',
        $password,
        'STU-' . $suffix,
        'BSIT Year 2',
        'IT-2A'
    );
    $studentQuery = $pdo->prepare('SELECT u.email,u.role,u.password_hash,s.id AS student_id,s.student_number,(SELECT COUNT(*) FROM enrollments e WHERE e.student_id=s.id) AS enrollment_count FROM users u JOIN students s ON s.user_id=u.id WHERE u.id=?');
    $studentQuery->execute([$studentUserId]);
    $student = $studentQuery->fetch();
    auth_check($student && $student['role'] === 'student', 'Public registration did not persist a Student account.');
    auth_check($student['student_number'] === 'STU-' . $suffix, 'The registered Student number was not saved.');
    auth_check((int)$student['enrollment_count'] === 0, 'A Student could not register without class enrollment.');
    auth_check(password_verify($password, (string)$student['password_hash']), 'Student registration did not hash the password correctly.');
    auth_check(authenticate_account($pdo, (string)$student['email'], 'student', $password) !== null, 'Student sign-in by email failed.');
    auth_check(authenticate_account($pdo, (string)$student['student_number'], 'student', $password) !== null, 'Student sign-in by account ID failed.');
    auth_check(authenticate_account($pdo, (string)$student['email'], 'student', 'incorrect-password') === null, 'An incorrect Student password was accepted.');
    auth_check(authenticate_account($pdo, (string)$student['email'], 'teacher', $password) === null, 'Student credentials were accepted under the Instructor role.');
    auth_check(authenticate_account($pdo, (string)$student['email'], 'admin', $password) === null, 'Student credentials were accepted under the Administrator role.');
    auth_check(authenticate_account($pdo, (string)$student['email'], 'administrator', $password) === null, 'An unknown role was accepted.');

    auth_expect_duplicate(
        fn() => $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role) VALUES (?,?,?,'student')")->execute(['Duplicate Email', (string)$student['email'], password_hash($password, PASSWORD_DEFAULT)]),
        'Duplicate email registration was accepted.'
    );

    $duplicateStudentUser = $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role) VALUES (?,?,?,'student')");
    $duplicateStudentUser->execute(['Duplicate Student Number', 'duplicate-' . $emailStem . '@attendease.test', password_hash($password, PASSWORD_DEFAULT)]);
    $duplicateStudentUserId = (int)$pdo->lastInsertId();
    auth_expect_duplicate(
        fn() => $pdo->prepare('INSERT INTO students (user_id,student_number,program_year,section) VALUES (?,?,?,?)')->execute([$duplicateStudentUserId, (string)$student['student_number'], 'BSIT Year 2', 'IT-2A']),
        'Duplicate student number registration was accepted.'
    );

    $teacherInsert = $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role) VALUES (?,?,?,'teacher')");
    $teacherInsert->execute(['Authentication Workflow Instructor', 'teacher-' . $emailStem . '@attendease.test', password_hash($password, PASSWORD_DEFAULT)]);
    $teacherId = (int)$pdo->lastInsertId();
    $employeeNumber = 'EMP-' . $suffix;
    $pdo->prepare('INSERT INTO instructors (user_id,employee_number,department) VALUES (?,?,?)')->execute([$teacherId, $employeeNumber, 'Information Technology']);
    auth_check(authenticate_account($pdo, 'teacher-' . $emailStem . '@attendease.test', 'teacher', $password) !== null, 'Instructor sign-in by email failed.');
    auth_check(authenticate_account($pdo, $employeeNumber, 'teacher', $password) !== null, 'Instructor sign-in by employee ID failed.');
    auth_check(authenticate_account($pdo, 'teacher-' . $emailStem . '@attendease.test', 'student', $password) === null, 'Instructor credentials were accepted under the Student role.');
    $duplicateTeacherInsert = $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role) VALUES (?,?,?,'teacher')");
    $duplicateTeacherInsert->execute(['Duplicate Authentication Workflow Instructor', 'duplicate-teacher-' . $emailStem . '@attendease.test', password_hash($password, PASSWORD_DEFAULT)]);
    $duplicateTeacherId = (int)$pdo->lastInsertId();
    auth_expect_duplicate(
        fn() => $pdo->prepare('INSERT INTO instructors (user_id,employee_number,department) VALUES (?,?,?)')->execute([$duplicateTeacherId, $employeeNumber, 'Duplicate Department']),
        'Duplicate Instructor ID was accepted.'
    );

    $adminInsert = $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role) VALUES (?,?,?,'admin')");
    $adminInsert->execute(['Authentication Workflow Administrator', 'admin-' . $emailStem . '@attendease.test', password_hash($password, PASSWORD_DEFAULT)]);
    $adminEmail = 'admin-' . $emailStem . '@attendease.test';
    auth_check(authenticate_account($pdo, $adminEmail, 'admin', $password) !== null, 'Administrator sign-in failed.');
    auth_check(authenticate_account($pdo, $adminEmail, 'teacher', $password) === null, 'Administrator credentials were accepted under the Instructor role.');

    $pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$studentUserId]);
    auth_check(authenticate_account($pdo, (string)$student['email'], 'student', $password) === null, 'An inactive Student account was allowed to sign in.');

    auth_check(safe_destination_for_role('dashboard.php', 'student') === 'dashboard.php', 'Student sign-in did not use the dashboard destination.');
    auth_check(safe_destination_for_role('dashboard.php', 'teacher') === 'dashboard.php', 'Instructor sign-in did not use the dashboard destination.');
    auth_check(safe_destination_for_role('dashboard.php', 'admin') === 'dashboard.php', 'Administrator sign-in did not use the dashboard destination.');
    auth_check(safe_destination_for_role('students_manage.php', 'student') === 'dashboard.php', 'A Student could redirect to the class-management page.');

    $pdo->rollBack();

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    $_POST = [];
    ob_start();
    include __DIR__ . '/../index.php';
    $loginPage = (string)ob_get_clean();
    foreach (['Sign in as:', 'Administrator', 'Instructor', 'Student', 'name="role" value="admin"', 'name="role" value="teacher"', 'name="role" value="student"', 'Email or Account ID', 'Forgot Password?', 'Create an Account'] as $requiredText) {
        auth_check(str_contains($loginPage, $requiredText), 'The login page is missing required control text: ' . $requiredText);
    }

    foreach (['admin', 'teacher', 'student'] as $role) {
        $_GET = ['role' => $role];
        $_POST = [];
        ob_start();
        include __DIR__ . '/../index.php';
        $rolePage = (string)ob_get_clean();
        auth_check(str_contains($rolePage, 'value="' . $role . '" checked'), 'The selected login role was not visibly highlighted: ' . $role);
    }

    $_GET = ['mode' => 'signup', 'role' => 'student'];
    $_POST = [];
    ob_start();
    include __DIR__ . '/../index.php';
    $signupPage = (string)ob_get_clean();
    foreach (['Create your student account', 'name="action" value="signup"', 'name="student_number"', 'name="section"', 'name="program_year"', 'name="password_confirm"', 'Already have an account?'] as $requiredText) {
        auth_check(str_contains($signupPage, $requiredText), 'The registration route is missing: ' . $requiredText);
    }
    $authCss = (string)file_get_contents(__DIR__ . '/../assets/css/app.css');
    auth_check(str_contains($authCss, 'grid-template-columns:repeat(3,minmax(0,1fr))') && str_contains($authCss, '@media(max-width:380px)'), 'The responsive role selector styles are missing.');

    echo "Authentication workflow checks passed; temporary accounts were rolled back.\n";
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $error;
}
