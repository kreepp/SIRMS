<?php
/**
 * CONFIG.PHP - Shared Application Bootstrap, Security & Presentation Helpers
 *
 * Purpose:
 * Loaded at the top of every page in SIRMS to initialize secure sessions, configure
 * the Manila timezone, establish the PDO MySQL connection, define global role/status
 * constants, and provide reusable helpers for security (CSRF, RBAC, escaping, audit
 * logging), navigation, interactive Leaflet maps, and the responsive HTML app shell.
 *
 * Security:
 * - Configures HttpOnly, SameSite=Lax, and conditional Secure session cookies.
 * - Uses PDO with native prepared statements (`ATTR_EMULATE_PREPARES => false`) and
 *   exception error handling.
 * - Provides `need()` for route-level authentication and role allowlists, `csrf()` /
 *   `chk()` for timing-safe CSRF token verification, and `e()` for HTML escaping.
 */

// -------------------------------------------------------------------------
// 1. Session, Timezone & Environment Configuration
// -------------------------------------------------------------------------
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

date_default_timezone_set('Asia/Manila');

require __DIR__ . '/db_credentials.php';

if (is_file(__DIR__ . '/maps_config.php')) {
    require __DIR__ . '/maps_config.php';
}

// Default campus map center coordinates and zoom level (override in maps_config.php)
defined('MAP_LAT')  or define('MAP_LAT', 7.8588);
defined('MAP_LNG')  or define('MAP_LNG', 125.0505);
defined('MAP_ZOOM') or define('MAP_ZOOM', 16);

// -------------------------------------------------------------------------
// 2. Database Connection (PDO MySQL)
// -------------------------------------------------------------------------
try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $exception) {
    http_response_code(500);
    exit('Database connection failed. Check db_credentials.php.');
}

// -------------------------------------------------------------------------
// 3. Global Application Constants
// -------------------------------------------------------------------------

/** Optional institutional email domain restriction (leave empty to allow all domains). */
const ALLOWED_EMAIL_DOMAIN = '';

/** Valid lifecycle statuses for incident reports. */
const STATUSES = ['Submitted', 'Under Review', 'Resolved', 'Dismissed'];

/** User roles classified as general campus reporters. */
const GENERAL = ['Student', 'Faculty', 'Resident'];

// -------------------------------------------------------------------------
// 4. Formatting, Authentication, CSRF & Audit Helpers
// -------------------------------------------------------------------------

/**
 * Escape a value before placing it in HTML.
 *
 * @param mixed $value
 * @return string
 */
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * Format a numeric incident report ID for display (e.g., RPT-001).
 *
 * @param int|string $number
 * @return string
 */
function rid($number): string
{
    return sprintf('RPT-%03d', (int)$number);
}

/**
 * Return the authenticated session user array, or null if signed out.
 *
 * @return array|null
 */
function user(): ?array
{
    return $_SESSION['u'] ?? null;
}

/**
 * Redirect unauthenticated users and enforce optional role allowlists.
 *
 * @param array $roles Optional list of permitted role names.
 */
function need(array $roles = []): void
{
    if (!user()) {
        header('Location: index.php');
        exit;
    }

    if ($roles && !in_array(user()['role'], $roles, true)) {
        http_response_code(403);
        exit('Access denied');
    }
}

/**
 * Render a hidden CSRF token input and ensure a token exists in the session.
 *
 * @return string HTML hidden input element.
 */
function csrf(): string
{
    $_SESSION['t'] ??= bin2hex(random_bytes(16));

    return '<input type="hidden" name="t" value="' . e($_SESSION['t']) . '">';
}

/**
 * Reject state-changing POST requests that do not contain a valid session CSRF token.
 */
function chk(): void
{
    if (!hash_equals($_SESSION['t'] ?? '', $_POST['t'] ?? '')) {
        http_response_code(400);
        exit('Invalid request');
    }
}

/**
 * Record an audited user action in `activity_logs`.
 *
 * @param int      $userId   ID of the acting user.
 * @param int|null $reportId Optional related incident report ID.
 * @param string   $action   Human-readable description of the event.
 */
