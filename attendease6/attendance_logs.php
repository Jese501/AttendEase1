<?php

require_once __DIR__ . '/functions.php';

require_login();

$pdo = db();
$user = current_user();
$role = $user['role'];
$student = $role === 'student' ? student_record() : null;

// PROCESS ATTENDANCE CORRECTIONS.
if (        
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'update'
) {
    verify_csrf();

    if (!in_array($role, ['admin', 'teacher'], true)) {
        http_response_code(403);
        exit('Only instructors and administrators can update attendance records.');
    }

    $id = (int)($_POST['id'] ?? 0);
    $statusValue = (string)($_POST['status'] ?? '');
    $remarks = trim((string)($_POST['remarks'] ?? ''));
    $reason = trim((string)($_POST['reason'] ?? ''));

    if (
        $id < 1 ||
        !in_array($statusValue, ['Present', 'Late', 'Absent', 'Excused'], true) ||
        text_length($reason) < 3 ||
        text_length($reason) > 500
    ) {
        flash(
            'error',
            'Choose a valid status and provide a correction reason of 3 to 500 characters.'
        );

        header('Location: attendance_logs.php');
        exit;
    }

    try {
        $checkSql = '
            SELECT a.id,a.status
            FROM attendance_logs a
            JOIN classes c ON c.id=a.class_id
            WHERE a.id=?
        ';

        $checkParams = [$id];

        if ($role === 'teacher') {
            $checkSql .= ' AND c.teacher_id=?';
            $checkParams[] = $user['id'];
        }

        $checkSql .= ' FOR UPDATE';

        $pdo->beginTransaction();

        $check = $pdo->prepare($checkSql);
        $check->execute($checkParams);

        $record = $check->fetch();

        if (!$record) {
            $pdo->rollBack();

            flash(
                'error',
                'That record was not found in your classes.'
            );

            header('Location: attendance_logs.php');
            exit;
        }

        // Record the previous and updated status for auditing.
        $audit = $pdo->prepare(
            'INSERT INTO attendance_audit_logs
             (attendance_log_id,actor_user_id,previous_status,new_status,reason)
             VALUES (?,?,?,?,?)'
        );

        $audit->execute([
            $id,
            $user['id'],
            $record['status'],
            $statusValue,
            $reason
        ]);

        // Save the corrected attendance status.
        $update = $pdo->prepare(
            "UPDATE attendance_logs
             SET status=?,
                 remarks=?,
                 verification_method='Manual Override'
             WHERE id=?"
        );

        $update->execute([
            $statusValue,
            $remarks !== '' ? $remarks : null,
            $id
        ]);

        $pdo->commit();

        flash('success', 'Attendance record updated.');

    } catch (Throwable $error) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'AttendEase attendance correction error: ' .
            $error->getMessage()
        );

        flash(
            'error',
            'The attendance correction could not be saved. Try again.'
        );
    }

    header('Location: attendance_logs.php');
    exit;
}

// GET CLASSES AVAILABLE TO THE CURRENT USER.
if ($role === 'student') {

    $classQuery = $pdo->prepare(
        'SELECT c.id,c.class_code,c.subject_name,su.subject_code
         FROM enrollments e
         JOIN classes c ON c.id=e.class_id
         JOIN subjects su ON su.id=c.subject_id
         WHERE e.student_id=?
         ORDER BY c.class_code'
    );

    $classQuery->execute([$student['id'] ?? 0]);

} elseif ($role === 'teacher') {

    $classQuery = $pdo->prepare(
        'SELECT c.id,c.class_code,c.subject_name,su.subject_code
         FROM classes c
         JOIN subjects su ON su.id=c.subject_id
         WHERE c.teacher_id=?
         ORDER BY c.class_code'
    );

    $classQuery->execute([$user['id']]);

} else {

    $classQuery = $pdo->query(
        'SELECT c.id,c.class_code,c.subject_name,su.subject_code
         FROM classes c
         JOIN subjects su ON su.id=c.subject_id
         ORDER BY c.class_code'
    );
}

