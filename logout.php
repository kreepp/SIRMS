<?php
/**
 * LOGOUT.PHP - User Session Termination & Sign-Out Handler
 *
 * Purpose:
 * Logs the sign-out event in `activity_logs` if an authenticated session is active,
 * clears and destroys the PHP session, and redirects the user back to the public
 * login screen (`index.php`).
 *
 * Security:
 * - Unsets session data and clears the session cookie before destroying the session
 *   to ensure complete session termination.
 */

require 'config.php';

// -------------------------------------------------------------------------
// 1. Audit Sign-Out Event (If Signed In)
// -------------------------------------------------------------------------
$currentUser = user();
if ($currentUser) {
    logit($currentUser['id'], null, 'Signed out');
}

// -------------------------------------------------------------------------
// 2. Clear Session Data, Expire Cookie & Destroy Session
// -------------------------------------------------------------------------
$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

// -------------------------------------------------------------------------
// 3. Redirect to Login Page
// -------------------------------------------------------------------------
header('Location: index.php');
exit;