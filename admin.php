<?php
/**
 * ADMIN.PHP - System Administrator Control Panel
 *
 * Purpose:
 * Allows System Administrators to manage user accounts (create new accounts,
 * update user roles, reset passwords) and audit the latest 100 activity logs.
 *
 * Security:
 * - Restricted strictly to authenticated 'System Administrator' users via need().
 * - Protected against CSRF on all POST actions via chk().
 * - Prevents administrators from changing their own role.
 */

require 'config.php';

// Enforce authentication and System Administrator role access
need(['System Administrator']);

$currentUser = user();
$successMsg  = '';
$errorMsg    = '';

// -------------------------------------------------------------------------
// 1. Handle Account Management Form Submissions
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    chk(); // Verify CSRF token
    $action = $_POST['a'] ?? '';

    try {
        if ($action === 'create') {
            $fullName = trim($_POST['name'] ?? '');
            $email    = trim($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';
            $roleId   = (int)($_POST['role'] ?? 0);

            if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8 || !$roleId) {
                $errorMsg = 'Enter a name, a valid email, a role and a password of at least 8 characters.';
            } else {
                $stmt = $pdo->prepare('
                    INSERT INTO users (role_id, full_name, email, password_hash) 
                    VALUES (?, ?, ?, ?)
                ');
                $stmt->execute([
                    $roleId,
                    $fullName,
                    $email,
                    password_hash($password, PASSWORD_DEFAULT),
                ]);

                logit($currentUser['id'], null, "Created account $email");
                $successMsg = 'Account created.';
            }

        } elseif ($action === 'role') {
            $targetUserId = (int)($_POST['user_id'] ?? 0);
            $newRoleId    = (int)($_POST['role'] ?? 0);

            if ($targetUserId === (int)$currentUser['id']) {
                $errorMsg = 'You cannot change your own role.';
            } else {
                $stmt = $pdo->prepare('UPDATE users SET role_id = ? WHERE user_id = ?');
                $stmt->execute([$newRoleId, $targetUserId]);

                logit($currentUser['id'], null, "Changed role of user #$targetUserId");
                $successMsg = 'Role updated.';
            }

        } elseif ($action === 'reset') {
            $targetUserId = (int)($_POST['user_id'] ?? 0);
            $newPassword  = $_POST['password'] ?? '';

            if (strlen($newPassword) < 8) {
                $errorMsg = 'Password must be at least 8 characters.';
            } else {
                $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
                $stmt->execute([password_hash($newPassword, PASSWORD_DEFAULT), $targetUserId]);

                logit($currentUser['id'], null, "Reset password of user #$targetUserId");
                $successMsg = 'Password updated.';
            }
        }
    } catch (PDOException $e) {
        $errorMsg = 'Could not save. That email may already be registered.';
    }
}

// -------------------------------------------------------------------------
// 2. Fetch Data & Prepare View Helpers
// -------------------------------------------------------------------------
$roles = $pdo->query('SELECT * FROM roles')->fetchAll();

/**
 * Generates HTML <option> elements for the roles dropdown.
 *
 * @param int $selectedRoleId Role ID to pre-select.
 * @return string HTML option tags.
 */
$renderRoleOptions = function (int $selectedRoleId = 0) use ($roles): string {
    $optionsHtml = '';
    foreach ($roles as $role) {
        $isSelected   = ((int)$role['role_id'] === $selectedRoleId) ? ' selected' : '';
        $optionsHtml .= '<option value="' . (int)$role['role_id'] . '"' . $isSelected . '>'
                      . e($role['role_name'])
                      . '</option>';
    }
    return $optionsHtml;
};

// Fetch users and recent activity logs before rendering HTML
$users = $pdo->query('SELECT * FROM users ORDER BY full_name')->fetchAll();
$logs  = $pdo->query('
    SELECT l.*, u.full_name 
    FROM activity_logs l 
    JOIN users u USING (user_id) 
    ORDER BY log_id DESC 
    LIMIT 100
')->fetchAll();

// -------------------------------------------------------------------------
// 3. Render Administration Dashboard
// -------------------------------------------------------------------------
head('Administration');

if ($successMsg !== '') {
    echo '<p class="ok card">' . e($successMsg) . '</p>';
}
if ($errorMsg !== '') {
    echo '<p class="err">' . e($errorMsg) . '</p>';
}
?>

<!-- Card: Create New User Account -->
<form method="post" class="card">
    <?= csrf() ?>
    <input type="hidden" name="a" value="create">
    <h2>Create account</h2>

    <label>Full name
        <input name="name" required>
    </label>

    <label>Email
        <input type="email" name="email" required>
    </label>

    <label>Temporary password
        <input type="password" name="password" minlength="8" required>
    </label>

    <label>Role
        <select name="role"><?= $renderRoleOptions() ?></select>
    </label>

    <button>Create account</button>
</form>

<!-- Card: Manage Existing User Accounts -->
<div class="card">
    <h2>User accounts</h2>
    <table>
        <thead>
            <tr>
                <th>Name</th>
                <th>Email</th>
                <th>Role</th>
                <th>Password</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($users as $usr): ?>
                <tr>
                    <td><?= e($usr['full_name']) ?></td>
                    <td><?= e($usr['email']) ?></td>
                    <td>
                        <form method="post" class="row">
                            <?= csrf() ?>
                            <input type="hidden" name="a" value="role">
                            <input type="hidden" name="user_id" value="<?= (int)$usr['user_id'] ?>">
                            <select name="role"><?= $renderRoleOptions((int)$usr['role_id']) ?></select>
                            <button>Save</button>
                        </form>
                    </td>
                    <td>
                        <form method="post" class="row">
                            <?= csrf() ?>
                            <input type="hidden" name="a" value="reset">
                            <input type="hidden" name="user_id" value="<?= (int)$usr['user_id'] ?>">
                            <input type="password" name="password" minlength="8" placeholder="New password" required>
                            <button>Reset</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Card: System Activity Log -->
<div class="card">
    <h2>Activity log</h2>
    <table>
        <thead>
            <tr>
                <th>User</th>
                <th>Action</th>
                <th>Report</th>
                <th>Time</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($logs as $log): ?>
                <tr>
                    <td><?= e($log['full_name']) ?></td>
                    <td><?= e($log['action']) ?></td>
                    <td><?= $log['report_id'] ? rid($log['report_id']) : '' ?></td>
                    <td><?= e($log['timestamp']) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php foot(); ?>