$classes = $classQuery->fetchAll();

$classId = (int)($_GET['class_id'] ?? 0);

// GET ACTIVE STUDENT SESSIONS.
$activeStudentSessions = [];

if ($role === 'student' && $student) {

    $activeQuery = $pdo->prepare(
        "SELECT
            c.id AS class_id,
            c.class_code,
            c.subject_name,
            su.subject_code,
            teacher.full_name AS instructor_name,
            a.expires_at,
            TIMESTAMPDIFF(SECOND,NOW(),a.expires_at) AS seconds_left
         FROM enrollments e
         JOIN attendance_sessions a ON a.class_id=e.class_id
         JOIN classes c ON c.id=a.class_id
         JOIN subjects su ON su.id=c.subject_id
         JOIN users teacher ON teacher.id=c.teacher_id
         WHERE e.student_id=?
         AND a.secret_ciphertext IS NOT NULL
         AND a.ended_at IS NULL
         AND a.expires_at>NOW()
         ORDER BY a.expires_at,c.class_code"
    );

    $activeQuery->execute([$student['id']]);
    $activeStudentSessions = $activeQuery->fetchAll();
}

// GET SEARCH AND FILTER VALUES.
$term = trim((string)($_GET['q'] ?? ''));
$status = (string)($_GET['status'] ?? '');
$from = (string)($_GET['from'] ?? '');
$to = (string)($_GET['to'] ?? '');

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;

$where = [];
$params = [];

// Search student, class, and subject details.
if ($term !== '') {
    $where[] = '(
        u.full_name LIKE ?
        OR s.student_number LIKE ?
        OR s.program_year LIKE ?
        OR c.class_code LIKE ?
        OR c.subject_name LIKE ?
        OR su.subject_code LIKE ?
    )';

    $like = '%' . $term . '%';

    array_push(
        $params,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like
    );
}

// Filter by class.
if (
    $classId > 0 &&
    in_array(
        $classId,
        array_map('intval', array_column($classes, 'id')),
        true
    )
) {
    $where[] = 'a.class_id=?';
    $params[] = $classId;
}

// Filter by attendance status.
if (in_array($status, ['Present', 'Late', 'Absent', 'Excused'], true)) {
    $where[] = 'a.status=?';
    $params[] = $status;
}

// Filter by date.
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
    $where[] = 'a.attendance_date>=?';
    $params[] = $from;
} else {
    $from = '';
}

if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    $where[] = 'a.attendance_date<=?';
    $params[] = $to;
} else {
    $to = '';
}

// Instructors can only view their assigned classes.
if ($role === 'teacher') {
    $where[] = 'c.teacher_id=?';
    $params[] = $user['id'];
}

// Students can only view their own attendance.
if ($role === 'student') {
    $where[] = 's.id=?';
    $params[] = $student['id'] ?? 0;
}

// BASE ATTENDANCE QUERY.
$base = '
    FROM attendance_logs a
    JOIN students s ON s.id=a.student_id
    JOIN users u ON u.id=s.user_id
    JOIN classes c ON c.id=a.class_id
    JOIN subjects su ON su.id=c.subject_id
    JOIN users class_instructor ON class_instructor.id=c.teacher_id
    LEFT JOIN attendance_sessions sess ON sess.id=a.session_id
    LEFT JOIN users session_instructor ON session_instructor.id=sess.created_by
';

$whereSql = $where
    ? ' WHERE ' . implode(' AND ', $where)
    : '';

// COUNT ATTENDANCE RECORDS.
$countQuery = $pdo->prepare(
    'SELECT COUNT(*)' . $base . $whereSql
);

$countQuery->execute($params);

$totalRows = (int)$countQuery->fetchColumn();

