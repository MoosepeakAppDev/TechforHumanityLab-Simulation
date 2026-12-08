<?php
require_once __DIR__ . '/url.php';

/** Returns an in-app path to send the user to after sign-in, or null. */
function safeLoginRedirect(string $uri): ?string {
    $path = (string)parse_url($uri, PHP_URL_PATH);
    $query = (string)parse_url($uri, PHP_URL_QUERY);
    $base = appBasePath();
    if ($base !== '' && strpos($path, $base . '/') === 0) {
        $path = substr($path, strlen($base));
    }
    $path = ltrim($path, '/');
    if (!preg_match('#^public/[A-Za-z0-9_]+\.php$#', $path) || in_array(basename($path), ['login.php', 'logout.php'], true) || strpos($path, 'public/api/') === 0) {
        return null;
    }
    return $path . ($query !== '' ? '?' . $query : '');
}

class Auth {
    private $pdo;
    private $lastLoginError = '';
    public $roles = [
        'student' => 'Student',
        'red_team' => 'Red Team',
        'admin' => 'Administrator',
    ];

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function getRoles() {
        return $this->roles;
    }

    public function getLastLoginError(): string {
        return $this->lastLoginError;
    }

    private function loginIp(): string {
        return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    }

    private function loginIsThrottled(string $email): bool {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) AND (email = ? OR ip_address = ?) AND succeeded = 0');
        $stmt->execute([$email, $this->loginIp()]);
        return (int)$stmt->fetchColumn() >= 10;
    }

    private function recordLoginAttempt(string $email, bool $succeeded): void {
        $stmt = $this->pdo->prepare('INSERT INTO login_attempts (email, ip_address, succeeded) VALUES (?, ?, ?)');
        $stmt->execute([$email, $this->loginIp(), $succeeded ? 1 : 0]);
    }

    private function touchLastSeen(int $userId): void {
        if ($userId <= 0) {
            return;
        }

        try {
            $stmt = $this->pdo->prepare('UPDATE users SET last_seen_at = NOW() WHERE id = ?');
            $stmt->execute([$userId]);
        } catch (Throwable $e) {
            return;
        }
    }

    /**
     * The signed-in user with role/position refreshed from the database, or
     * null when nobody is signed in or the account is suspended.
     */
    public function currentUser(): ?array {
        if (empty($_SESSION['user'])) {
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT full_name, email, role, position, force_password_change, is_suspended FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([(int)($_SESSION['user']['id'] ?? 0)]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$account || (int)$account['is_suspended'] === 1) {
            return null;
        }

        foreach (['full_name', 'email', 'role', 'position', 'force_password_change'] as $field) {
            $_SESSION['user'][$field] = $account[$field];
        }
        $this->touchLastSeen((int)($_SESSION['user']['id'] ?? 0));
        // Someone who stays signed in overnight still earns that day's point.
        $this->awardAttendanceOncePerDay($_SESSION['user']);
        return $_SESSION['user'];
    }

    private function awardAttendanceOncePerDay(array $user): void {
        $today = attendanceDay();
        if (($_SESSION['attendance_day'] ?? '') === $today) {
            return; // Already checked this session today; skip the query.
        }
        try {
            awardDailyAttendancePoint($this->pdo, $user, $today);
            $_SESSION['attendance_day'] = $today;
        } catch (Throwable $e) {
            // Points must never block signing in.
        }
    }

    public function requireLogin(): array {
        $wasSignedIn = !empty($_SESSION['user']);
        $user = $this->currentUser();
        if ($user === null) {
            if ($wasSignedIn) {
                $this->logout();
                header('Location: ' . appUrl('public/login.php?suspended=1'));
                exit;
            }
            // Remember where the user was going so signing in returns them there
            // (e.g. back to the report they were writing) instead of the dashboard.
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
                $_SESSION['login_redirect'] = safeLoginRedirect((string)($_SERVER['REQUEST_URI'] ?? ''));
            }
            header('Location: ' . appUrl('public/login.php' . (!empty($_SESSION['_expired']) ? '?expired=1' : '')));
            exit;
        }

        $currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
        if (!empty($user['force_password_change']) && !in_array($currentScript, ['change_password.php', 'logout.php'], true)) {
            header('Location: ' . appUrl('public/change_password.php'));
            exit;
        }

        return $user;
    }

    public function requireRole(array $allowedRoles): array {
        $user = $this->requireLogin();
        if (!in_array($user['role'] ?? '', $allowedRoles, true)) {
            header('Location: ' . appUrl());
            exit;
        }

        return $user;
    }

    public function login($email, $password) {
        $this->lastLoginError = '';
        $email = strtolower(trim((string)$email));
        if ($this->loginIsThrottled($email)) {
            $this->lastLoginError = 'Too many sign-in attempts. Please wait 15 minutes and try again.';
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $this->recordLoginAttempt($email, false);
            $this->lastLoginError = 'Invalid email or password.';
            return null;
        }

        if ((int)($user['is_suspended'] ?? 0) === 1) {
            $this->recordLoginAttempt($email, false);
            $this->lastLoginError = 'This account is currently suspended. Please see the class instructor for help.';
            return null;
        }

        $this->recordLoginAttempt($email, true);
        session_regenerate_id(true);
        unset($_SESSION['_expired']);
        $this->touchLastSeen((int)$user['id']);
        $_SESSION['user'] = [
            'id' => (int)$user['id'],
            'full_name' => $user['full_name'],
            'email' => $user['email'],
            'role' => $user['role'],
            'position' => $user['position'],
            'force_password_change' => (int)($user['force_password_change'] ?? 0),
        ];
        $this->awardAttendanceOncePerDay($_SESSION['user']);

        return $_SESSION['user'];
    }

    public function logout() {
        $userId = (int)($_SESSION['user']['id'] ?? 0);
        if ($userId > 0) {
            try {
                $stmt = $this->pdo->prepare('UPDATE users SET last_seen_at = NULL WHERE id = ?');
                $stmt->execute([$userId]);
            } catch (Throwable $e) {
                // Continue logout even if the presence timestamp cannot be cleared.
            }
        }

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }
}

