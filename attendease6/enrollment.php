<?php
declare(strict_types=1);
require_once __DIR__ . '/functions.php';
require_login();
$pdo = db();
$user = current_user();
$role = (string)$user['role'];
if (!in_array($role, ['student', 'admin'], true)) {
    require_role(['student', 'admin']);
}
$student = $role === 'student' ? student_record() : null;
if ($role === 'student' && !$student) {
    http_response_code(403);
    exit('Student profile was not found. Please contact the administrator.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($role === 'student' && $action === 'request_enrollment') {
            $classId = (int)($_POST['class_id'] ?? 0);
            $classQuery = $pdo->prepare('SELECT id,class_code FROM classes WHERE id=?');
            $classQuery->execute([$classId]);
            $class = $classQuery->fetch();
            if (!$class) {
                throw new RuntimeException('The selected class is no longer available. Refresh the page and try again.');
            }
            $already = $pdo->prepare('SELECT 1 FROM enrollments WHERE student_id=? AND class_id=?');
            $already->execute([(int)$student['id'], $classId]);
            if ($already->fetchColumn()) {
                throw new RuntimeException('You are already enrolled in this class.');
            }
            $existing = $pdo->prepare('SELECT status FROM enrollment_requests WHERE student_id=? AND class_id=?');
            $existing->execute([(int)$student['id'], $classId]);
            $status = $existing->fetchColumn();
            if ($status === 'Pending') {
                throw new RuntimeException('You already have a pending request for this class.');
            }
            if ($status === 'Approved') {
                throw new RuntimeException('You are already approved for this class.');
            }
            if ($status === false) {
                $request = $pdo->prepare("INSERT INTO enrollment_requests (student_id,class_id,status) VALUES (?,?,'Pending')");
                $request->execute([(int)$student['id'], $classId]);
            } else {
                $request = $pdo->prepare("UPDATE enrollment_requests SET status='Pending',requested_at=CURRENT_TIMESTAMP,reviewed_at=NULL,reviewed_by=NULL,review_note=NULL WHERE student_id=? AND class_id=?");
                $request->execute([(int)$student['id'], $classId]);
            }
            $admins = $pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
            $notice = $pdo->prepare("INSERT INTO notifications (user_id,title,message,type) VALUES (?,? ,?,'info')");
            foreach ($admins as $adminId) {
                $notice->execute([(int)$adminId, 'New enrollment request', $student['full_name'] . ' requested enrollment in class ' . $class['class_code'] . '.']);
            }
            flash('success', 'Your enrollment request was submitted. Your subject will appear after Administrator approval.');
        } elseif ($role === 'admin' && in_array($action, ['approve_request','reject_request'], true)) {
            $requestId = (int)($_POST['request_id'] ?? 0);
            $pdo->beginTransaction();
            $query = $pdo->prepare("SELECT er.id,er.student_id,er.class_id,er.status,s.user_id,u.full_name,c.class_code FROM enrollment_requests er JOIN students s ON s.id=er.student_id JOIN users u ON u.id=s.user_id JOIN classes c ON c.id=er.class_id WHERE er.id=? FOR UPDATE");
            $query->execute([$requestId]);
            $request = $query->fetch();
            if (!$request || $request['status'] !== 'Pending') {
                throw new RuntimeException('This request is no longer pending. Refresh the page.');
            }
            if ($action === 'approve_request') {
                $insert = $pdo->prepare('INSERT IGNORE INTO enrollments (student_id,class_id) VALUES (?,?)');
                $insert->execute([(int)$request['student_id'],(int)$request['class_id']]);
                $newStatus = 'Approved';
                $message = 'Your enrollment in class ' . $request['class_code'] . ' has been approved. It is now available in My Classes.';
            } else {
                $newStatus = 'Rejected';
                $message = 'Your enrollment request for class ' . $request['class_code'] . ' was not approved. Please contact the Administrator for details.';
            }
            $update = $pdo->prepare('UPDATE enrollment_requests SET status=?,reviewed_at=NOW(),reviewed_by=? WHERE id=?');
            $update->execute([$newStatus,(int)$user['id'],$requestId]);
            $notice = $pdo->prepare('INSERT INTO notifications (user_id,title,message,type) VALUES (?,?,?,?)');
            $notice->execute([(int)$request['user_id'], 'Enrollment ' . strtolower($newStatus), $message, $newStatus === 'Approved' ? 'success' : 'alert']);
            audit_admin_action($pdo,(int)$user['id'],'enrollment_request.'.strtolower($newStatus),'enrollment_request',$requestId,['student_id'=>(int)$request['student_id'],'class_id'=>(int)$request['class_id']]);
            $pdo->commit();
            flash('success', 'Enrollment request ' . strtolower($newStatus) . '.');
        } else {
            throw new RuntimeException('That action is not available.');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        flash('error', $exception instanceof RuntimeException ? $exception->getMessage() : 'The enrollment action could not be completed. Check that migration 004 has been applied.');
        if (!$exception instanceof RuntimeException) {
            error_log('AttendEase enrollment error: ' . $exception->getMessage());
        }
    }
    header('Location: enrollment.php');
    exit;
}

