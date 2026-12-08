<?php
/**
 * HOME.PHP - Authenticated Landing Page & Campus Incident Hotspot Map
 *
 * Purpose:
 * Serves as the primary post-login home screen for all SIRMS users. Displays a
 * personalized greeting, a full-viewport interactive campus hotspot map showing
 * active incident clusters (`hotspots.php`), and a primary role-specific
 * call-to-action button:
 * - General Users (Student, Faculty, Resident): "+ Submit Incident Report" (`submit.php`)
 * - School Authority: "View Incident Reports" (`dashboard.php`)
 * - System Administrator: "Open Administration" (`admin.php`)
 *
 * Security:
 * - Requires an active authenticated session via need().
 */

require 'config.php';

// Enforce authentication for any signed-in user
need();

// -------------------------------------------------------------------------
// 1. Extract User Context & Personalized Greeting
// -------------------------------------------------------------------------
$currentUser = user();
$role        = $currentUser['role'];
$firstName   = explode(' ', trim($currentUser['name']))[0];

// -------------------------------------------------------------------------
// 2. Render Home Map & Role-Based Primary Action
// -------------------------------------------------------------------------
head('Welcome, ' . $firstName . '!');
?>

<!-- Full-Viewport Campus Incident Hotspot Map -->
<div class="homemap">
    <?= map_div(null, null, false, true) ?>
</div>

<!-- Role-Specific Primary Call-to-Action -->
<?php if (in_array($role, GENERAL, true)): ?>
    <a class="btn" href="submit.php">+ Submit Incident Report</a>
<?php elseif ($role === 'School Authority'): ?>
    <a class="btn" href="dashboard.php">View Incident Reports</a>
<?php else: ?>
    <a class="btn" href="admin.php">Open Administration</a>
<?php endif; ?>

<?php
map_scripts();
foot();
?>