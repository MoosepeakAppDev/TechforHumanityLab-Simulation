<?php
session_start();
require __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';

$basePath = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
if ($basePath === '.' || $basePath === '/' || $basePath === '\\') {
    $basePath = '';
}
$baseUrl = $basePath ? $basePath . '/' : '/';
$assetUrl = $basePath ? $basePath . '/assets/styles.css' : '/assets/styles.css';
$redirectUrl = $basePath ? $basePath . '/public/login.php' : '/public/login.php';

$errors = [];
$success = false;

if (file_exists(__DIR__ . '/.installed') && file_exists(__DIR__ . '/includes/installed_config.php')) {
    header('Location: ' . $redirectUrl);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    if (!extension_loaded('pdo_mysql')) {
        $errors[] = 'The PDO MySQL extension is not enabled on this server. Please enable the PHP MySQL extension and try again.';
    }

    $dbHost = trim((string)($_POST['db_host'] ?? 'localhost'));
    $dbName = trim((string)($_POST['db_name'] ?? 'simulation_platform'));
    $dbUser = trim((string)($_POST['db_user'] ?? 'sim_user'));
    $dbPass = (string)($_POST['db_pass'] ?? '');
    $adminName = trim((string)($_POST['admin_name'] ?? 'Administrator'));
    $adminEmail = trim((string)($_POST['admin_email'] ?? ''));
    $adminPassword = (string)($_POST['admin_password'] ?? '');

    if ($adminEmail === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid administrator email address.';
    }
    if (strlen($adminPassword) < 12) {
        $errors[] = 'Please choose an administrator password with at least 12 characters.';
    }

    try {
        if ($errors) {
            throw new RuntimeException('Please fix the installation form errors and try again.');
        }

        $dsn = 'mysql:host=' . $dbHost . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        try {
            $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '``', $dbName) . '`');
        } catch (Throwable $createError) {
            if (preg_match('/1044|1045|1142|1227|access denied/i', $createError->getMessage())) {
                $errors[] = "The MySQL user '{$dbUser}' cannot create or access the database '{$dbName}'. Create the database manually in Virtualmin or phpMyAdmin and grant this user ALL PRIVILEGES on it, then try again.";
                $errors[] = "Example SQL: CREATE DATABASE {$dbName}; GRANT ALL PRIVILEGES ON {$dbName}.* TO '{$dbUser}'@'localhost';";
                throw new RuntimeException('Database privileges are insufficient.');
            }
            throw $createError;
        }

        $dbDsn = 'mysql:host=' . $dbHost . ';dbname=' . $dbName . ';charset=utf8mb4';
        $pdo = new PDO($dbDsn, $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $pdo->exec('CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            full_name VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(50) NOT NULL,
            position VARCHAR(255) NOT NULL,
            force_password_change TINYINT(1) NOT NULL DEFAULT 0,
            last_seen_at DATETIME NULL,
            is_suspended TINYINT(1) NOT NULL DEFAULT 0,
            suspension_reason TEXT NULL,
            suspended_at DATETIME NULL,
            suspended_by_user_id INT NULL,
            suspended_by_name VARCHAR(255) NULL,
            profile_image_path VARCHAR(255) NULL,
            bio TEXT NULL,
            location VARCHAR(255) NULL,
            timezone VARCHAR(100) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS reports (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            body TEXT NOT NULL,
            status VARCHAR(50) NOT NULL DEFAULT "draft",
            user_id INT NULL,
            submitted_by_name VARCHAR(255) NULL,
            collaborated_roles TEXT NULL,
            submitter_role VARCHAR(100) NULL,
            submitter_position VARCHAR(255) NULL,
            submitter_sector VARCHAR(100) NULL,
            deadline_id INT NULL,
            deadline_label VARCHAR(255) NULL,
            report_day INT NULL,
            is_late TINYINT(1) NOT NULL DEFAULT 0,
            platform_feedback TEXT NULL,
            updated_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS chat_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sender_name VARCHAR(255) NOT NULL,
            message TEXT NOT NULL,
            user_id INT NULL,
            channel VARCHAR(50) NOT NULL DEFAULT "all",
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS news_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            headline VARCHAR(255) NOT NULL,
            body TEXT NOT NULL,
            release_day INT NOT NULL DEFAULT 1,
            source_date DATE NULL,
            image_path VARCHAR(255) NULL,
            media_id INT NULL,
            published_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS news_comments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            news_item_id INT NOT NULL,
            user_id INT NULL,
            author_name VARCHAR(255) NOT NULL,
            author_role VARCHAR(50) NULL,
            comment_text TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (news_item_id) REFERENCES news_items(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS map_injects (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            description TEXT NOT NULL,
            location VARCHAR(255) NOT NULL,
            latitude DECIMAL(10,7) NULL,
            longitude DECIMAL(10,7) NULL,
            image_path VARCHAR(255) NULL,
            media_id INT NULL,
            release_day INT NOT NULL DEFAULT 1,
            is_cleared TINYINT(1) NOT NULL DEFAULT 0,
            cleared_at DATETIME NULL,
            cleared_by_user_id INT NULL,
            cleared_by_name VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS report_feedback (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_id INT NOT NULL,
            reviewer_name VARCHAR(255) NOT NULL,
            feedback TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (report_id) REFERENCES reports(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS timeline_events (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            description TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS simulation_settings (
            setting_key VARCHAR(100) PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL
        )');
        $pdo->exec("INSERT IGNORE INTO simulation_settings (setting_key, setting_value) VALUES ('current_day', '1')");
        $pdo->exec("INSERT IGNORE INTO simulation_settings (setting_key, setting_value) VALUES ('simulation_state', 'not_started')");
        $pdo->exec("INSERT IGNORE INTO simulation_settings (setting_key, setting_value) VALUES ('student_engagement_dashboard_enabled', '1')");
        $pdo->exec("INSERT IGNORE INTO simulation_settings (setting_key, setting_value) VALUES ('student_engagement_rank_enabled', '0')");
        $pdo->exec("INSERT IGNORE INTO simulation_settings (setting_key, setting_value) VALUES ('submission_deadlines_seeded', '1')");

        $pdo->exec('CREATE TABLE IF NOT EXISTS activity_events (
            id INT AUTO_INCREMENT PRIMARY KEY,
            event_type VARCHAR(50) NOT NULL,
            title VARCHAR(255) NOT NULL,
            body TEXT NULL,
            actor_name VARCHAR(255) NULL,
            actor_role VARCHAR(50) NULL,
            related_url VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            body TEXT NULL,
            related_url VARCHAR(255) NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(255) NOT NULL,
            ip_address VARCHAR(45) NULL,
            succeeded TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX login_attempts_created_at (created_at),
            INDEX login_attempts_email (email),
            INDEX login_attempts_ip_address (ip_address)
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS private_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sender_id INT NOT NULL,
            recipient_id INT NOT NULL,
            recipient_group VARCHAR(50) NULL,
            subject VARCHAR(255) NOT NULL,
            body TEXT NOT NULL,
            thread_id INT NULL,
            parent_id INT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS point_events (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            event_type VARCHAR(50) NOT NULL,
            points INT NOT NULL DEFAULT 1,
            related_id INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS report_versions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_id INT NOT NULL,
            version_number INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            body TEXT NOT NULL,
            status VARCHAR(50) NOT NULL,
            collaborated_roles TEXT NULL,
            edited_by_user_id INT NULL,
            edited_by_name VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS report_rubric_scores (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_id INT NOT NULL,
            reviewer_id INT NOT NULL,
            reviewer_name VARCHAR(255) NOT NULL,
            accuracy INT NOT NULL,
            timeliness INT NOT NULL,
            collaboration INT NOT NULL,
            clarity INT NOT NULL,
            evidence_use INT NOT NULL,
            comments TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS broadcast_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sender_id INT NOT NULL,
            sender_name VARCHAR(255) NOT NULL,
            audience VARCHAR(50) NOT NULL,
            subject VARCHAR(255) NOT NULL,
            body TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS submission_deadlines (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            due_day INT NOT NULL DEFAULT 1,
            due_time TIME NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');
        $stmt = $pdo->prepare('INSERT INTO submission_deadlines (title, due_day, due_time, is_active) VALUES (?, ?, ?, 1)');
        $stmt->execute(['Day 1 Report Due', 1, null]);
        $stmt->execute(['Day 2 Update Due', 2, null]);
        $stmt->execute(['Final Report Due', 5, null]);

        $pdo->exec('CREATE TABLE IF NOT EXISTS scenario_templates (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            description TEXT NULL,
            package_json LONGTEXT NOT NULL,
            created_by_user_id INT NULL,
            created_by_name VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS observer_notes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            target_type VARCHAR(50) NOT NULL,
            target_id INT NULL,
            target_label VARCHAR(255) NULL,
            simulation_day INT NULL,
            note TEXT NOT NULL,
            created_by_user_id INT NULL,
            created_by_name VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS audit_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            event_type VARCHAR(80) NOT NULL,
            title VARCHAR(255) NOT NULL,
            body TEXT NULL,
            actor_user_id INT NULL,
            actor_name VARCHAR(255) NULL,
            actor_role VARCHAR(50) NULL,
            related_url VARCHAR(255) NULL,
            previous_hash CHAR(64) NULL,
            entry_hash CHAR(64) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS media_library (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            file_path VARCHAR(255) NOT NULL,
            alt_text VARCHAR(255) NULL,
            media_type VARCHAR(50) NOT NULL DEFAULT "image",
            uploaded_by_user_id INT NULL,
            uploaded_by_name VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS rubric_criteria (
            id INT AUTO_INCREMENT PRIMARY KEY,
            label VARCHAR(255) NOT NULL,
            weight DECIMAL(6,2) NOT NULL DEFAULT 1.00,
            max_score INT NOT NULL DEFAULT 5,
            display_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');
        $rubricStmt = $pdo->prepare('INSERT INTO rubric_criteria (label, weight, max_score, display_order, is_active) VALUES (?, 1, 5, ?, 1)');
        foreach (['Accuracy', 'Timeliness', 'Collaboration', 'Clarity', 'Use of evidence/news/injects'] as $index => $label) {
            $rubricStmt->execute([$label, $index + 1]);
        }

        $pdo->exec('CREATE TABLE IF NOT EXISTS report_rubric_score_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_id INT NOT NULL,
            reviewer_id INT NOT NULL,
            reviewer_name VARCHAR(255) NOT NULL,
            criterion_id INT NULL,
            criterion_label VARCHAR(255) NOT NULL,
            score DECIMAL(8,2) NOT NULL,
            max_score INT NOT NULL DEFAULT 5,
            weight DECIMAL(6,2) NOT NULL DEFAULT 1.00,
            comments TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS student_reflections (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            student_name VARCHAR(255) NOT NULL,
            noticed TEXT NOT NULL,
            information_used TEXT NOT NULL,
            would_do_differently TEXT NOT NULL,
            self_assessment TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS role_sector_overrides (
            position VARCHAR(255) PRIMARY KEY,
            sector_channel VARCHAR(50) NOT NULL,
            updated_by_user_id INT NULL,
            updated_by_name VARCHAR(255) NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )');

        $configContents = "<?php\n";
        $configContents .= "if (!defined('APP_NAME')) define('APP_NAME', 'Simulation Platform');\n";
        $configContents .= "if (!defined('DB_HOST')) define('DB_HOST', " . var_export($dbHost, true) . ");\n";
        $configContents .= "if (!defined('DB_NAME')) define('DB_NAME', " . var_export($dbName, true) . ");\n";
        $configContents .= "if (!defined('DB_USER')) define('DB_USER', " . var_export($dbUser, true) . ");\n";
        $configContents .= "if (!defined('DB_PASS')) define('DB_PASS', " . var_export($dbPass, true) . ");\n";
        $configContents .= "if (!defined('BASE_URL')) define('BASE_URL', " . var_export($baseUrl, true) . ");\n";
        $configContents .= "if (!defined('APP_DEBUG')) define('APP_DEBUG', false);\n";
        $configContents .= "?>\n";
        if (file_put_contents(__DIR__ . '/includes/installed_config.php', $configContents) === false) {
            throw new RuntimeException('The installer could not write includes/installed_config.php. Check file permissions.');
        }

        $hash = password_hash($adminPassword, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, position) VALUES (?, ?, ?, 'admin', 'System Administrator')");
        $stmt->execute([$adminName, $adminEmail, $hash]);

        touch(__DIR__ . '/.installed');
        $success = true;
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Install Simulation Platform</title>
  <link rel="stylesheet" href="<?= htmlspecialchars($assetUrl) ?>">
</head>
<body>
  <header class="topbar">
    <div>
      <h1>Install Simulation Platform</h1>
      <p>Set up the database and first administrator account</p>
    </div>
  </header>

  <main class="container">
    <section class="card">
      <?php if ($success): ?>
        <h2>Installation complete</h2>
        <p>The platform is ready. You can now sign in and begin using the simulation environment.</p>
        <p><a href="<?= htmlspecialchars($redirectUrl) ?>">Continue to the login page</a></p>
      <?php else: ?>
        <h2>Welcome</h2>
        <p>Use this installer to configure the database and create the initial administrator account for the platform.</p>
        <p><strong>Important:</strong> PHP must support PDO MySQL and the web server must be able to write to the project folder. If MySQL rejects the database name, create the database manually in Virtualmin or phpMyAdmin and grant the user full privileges before retrying.</p>
        <?php if ($errors): ?>
          <div class="error">
            <ul>
              <?php foreach ($errors as $error): ?>
                <li><?= htmlspecialchars($error) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>
        <form method="post" action="<?= htmlspecialchars($basePath ? $basePath . '/install.php' : '/install.php') ?>">
          <?= csrfField() ?>
          <label>Database host</label>
          <input type="text" name="db_host" value="localhost" required>

          <label>Database name</label>
          <input type="text" name="db_name" value="simulation_platform" required>

          <label>Database user</label>
          <input type="text" name="db_user" value="sim_user" required>

          <label>Database password</label>
          <input type="password" name="db_pass" required>

          <label>Administrator name</label>
          <input type="text" name="admin_name" value="Administrator" required>

          <label>Administrator email</label>
          <input type="email" name="admin_email" required>

          <label>Administrator password</label>
          <input type="password" name="admin_password" minlength="12" required>

          <button type="submit">Install platform</button>
        </form>
      <?php endif; ?>
    </section>
  </main>
</body>
</html>