$totalPages = max(
    1,
    (int)ceil($totalRows / $perPage)
);

$page = min($page, $totalPages);

// GET ATTENDANCE REPORT.
$select = '
    SELECT
        a.id,
        a.student_id,
        a.class_id,
        a.session_id,
        a.attendance_date,
        a.time_in,
        a.time_out,
        a.status,
        a.verification_method,
        a.remarks,
        s.student_number,
        s.program_year,
        s.section,
        u.full_name,
        c.class_code,
        c.subject_name,
        su.subject_code,
        c.room,
        COALESCE(
            session_instructor.full_name,
            class_instructor.full_name
        ) AS instructor_name
' . $base . $whereSql . '
    ORDER BY
        a.attendance_date DESC,
        a.time_in DESC,
        a.id DESC
';

// EXPORT ATTENDANCE TO CSV.
$export = (string)($_GET['export'] ?? '') === 'csv';

if ($export) {

    $exportQuery = $pdo->prepare($select);
    $exportQuery->execute($params);

    header('Content-Type: text/csv; charset=utf-8');

    header(
        'Content-Disposition: attachment; filename="attendease-attendance-' .
        date('Y-m-d') . '.csv"'
    );

    $out = fopen('php://output', 'w');

    fputcsv(
        $out,
        [
            'Student',
            'Student number',
            'Class code',
            'Subject',
            'Instructor',
            'Session ID',
            'Date',
            'Time in',
            'Time out',
            'Status',
            'Verification method',
            'Remarks'
        ],
        ',',
        '"',
        ''
    );

    while ($record = $exportQuery->fetch()) {

        $cells = [
            $record['full_name'],
            $record['student_number'],
            $record['class_code'],
            $record['subject_name'],
            $record['instructor_name'],
            $record['session_id'],
            $record['attendance_date'],
            $record['time_in'],
            $record['time_out'],
            $record['status'],
            $record['verification_method'],
            $record['remarks']
        ];

        fputcsv(
            $out,
            array_map('csv_safe_cell', $cells),
            ',',
            '"',
            ''
        );
    }

    fclose($out);
    exit;
}

// GET THE CURRENT PAGE OF ATTENDANCE RECORDS.
$rowQuery = $pdo->prepare(
    $select .
    ' LIMIT ' . $perPage .
    ' OFFSET ' . (($page - 1) * $perPage)
);

$rowQuery->execute($params);
$rows = $rowQuery->fetchAll();

page_start(
    $role === 'student' ? 'My attendance' : 'Attendance logs',
    'attendance_logs.php'
);
?>

<div class="page-heading">
    <div>
        <p class="overline">ATTENDANCE MANAGEMENT</p>

        <h1>
            <?= $role === 'student' ? 'My attendance' : 'Attendance logs' ?>
        </h1>

        <p class="heading-subtitle">
            <?= $role === 'student'
                ? 'Review your attendance and check in with the current class code.'
                : 'Review, update, and export verified class attendance.'
            ?>
        </p>
    </div>

    <div class="directory-tools">
        <span class="record-chip">
            <i class="bi bi-list-check me-1"></i>
            <?= number_format($totalRows) ?> records
        </span>
    </div>
</div>

<?php if ($role === 'student'): ?>

