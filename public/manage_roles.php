<?php
require_once __DIR__ . '/../includes/session.php';
require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/url.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = getDb();
$auth = new Auth($pdo);
$user = $auth->requireRole(['admin']);

$classListColumns = ['full_name', 'email', 'assigned_role', 'system_role'];

function streamClassListTemplate(PDO $pdo, array $columns): void {
    streamCsvHeaders('class-list-template.csv');
    $handle = fopen('php://output', 'w');
    csvRow($handle, $columns);
    foreach (simulationPositions($pdo) as $position) {
        $systemRole = strpos($position, 'Red Team') === 0 ? 'red_team' : 'student';
        csvRow($handle, ['', '', $position, $systemRole]);
    }
    csvRow($handle, ['', '', '', 'admin']);
    fclose($handle);
    exit;
}

function classListValue(array $row, array $indexes, array $names): string {
    foreach ($names as $name) {
        if (isset($indexes[$name])) {
            return trim((string)($row[$indexes[$name]] ?? ''));
        }
    }

    return '';
}

function normalizeClassListHeader(string $header): string {
    return strtolower(trim(str_replace(['-', ' '], '_', $header)));
}

function normalizeImportedSystemRole(string $role): ?string {
    $role = strtolower(trim(str_replace(['-', ' '], '_', $role)));
    $aliases = [
        '' => 'student',
        'student' => 'student',
        'participant' => 'student',
        'red_team' => 'red_team',
        'redteam' => 'red_team',
        'reviewer' => 'red_team',
        'admin' => 'admin',
        'administrator' => 'admin',
    ];

    return $aliases[$role] ?? null;
}

function normalizeUserSimulationPosition(PDO $pdo, string $role, string $position): ?string {
    $role = trim($role);
    $position = trim($position);

    if ($role === 'admin') {
        return '';
    }

    return in_array($position, simulationPositions($pdo), true) ? $position : null;
}

function userSimulationPositionLabel(array $member): string {
    if (($member['role'] ?? '') === 'admin') {
        return 'Administrator account';
    }

    return trim((string)($member['position'] ?? '')) ?: 'No simulation role assigned';
}

if (isset($_GET['download']) && $_GET['download'] === 'class_template') {
    streamClassListTemplate($pdo, $classListColumns);
}

