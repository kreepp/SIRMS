<?php
/**
 * SUBMIT.PHP - Incident Report Submission Form & Handler
 *
 * Purpose:
 * Allows general campus users ('Student', 'Faculty', 'Resident') to submit a new
 * incident report with an incident category, occurrence date/time, interactive
 * Leaflet map pin and/or written location description, and detailed narrative.
 * Upon successful submission, displays the formatted report ID (`RPT-001`) with a
 * direct tracking link to `my_reports.php`.
 *
 * Security:
 * - Restricted to authenticated GENERAL roles via need(GENERAL).
 * - Protected against CSRF on form submission via chk().
 * - Validates category ID against database records, timestamp against future
 *   dates (allowing a 5-minute clock-skew buffer), GPS coordinate bounds, and
 *   minimum description length.
 * - Uses prepared SQL statements and logs the submission in `activity_logs`.
 */

require 'config.php';

// Enforce authentication for general user roles (Student, Faculty, Resident)
need(GENERAL);

$currentUser     = user();
$errors          = [];
$createdReportId = null;

// Fetch available incident categories for the dropdown menu
$categories = $pdo->query('SELECT * FROM categories ORDER BY category_name')->fetchAll();

// -------------------------------------------------------------------------
// 1. Handle Incident Report Form Submission
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    chk(); // Verify CSRF token

    $categoryId  = (int)($_POST['category'] ?? 0);
    $incidentTs  = strtotime($_POST['when'] ?? '');
    $location    = trim($_POST['location'] ?? '');
    $latitude    = trim($_POST['lat'] ?? '');
    $longitude   = trim($_POST['lng'] ?? '');
    $hasPin      = ($latitude !== '' && $longitude !== '');
    $description = trim($_POST['description'] ?? '');

    // Validate category selection against fetched category IDs
    $validCategoryIds = array_map('intval', array_column($categories, 'category_id'));
    if (!in_array($categoryId, $validCategoryIds, true)) {
        $errors[] = 'Choose an incident category.';
    }

    // Validate occurrence timestamp (disallow timestamps more than 5 minutes in the future)
    if (!$incidentTs || $incidentTs > time() + 300) {
        $errors[] = 'Enter the date and time the incident happened (not in the future).';
    }

    // Validate map pin coordinates and/or text location requirement
    if (
        $hasPin &&
        (!is_numeric($latitude) || !is_numeric($longitude) || abs((float)$latitude) > 90 || abs((float)$longitude) > 180)
    ) {
        $errors[] = 'The pinned location is not valid. Tap the map again.';
    } elseif (!$hasPin && $location === '') {
        $errors[] = 'Drop a pin on the map or type where the incident happened.';
    }

    // Default location text when a map pin is provided without written details
    if ($hasPin && $location === '') {
        $location = 'Pinned on map';
    }

    // Validate minimum narrative length
    if (strlen($description) < 10) {
        $errors[] = 'Describe what happened in at least 10 characters.';
    }

    // Persist report and write audit log entry if validation succeeds
    if (!$errors) {
        try {
            $insertStmt = $pdo->prepare('
                INSERT INTO incident_reports (
                    reporter_id, 
                    category_id, 
                    incident_datetime, 
                    location, 
                    latitude, 
                    longitude, 
                    description
                ) VALUES (?, ?, ?, ?, ?, ?, ?)
            ');
            $insertStmt->execute([
                $currentUser['id'],
                $categoryId,
                date('Y-m-d H:i:s', $incidentTs),
                $location,
                $hasPin ? $latitude : null,
                $hasPin ? $longitude : null,
                $description,
            ]);

            $createdReportId = $pdo->lastInsertId();
            logit($currentUser['id'], $createdReportId, 'Submitted incident report');

        } catch (PDOException $e) {
            $errors[] = 'The report could not be saved. Try again.';
        }
    }
}

// -------------------------------------------------------------------------
// 2. Render Confirmation Banner or Incident Submission Form
// -------------------------------------------------------------------------
head('Submit an incident');

if ($createdReportId): ?>
    <div class="card ok">
        Report submitted. Your report ID is <b><?= rid($createdReportId) ?></b>.
        <a href="my_reports.php?id=<?= (int)$createdReportId ?>">Track it</a>
    </div>
    <?php foot(); exit; ?>
<?php endif; ?>

<?php foreach ($errors as $errorMsg): ?>
    <p class="err"><?= e($errorMsg) ?></p>
<?php endforeach; ?>

<form method="post" class="card" novalidate>
    <?= csrf() ?>

    <label>Incident category
        <select name="category" required>
            <option value="">Select a category</option>
            <?php foreach ($categories as $category): ?>
                <option value="<?= (int)$category['category_id'] ?>"<?= (($_POST['category'] ?? '') == $category['category_id']) ? ' selected' : '' ?>>
                    <?= e($category['category_name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <label>Date and time of incident
        <input type="datetime-local" name="when" value="<?= e($_POST['when'] ?? '') ?>" required>
    </label>

    <label>Incident location (starts at your current location; tap the map to move the pin)</label>
    <?= map_div(null, null, true) ?>
    <input type="hidden" name="lat" id="lat" value="<?= e($_POST['lat'] ?? '') ?>">
    <input type="hidden" name="lng" id="lng" value="<?= e($_POST['lng'] ?? '') ?>">

    <div class="row mapbar">
        <span id="pinstat" class="muted">Getting your location...</span>
    </div>

    <label>Location details <span class="muted">(building or room; optional if you dropped a pin)</span>
        <input name="location" maxlength="255" value="<?= e($_POST['location'] ?? '') ?>">
    </label>

    <label>Incident description
        <textarea name="description" rows="5" required><?= e($_POST['description'] ?? '') ?></textarea>
    </label>

    <p class="muted">Reporter: <?= e($currentUser['name']) ?> (<?= e($currentUser['email']) ?>)</p>

    <button>Submit report</button>
</form>

<?php
map_scripts();
foot();
?>