<section class="content-card p-3 mb-3">

    <div class="card-heading p-0 pb-2">
        <div>
            <h2>Eligible active sessions</h2>
            <p>Only sessions for your enrolled classes appear here.</p>
        </div>

        <span class="stat-icon icon-blue">
            <i class="bi bi-clock-history"></i>
        </span>
    </div>

    <?php if (!$activeStudentSessions): ?>

        <p class="empty-state mb-0">
            There is currently no active attendance session.
        </p>

    <?php else: ?>

        <div class="row g-3">

            <?php foreach ($activeStudentSessions as $session): ?>

                <div class="col-12 col-lg-6">

                    <article class="class-item h-100">

                        <strong>
                            <?= e(
                                $session['subject_code'] .
                                ' · ' .
                                $session['subject_name']
                            ) ?>
                        </strong>

                        <span>
                            <?= e(
                                $session['class_code'] .
                                ' · ' .
                                $session['instructor_name']
                            ) ?>
                        </span>

                        <span>
                            <?= status_badge('Active') ?>
                            ·
                            <?= max(
                                1,
                                (int)ceil((int)$session['seconds_left'] / 60)
                            ) ?>
                            min remaining
                        </span>

                        <span>
                            Ends at
                            <?= e(
                                date(
                                    'g:i A',
                                    strtotime($session['expires_at'])
                                )
                            ) ?>
                        </span>

                        <button
                            class="btn btn-outline-primary student-session-checkin mt-2"
                            type="button"
                            data-class-id="<?= (int)$session['class_id'] ?>"
                        >
                            <i class="bi bi-keyboard me-1"></i>
                            Check in
                        </button>

                    </article>

                </div>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

    <hr>

    <form
        id="studentCheckinForm"
        action="checkin.php"
        method="post"
        class="row align-items-end g-2"
    >

        <input
            type="hidden"
            name="csrf"
            value="<?= e(csrf_token()) ?>"
        >

        <div class="col-12 col-md-7">

            <label class="field-label" for="attendanceCode">
                CURRENT SIX-DIGIT CODE
            </label>

            <input
                id="attendanceCode"
                name="code"
                inputmode="numeric"
                pattern="[0-9]{6}"
                maxlength="6"
                class="form-control"
                placeholder="Enter the current code from your instructor"
                autocomplete="one-time-code"
                required
            >

        </div>

        <div class="col-12 col-md-3">

            <label class="field-label" for="attendanceClass">
                CLASS
            </label>

            <select
                id="attendanceClass"
                name="class_id"
                class="form-select"
                required
            >

                <option value="">Choose class</option>

                <?php foreach ($classes as $class): ?>

                    <option
                        value="<?= (int)$class['id'] ?>"
                        <?= $classId === (int)$class['id'] ? 'selected' : '' ?>
                    >
                        <?= e(
                            $class['subject_code'] .
                            ' · ' .
                            $class['class_code'] .
                            ' · ' .
                            $class['subject_name']
                        ) ?>
                    </option>

                <?php endforeach; ?>

            </select>

        </div>

        <div class="col-12 col-md-2">

            <button
                class="btn btn-primary w-100"
                type="submit"
            >
                Submit
            </button>

        </div>

    </form>

    <div
        id="studentSessionStatus"
        class="mt-3"
        aria-live="polite"
    ></div>

</section>

<?php else: ?>

<section class="content-card p-3 mb-3" id="attendanceSessionPanel">

    <div class="card-heading p-0 pb-2">

        <div>
            <h2>Class attendance session</h2>

            <p>
                Start a session manually. Its six-digit code changes every
                30 seconds and remains available until the scheduled class
                end time.
            </p>
        </div>

        <span class="stat-icon icon-blue">
            <i class="bi bi-shield-check"></i>
        </span>

    </div>

    <form
        id="sessionStartForm"
        class="row align-items-end g-2"
    >

        <?= csrf_field() ?>

        <div class="col-12 col-md-8">

            <label class="field-label" for="sessionClass">
                CLASS
            </label>

            <select
                id="sessionClass"
                name="class_id"
                class="form-select"
                required
            >

                <option value="">Choose class</option>

                <?php foreach ($classes as $class): ?>

                    <option value="<?= (int)$class['id'] ?>">
                        <?= e(
                            $class['subject_name'] .
                            ' · ' .
                            $class['class_code']
                        ) ?>
                    </option>

                <?php endforeach; ?>

            </select>

        </div>

        <div class="col-12 col-md-4">

            <button
                class="btn btn-primary w-100"
                id="startAttendance"
                type="submit"
            >
                <i class="bi bi-play-circle me-1"></i>
                Start Attendance
            </button>

        </div>

    </form>

    <div
        id="sessionNotice"
        class="alert alert-danger mt-3 d-none"
        role="alert"
    ></div>

    <div
        id="activeSession"
        class="totp-session-card mt-3 d-none"
    >

        <div class="totp-session-info">

            <p class="overline mb-1">
                CURRENT ATTENDANCE CODE
            </p>

            <div
                id="totpCode"
                class="totp-code"
                aria-live="polite"
            >
                ------
            </div>

            <p class="helper-copy mb-1">
                Refreshes in
                <strong id="totpCountdown">30</strong>
                seconds · session ends at
                <strong id="sessionExpiry">—</strong>
            </p>

            <p class="helper-copy mb-0">
                Students enter this code from their enrolled class page.
            </p>

        </div>

        <button
            class="btn btn-outline-danger"
            type="button"
            id="endAttendance"
        >
            <i class="bi bi-stop-circle me-1"></i>
            End Attendance
        </button>

    </div>