$message = '';
$messageClass = 'success';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = $_POST['action'] ?? 'update_role';

    if ($action === 'create_user') {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $role = trim((string)($_POST['role'] ?? 'student'));
        $position = normalizeUserSimulationPosition($pdo, $role, (string)($_POST['position'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $forcePasswordChange = !empty($_POST['force_password_change']) ? 1 : 0;

        try {
            if ($fullName === '') {
                throw new RuntimeException('Please enter the user full name.');
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Please enter a valid email address.');
            }
            if (!in_array($role, ['student', 'red_team', 'admin'], true)) {
                throw new RuntimeException('Please choose a valid system role.');
            }
            if ($position === null) {
                throw new RuntimeException('Please choose a valid simulation role for students and red team users. Administrators do not need a simulation role.');
            }
            if (strlen($password) < 12) {
              throw new RuntimeException('Temporary passwords must be at least 12 characters.');
            }

            $stmt = $pdo->prepare('INSERT INTO users (full_name, email, password_hash, role, position, force_password_change, is_suspended) VALUES (?, ?, ?, ?, ?, ?, 0)');
            $stmt->execute([$fullName, $email, password_hash($password, PASSWORD_DEFAULT), $role, $position, $forcePasswordChange]);
            logActivity($pdo, 'user_created', 'User account created', $fullName . ' added as ' . $role . ($position !== '' ? ' / ' . $position : ''), $user, 'public/manage_roles.php');
            $message = 'User account created. Temporary password: ' . $password . ($forcePasswordChange ? ' (password change required at first login).' : '.');
        } catch (Throwable $e) {
            $message = strpos($e->getMessage(), 'Duplicate') !== false || $e->getCode() === '23000'
                ? 'That email address already has an account. Use the controls below to update the existing user.'
                : $e->getMessage();
            $messageClass = 'error';
        }
    } elseif ($action === 'import_class_list') {
        try {
        $importPassword = (string)($_POST['import_password'] ?? '');
        if (strlen($importPassword) < 12) {
          throw new RuntimeException('Please provide a temporary password with at least 12 characters for imported accounts.');
        }
            $handle = fopen(uploadedCsvPath($_FILES['class_list_csv'] ?? []), 'r');
            if ($handle === false) {
                throw new RuntimeException('The CSV file could not be read.');
            }

            $header = fgetcsv($handle, null, ',', '"', '\\');
            if ($header === false) {
                throw new RuntimeException('The CSV file is empty.');
            }

            $indexes = [];
            foreach ($header as $index => $column) {
                $indexes[normalizeClassListHeader((string)$column)] = $index;
            }

            $passwordHash = password_hash($importPassword, PASSWORD_DEFAULT);
            $upsertStmt = $pdo->prepare('INSERT INTO users (full_name, email, password_hash, role, position, force_password_change) VALUES (?, ?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), password_hash = VALUES(password_hash), role = VALUES(role), position = VALUES(position), force_password_change = 1');
            $imported = 0;
            $skipped = 0;

            while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
                $fullName = classListValue($row, $indexes, ['full_name', 'name', 'student_name']);
                $email = strtolower(classListValue($row, $indexes, ['email', 'email_address']));
                $role = normalizeImportedSystemRole(classListValue($row, $indexes, ['system_role', 'access_role', 'platform_role']));
                if ($role === null) {
                    $skipped++;
                    continue;
                }
                $position = normalizeUserSimulationPosition($pdo, (string)$role, classListValue($row, $indexes, ['assigned_role', 'role', 'position', 'simulation_role', 'role_assignment']));

                if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $position === null) {
                    $skipped++;
                    continue;
                }

                $upsertStmt->execute([$fullName, $email, $passwordHash, $role, $position]);
                $imported++;
            }
            fclose($handle);

            logActivity($pdo, 'class_list_imported', $imported . ' class roster account' . ($imported === 1 ? '' : 's') . ' imported', $skipped > 0 ? $skipped . ' row' . ($skipped === 1 ? '' : 's') . ' skipped.' : null, $user, 'public/manage_roles.php');
            $message = $imported . ' account' . ($imported === 1 ? '' : 's') . ' imported or updated. Require each participant to change the temporary password at first login. ' . ($skipped > 0 ? $skipped . ' row' . ($skipped === 1 ? '' : 's') . ' skipped.' : '');
        } catch (Throwable $e) {
            if (isset($handle) && is_resource($handle)) {
                fclose($handle);
            }
            $message = $e->getMessage();
            $messageClass = 'error';
        }
    } elseif ($action === 'update_role') {
        $id = (int)($_POST['id'] ?? 0);
        $role = trim($_POST['role'] ?? 'student');
        $position = normalizeUserSimulationPosition($pdo, $role, (string)($_POST['position'] ?? ''));
        if ($id > 0 && in_array($role, ['student', 'red_team', 'admin'], true) && $position !== null) {
            $stmt = $pdo->prepare('UPDATE users SET role = ?, position = ? WHERE id = ?');
            $stmt->execute([$role, $position, $id]);
            setUserAdditionalPositions($pdo, $id, (string)$position, (array)($_POST['additional_positions'] ?? []));
            logActivity($pdo, 'user_role_changed', 'User role assignment updated', 'User #' . $id . ' set to ' . $role . ($position !== '' ? ' / ' . $position : ''), $user, 'public/manage_roles.php');
            $message = 'Role assignment updated.';
        } else {
            $message = 'Please choose a valid simulation role for students and red team users. Administrators do not need a simulation role.';
            $messageClass = 'error';
        }
    } elseif ($action === 'reset_password') {
        $id = (int)($_POST['id'] ?? 0);
        $password = (string)($_POST['reset_password'] ?? '');
        $forcePasswordChange = !empty($_POST['force_password_change']) ? 1 : 0;

        try {
            if ($id <= 0) {
                throw new RuntimeException('Choose a valid user account.');
            }
            if (strlen($password) < 12) {
                throw new RuntimeException('Temporary passwords must be at least 12 characters.');
            }

            $stmt = $pdo->prepare('SELECT full_name, email FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $target = $stmt->fetch();
            if (!$target) {
                throw new RuntimeException('User account not found.');
            }

            $update = $pdo->prepare('UPDATE users SET password_hash = ?, force_password_change = ? WHERE id = ?');
            $update->execute([password_hash($password, PASSWORD_DEFAULT), $forcePasswordChange, $id]);
            logActivity($pdo, 'user_password_reset', 'User password reset', $target['full_name'] . ' / ' . $target['email'], $user, 'public/manage_roles.php');
            $message = 'Password reset for ' . $target['full_name'] . '. Temporary password: ' . $password . ($forcePasswordChange ? ' (password change required at next login).' : '.');
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $messageClass = 'error';
        }
    } elseif ($action === 'suspend_user' || $action === 'reactivate_user') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            $message = 'Choose a valid user account.';
            $messageClass = 'error';
        } elseif ($id === (int)$user['id'] && $action === 'suspend_user') {
            $message = 'You cannot suspend your own account.';
            $messageClass = 'error';
        } else {
            $stmt = $pdo->prepare('SELECT full_name, email, role FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $target = $stmt->fetch();
            if (!$target) {
                $message = 'User account not found.';
                $messageClass = 'error';
            } elseif ($action === 'suspend_user') {
                $reason = trim((string)($_POST['suspension_reason'] ?? ''));
                $update = $pdo->prepare('UPDATE users SET is_suspended = 1, suspension_reason = ?, suspended_at = NOW(), suspended_by_user_id = ?, suspended_by_name = ?, last_seen_at = NULL WHERE id = ?');
                $update->execute([$reason ?: null, (int)$user['id'], $user['full_name'], $id]);
                logActivity($pdo, 'user_suspended', 'User account suspended', $target['full_name'] . ($reason ? ': ' . $reason : ''), $user, 'public/manage_roles.php');
                $alertType = ($target['role'] ?? '') === 'student' ? 'student_suspended' : 'user_suspended';
                $alertTitle = ($target['role'] ?? '') === 'student' ? 'Student suspended' : 'User suspended';
                raiseInstructorAlert($pdo, $alertType . ':' . $id . ':' . date('YmdHis'), $alertType, $alertTitle, $target['full_name'] . ' was suspended.' . ($reason ? ' Reason: ' . $reason : ''), 'critical', 'public/manage_roles.php');
                $message = 'User account suspended.';
            } else {
                $update = $pdo->prepare('UPDATE users SET is_suspended = 0, suspension_reason = NULL, suspended_at = NULL, suspended_by_user_id = NULL, suspended_by_name = NULL WHERE id = ?');
                $update->execute([$id]);
                logActivity($pdo, 'user_reactivated', 'User account reactivated', $target['full_name'], $user, 'public/manage_roles.php');
                $message = 'User account reactivated.';
            }
        }
    }
}