page_start($role === 'admin' ? 'Enrollment requests' : 'Available subjects', 'enrollment.php');
if ($role === 'student') {
    $availableQuery = $pdo->prepare("SELECT c.id,c.class_code,c.subject_name,su.subject_code,c.schedule_day,c.start_time,c.end_time,c.room,ins.full_name AS instructor_name,COALESCE(er.status,IF(e.id IS NULL,'Available','Enrolled')) AS enrollment_status FROM classes c JOIN subjects su ON su.id=c.subject_id JOIN users ins ON ins.id=c.teacher_id LEFT JOIN enrollments e ON e.class_id=c.id AND e.student_id=? LEFT JOIN enrollment_requests er ON er.class_id=c.id AND er.student_id=? ORDER BY su.subject_code,c.class_code");
    $availableQuery->execute([(int)$student['id'],(int)$student['id']]);
    $availableClasses = $availableQuery->fetchAll();
    $myQuery = $pdo->prepare('SELECT c.class_code,su.subject_code,c.subject_name,c.schedule_day,c.start_time,c.end_time,c.room,u.full_name AS instructor_name FROM enrollments e JOIN classes c ON c.id=e.class_id JOIN subjects su ON su.id=c.subject_id JOIN users u ON u.id=c.teacher_id WHERE e.student_id=? ORDER BY su.subject_code');
    $myQuery->execute([(int)$student['id']]);
    $myClasses = $myQuery->fetchAll();
} else {
    $pendingQuery = $pdo->query("SELECT er.id,er.requested_at,s.student_number,s.program_year,s.section,u.full_name,u.email,c.class_code,su.subject_code,c.subject_name,c.schedule_day,c.start_time,c.end_time,c.room,ins.full_name AS instructor_name FROM enrollment_requests er JOIN students s ON s.id=er.student_id JOIN users u ON u.id=s.user_id JOIN classes c ON c.id=er.class_id JOIN subjects su ON su.id=c.subject_id JOIN users ins ON ins.id=c.teacher_id WHERE er.status='Pending' ORDER BY er.requested_at ASC");
    $pendingRequests = $pendingQuery->fetchAll();
    $recentQuery = $pdo->query("SELECT er.status,er.reviewed_at,s.student_number,u.full_name,c.class_code,su.subject_code FROM enrollment_requests er JOIN students s ON s.id=er.student_id JOIN users u ON u.id=s.user_id JOIN classes c ON c.id=er.class_id JOIN subjects su ON su.id=c.subject_id WHERE er.status<>'Pending' ORDER BY er.reviewed_at DESC LIMIT 20");
    $recentRequests = $recentQuery->fetchAll();
}
?>
<div class="page-heading"><div><p class="overline"><?= $role === 'admin' ? 'STUDENT MANAGEMENT' : 'COURSE REGISTRATION' ?></p><h1><?= $role === 'admin' ? 'Enrollment requests' : 'Available subjects' ?></h1><p><?= $role === 'admin' ? 'Review student requests and approve the classes they are officially taking.' : 'Choose the class sections you are officially enrolled in. Requests require Administrator approval.' ?></p></div></div>
<?php if ($role === 'student'): ?>
<section class="content-card mb-3"><div class="card-heading"><div><h2>My enrolled classes</h2><p>Approved subjects appear in your timetable and attendance dashboard.</p></div><span class="record-chip"><?= count($myClasses) ?> enrolled</span></div>
<?php if (!$myClasses): ?><p class="empty-state px-3 pb-3">You do not have approved classes yet. Browse the available classes below and submit an enrollment request.</p><?php else: ?><div class="table-responsive"><table class="table"><thead><tr><th>SUBJECT</th><th>CLASS / SECTION</th><th>SCHEDULE</th><th>INSTRUCTOR</th><th>ROOM</th></tr></thead><tbody><?php foreach ($myClasses as $class): ?><tr><td><strong><?= e($class['subject_code']) ?></strong><small class="d-block helper-copy"><?= e($class['subject_name']) ?></small></td><td><?= e($class['class_code']) ?></td><td><?= e($class['schedule_day']) ?> · <?= e(date('g:i A',strtotime($class['start_time']))) ?>–<?= e(date('g:i A',strtotime($class['end_time']))) ?></td><td><?= e($class['instructor_name']) ?></td><td><?= e($class['room']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<section class="content-card"><div class="card-heading"><div><h2>Available classes</h2><p>Only classes already created by the Administrator are listed.</p></div></div><?php if (!$availableClasses): ?><p class="empty-state px-3 pb-3">No classes are available yet. Please check again after the Administrator creates class sections and assigns instructors.</p><?php else: ?><div class="table-responsive"><table class="table"><thead><tr><th>SUBJECT</th><th>CLASS / SECTION</th><th>SCHEDULE</th><th>INSTRUCTOR</th><th>STATUS / ACTION</th></tr></thead><tbody><?php foreach ($availableClasses as $class): ?><tr><td><strong><?= e($class['subject_code']) ?></strong><small class="d-block helper-copy"><?= e($class['subject_name']) ?></small></td><td><?= e($class['class_code']) ?></td><td><?= e($class['schedule_day']) ?> · <?= e(date('g:i A',strtotime($class['start_time']))) ?>–<?= e(date('g:i A',strtotime($class['end_time']))) ?><small class="d-block helper-copy"><?= e($class['room']) ?></small></td><td><?= e($class['instructor_name']) ?></td><td><?php if ($class['enrollment_status'] === 'Available'): ?><form method="post" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="request_enrollment"><input type="hidden" name="class_id" value="<?= (int)$class['id'] ?>"><button class="btn btn-primary btn-sm" type="submit">Request enrollment</button></form><?php elseif ($class['enrollment_status'] === 'Pending'): ?><span class="badge text-bg-warning">Pending approval</span><?php elseif ($class['enrollment_status'] === 'Approved' || $class['enrollment_status'] === 'Enrolled'): ?><span class="badge text-bg-success">Enrolled</span><?php else: ?><span class="badge text-bg-secondary"><?= e($class['enrollment_status']) ?></span><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php else: ?>
<section class="content-card mb-3"><div class="card-heading"><div><h2>Pending requests</h2><p>Approve only after checking that the student is eligible for the selected class.</p></div><span class="record-chip"><?= count($pendingRequests) ?> pending</span></div><?php if (!$pendingRequests): ?><p class="empty-state px-3 pb-3">There are no pending enrollment requests.</p><?php else: ?><div class="table-responsive"><table class="table"><thead><tr><th>STUDENT</th><th>PROGRAM / SECTION</th><th>SUBJECT / CLASS</th><th>INSTRUCTOR</th><th>REQUESTED</th><th>ACTION</th></tr></thead><tbody><?php foreach ($pendingRequests as $request): ?><tr><td><strong><?= e($request['full_name']) ?></strong><small class="d-block helper-copy"><?= e($request['student_number']) ?> · <?= e($request['email']) ?></small></td><td><?= e($request['program_year']) ?><small class="d-block helper-copy"><?= e($request['section']) ?></small></td><td><strong><?= e($request['subject_code']) ?></strong><small class="d-block helper-copy"><?= e($request['subject_name']) ?> · <?= e($request['class_code']) ?></small></td><td><?= e($request['instructor_name']) ?></td><td><?= e(date('M j, Y g:i A',strtotime($request['requested_at']))) ?></td><td><div class="d-flex gap-1"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="approve_request"><input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>"><button class="btn btn-success btn-sm" type="submit">Approve</button></form><form method="post" onsubmit="return confirm('Reject this enrollment request?');"><?= csrf_field() ?><input type="hidden" name="action" value="reject_request"><input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>"><button class="btn btn-outline-danger btn-sm" type="submit">Reject</button></form></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<section class="content-card"><div class="card-heading"><div><h2>Recently reviewed requests</h2><p>Latest approved and rejected enrollment requests.</p></div></div><?php if (!$recentRequests): ?><p class="empty-state px-3 pb-3">No reviewed requests yet.</p><?php else: ?><div class="table-responsive"><table class="table"><thead><tr><th>STUDENT</th><th>SUBJECT</th><th>CLASS</th><th>STATUS</th><th>REVIEWED</th></tr></thead><tbody><?php foreach ($recentRequests as $request): ?><tr><td><?= e($request['full_name']) ?><small class="d-block helper-copy"><?= e($request['student_number']) ?></small></td><td><?= e($request['subject_code']) ?></td><td><?= e($request['class_code']) ?></td><td><span class="badge text-bg-<?= $request['status'] === 'Approved' ? 'success' : 'danger' ?>"><?= e($request['status']) ?></span></td><td><?= $request['reviewed_at'] ? e(date('M j, Y',strtotime($request['reviewed_at']))) : '—' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php endif; ?>
<?php page_end(); ?>