</section>

<?php endif; ?>

<section class="content-card report-card">

    <div class="card-heading report-heading">

        <div>
            <h2>Attendance report</h2>
            <p>Search by student, class, status, or date range</p>
        </div>

        <?php if ($role !== 'student'): ?>

            <span class="record-chip">
                <i class="bi bi-shield-check me-1"></i>
                Staff controls enabled
            </span>

        <?php endif; ?>

    </div>

    <form method="get" class="filter-bar">

        <div class="search-field">
            <i class="bi bi-search"></i>

            <input
                name="q"
                type="search"
                placeholder="Search student, number, class…"
                value="<?= e($term) ?>"
            >
        </div>

        <div class="filter-control">

            <label for="class_id">CLASS</label>

            <select id="class_id" name="class_id">

                <option value="0">All classes</option>

                <?php foreach ($classes as $class): ?>

                    <option
                        value="<?= (int)$class['id'] ?>"
                        <?= $classId === (int)$class['id'] ? 'selected' : '' ?>
                    >
                        <?= e(
                            $class['subject_name'] .
                            ' · ' .
                            $class['class_code']
                        ) ?>
                    </option>

                <?php endforeach; ?>

            </select>

        </div>

        <div class="filter-control">

            <label for="from">FROM</label>

            <input
                id="from"
                name="from"
                type="date"
                value="<?= e($from) ?>"
            >

        </div>

        <div class="filter-control">

            <label for="to">TO</label>

            <input
                id="to"
                name="to"
                type="date"
                value="<?= e($to) ?>"
            >

        </div>

        <div class="filter-control status-filter">

            <label for="status">STATUS</label>

            <select id="status" name="status">

                <option value="">All statuses</option>

                <?php foreach (
                    ['Present', 'Late', 'Absent', 'Excused'] as $option
                ): ?>

                    <option
                        value="<?= e($option) ?>"
                        <?= $status === $option ? 'selected' : '' ?>
                    >
                        <?= e($option) ?>
                    </option>

                <?php endforeach; ?>

            </select>

        </div>

        <button
            class="btn btn-primary filter-button"
            type="submit"
        >
            <i class="bi bi-funnel me-1"></i>
            Filter
        </button>

        <?php if ($term || $classId || $status || $from || $to): ?>

            <a
                class="clear-filter"
                href="attendance_logs.php"
            >
                Clear
            </a>

        <?php endif; ?>

        <button
            class="btn btn-outline-secondary filter-button"
            name="export"
            value="csv"
            type="submit"
        >
            <i class="bi bi-download me-1"></i>
            Export CSV
        </button>

    </form>

    <div class="table-responsive">

        <table class="table activity-table report-table">

            <thead>
                <tr>
                    <th>STUDENT</th>
                    <th>STUDENT ID</th>
                    <th>CLASS</th>
                    <th>INSTRUCTOR</th>
                    <th>SESSION</th>
                    <th>DATE</th>
                    <th>TIME IN</th>
                    <th>VERIFICATION</th>
                    <th>STATUS</th>

                    <?php if ($role !== 'student'): ?>
                        <th>ACTION</th>
                    <?php endif; ?>

                </tr>
            </thead>

            <tbody>

                <?php if (!$rows): ?>

                    <tr>
                        <td
                            colspan="<?= $role === 'student' ? 9 : 10 ?>"
                            class="empty-state"
                        >
                            No records match these filters.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($rows as $row): ?>

                        <tr>

                            <td>
                                <div class="student-cell">

                                    <span class="avatar student-avatar">
                                        <?= e(initials($row['full_name'])) ?>
                                    </span>

                                    <strong>
                                        <?= e($row['full_name']) ?>
                                    </strong>

                                </div>
                            </td>

                            <td class="table-secondary-text">
                                <?= e($row['student_number']) ?>
                            </td>

                            <td>
                                <strong>
                                    <?= e($row['class_code']) ?>
                                </strong>

                                <small class="d-block helper-copy">
                                    <?= e($row['subject_name']) ?>
                                </small>
                            </td>

                            <td class="table-secondary-text">
                                <?= e($row['instructor_name']) ?>
                            </td>

                            <td class="table-secondary-text">
                                <?= $row['session_id']
                                    ? '#' . (int)$row['session_id']
                                    : 'Legacy'
                                ?>
                            </td>

                            <td class="table-secondary-text">
                                <?= e(
                                    date(
                                        'M j, Y',
                                        strtotime($row['attendance_date'])
                                    )
                                ) ?>
                            </td>

                            <td class="table-secondary-text">
                                <?= $row['time_in']
                                    ? e(date('g:i A', strtotime($row['time_in'])))
                                    : '—'
                                ?>
                            </td>

                            <td class="table-secondary-text">
                                <?= e($row['verification_method']) ?>
                            </td>

                            <td>
                                <?= status_badge($row['status']) ?>
                            </td>

                            <?php if ($role !== 'student'): ?>

                                <td>

                                    <button
                                        class="btn btn-sm btn-outline-secondary"
                                        data-bs-toggle="modal"
                                        data-bs-target="#editAttendance<?= (int)$row['id'] ?>"
                                        aria-label="Update attendance"
                                    >
                                        <i class="bi bi-pencil-square"></i>
                                    </button>

                                </td>

                            <?php endif; ?>

                        </tr>

                        <?php if ($role !== 'student'): ?>

                            <div
                                class="modal fade"
                                id="editAttendance<?= (int)$row['id'] ?>"
                                tabindex="-1"
                                aria-hidden="true"
                            >

                                <div class="modal-dialog modal-dialog-centered">

                                    <form method="post" class="modal-content">

                                        <?= csrf_field() ?>

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="update"
                                        >

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= (int)$row['id'] ?>"
                                        >

                                        <div class="modal-header">

                                            <div>

                                                <h2 class="modal-title">
                                                    Update attendance
                                                </h2>

                                                <p class="helper-copy mb-0 mt-1">
                                                    <?= e(
                                                        $row['full_name'] .
                                                        ' · ' .
                                                        $row['class_code'] .
                                                        ' · ' .
                                                        date(
                                                            'M j, Y',
                                                            strtotime($row['attendance_date'])
                                                        )
                                                    ) ?>
                                                </p>

                                            </div>

                                            <button
                                                type="button"
                                                class="btn-close"
                                                data-bs-dismiss="modal"
                                            ></button>

                                        </div>

                                        <div class="modal-body">

                                            <label
                                                class="field-label"
                                                for="status<?= (int)$row['id'] ?>"
                                            >
                                                STATUS
                                            </label>

                                            <select
                                                class="form-select mb-3"
                                                id="status<?= (int)$row['id'] ?>"
                                                name="status"
                                                required
                                            >

                                                <?php foreach (
                                                    ['Present', 'Late', 'Absent', 'Excused'] as $option
                                                ): ?>

                                                    <option
                                                        <?= $row['status'] === $option ? 'selected' : '' ?>
                                                    >
                                                        <?= e($option) ?>
                                                    </option>

                                                <?php endforeach; ?>

                                            </select>

                                            <label
                                                class="field-label"
                                                for="reason<?= (int)$row['id'] ?>"
                                            >
                                                CORRECTION REASON
                                            </label>

                                            <textarea
                                                class="form-control mb-3"
                                                id="reason<?= (int)$row['id'] ?>"
                                                name="reason"
                                                rows="2"
                                                maxlength="500"
                                                minlength="3"
                                                required
                                                placeholder="Explain why this record is being corrected"
                                            ></textarea>

                                            <label
                                                class="field-label"
                                                for="remarks<?= (int)$row['id'] ?>"
                                            >
                                                REMARKS
                                            </label>

                                            <textarea
                                                class="form-control"
                                                id="remarks<?= (int)$row['id'] ?>"
                                                name="remarks"
                                                rows="2"
                                                maxlength="500"
                                                placeholder="Optional note displayed with the record"
                                            ><?= e($row['remarks'] ?? '') ?></textarea>

                                            <div class="form-text">
                                                The status change and reason are saved in the audit log.
                                            </div>

                                        </div>

                                        <div class="modal-footer">

                                            <button
                                                type="button"
                                                class="btn btn-outline-secondary"
                                                data-bs-dismiss="modal"
                                            >
                                                Cancel
                                            </button>

                                            <button
                                                class="btn btn-primary"
                                                type="submit"
                                            >
                                                Save update
                                            </button>

                                        </div>

                                    </form>

                                </div>

                            </div>

                        <?php endif; ?>

                    <?php endforeach; ?>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

    <div class="table-footer">

        <span>
            Showing <?= count($rows) ?>
            of <?= number_format($totalRows) ?> records
        </span>

        <nav aria-label="Attendance pages">

            <ul class="pagination pagination-sm mb-0">

                <?php
                for (
                    $p = max(1, $page - 2);
                    $p <= min($totalPages, $page + 2);
                    $p++
                ):
                ?>

                    <li class="page-item <?= $p === $page ? 'active' : '' ?>">

                        <a
                            class="page-link"
                            href="?<?= e(
                                http_build_query(
                                    array_merge($_GET, ['page' => $p])
                                )
                            ) ?>"
                        >
                            <?= $p ?>
                        </a>

                    </li>

                <?php endfor; ?>

            </ul>

        </nav>

    </div>

