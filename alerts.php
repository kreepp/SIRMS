<?php
/**
 * ALERTS.PHP - Emergency Alerts Responder Dashboard & Action Handler
 *
 * Purpose:
 * - GET: Renders the live SOS alert map and responder list container (populated dynamically by alerts.js).
 * - POST: Acts as a JSON API endpoint allowing School Authority responders to join ('respond'),
 *         close ('resolve'), or step down from ('release') active emergency alerts.
 *
 * Security:
 * - Restricted strictly to authenticated 'School Authority' users via need().
 * - Protected against CSRF on all POST mutations via chk() and window.SIRMS_T.
 */

require 'config.php';

// Enforce authentication and School Authority role access
need(['School Authority']);

$currentUser = user();

// -------------------------------------------------------------------------
// 1. Handle AJAX POST Mutations (Respond, Resolve, Release)
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    chk(); // Verify CSRF token
    header('Content-Type: application/json');

    $action   = $_POST['a'] ?? '';
    $errorMsg = '';

    // Parse comma-separated alert IDs into clean integers (capped at 50 per batch)
    $rawIds   = explode(',', $_POST['ids'] ?? '');
    $alertIds = array_slice(array_filter(array_map('intval', $rawIds)), 0, 50);

    foreach ($alertIds as $alertId) {
        if ($action === 'respond') {
            // Verify the alert is still open before joining
            $statusStmt = $pdo->prepare('SELECT status FROM emergency_alerts WHERE alert_id = ?');
            $statusStmt->execute([$alertId]);
            $currentStatus = $statusStmt->fetchColumn();

            if (!in_array($currentStatus, ['Active', 'Responding'], true)) {
                $errorMsg = 'This alert is already closed.';
                continue;
            }

            // Register this responder (ignore if already joined)
            $insertStmt = $pdo->prepare('INSERT IGNORE INTO alert_responders (alert_id, user_id) VALUES (?, ?)');
            $insertStmt->execute([$alertId, $currentUser['id']]);

            if ($insertStmt->rowCount()) {
                logit($currentUser['id'], null, "Responding to SOS alert #$alertId");
            }

            // Transition alert to 'Responding' and record the primary responder/timestamp if unset
            $updateStmt = $pdo->prepare("
                UPDATE emergency_alerts 
                SET status = 'Responding', 
                    responder_id = COALESCE(responder_id, ?), 
                    acknowledged_at = COALESCE(acknowledged_at, NOW()) 
                WHERE alert_id = ? 
                  AND status IN ('Active', 'Responding')
            ");
            $updateStmt->execute([$currentUser['id'], $alertId]);

        } elseif ($action === 'resolve') {
            // Only an assigned responder can resolve the alert; also clears live GPS telemetry
            $resolveStmt = $pdo->prepare("
                UPDATE emergency_alerts a 
                SET a.status = 'Resolved', 
                    a.resolved_at = NOW(),
                    a.live_lat = NULL,
                    a.live_lng = NULL,
                    a.live_accuracy = NULL,
                    a.live_at = NULL
                WHERE a.alert_id = ? 
                  AND a.status = 'Responding' 
                  AND EXISTS (
                      SELECT 1 
                      FROM alert_responders r 
                      WHERE r.alert_id = a.alert_id 
                        AND r.user_id = ?
                  )
            ");
            $resolveStmt->execute([$alertId, $currentUser['id']]);

            if ($resolveStmt->rowCount()) {
                logit($currentUser['id'], null, "Resolved SOS alert #$alertId");
            } else {
                $errorMsg = 'Only a responder on this alert can resolve it.';
            }

        } elseif ($action === 'release') {
            // Remove the current user from the alert's responder list
            $deleteStmt = $pdo->prepare('DELETE FROM alert_responders WHERE alert_id = ? AND user_id = ?');
            $deleteStmt->execute([$alertId, $currentUser['id']]);

            if ($deleteStmt->rowCount()) {
                // Promote the next earliest responder; if none remain, revert alert status to 'Active'
                $nextStmt = $pdo->prepare('
                    SELECT user_id 
                    FROM alert_responders 
                    WHERE alert_id = ? 
                    ORDER BY joined_at, user_id 
                    LIMIT 1
                ');
                $nextStmt->execute([$alertId]);
                $nextResponderId = $nextStmt->fetchColumn() ?: null;
                $hasResponders   = $nextResponderId ? 1 : 0;

                $revertStmt = $pdo->prepare("
                    UPDATE emergency_alerts 
                    SET responder_id = ?, 
                        status = IF(? > 0, 'Responding', 'Active'), 
                        acknowledged_at = IF(? > 0, acknowledged_at, NULL) 
                    WHERE alert_id = ? 
                      AND status IN ('Active', 'Responding')
                ");
                $revertStmt->execute([$nextResponderId, $hasResponders, $hasResponders, $alertId]);

                logit($currentUser['id'], null, "Stopped responding to SOS alert #$alertId");
            } else {
                $errorMsg = 'You are not a responder on this alert.';
            }
        }
    }

    echo json_encode($errorMsg ? ['ok' => false, 'error' => $errorMsg] : ['ok' => true]);
    exit;
}

// -------------------------------------------------------------------------
// 2. Render Live Emergency Alerts Page (GET)
// -------------------------------------------------------------------------
head('Emergency alerts');
?>

<!-- Expose CSRF token to alerts.js for background POST requests -->
<script>window.SIRMS_T = <?= json_encode($_SESSION['t'] ?? '') ?>;</script>
<?= csrf() ?>

<!-- Interactive Campus Map & Dynamic Alert List -->
<?= map_div() ?>
<div id="alertlist">
    <p class="muted">Loading alerts...</p>
</div>

<p class="muted">
    This page checks for new alerts every few seconds while it is open. Tap anywhere on the page once so your browser allows the alert sound.
</p>

<?php
map_scripts();
foot();
?>