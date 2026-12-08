<?php
/**
 * SETTINGS.PHP - User Account Profile & Password Management
 *
 * Purpose:
 * Displays the authenticated user's profile summary (name, email, and role),
 * provides a self-service password change form, and includes a sign-out button.
 *
 * Security:
 * - Requires an active authenticated session via need().
 * - Protected against CSRF on password change submissions via chk().
 * - Verifies the user's current password hash via password_verify() before
 *   updating `password_hash` and logs the change via logit().
 */

require 'config.php';

// Enforce authentication for any signed-in user
need();

$currentUser = user();
$successMsg  = '';
$errorMsg    = '';

// -------------------------------------------------------------------------
// 1. Handle Password Change Form Submission
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    chk(); // Verify CSRF token

    $currentPassword = $_POST['current'] ?? '';
    $newPassword     = $_POST['new'] ?? '';
    $confirmPassword = $_POST['confirm'] ?? '';

    // Fetch current stored password hash for verification
    $hashStmt = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = ?');
    $hashStmt->execute([$currentUser['id']]);
    $storedHash = (string)$hashStmt->fetchColumn();

    if (!password_verify($currentPassword, $storedHash)) {
        $errorMsg = 'Your current password is incorrect.';
    } elseif (strlen($newPassword) < 8) {
        $errorMsg = 'The new password must be at least 8 characters.';
    } elseif ($newPassword !== $confirmPassword) {
        $errorMsg = 'The new passwords do not match.';
    } else {
        $updateStmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
        $updateStmt->execute([
            password_hash($newPassword, PASSWORD_DEFAULT),
            $currentUser['id'],
        ]);

        logit($currentUser['id'], null, 'Changed own password');
        $successMsg = 'Password changed.';
    }
}

// -------------------------------------------------------------------------
// 2. Render Account Settings Page
// -------------------------------------------------------------------------
head('Settings');

if ($successMsg !== '') {
    echo '<p class="ok card">' . e($successMsg) . '</p>';
}
if ($errorMsg !== '') {
    echo '<p class="err">' . e($errorMsg) . '</p>';
}
?>

<!-- Card: Account Details -->
<div class="card">
    <h2>Account</h2>
    <p>
        <b><?= e($currentUser['name']) ?></b><br>
        <?= e($currentUser['email']) ?><br>
        <span class="muted"><?= e($currentUser['role']) ?></span>
    </p>
</div>

<!-- Card: Change Password Form -->
<form method="post" class="card">
    <?= csrf() ?>
    <h2>Change password</h2>

    <label>Current password
        <input type="password" name="current" autocomplete="current-password" required>
    </label>

    <label>New password
        <input type="password" name="new" minlength="8" autocomplete="new-password" required>
    </label>

    <label>Confirm new password
        <input type="password" name="confirm" minlength="8" autocomplete="new-password" required>
    </label>

    <button>Change password</button>
</form>

<a class="btn out" href="logout.php">Sign out</a>

<?php foot(); ?>