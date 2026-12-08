<?php
/**
 * REGISTER.PHP - Public User Account Registration Page
 *
 * Purpose:
 * Allows new general users ('Student', 'Faculty', or 'Resident') to self-register
 * for a SIRMS account. Validates all inputs on the server, optionally enforces a
 * school email domain restriction (ALLOWED_EMAIL_DOMAIN), hashes the password,
 * creates the database user record, initializes an authenticated session, and
 * redirects immediately to home.php.
 *
 * Security:
 * - Redirects already signed-in users to home.php.
 * - Protected against CSRF on form submission via chk().
 * - Restricts selectable roles strictly to self-service general roles (blocking
 *   privileged roles like 'School Authority' or 'System Administrator').
 * - Hashes passwords with password_hash(..., PASSWORD_DEFAULT) and regenerates the
 *   session ID upon registration to prevent session fixation.
 */

require 'config.php';

// Redirect already authenticated users straight to the home page
if (user()) {
    header('Location: home.php');
    exit;
}

$errors = [];

// Fetch self-service roles permitted for public registration
$allowedRoles = $pdo->query("
    SELECT * 
    FROM roles 
    WHERE role_name IN ('Student', 'Faculty', 'Resident') 
    ORDER BY role_id
")->fetchAll();

// -------------------------------------------------------------------------
// 1. Handle Registration Form Submission
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    chk(); // Verify CSRF token

    $fullName        = trim($_POST['name'] ?? '');
    $email           = strtolower(trim($_POST['email'] ?? ''));
    $password        = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm'] ?? '';
    $selectedRoleId  = (int)($_POST['role'] ?? 0);

    // Resolve the selected role ID against the allowed public roles list
    $selectedRoleName = null;
    foreach ($allowedRoles as $roleRow) {
        if ((int)$roleRow['role_id'] === $selectedRoleId) {
            $selectedRoleName = $roleRow['role_name'];
            break;
        }
    }

    // Validate name
    if ($fullName === '' || strlen($fullName) > 100) {
        $errors[] = 'Enter your full name.';
    }

    // Validate email format, length, and optional institutional domain restriction
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
        $errors[] = 'Enter a valid email address.';
    } elseif (
        ALLOWED_EMAIL_DOMAIN !== '' &&
        substr($email, -strlen(ALLOWED_EMAIL_DOMAIN) - 1) !== '@' . ALLOWED_EMAIL_DOMAIN
    ) {
        $errors[] = 'Use your school email (@' . ALLOWED_EMAIL_DOMAIN . ').';
    }

    // Validate role selection
    if (!$selectedRoleName) {
        $errors[] = 'Choose whether you are a student, faculty member or resident.';
    }

    // Validate password length and confirmation match
    if (strlen($password) < 8) {
        $errors[] = 'The password must be at least 8 characters.';
    } elseif ($password !== $confirmPassword) {
        $errors[] = 'The passwords do not match.';
    }

    // Insert new account and auto-login if all validations pass
    if (!$errors) {
        try {
            $insertStmt = $pdo->prepare('
                INSERT INTO users (role_id, full_name, email, password_hash) 
                VALUES (?, ?, ?, ?)
            ');
            $insertStmt->execute([
                $selectedRoleId,
                $fullName,
                $email,
                password_hash($password, PASSWORD_DEFAULT),
            ]);

            $newUserId = $pdo->lastInsertId();
            session_regenerate_id(true);

            $_SESSION['u'] = [
                'id'    => $newUserId,
                'name'  => $fullName,
                'email' => $email,
                'role'  => $selectedRoleName,
            ];

            logit($newUserId, null, 'Registered account');

            header('Location: home.php');
            exit;

        } catch (PDOException $e) {
            // SQLSTATE 23000 indicates a duplicate unique key violation (email already exists)
            $errors[] = ($e->getCode() == 23000)
                ? 'That email is already registered. Try signing in.'
                : 'The account could not be created. Try again.';
        }
    }
}

// -------------------------------------------------------------------------
// 2. Render Registration Form
// -------------------------------------------------------------------------
head('');
?>

<div class="login">
    <div class="logo"><?= logo() ?></div>
    <p class="wordmark">SIRMS</p>
    <h2>Create account</h2>

    <?php foreach ($errors as $errorMsg): ?>
        <p class="err"><?= e($errorMsg) ?></p>
    <?php endforeach; ?>

    <form method="post">
        <?= csrf() ?>

        <label>Full name
            <input name="name" maxlength="100" autocomplete="name" value="<?= e($_POST['name'] ?? '') ?>" required autofocus>
        </label>

        <label>Email
            <input type="email" name="email" maxlength="100" autocomplete="username" value="<?= e($_POST['email'] ?? '') ?>" required>
        </label>

        <label>I am a
            <select name="role" required>
                <?php foreach ($allowedRoles as $roleRow): ?>
                    <option value="<?= (int)$roleRow['role_id'] ?>"<?= (($_POST['role'] ?? '') == $roleRow['role_id']) ? ' selected' : '' ?>>
                        <?= e($roleRow['role_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>Password
            <input type="password" name="password" minlength="8" autocomplete="new-password" required>
        </label>

        <label>Confirm password
            <input type="password" name="confirm" minlength="8" autocomplete="new-password" required>
        </label>

        <button>Create account</button>
    </form>

    <p class="alt muted">Already have an account? <a href="index.php">Log in</a></p>
</div>

<?php foot(); ?>