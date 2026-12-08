<?php
// Step 1.4: the login/attendance point is awarded once per user per day.
require __DIR__ . '/lib/harness.php';
TestEnv::boot();

$student = TestEnv::user('Lena Login', 'student', 'Mayor');
$red = TestEnv::user('Remy Red', 'red_team', 'Red Team 1');
$admin = TestEnv::user('Ada Admin', 'admin', '');
$loginPoints = fn($user) => (int)TestEnv::scalar("SELECT COALESCE(SUM(points), 0) FROM point_events WHERE user_id = ? AND event_type = 'login'", [$user['id']]);

// Several sign-ins on the same day, from separate browsers and after logout.
$first = (new Browser())->login($student);
(new Browser())->login($student);
$first->get('public/logout.php');
$first->login($student);
$first->get('public/home.php');
check($loginPoints($student) === 1, 'Student earns one login point however often they sign in today');

// Red team members are scored the same way; admins earn nothing.
(new Browser())->login($red);
(new Browser())->login($red);
check($loginPoints($red) === 1, 'Red team earns one login point per day');
(new Browser())->login($admin);
check($loginPoints($admin) === 0, 'Admins do not earn points');

// A different day earns a new point; the same day again does not.
check(awardDailyAttendancePoint(TestEnv::$pdo, $student, '2030-01-02') === true, 'Next day awards a point');
check(awardDailyAttendancePoint(TestEnv::$pdo, $student, '2030-01-02') === false, 'Second award on that day is refused');
check($loginPoints($student) === 2, 'Two days, two points');

// Staying signed in across midnight still earns the new day's point once.
TestEnv::$pdo->prepare("DELETE FROM point_events WHERE user_id = ? AND award_key = ?")->execute([$student['id'], 'login:' . attendanceDay()]);
foreach (glob(TestEnv::$tmp . '/sessions/sess_*') as $file) {
    $data = file_get_contents($file);
    file_put_contents($file, str_replace('attendance_day|s:10:"' . attendanceDay() . '"', 'attendance_day|s:10:"2000-01-01"', $data));
}
$first->get('public/home.php');
$first->get('public/chat.php');
check((int)TestEnv::scalar('SELECT COUNT(*) FROM point_events WHERE user_id = ? AND award_key = ?', [$student['id'], 'login:' . attendanceDay()]) === 1, 'Overnight session earns today\'s point exactly once');

// Historical rows without a key are left alone.
TestEnv::$pdo->prepare("INSERT INTO point_events (user_id, event_type, points) VALUES (?, 'login', 1), (?, 'login', 1)")->execute([$student['id'], $student['id']]);
check((int)TestEnv::scalar('SELECT COUNT(*) FROM point_events WHERE user_id = ? AND award_key IS NULL', [$student['id']]) === 2, 'Existing un-keyed point rows are not rewritten');

done('login_points');
