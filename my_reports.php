<?php
/**
 * MY_REPORTS.PHP - Reporter Incident Detail & Progress Tracker
 *
 * Purpose:
 * Allows general users (Student, Faculty, Resident) to view the full details
 * of one of their own submitted incident reports—including status badge, category,
 * timestamp, location/map pin, description, and a chronological progress timeline
 * of follow-up updates from school authorities.
 *
 * Security:
 * - Restricted to authenticated GENERAL roles via need(GENERAL).
 * - Enforces ownership by querying both `report_id` and `reporter_id = $currentUser['id']`,
 *   returning HTTP 404 if the report does not exist or belongs to another user.
 */

require 'config.php';

// Enforce authentication for general user roles (Student, Faculty, Resident)
need(GENERAL);

$currentUser = user();

// Extract and validate the requested report ID
$reportId = (int)($_GET['id'] ?? 0);
if (!$reportId) {
    header('Location: dashboard.php');
    exit;
}

// -------------------------------------------------------------------------
// 1. Fetch Report Details (Restricted to Current Reporter)
// -------------------------------------------------------------------------
$reportStmt = $pdo->prepare('
    SELECT 
        i.*, 
        c.category_name 
    FROM incident_reports i 
    JOIN categories c ON c.category_id = i.category_id 
    WHERE i.report_id = ? 
      AND i.reporter_id = ?
');
$reportStmt->execute([$reportId, $currentUser['id']]);
$report = $reportStmt->fetch();

if (!$report) {
    http_response_code(404);
    exit('Report not found');
}

// -------------------------------------------------------------------------
// 2. Fetch Chronological Status & Remarks History
// -------------------------------------------------------------------------
$historyStmt = $pdo->prepare('
    SELECT 
        h.*, 
        u.full_name 
    FROM status_history h 
    JOIN users u ON u.user_id = h.changed_by 
    WHERE h.report_id = ? 
    ORDER BY h.changed_at DESC
');
$historyStmt->execute([$reportId]);
$historyEntries = $historyStmt->fetchAll();

// -------------------------------------------------------------------------
// 3. Render Report Summary & Progress Timeline
// -------------------------------------------------------------------------
head(rid($reportId));
?>

<!-- Card: Incident Report Summary -->
<div class="card">
    <p><?= badge($report['status']) ?> <?= e($report['category_name']) ?></p>

    <p>
        <b>When:</b> <?= e($report['incident_datetime']) ?><br>
        <b>Where:</b> <?= e($report['location']) ?>
    </p>

    <p><?= nl2br(e($report['description'])) ?></p>

    <?= pin_html($report) ?>
</div>

<!-- Card: Authority Review & Status Progress -->
<div class="card">
    <h2>Progress</h2>

    <?php if (!$historyEntries): ?>
        <p class="muted">Waiting for review by school authorities.</p>
    <?php else: ?>
        <?php foreach ($historyEntries as $entry): ?>
            <p>
                <?= badge($entry['new_status']) ?>
                <span class="muted"><?= e($entry['changed_at']) ?></span><br>
                <?= nl2br(e($entry['remarks'])) ?>
            </p>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<a class="btn light" href="dashboard.php">Back to dashboard</a>

<?php
map_scripts();
foot();
?>