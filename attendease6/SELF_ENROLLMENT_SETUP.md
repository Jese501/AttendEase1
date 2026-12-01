# AttendEase Student Self-Enrollment Setup

This update adds student self-enrollment requests with Administrator approval.

## 1. Back up your current project and database

Before replacing files or running SQL, copy your current `attendease6` folder and export `attendease_db` from phpMyAdmin.

## 2. Replace the project files

Extract this ZIP. Copy the updated `attendease6` folder contents into your existing `D:\xampp\htdocs\attendease6` folder, replacing files when prompted. Keep your existing `.env` or local configuration and do not overwrite it with `.env.example`.

## 3. Run the database migration

Open `http://localhost/phpmyadmin`, select the `attendease_db` database, open the **SQL** tab, and run the full contents of:

`D:\xampp\htdocs\attendease6\migrations\004_student_self_enrollment.sql`

This creates the `enrollment_requests` table. It does not delete existing users, classes, enrollments, or attendance records.

## 4. Administrator workflow

1. Sign in as Administrator.
2. Open **Students & classes**.
3. Create each subject's class section and assign an instructor, schedule, and room.
4. Open **Enrollment requests** to review requests submitted by students.
5. Approve eligible requests. Approval inserts the student/class link into `enrollments` and notifies the student.

## 5. Student workflow

1. Sign in using a Student account (new or existing).
2. Open **Available subjects** in the sidebar.
3. Choose an available class section and click **Request enrollment**.
4. Wait for Administrator approval.
5. After approval, the class appears under **My enrolled classes**, the dashboard timetable, and student attendance views.

## Important

The subject catalog alone is not enough for enrollment. The Administrator must first create a class section from a subject and assign an instructor. Students request enrollment in those class sections, not directly in unassigned catalog entries.

The PHP files in this update were checked with `php -l`. Apply the SQL migration before opening `enrollment.php`; database integration should then be verified in the local XAMPP environment.