$stmt = $pdo->query('SELECT id, full_name, email, role, position, force_password_change, is_suspended, suspension_reason, suspended_at, suspended_by_name FROM users ORDER BY full_name');
$users = $stmt->fetchAll();
$additionalPositions = [];
foreach ($pdo->query('SELECT user_id, position FROM user_positions ORDER BY position')->fetchAll() as $row) {
    $additionalPositions[(int)$row['user_id']][] = $row['position'];
}
// Accounts whose access role does not match their simulation role(s) see the
// wrong dashboard (e.g. a student account holding a Red Team position).
$roleMismatches = [];
$nameCounts = array_count_values(array_map(static fn($member) => strtolower(trim((string)$member['full_name'])), $users));
foreach ($users as $member) {
    $held = array_merge(array_filter([(string)$member['position']]), $additionalPositions[(int)$member['id']] ?? []);
    $redTeamHeld = array_filter($held, static fn($position) => isRedTeamPosition($pdo, $position));
    if ($member['role'] === 'student' && $redTeamHeld) {
        $roleMismatches[] = $member['full_name'] . ' holds a Red Team position but has Student access. Give them Red Team access (they keep any agency role for reports).';
    } elseif ($member['role'] === 'red_team' && !$redTeamHeld) {
        $roleMismatches[] = $member['full_name'] . ' has Red Team access but no Red Team position.';
    }
    if (($nameCounts[strtolower(trim((string)$member['full_name']))] ?? 0) > 1) {
        $roleMismatches[] = 'More than one account is named ' . $member['full_name'] . '. If this is one person holding two roles, use a single account with an additional position instead.';
    }
}
$roleMismatches = array_values(array_unique($roleMismatches));
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Manage Roles</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(appUrl('assets/styles.css')) ?>">
</head>
<body>
  <header class="topbar">
    <div><h1>Manage Roles</h1></div>
    <?php renderTopNav($user, $pdo); ?>
  </header>
  <main class="container">
    <p><a href="<?= htmlspecialchars(appUrl('public/manage_positions.php')) ?>">Manage Positions</a> — add, rename, or retire simulation positions.</p>
    <?php if ($message): ?><p class="<?= htmlspecialchars($messageClass) ?>"><?= htmlspecialchars($message) ?></p><?php endif; ?>
    <section class="card">
      <h2>Add User Manually</h2>
      <p class="form-note">Create one account at a time. Students and red team members need a simulation role; administrators do not.</p>
      <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_user">
        <label>Full name</label>
        <input type="text" name="full_name" required>
        <label>Email</label>
        <input type="email" name="email" required>
        <label>System role</label>
        <select name="role" class="system-role-select" required>
          <?php foreach ($auth->getRoles() as $roleValue => $roleLabel): ?>
            <option value="<?= htmlspecialchars($roleValue) ?>"><?= htmlspecialchars($roleLabel) ?></option>
          <?php endforeach; ?>
        </select>
        <label>Simulation role</label>
        <select name="position" class="simulation-role-select">
          <option value="">No simulation role (administrators)</option>
          <?php foreach (simulationPositions($pdo) as $position): ?>
            <option value="<?= htmlspecialchars($position) ?>"><?= htmlspecialchars($position) ?></option>
          <?php endforeach; ?>
        </select>
        <label>Temporary password</label>
        <input type="password" name="password" minlength="12" required>
        <label class="checkbox-row">
          <input type="checkbox" name="force_password_change" value="1" checked>
          <span>Require password change on first login</span>
        </label>
        <button type="submit">Create User</button>
      </form>
    </section>
    <section class="card">
      <h2>Upload Class List</h2>
      <p class="form-note">CSV columns: full_name, email, assigned_role, system_role. Assigned role must match one of the simulation roles for students and red team members. Leave assigned_role blank for administrators.</p>
      <p><a class="button-link" href="<?= htmlspecialchars(appUrl('public/manage_roles.php?download=class_template')) ?>">Download Class List Template</a></p>
      <form method="post" enctype="multipart/form-data">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="import_class_list">
        <label>Class list CSV</label>
        <input type="file" name="class_list_csv" accept=".csv,text/csv" required>
        <label>Temporary password for imported accounts</label>
        <input type="password" name="import_password" minlength="12" required>
        <button type="submit">Upload Class List</button>
      </form>
    </section>
    <?php if ($roleMismatches): ?>
      <section class="notice-panel" aria-labelledby="role-mismatch-heading">
        <h2 id="role-mismatch-heading">Check these role assignments</h2>
        <ul><?php foreach ($roleMismatches as $mismatch): ?><li><?= htmlspecialchars($mismatch) ?></li><?php endforeach; ?></ul>
      </section>
    <?php endif; ?>
    <?php foreach ($users as $member): ?>
      <article class="card <?= !empty($member['is_suspended']) ? 'danger-zone' : '' ?>">
        <h3><?= htmlspecialchars($member['full_name']) ?></h3>
        <p>
          <?= htmlspecialchars($member['email']) ?> | <?= htmlspecialchars($member['role']) ?> | <?= htmlspecialchars(userSimulationPositionLabel($member)) ?><?= !empty($additionalPositions[(int)$member['id']]) ? ' + ' . htmlspecialchars(implode(', ', $additionalPositions[(int)$member['id']])) : '' ?>
          <?= !empty($member['force_password_change']) ? ' | password change required' : '' ?>
          <?= !empty($member['is_suspended']) ? ' | suspended' : '' ?>
        </p>
        <?php if (!empty($member['is_suspended'])): ?>
          <p class="form-note">
            Suspended<?= !empty($member['suspended_at']) ? ' at ' . htmlspecialchars($member['suspended_at']) : '' ?><?= !empty($member['suspended_by_name']) ? ' by ' . htmlspecialchars($member['suspended_by_name']) : '' ?>.
            <?= !empty($member['suspension_reason']) ? htmlspecialchars($member['suspension_reason']) : '' ?>
          </p>
        <?php endif; ?>
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="update_role">
          <input type="hidden" name="id" value="<?= (int)$member['id'] ?>">
          <select name="role" class="system-role-select">
            <?php foreach ($auth->getRoles() as $roleValue => $roleLabel): ?>
              <option value="<?= htmlspecialchars($roleValue) ?>" <?= $member['role'] === $roleValue ? 'selected' : '' ?>><?= htmlspecialchars($roleLabel) ?></option>
            <?php endforeach; ?>
          </select>
          <select name="position" class="simulation-role-select">
            <option value="" <?= trim((string)$member['position']) === '' ? 'selected' : '' ?>>No simulation role (administrators)</option>
            <?php foreach (simulationPositions($pdo) as $position): ?>
              <option value="<?= htmlspecialchars($position) ?>" <?= $member['position'] === $position ? 'selected' : '' ?>><?= htmlspecialchars($position) ?></option>
            <?php endforeach; ?>
          </select>
          <label for="additional-positions-<?= (int)$member['id'] ?>">Additional simulation roles (one person covering two positions)</label>
          <select id="additional-positions-<?= (int)$member['id'] ?>" name="additional_positions[]" multiple size="4" class="simulation-role-select">
            <?php foreach (simulationPositions($pdo) as $position): ?>
              <option value="<?= htmlspecialchars($position) ?>" <?= in_array($position, $additionalPositions[(int)$member['id']] ?? [], true) ? 'selected' : '' ?>><?= htmlspecialchars($position) ?></option>
            <?php endforeach; ?>
          </select>
          <button type="submit">Update Access</button>
        </form>
        <details class="inline-edit-toggle">
          <summary>Reset Password</summary>
          <form method="post" class="manage-edit-form open">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="id" value="<?= (int)$member['id'] ?>">
            <label>New temporary password</label>
            <input type="password" name="reset_password" minlength="12" required>
            <label class="checkbox-row">
              <input type="checkbox" name="force_password_change" value="1" checked>
              <span>Require password change at next login</span>
            </label>
            <button type="submit">Reset Password</button>
          </form>
        </details>
        <?php if (!empty($member['is_suspended'])): ?>
          <form method="post" class="inline-form compact-inline-form">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="reactivate_user">
            <input type="hidden" name="id" value="<?= (int)$member['id'] ?>">
            <button type="submit">Reactivate User</button>
          </form>
        <?php else: ?>
          <form method="post" class="inline-form compact-inline-form" onsubmit="return confirm('Suspend this user account? They will be blocked from login and removed from active presence.');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="suspend_user">
            <input type="hidden" name="id" value="<?= (int)$member['id'] ?>">
            <label>Suspension reason</label>
            <input type="text" name="suspension_reason" placeholder="Optional note for admin audit">
            <button type="submit" class="danger-button" <?= (int)$member['id'] === (int)$user['id'] ? 'disabled' : '' ?>>Suspend User</button>
          </form>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </main>
  <script>
    document.querySelectorAll('form').forEach(form => {
      const roleSelect = form.querySelector('.system-role-select');
      const positionSelect = form.querySelector('.simulation-role-select');
      if (!roleSelect || !positionSelect) {
        return;
      }

      const syncSimulationRole = () => {
        const isAdmin = roleSelect.value === 'admin';
        positionSelect.required = !isAdmin;
        if (isAdmin) {
          positionSelect.value = '';
        }
      };

      roleSelect.addEventListener('change', syncSimulationRole);
      syncSimulationRole();
    });
  </script>
</body>
</html>
