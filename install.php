<?php
require_once __DIR__ . '/includes/session.php';
require __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/schema.php';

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

        createCoreTables($pdo);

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
