<?php
/**
 * INDEX.PHP - User Authentication & Login Page
 *
 * Purpose:
 * Serves as the public entry point for SIRMS. Authenticated users are redirected
 * immediately to home.php. Guests are presented with a login form that validates
 * credentials against the database, initializes a secure session, logs the sign-in
 * event, and redirects to the home dashboard.
 *
 * Security:
 * - Protected against CSRF on login submission via chk().
 * - Uses parameterized SQL queries to prevent SQL injection.
 * - Verifies passwords securely with password_verify() against stored hashes.
 * - Regenerates the session ID upon login (session_regenerate_id(true)) to prevent
 *   session fixation attacks.
 */

require 'config.php';

// Redirect already authenticated users straight to the home page
if (user()) {
    header('Location: home.php');
    exit;
}

$errorMsg = '';

// -------------------------------------------------------------------------
// 1. Handle Login Form Submission
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    chk(); // Verify CSRF token

    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    // Look up user record along with their assigned role name
    $stmt = $pdo->prepare('
        SELECT u.*, r.role_name 
        FROM users u 
        JOIN roles r ON r.role_id = u.role_id 
        WHERE u.email = ?
    ');
    $stmt->execute([$email]);
    $userRecord = $stmt->fetch();

    // Verify credentials and initialize authenticated session
    if ($userRecord && password_verify($password, $userRecord['password_hash'])) {
        session_regenerate_id(true);

        $_SESSION['u'] = [
            'id'    => $userRecord['user_id'],
            'name'  => $userRecord['full_name'],
            'email' => $userRecord['email'],
            'role'  => $userRecord['role_name'],
        ];

        logit($userRecord['user_id'], null, 'Signed in');

        header('Location: home.php');
        exit;
    }

    // Use a generic error message to avoid leaking whether the email exists
    $errorMsg = 'Incorrect email or password. Try again.';
}

// -------------------------------------------------------------------------
// 2. Render Login Page
// -------------------------------------------------------------------------
head('');
?>

<div class="login">
    <div class="logo"><?= logo() ?></div>
    <p class="wordmark">SIRMS</p>
    <p class="sub">School Incident Reporting<br>Management System</p>

    <h2>Log in</h2>

    <?php if ($errorMsg !== ''): ?>
        <p class="err"><?= e($errorMsg) ?></p>
    <?php endif; ?>

    <form method="post">
        <?= csrf() ?>

        <label>Email
            <input type="email" name="email" autocomplete="username" required autofocus>
        </label>

        <label>Password
            <input type="password" name="password" autocomplete="current-password" required>
        </label>

        <p class="muted">Forgot your password? Ask your system administrator to reset it.</p>
        <p class="muted">By continuing, you agree to the school's terms of use and privacy policy.</p>

        <button>Log in</button>
    </form>

    <p class="alt muted">No account yet? <a href="register.php">Create one</a></p>
</div>

<?php foot(); ?>