function logit($userId, $reportId, string $action): void
{
    global $pdo;

    $stmt = $pdo->prepare('INSERT INTO activity_logs (user_id, report_id, action) VALUES (?, ?, ?)');
    $stmt->execute([$userId, $reportId, $action]);
}

/**
 * Render a styled status badge span.
 *
 * @param string $status
 * @return string HTML span element.
 */
function badge($status): string
{
    $class = strtolower(str_replace(' ', '-', (string)$status));

    return '<span class="badge ' . e($class) . '">' . e($status) . '</span>';
}

// -------------------------------------------------------------------------
// 5. Icons, Branding & Role-Aware Navigation Helpers
// -------------------------------------------------------------------------

/**
 * Return the inline SVG markup for a named navigation icon.
 *
 * @param string $name Icon key name.
 * @return string SVG HTML string.
 */
function ico(string $name): string
{
    $paths = [
        'home'   => 'M3 11l9-8 9 8v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z',
        'add'    => 'M12 5v14M5 12h14',
        'list'   => 'M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01',
        'out'    => 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9',
        'users'  => 'M17 21v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2M10 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M21 21v-2a4 4 0 0 0-3-3.9',
        'back'   => 'M15 18l-6-6 6-6',
        'warn'   => 'M12 3l10 18H2zM12 10v5M12 18h.01',
        'chart'  => 'M21 12A9 9 0 1 1 12 3v9zM15 3.5A9 9 0 0 1 20.5 9H15z',
        'user'   => 'M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8',
        'shield' => 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6zM9 12l2 2 4-4',
    ];

    $path = $paths[$name] ?? '';

    return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="' . e($path) . '"/></svg>';
}

/**
 * Render the application logo image tag.
 *
 * @return string HTML img element.
 */
function logo(): string
{
    return '<img class="logoimg" src="assets/logo.png?v=15" alt="" width="256" height="256">';
}

/**
 * Build role-aware navigation menu entries: [href, label, icon, optionalClass].
 *
 * @return array<int, array<int, string>>
 */
function navitems(): array
{
    $sessionUser = user();
    if (!$sessionUser) {
        return [];
    }

    $role = $sessionUser['role'];

    if (in_array($role, GENERAL, true)) {
        $primary = ['sos.php', 'SOS', 'warn', 'sos'];
    } elseif ($role === 'School Authority') {
        $primary = ['alerts.php', 'Alerts', 'warn', 'sos'];
    } else {
        $primary = ['admin.php', 'Admin', 'users'];
    }

    $items = [
        $primary,
        ['home.php', 'Home', 'home'],
        ['dashboard.php', 'Dashboard', 'chart'],
    ];

    if (in_array($role, GENERAL, true) || $role === 'School Authority') {
        $items[] = ['history.php', 'Report history', 'list', 'desk'];
    }

    $items[] = ['settings.php', 'Settings', 'user'];

    return $items;
}

/**
 * Render navigation anchor links for the desktop sidebar and mobile bottom tabs.
 *
 * @return string HTML anchor elements.
 */
function navlinks(): string
{
    $currentScript = basename($_SERVER['SCRIPT_NAME']);
    $output        = '';

    foreach (navitems() as $link) {
        $classes  = ($currentScript === $link[0] ? 'on ' : '') . ($link[3] ?? '');
        $output  .= '<a href="' . e($link[0]) . '" class="' . e(trim($classes)) . '">'
                  . ico($link[2]) . '<span>' . e($link[1]) . '</span>'
                  . '</a>';
    }

    return $output;
}

// -------------------------------------------------------------------------
// 6. Interactive Map Container & Script Helpers
// -------------------------------------------------------------------------

/**
 * Render a configurable Leaflet map container and increment the page map counter.
 *
 * @param float|string|null $lat  Initial marker latitude.
 * @param float|string|null $lng  Initial marker longitude.
 * @param bool              $edit Whether the pin is user-editable (submit/sos).
 * @param bool              $hot  Whether to render campus incident hotspot clusters.
 * @return string HTML div element.
 */
