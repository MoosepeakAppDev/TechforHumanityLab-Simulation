<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/url.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$publicRegistrationEnabled = publicRegistrationEnabled($pdo);

$errors = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $fullName = trim($_POST['full_name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $role = 'student';
    $position = trim($_POST['position'] ?? '');

    if (!$publicRegistrationEnabled) {
        $errors[] = 'Public account creation is currently disabled. Please contact the instructor for access.';
    }
    if ($fullName === '') {
        $errors[] = 'Please enter your full name.';
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if ($password === '') {
        $errors[] = 'Please choose a password.';
    } elseif (strlen($password) < 12) {
        $errors[] = 'Please choose a password with at least 12 characters.';
    }
    if ($position === '' || !in_array($position, simulationPositions($pdo), true)) {
        $errors[] = 'Please choose a valid simulation position.';
    }

    if (!$errors) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        try {
            $stmt = $pdo->prepare('INSERT INTO users (full_name, email, password_hash, role, position) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$fullName, $email, $hash, $role, $position]);
            $success = 'Account created successfully. You can now sign in.';
        } catch (PDOException $e) {
            $errors[] = 'That email is already in use.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Register</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <button type="button" class="theme-toggle public-theme-toggle" aria-pressed="false">Light Theme</button>
  <main class="container login-box">
    <h1>Create Your Account</h1>
    <p>Join the simulation. An administrator can assign elevated roles after registration.</p>
    <?php if ($errors): foreach ($errors as $error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endforeach; endif; ?>
    <?php if ($success): ?><p class="success"><?= htmlspecialchars($success) ?></p><?php endif; ?>
    <?php if (!$publicRegistrationEnabled): ?>
      <p class="error">Public account creation is currently disabled. Please contact the instructor for access.</p>
    <?php else: ?>
      <form method="post">
        <?= csrfField() ?>
        <label>Full name</label>
        <input type="text" name="full_name" required>
        <label>Email</label>
        <input type="email" name="email" required>
        <label>Password</label>
        <input type="password" name="password" minlength="12" required>
        <label>Simulation position</label>
        <select name="position">
          <?php foreach (simulationPositions($pdo) as $position): ?>
            <option value="<?= htmlspecialchars($position) ?>"><?= htmlspecialchars($position) ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit">Create Account</button>
      </form>
    <?php endif; ?>
    <p><a href="<?= htmlspecialchars(appUrl('public/login.php')) ?>">Already have an account? Sign in</a></p>
  </main>
  <footer class="site-footer">
    <img class="site-footer-logo" src="<?= htmlspecialchars(appUrl('assets/tech-for-humanity-lab-logo.png')) ?>" alt="Tech For Humanity Lab">
    <strong>Integrated Security Simulation 3.0</strong>
    <span>Copyright Aaron F. Brantly</span>
    <span>Tech for Humanity Lab at Virginia Tech</span>
    <span>School of Public and International Affairs at Virginia Tech</span>
  </footer>
  <script src="<?= htmlspecialchars(appUrl('assets/theme.js')) ?>"></script>
</body>
</html>