function renderTopNav(array $user, ?PDO $pdo = null): void {
    $role = $user['role'] ?? '';
    $notificationLabel = 'Notifications';
    $messageLabel = 'Messages';
    $alertLabel = 'Instructor Alerts';
    $notificationState = ['unread' => 0, 'unreadDm' => 0, 'chatUnread' => 0, 'latestId' => 0, 'latestChatId' => 0, 'muted' => []];

    if ($pdo instanceof PDO && !empty($user['id'])) {
        if (in_array($role, ['admin', 'red_team'], true)) {
            try {
                // The scan runs several correlated queries; on every page view of
                // every instructor/red team tab it added up. Once a minute is plenty.
                $lastScan = (int)getSimulationSetting($pdo, 'instructor_alerts_scanned_at', '0');
                if (time() - $lastScan >= 60) {
                    setSimulationSetting($pdo, 'instructor_alerts_scanned_at', (string)time());
                    generateInstructorAlerts($pdo);
                }
                $alertStmt = $pdo->query('SELECT COUNT(*) FROM instructor_alerts WHERE is_resolved = 0');
                $alertCount = (int)$alertStmt->fetchColumn();
                if ($alertCount > 0) {
                    $alertLabel .= ' (' . $alertCount . ')';
                }
            } catch (Throwable $e) {
                // Navigation should remain available even if an alert scan fails.
            }
        }

        try {
            $notificationState['muted'] = userMutedTypes($pdo, (int)$user['id']);
            $notificationState['unread'] = unreadNotificationCount($pdo, (int)$user['id'], $notificationState['muted']);
            $notificationState['latestId'] = latestNotificationId($pdo, (int)$user['id']);
            $notificationState['latestChatId'] = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM chat_messages')->fetchColumn();
            if (!in_array('chat', $notificationState['muted'], true)) {
                $notificationState['chatUnread'] = array_sum(chatUnreadCounts($pdo, $user));
            }
            if ($notificationState['unread'] > 0) {
                $notificationLabel .= ' (' . $notificationState['unread'] . ')';
            }
        } catch (Throwable $e) {
            $notificationLabel = 'Notifications';
        }

        try {
            $notificationState['unreadDm'] = unreadDirectMessageCount($pdo, (int)$user['id']);
            if ($notificationState['unreadDm'] > 0) {
                $messageLabel .= ' (' . $notificationState['unreadDm'] . ')';
            }
        } catch (Throwable $e) {
            $messageLabel = 'Messages';
        }
    }

    if ($role === 'admin') {
        $quickLinks = [
            ['Dashboard', appUrl()],
            ['Control Center', appUrl('public/simulation_control.php')],
            ['Review Queue', appUrl('public/review_reports.php')],
            ['Live Map', appUrl('public/map_live.php')],
        ];
    } elseif ($role === 'student') {
        $quickLinks = [];
    } else {
        $quickLinks = [
            ['Dashboard', appUrl()],
            ['Reports', appUrl('public/reports.php')],
            ['Map', appUrl('public/map_live.php')],
            ['Chat', appUrl('public/chat.php')],
        ];
    }

    $groups = $role === 'admin' ? [] : [
        'Simulation' => [
            ['News', appUrl('public/news.php')],
            ['Timeline', appUrl('public/timeline.php')],
        ],
        'Communication' => [
            [$messageLabel, appUrl('public/messages.php')],
            ['Activity', appUrl('public/activity.php')],
            [$notificationLabel, appUrl('public/notifications.php')],
        ],
    ];

    if ($role === 'student') {
        $groups['Simulation'][] = ['Task Checklist', appUrl('public/student_tasks.php')];
        $groups['Simulation'][] = ['Submit Report', appUrl('public/submit_report.php')];
        $groups['Simulation'][] = ['My Reports', appUrl('public/my_reports.php')];
        $groups['Simulation'][] = ['My Incidents', appUrl('public/my_incidents.php')];
        $groups['Simulation'][] = ['Daily Reflection', appUrl('public/reflection.php')];
    }

    if ($role === 'red_team') {
        // Red team members submit reflections and the AAR like everyone else.
        if ($pdo instanceof PDO && function_exists('canSubmitIncidentReports') && canSubmitIncidentReports($pdo, $user)) {
            // ...and incident reports too if they also cover an agency role.
            $groups['Simulation'][] = ['Submit Report', appUrl('public/submit_report.php')];
            $groups['Simulation'][] = ['My Incidents', appUrl('public/my_incidents.php')];
        }
        $groups['Simulation'][] = ['My Reports', appUrl('public/my_reports.php')];
        $groups['Simulation'][] = ['Daily Reflection', appUrl('public/reflection.php')];
        if ($pdo instanceof PDO && function_exists('getCurrentSimulationDay') && getCurrentSimulationDay($pdo) === 5) {
            $groups['Simulation'][] = ['After Action Report (AAR)', appUrl('public/submit_report.php?aar=1')];
        }
    }

    if ($role !== 'admin') {
        $groups['Simulation'][] = ['Quick Start', appUrl('public/student_quickstart.php')];
        $groups['Simulation'][] = ['Briefing', appUrl('public/briefing.php')];
        $groups['Simulation'][] = ['Status Board', appUrl('public/status_board.php')];
        $groups['Simulation'][] = ['How Points Work', appUrl('public/points.php')];
        $groups['Simulation'][] = ['Help', appUrl('public/help.php')];
    }

    if ($role === 'red_team') {
        $groups['Command'] = [
            [$alertLabel, appUrl('public/instructor_alerts.php')],
            ['Red Team Queue', appUrl('public/red_team_queue.php')],
            ['Review Reports', appUrl('public/review_reports.php')],
            ['Manage Map Incidents', appUrl('public/post_inject.php')],
            ['Sectors', appUrl('public/sector_dashboard.php')],
            ['Presence', appUrl('public/presence.php')],
            ['Media Library', appUrl('public/media_library.php')],
            ['Debrief Dashboard', appUrl('public/debrief_dashboard.php')],
            ['Instructor Runbook', appUrl('public/instructor_runbook.php')],
        ];
    }

    if ($role === 'admin') {
        $groups['Operations'] = [
            [$alertLabel, appUrl('public/instructor_alerts.php')],
            ['Review Reports', appUrl('public/review_reports.php')],
            ['Gradebook', appUrl('public/gradebook.php')],
            ['Broadcast', appUrl('public/broadcast.php')],
            ['Presence', appUrl('public/presence.php')],
            ['Sectors', appUrl('public/sector_dashboard.php')],
            ['Instructor Runbook', appUrl('public/instructor_runbook.php')],
            [$messageLabel, appUrl('public/messages.php')],
            ['Activity', appUrl('public/activity.php')],
            [$notificationLabel, appUrl('public/notifications.php')],
        ];
        $groups['Scenario'] = [
            ['Setup Wizard', appUrl('public/setup_wizard.php')],
            ['News Schedule', appUrl('public/post_news.php')],
            ['Manage Map Incidents', appUrl('public/post_inject.php')],
            ['Timeline Event', appUrl('public/post_timeline.php')],
            ['Report Deadlines', appUrl('public/report_deadlines.php')],
            ['Scenario Templates', appUrl('public/scenario_templates.php')],
            ['Role / Sector Calibration', appUrl('public/role_sector_calibration.php')],
        ];
        $groups['Administration'] = [
            ['Manage Roles', appUrl('public/manage_roles.php')],
            ['Manage Positions', appUrl('public/manage_positions.php')],
            ['Admin Console', appUrl('public/admin.php')],
            ['Engagement Dashboard', appUrl('public/admin_dashboard.php')],
            ['Rubric Config', appUrl('public/rubric_config.php')],
            ['Observer Notes', appUrl('public/observer_notes.php')],
            ['Contact Submissions', appUrl('public/contact_submissions.php')],
            ['Media Library', appUrl('public/media_library.php')],
        ];
        $groups['Records & Safety'] = [
            ['Debrief Dashboard', appUrl('public/debrief_dashboard.php')],
            ['Debrief Export', appUrl('public/debrief_export.php')],
            ['Archive Snapshots', appUrl('public/archive_snapshots.php')],
            ['Backup / Restore', appUrl('public/backup_restore.php')],
            ['Audit Log', appUrl('public/audit_log.php')],
            ['Permission Audit', appUrl('public/permission_audit.php')],
            ['Preflight Checklist', appUrl('public/preflight_checklist.php')],
            ['Deployment Validation', appUrl('public/deployment_validation.php')],
            ['System Health', appUrl('public/system_health.php')],
            ['Reset Simulation', appUrl('public/reset_simulation.php')],
        ];
        if (ALLOW_DEMO_SEED) {
            $groups['Scenario'][] = ['Demo Scenario Seed', appUrl('public/demo_seed.php')];
        }
    }

    $groups['Account'] = [
        ['Profile', appUrl('public/profile.php')],
        ['Change Password', appUrl('public/account_password.php')],
        ['Logout', appUrl('public/logout.php')],
    ];

    $footerLogoUrl = htmlspecialchars(appUrl('assets/tech-for-humanity-lab-logo.png'));
    $themeScriptUrl = htmlspecialchars(appUrl('assets/theme.js'));
    $attentionHtml = '';
    if ($pdo instanceof PDO && in_array($role, ['admin', 'red_team'], true)) {
        try {
            $openAlerts = (int)$pdo->query('SELECT COUNT(*) FROM instructor_alerts WHERE is_resolved = 0')->fetchColumn();
            $reviewQueue = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status IN ('submitted', 'under_review')")->fetchColumn();
            $currentDayForAttention = function_exists('getCurrentSimulationDay') ? getCurrentSimulationDay($pdo) : 1;
            $incidentStmt = $pdo->prepare('SELECT COUNT(*) FROM map_injects mi WHERE mi.release_day <= ? AND mi.is_cleared = 0 AND NOT EXISTS (SELECT 1 FROM report_inject_links ril JOIN reports r ON r.id = ril.report_id WHERE ril.inject_id = mi.id AND r.status IN ("accepted", "finalized"))');
            $incidentStmt->execute([$currentDayForAttention]);
            $openIncidents = (int)$incidentStmt->fetchColumn();
            $attentionHtml = '<section class="instructor-attention" aria-label="Instructor attention summary">'
                . '<a href="' . htmlspecialchars(appUrl('public/instructor_alerts.php'), ENT_QUOTES, 'UTF-8') . '"><span>Alerts</span><strong>' . $openAlerts . '</strong></a>'
                . '<a href="' . htmlspecialchars(appUrl('public/red_team_queue.php'), ENT_QUOTES, 'UTF-8') . '"><span>Review Queue</span><strong>' . $reviewQueue . '</strong></a>'
                . '<a href="' . htmlspecialchars(appUrl('public/map_live.php'), ENT_QUOTES, 'UTF-8') . '"><span>Open Incidents</span><strong>' . $openIncidents . '</strong></a>'
                . '</section>';
        } catch (Throwable $e) {
            $attentionHtml = '';
        }
    }
    $photoPromptHtml = '';
    if ($pdo instanceof PDO && function_exists('shouldPromptForPhoto') && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'profile_edit.php') {
        try {
            if (shouldPromptForPhoto($pdo, $user)) {
                $photoPromptHtml = '<section class="notice-panel photo-prompt" aria-labelledby="photo-prompt-title">'
                    . '<h2 id="photo-prompt-title">Add a profile photo</h2>'
                    . '<p>A photo helps classmates recognise you in the personnel directory. It is optional.</p>'
                    . '<div class="inline-actions"><a class="button-link" href="' . htmlspecialchars(appUrl('public/profile_edit.php'), ENT_QUOTES, 'UTF-8') . '">Add a photo</a>'
                    . '<form method="post" action="' . htmlspecialchars(appUrl('public/profile_edit.php'), ENT_QUOTES, 'UTF-8') . '">'
                    . (function_exists('csrfField') ? csrfField() : '')
                    . '<input type="hidden" name="action" value="dismiss_photo_prompt"><input type="hidden" name="return_to" value="' . htmlspecialchars((string)(safeLoginRedirect((string)($_SERVER['REQUEST_URI'] ?? '')) ?? ''), ENT_QUOTES, 'UTF-8') . '">'
                    . '<button type="submit" class="link-button">Not now</button></form></div></section>';
            }
        } catch (Throwable $e) {
            $photoPromptHtml = '';
        }
    }
    $simulationStateLabel = '';
    if ($pdo instanceof PDO && function_exists('getSimulationState') && function_exists('getCurrentSimulationDay')) {
        try {
            $simulationStateLabel = simulationStateLabel(getSimulationState($pdo)) . ' · Day ' . getCurrentSimulationDay($pdo);
        } catch (Throwable $e) {
            $simulationStateLabel = '';
        }
    }
    $userPositionLabel = trim((string)($user['position'] ?? ''));
    if ($userPositionLabel === '' && $role === 'admin') {
        $userPositionLabel = 'Administrator account';
    }
    $roleLabels = [
        'student' => 'Student',
        'red_team' => 'Red Team',
        'admin' => 'Administrator',
    ];
    $roleLabel = $roleLabels[$role] ?? ucwords(str_replace('_', ' ', $role));
    $bannerDetail = trim(implode(' · ', array_filter([$simulationStateLabel, $roleLabel, $userPositionLabel])));
    $simulationBannerHtml = '<section class="dashboard-hero universal-sim-banner"><div><span class="dashboard-eyebrow">Integrated Security Simulation</span><h2>Integrated Security Simulation</h2>' . ($bannerDetail !== '' ? '<p>' . htmlspecialchars($bannerDetail, ENT_QUOTES, 'UTF-8') . '</p>' : '') . '</div></section>';
    $quickActionHtml = '';
    $chatUrl = appUrl('public/chat.php');
    if ($role === 'student' && $pdo instanceof PDO && function_exists('userSectorChannel')) {
        $chatUrl = appUrl('public/chat.php?channel=' . urlencode(userSectorChannel($pdo, $user)));
    } elseif ($role === 'red_team') {
        $chatUrl = appUrl('public/chat.php?channel=red_team_ops');
    }

    $quickActionsByRole = [
        'student' => [
            ['Dashboard', appUrl(), true],
            ['Status Board', appUrl('public/status_board.php'), true],
            ['Submit Report', appUrl('public/submit_report.php'), true],
            ['Task Checklist', appUrl('public/student_tasks.php'), true],
            ['My Reports', appUrl('public/my_reports.php'), true],
            ['My Incidents', appUrl('public/my_incidents.php'), true],
            ['Personnel Directory', appUrl('public/role_directory.php'), true],
            ['Open Chat', $chatUrl, true],
            ['Live Map', appUrl('public/map_live.php'), true],
            ['Scenario Briefing', appUrl('public/briefing.php'), false],
            ['Scenario News', appUrl('public/news.php'), false],
            ['Timeline', appUrl('public/timeline.php'), false],
            ['Profile', appUrl('public/profile.php'), false],
        ],
        'red_team' => [
            ['Dashboard', appUrl(), true],
            ['Status Board', appUrl('public/status_board.php'), true],
            ['Red Team Queue', appUrl('public/red_team_queue.php'), true],
            ['Daily Reflection', appUrl('public/reflection.php'), true],
            ['Activity Feed', appUrl('public/activity.php'), true],
            ['Live Map', appUrl('public/map_live.php'), true],
            ['Manage Incidents', appUrl('public/post_inject.php'), false],
            ['Red Team Chat', $chatUrl, false],
            ['Roster', appUrl('public/roster.php'), false],
            ['Scenario News', appUrl('public/news.php'), false],
            ['Timeline', appUrl('public/timeline.php'), false],
            ['Profile', appUrl('public/profile.php'), false],
        ],
        'admin' => [
            ['Dashboard', appUrl(), true],
            ['Status Board', appUrl('public/status_board.php'), true],
            ['Setup Wizard', appUrl('public/setup_wizard.php'), true],
            ['Control Center', appUrl('public/simulation_control.php'), true],
            ['Manage Map Incidents', appUrl('public/post_inject.php'), true],
            ['Instructor Alerts', appUrl('public/instructor_alerts.php'), true],
            ['Review Queue', appUrl('public/red_team_queue.php'), true],
            ['Gradebook', appUrl('public/gradebook.php'), true],
            ['Personnel Directory', appUrl('public/role_directory.php'), true],
            ['Timeline Event', appUrl('public/post_timeline.php'), true],
            ['Archive Snapshots', appUrl('public/archive_snapshots.php'), false],
            ['System Health', appUrl('public/system_health.php'), false],
            ['Permission Audit', appUrl('public/permission_audit.php'), false],
            ['Debrief Export', appUrl('public/debrief_export.php'), false],
            ['Manage Roles', appUrl('public/manage_roles.php'), false],
            ['Admin Console', appUrl('public/admin.php'), false],
            ['Profile', appUrl('public/profile.php'), false],
        ],
    ];

    $quickActions = $quickActionsByRole[$role] ?? [];
    if ($quickActions) {

        $quickActionHtml = '<section class="dashboard-actions universal-actions" aria-label="Primary actions">';
        foreach ($quickActions as $action) {
            $quickActionHtml .= '<a class="action-tile' . ($action[2] ? ' action-primary' : '') . '" href="' . htmlspecialchars($action[1], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($action[0], ENT_QUOTES, 'UTF-8') . '</a>';
        }
        $quickActionHtml .= '</section>';
    }

    echo renderHeaderAlerts($notificationState, $chatUrl);
    echo '<div class="site-nav">';
    echo '<button type="button" class="nav-toggle" aria-label="Open navigation menu" aria-expanded="false"><span></span><span></span><span></span><span class="visually-hidden">Menu</span></button>';
    echo '<nav class="site-nav-menu" aria-label="Main navigation">';
    echo '<form class="nav-search" action="' . htmlspecialchars(appUrl('public/search.php')) . '" method="get" role="search">';
    echo '<label class="visually-hidden" for="nav-search-query">Search the simulation</label>';
    echo '<input id="nav-search-query" type="search" name="q" placeholder="Search" value="' . htmlspecialchars((string)($_GET['q'] ?? ''), ENT_QUOTES, 'UTF-8') . '" autocomplete="off">';
    echo '<button type="submit" aria-label="Search">Search</button>';
    echo '</form> ';
    foreach ($quickLinks as $link) {
        echo '<a class="nav-item nav-quick" href="' . htmlspecialchars($link[1]) . '">' . htmlspecialchars($link[0]) . '</a>';
    }
    foreach ($groups as $groupLabel => $links) {
        if (!$links) {
            continue;
        }
        echo '<details class="nav-group">';
        echo '<summary class="nav-group-summary">' . htmlspecialchars($groupLabel) . '</summary>';
        echo '<div class="nav-group-menu">';
        foreach ($links as $link) {
            echo '<a class="nav-item" href="' . htmlspecialchars($link[1]) . '">' . htmlspecialchars($link[0]) . '</a>';
        }
        if ($groupLabel === 'Account') {
            echo '<button type="button" class="nav-item theme-toggle" aria-pressed="false">Light Theme</button>';
        }
        echo '</div>';
        echo '</details>';
    }
    echo '</nav>';
    echo '</div>';
    echo '<script src="' . $themeScriptUrl . '"></script>';
    $appConfig = [
        'baseUrl' => appUrl(),
        'csrfToken' => function_exists('csrfToken') ? csrfToken() : '',
        'userId' => (int)($user['id'] ?? 0),
        'clearDrafts' => function_exists('takeClearedDraftKeys') ? takeClearedDraftKeys() : [],
        'notifications' => $notificationState,
        'changes' => null,
    ];
    if ($pdo instanceof PDO && !empty($user['id']) && function_exists('storeUserChangeScopes')) {
        try {
            storeUserChangeScopes($pdo, $user);
            $scopes = sessionChangeScopes();
            if ($scopes !== null && changeSignalDir() !== null) {
                $appConfig['changes'] = ['versions' => changeScopeVersions($scopes)];
            }
        } catch (Throwable $e) {
            $appConfig['changes'] = null; // the page falls back to slow polling
        }
    }
    echo '<script>window.SIM_APP_CONFIG = ' . json_encode($appConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) . ';</script>';
    echo '<script src="' . htmlspecialchars(appUrl('assets/app.js') . '?v=' . (string)@filemtime(dirname(__DIR__) . '/assets/app.js')) . '"></script>';
    echo '<script>
(() => {
    const universalSimulationBannerHtml = ' . json_encode($simulationBannerHtml) . ';
    const universalQuickActionsHtml = ' . json_encode($quickActionHtml) . ';
    const instructorAttentionHtml = ' . json_encode($attentionHtml) . ';
    const photoPromptHtml = ' . json_encode($photoPromptHtml) . ';

    const ensureSkipLink = () => {
        const main = document.querySelector("main.container");
        if (!main) {
            return;
        }
        if (!main.id) {
            main.id = "main-content";
        }
        if (document.querySelector(".skip-link")) {
            return;
        }
        const skipLink = document.createElement("a");
        skipLink.className = "skip-link";
        skipLink.href = "#" + main.id;
        skipLink.textContent = "Skip to content";
        document.body.prepend(skipLink);
    };

    const addSiteFooter = () => {
        if (document.querySelector(".site-footer")) {
            return;
        }

        const footer = document.createElement("footer");
        footer.className = "site-footer";
        footer.innerHTML = `
            <img class="site-footer-logo" src="' . $footerLogoUrl . '" alt="Tech For Humanity Lab">
            <strong>Integrated Security Simulation 3.0</strong>
            <span>Copyright Aaron F. Brantly</span>
            <span>Tech for Humanity Lab at Virginia Tech</span>
            <span>School of Public and International Affairs at Virginia Tech</span>
        `;
        document.body.appendChild(footer);
    };

    const addBackLink = () => {
        const container = document.querySelector("main.container");
        if (!container || container.querySelector(".page-back-link")) {
            return;
        }

        const currentPath = window.location.pathname.replace(/\/+$/, "");
        const excludedSuffixes = [
            "/index.php",
            "/public/home.php",
            "/public/login.php",
            "/public/logout.php",
            "/public/register.php",
            "/public/change_password.php",
            "/public/account_password.php",
            "/public/password_reset_request.php"
        ];
        if (!currentPath.includes("/public/") || excludedSuffixes.some((suffix) => currentPath.endsWith(suffix))) {
            return;
        }

        let previousUrl;
        try {
            previousUrl = document.referrer ? new URL(document.referrer) : null;
        } catch (error) {
            previousUrl = null;
        }
        if (!previousUrl || previousUrl.origin !== window.location.origin || previousUrl.pathname === window.location.pathname) {
            return;
        }

        const previousPath = previousUrl.pathname.replace(/\/+$/, "");
        if (excludedSuffixes.some((suffix) => previousPath.endsWith(suffix))) {
            return;
        }

        const backLink = document.createElement("a");
        backLink.className = "page-back-link";
        backLink.href = previousUrl.href;
        backLink.textContent = "Back";
        backLink.addEventListener("click", (event) => {
            event.preventDefault();
            window.history.back();
        });
        container.prepend(backLink);
    };

    const addUniversalQuickActions = () => {
        if (!universalQuickActionsHtml || document.querySelector(".universal-actions")) {
            return;
        }

        const container = document.querySelector("main.container");
        if (!container) {
            return;
        }
        if (container.classList.contains("dashboard-shell") && container.querySelector(".dashboard-actions")) {
            return;
        }

        const template = document.createElement("template");
        template.innerHTML = universalQuickActionsHtml.trim();
        const actions = template.content.firstElementChild;
        if (!actions) {
            return;
        }

        const chromeAnchor = container.querySelector(".universal-sim-banner") || container.querySelector(".page-back-link");
        if (chromeAnchor) {
            chromeAnchor.insertAdjacentElement("afterend", actions);
            return;
        }

        container.prepend(actions);
    };

    const addInstructorAttention = () => {
        if (!instructorAttentionHtml || document.querySelector(".instructor-attention")) {
            return;
        }

        const container = document.querySelector("main.container");
        if (!container) {
            return;
        }

        const template = document.createElement("template");
        template.innerHTML = instructorAttentionHtml.trim();
        const attention = template.content.firstElementChild;
        if (!attention) {
            return;
        }

        const actions = container.querySelector(".universal-actions") || container.querySelector(".dashboard-actions");
        if (actions) {
            actions.insertAdjacentElement("afterend", attention);
            return;
        }

        const banner = container.querySelector(".universal-sim-banner") || container.querySelector(".dashboard-hero");
        if (banner) {
            banner.insertAdjacentElement("afterend", attention);
            return;
        }

        container.prepend(attention);
    };

    const addUniversalSimulationBanner = () => {
        if (!universalSimulationBannerHtml || document.querySelector(".universal-sim-banner")) {
            return;
        }

        const container = document.querySelector("main.container");
        if (!container || container.querySelector(".dashboard-hero")) {
            return;
        }

        const template = document.createElement("template");
        template.innerHTML = universalSimulationBannerHtml.trim();
        const banner = template.content.firstElementChild;
        if (!banner) {
            return;
        }

        const backLink = container.querySelector(".page-back-link");
        if (backLink) {
            backLink.insertAdjacentElement("afterend", banner);
            return;
        }

        container.prepend(banner);
    };

    const addPhotoPrompt = () => {
        const container = document.querySelector("main.container");
        if (!photoPromptHtml || !container || document.querySelector(".photo-prompt")) {
            return;
        }
        const template = document.createElement("template");
        template.innerHTML = photoPromptHtml.trim();
        container.prepend(template.content.firstElementChild);
    };

    const initSharedChrome = () => {
        addPhotoPrompt();
        ensureSkipLink();
        addBackLink();
        addUniversalSimulationBanner();
        addUniversalQuickActions();
        addInstructorAttention();
        addSiteFooter();
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initSharedChrome);
    } else {
        initSharedChrome();
    }

    document.querySelectorAll(".site-nav").forEach((nav) => {
        const toggle = nav.querySelector(".nav-toggle");
        if (!toggle || toggle.dataset.bound === "1") {
            return;
        }

        toggle.dataset.bound = "1";
        toggle.addEventListener("click", () => {
            const isOpen = nav.classList.toggle("is-open");
            toggle.setAttribute("aria-expanded", isOpen ? "true" : "false");
        });

        nav.querySelectorAll(".nav-group").forEach((group) => {
            const summary = group.querySelector(".nav-group-summary");
            if (!summary) {
                return;
            }
            summary.addEventListener("click", () => {
                nav.querySelectorAll(".nav-group").forEach((otherGroup) => {
                    if (otherGroup !== group) {
                        otherGroup.open = false;
                    }
                });
            });
        });

        nav.querySelectorAll(".site-nav-menu a, .nav-search button").forEach((control) => {
            control.addEventListener("click", () => {
                nav.classList.remove("is-open");
                toggle.setAttribute("aria-expanded", "false");
                nav.querySelectorAll(".nav-group").forEach((group) => {
                    group.open = false;
                });
            });
        });

        document.addEventListener("click", (event) => {
            if (nav.contains(event.target)) {
                return;
            }
            nav.classList.remove("is-open");
            toggle.setAttribute("aria-expanded", "false");
            nav.querySelectorAll(".nav-group").forEach((group) => {
                group.open = false;
            });
        });
    });
})();
</script>';
}