function map_div($lat = null, $lng = null, bool $edit = false, bool $hot = false): string
{
    $GLOBALS['maps'] = ($GLOBALS['maps'] ?? 0) + 1;

    return '<div class="pinmap"'
         . ' data-clat="' . e(MAP_LAT) . '"'
         . ' data-clng="' . e(MAP_LNG) . '"'
         . ' data-zoom="' . e(MAP_ZOOM) . '"'
         . ' data-lat="' . e($lat) . '"'
         . ' data-lng="' . e($lng) . '"'
         . ($edit ? ' data-edit="1"' : '')
         . ($hot ? ' data-hot="1"' : '')
         . '></div>';
}

/**
 * Render a saved coordinate map preview and external Google Maps link.
 *
 * @param array $report Report row containing nullable `latitude` and `longitude`.
 * @return string HTML markup or empty string if unpinned.
 */
function pin_html(array $report): string
{
    if ($report['latitude'] === null) {
        return '';
    }

    $latitude  = e($report['latitude']);
    $longitude = e($report['longitude']);

    return map_div($report['latitude'], $report['longitude'])
         . '<p><a href="https://www.google.com/maps?q=' . $latitude . ',' . $longitude
         . '" target="_blank" rel="noopener">Open in Google Maps</a></p>';
}

/**
 * Output Leaflet CSS/JS and map.js only if at least one map was rendered on the page.
 */
function map_scripts(): void
{
    if (empty($GLOBALS['maps'])) {
        return;
    }

    echo '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">'
       . '<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>'
       . '<script src="assets/map.js?v=21"></script>';
}

// -------------------------------------------------------------------------
// 7. Responsive Document Shell (Header & Footer)
// -------------------------------------------------------------------------

/**
 * Render the HTML document header, metadata, and signed-in sidebar/top bar.
 *
 * @param string $title Page heading (pass empty string '' on guest auth screens).
 */
function head(string $title): void
{
    $sessionUser   = user();
    $currentScript = basename($_SERVER['SCRIPT_NAME']);

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . '<meta name="theme-color" content="#6a4dff">'
       . '<title>' . e($title ?: 'Sign in') . ' | SIRMS</title>'
       . '<link rel="icon" type="image/png" href="assets/logo.png?v=15">'
       . '<link rel="stylesheet" href="assets/style.css?v=23"></head>'
       . '<body class="' . ($sessionUser ? 'app' : 'guest') . '">';

    if ($sessionUser) {
        // Desktop fixed navigation sidebar
        echo '<aside class="side">'
           . '<div class="brand">' . logo() . 'SIRMS</div>'
           . '<nav>' . navlinks() . '</nav>'
           . '<div class="who"><b>' . e($sessionUser['name']) . '</b>' . e($sessionUser['role']) . '</div>'
           . '</aside>';

        // Mobile sticky top bar with conditional back button
        $backLink = ($currentScript !== 'home.php')
            ? '<a class="back" href="home.php" aria-label="Back to home">' . ico('back') . '</a>'
            : '<span></span>';

        echo '<div class="top">' . $backLink . '<span class="brand">' . logo() . 'SIRMS</span></div>';
    }

    echo '<main>' . ($title !== '' ? '<h1>' . e($title) . '</h1>' : '');
}

/**
 * Close the main container, render mobile bottom tabs, and load role-specific scripts.
 */
function foot(): void
{
    echo '</main>';

    if (user()) {
        echo '<nav class="tabs">' . navlinks() . '</nav>';
    }

    if ((user()['role'] ?? '') === 'School Authority') {
        echo '<script src="assets/alerts.js?v=23"></script>';
    }

    // Ensure any legacy service workers are unregistered so live feeds stay fresh
    echo '<script>if("serviceWorker"in navigator)navigator.serviceWorker.getRegistrations().then(function(r){r.forEach(function(x){x.unregister()})})</script>'
       . '</body></html>';
}