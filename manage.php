<?php
/**
 * MANAGE.PHP - Incident Report Details & Status Management (School Authority)
 *
 * Purpose:
 * Allows School Authority personnel to inspect a specific incident report (including
 * reporter info, category, timestamp, location/map pin, and description) and update
 * its lifecycle status along with mandatory follow-up remarks.
 *
 * Database & Transaction Integrity:
 * - Uses a database transaction with row-level locking (`SELECT ... FOR UPDATE`)
 *   to atomically update `incident_reports`, insert an audit record into
 *   `status_history`, and log the action via `logit()`.
 *
 * Security:
 * - Restricted strictly to authenticated 'School Authority' users via need().
 * - Protected against CSRF on status updates via chk().
 */

require 'config.php';

// Enforce authentication and School Authority role access
need(['School Authority']);

$currentUser = user();
$successMsg  = '';
$errorMsg    = '';

// Extract and validate the target report ID from GET or POST
$reportId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if (!$reportId) {
    header('Location: dashboard.php');
    exit;
}

// -------------------------------------------------------------------------
// 1. Handle Status Update Submission
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $reportId) {
    chk(); // Verify CSRF token

    $newStatus = $_POST['status'] ?? '';
    $remarks   = trim($_POST['remarks'] ?? '');

    if (!in_array($newStatus, STATUSES, true)) {
        $errorMsg = 'Choose a valid status.';
    } elseif ($remarks === '') {
        $errorMsg = 'Add follow-up remarks.';
    } else {
        try {
            $pdo->beginTransaction();

            // Lock the report row to read its current status safely
            $lockStmt = $pdo->prepare('SELECT status FROM incident_reports WHERE report_id = ? FOR UPDATE');
            $lockStmt->execute([$reportId]);
            $previousStatus = $lockStmt->fetchColumn();

            if ($previousStatus === false) {
                throw new Exception('Report record missing');
            }

            // Update report status and assign to the reviewing authority
            $updateStmt = $pdo->prepare('
                UPDATE incident_reports 
                SET status = ?, assigned_to = ? 
                WHERE report_id = ?
            ');
            $updateStmt->execute([$newStatus, $currentUser['id'], $reportId]);

            // Record the transition in status_history
            $historyStmt = $pdo->prepare('
                INSERT INTO status_history (report_id, changed_by, previous_status, new_status, remarks) 
                VALUES (?, ?, ?, ?, ?)
            ');
            $historyStmt->execute([$reportId, $currentUser['id'], $previousStatus, $newStatus, $remarks]);

            // Write general activity log entry
            logit($currentUser['id'], $reportId, "Changed status from $previousStatus to $newStatus");

            $pdo->commit();
            $successMsg = 'Changes saved.';

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMsg = 'Changes could not be saved. Try again.';
        }
    }
}

// -------------------------------------------------------------------------
// 2. Fetch Full Incident Report Details
// -------------------------------------------------------------------------
$reportStmt = $pdo->prepare('
    SELECT 
        i.*, 
        c.category_name, 
        u.full_name 
    FROM incident_reports i 
    JOIN categories c ON c.category_id = i.category_id 
    JOIN users u ON u.user_id = i.reporter_id 
    WHERE i.report_id = ?
');
$reportStmt->execute([$reportId]);
$report = $reportStmt->fetch();

if (!$report) {
    http_response_code(404);
    exit('Report not found');
}

// -------------------------------------------------------------------------
// 3. Render Report Details & Status Update Form
// -------------------------------------------------------------------------
head('Incident report');

if ($successMsg !== '') {
    echo '<p class="ok card">' . e($successMsg) . '</p>';
}
if ($errorMsg !== '') {
    echo '<p class="err">' . e($errorMsg) . '</p>';
}
?>

<div class="card">
    <h2><?= rid($reportId) ?> <?= badge($report['status']) ?></h2>

    <p>
        <b>Reporter:</b> <?= e($report['full_name']) ?><br>
        <b>Category:</b> <?= e($report['category_name']) ?><br>
        <b>When:</b> <?= e($report['incident_datetime']) ?><br>
        <b>Where:</b> <?= e($report['location']) ?>
    </p>

    <p><?= nl2br(e($report['description'])) ?></p>

    <?= pin_html($report) ?>

    <form method="post">
        <?= csrf() ?>
        <input type="hidden" name="id" value="<?= $reportId ?>">

        <label>Update status
            <select name="status">
                <?php foreach (STATUSES as $statusOption): ?>
                    <option<?= ($statusOption === $report['status']) ? ' selected' : '' ?>>
                        <?= e($statusOption) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>Follow-up remarks
            <textarea name="remarks" rows="3" required></textarea>
        </label>

        <button>Save changes</button>
    </form>
</div>

<a class="btn light" href="dashboard.php">Back to dashboard</a>

<?php
map_scripts();
foot();
?>