/**
 * Header badges that stay visible outside the collapsible menu: Messages (an
 * unread DM always shows, whatever is muted), Chat and the notification bell
 * with its dropdown. Counts are live-updated by assets/app.js.
 */
function renderHeaderAlerts(array $state, string $chatUrl): string {
    $badge = static function (int $count, string $attribute): string {
        return '<span class="count-badge" ' . $attribute . ($count > 0 ? '' : ' hidden') . ' aria-hidden="true">' . ($count > 99 ? '99+' : $count) . '</span>';
    };
    $srLabel = static function (string $label, int $count): string {
        return htmlspecialchars($label . ($count > 0 ? ', ' . $count . ' unread' : ''), ENT_QUOTES, 'UTF-8');
    };
    $html = '<div class="header-alerts">';
    $html .= '<a class="header-alert" href="' . htmlspecialchars(appUrl('public/messages.php'), ENT_QUOTES, 'UTF-8') . '" data-dm-link aria-label="' . $srLabel('Messages', $state['unreadDm']) . '">'
        . '<span class="header-alert-icon" aria-hidden="true">✉</span><span class="header-alert-text" aria-hidden="true">Messages</span>' . $badge($state['unreadDm'], 'data-dm-badge') . '</a>';
    $html .= '<a class="header-alert" href="' . htmlspecialchars($chatUrl, ENT_QUOTES, 'UTF-8') . '" data-chat-link aria-label="' . $srLabel('Chat', $state['chatUnread']) . '">'
        . '<span class="header-alert-icon" aria-hidden="true">💬</span><span class="header-alert-text" aria-hidden="true">Chat</span>' . $badge($state['chatUnread'], 'data-chat-badge') . '</a>';
    $html .= '<div class="notification-menu">'
        . '<button type="button" class="header-alert" data-notification-toggle aria-expanded="false" aria-controls="notification-panel" aria-label="' . $srLabel('Notifications', $state['unread']) . '">'
        . '<span class="header-alert-icon" aria-hidden="true">🔔</span><span class="header-alert-text" aria-hidden="true">Alerts</span>' . $badge($state['unread'], 'data-notification-badge') . '</button>'
        . '<div id="notification-panel" class="notification-panel" role="region" aria-label="Recent notifications" hidden>'
        . '<div class="notification-panel-head"><strong>Notifications</strong><button type="button" class="link-button" data-notification-mark-all>Mark all read</button></div>'
        . '<ul class="notification-panel-list" data-notification-list><li class="empty-state">Loading…</li></ul>'
        . '<a class="notification-panel-footer" href="' . htmlspecialchars(appUrl('public/notifications.php'), ENT_QUOTES, 'UTF-8') . '">All notifications and mute settings</a>'
        . '</div></div>';
    $html .= '</div>';
    return $html;
}