</section>

<?php if ($role !== 'student'): ?>

<script>
(() => {

    const form = document.getElementById('sessionStartForm');
    const classSelect = document.getElementById('sessionClass');

    const card = document.getElementById('activeSession');
    const codeBox = document.getElementById('totpCode');
    const countdown = document.getElementById('totpCountdown');
    const expiry = document.getElementById('sessionExpiry');

    const notice = document.getElementById('sessionNotice');
    const startButton = document.getElementById('startAttendance');
    const endButton = document.getElementById('endAttendance');

    let sessionId = 0;
    let secondsLeft = 30;

    let pollTimer = null;
    let tickTimer = null;

    // Display an error message.
    const showError = message => {
        notice.textContent = message;
        notice.className = 'alert alert-danger mt-3';
    };

    // Stop all running timers.
    const clearTimers = () => {
        clearTimeout(pollTimer);
        clearInterval(tickTimer);

        pollTimer = null;
        tickTimer = null;
    };

    // Hide the current session.
    const hideSession = () => {
        clearTimers();

        sessionId = 0;

        card.classList.add('d-none');
    };

    // Send a request and safely read the JSON response.
    const request = async (url, data) => {

        const response = await fetch(
            url,
            data
                ? {
                    method: 'POST',
                    body: data,
                    headers: {
                        'Accept': 'application/json'
                    }
                }
                : {
                    headers: {
                        'Accept': 'application/json'
                    },
                    cache: 'no-store'
                }
        );

        const raw = await response.text();

        let result;

        try {
            result = JSON.parse(raw);

        } catch (parseError) {

            console.error(
                'Attendance endpoint returned non-JSON:',
                raw
            );

            throw new Error(
                'The server returned a PHP error instead of JSON. Check the PHP error log, then try again.'
            );
        }

        if (!response.ok) {
            throw new Error(
                result.error ||
                'The attendance session could not be loaded.'
            );
        }

        return result;
    };

    // Display the current six-digit TOTP code.
    const showSession = result => {

        sessionId = Number(result.session_id);

        secondsLeft = Number(
            result.seconds_remaining || 30
        );

        codeBox.textContent = result.code;

        countdown.textContent = secondsLeft;

        expiry.textContent =
            result.expires_label ||
            new Date(
                result.expires_at.replace(' ', 'T')
            ).toLocaleTimeString([], {
                hour: 'numeric',
                minute: '2-digit'
            });

        notice.classList.add('d-none');

        card.classList.remove('d-none');

        clearTimers();

        // Update the countdown every second.
        tickTimer = setInterval(() => {

            secondsLeft = Math.max(0, secondsLeft - 1);

            countdown.textContent = secondsLeft;

            if (secondsLeft === 0) {

                codeBox.textContent = '------';

                clearInterval(tickTimer);

                pollCode();
            }

        }, 1000);

        // Request the next code when the 30-second period ends.
        pollTimer = setTimeout(
            pollCode,
            Math.max(1000, secondsLeft * 1000)
        );
    };

    // Retrieve the latest code without ending the attendance session.
    async function pollCode() {

        if (!sessionId) {
            return;
        }

        try {

            const result = await request(
                `attendance_session.php?action=code&session_id=${sessionId}`
            );

            showSession(result);

        } catch (error) {

            hideSession();

            showError(error.message);
        }
    }

    // Check whether the selected class already has an active session.
    async function loadActive() {

        hideSession();

        notice.classList.add('d-none');

        if (!classSelect.value) {
            return;
        }

        try {

            const result = await request(
                `attendance_session.php?action=active&class_id=${encodeURIComponent(classSelect.value)}`
            );

            if (result.active) {

                sessionId = Number(result.session_id);

                await pollCode();
            }

        } catch (error) {

            showError(error.message);
        }
    }

    // START ATTENDANCE.
    form?.addEventListener('submit', async event => {

        event.preventDefault();

        startButton.disabled = true;

        notice.classList.add('d-none');

        const data = new FormData(form);

        data.append('action', 'start');

        try {

            const result = await request(
                'attendance_session.php',
                data
            );

            showSession(result);

        } catch (error) {

            showError(error.message);

        } finally {

            startButton.disabled = false;
        }

    });

    // Load the active session when the instructor changes classes.
    classSelect?.addEventListener(
        'change',
        loadActive
    );

    // END ATTENDANCE.
    endButton?.addEventListener('click', async () => {

        if (!sessionId) {
            return;
        }

        endButton.disabled = true;

        const data = new FormData(form);

        data.set('action', 'end');

        data.set('session_id', String(sessionId));

        try {

            await request(
                'attendance_session.php',
                data
            );

            hideSession();

            notice.textContent = 'Attendance session ended.';

            notice.className = 'alert alert-success mt-3';

        } catch (error) {

            showError(error.message);

        } finally {

            endButton.disabled = false;
        }

    });

    // Automatically load an existing active session.
    loadActive();

})();
</script>

<?php endif; ?>

<?php page_end(); ?>
