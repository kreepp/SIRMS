<?php
/**
 * SOS.PHP - Emergency SOS Trigger, Live GPS Telemetry & Status Endpoint
 *
 * Purpose:
 * Provides general campus users (Student, Faculty, Resident) with an emergency
 * SOS interface and JSON APIs:
 * 1. Status Polling Endpoint (`GET ?status=1`): Returns JSON status, responder
 *    count, and primary responder name for `sos.js` live status updates.
 * 2. Live GPS Telemetry Endpoint (`POST a=loc`): Receives continuous device GPS
 *    coordinates (`live_lat`, `live_lng`, `live_accuracy`) while an alert is open.
 * 3. Active Alert View: Displays the open alert's status banner, live-location
 *    sharing indicator, pinned map, and a false-alarm cancellation button (`a=cancel`).
 * 4. Pre-Alert Trigger Form: Allows users to choose an emergency type, place or
 *    adjust their location pin on the map, add an optional note, confirm via modal
 *    dialog, and dispatch a new alert (`a=send`).
 *
 * Security:
 * - Restricted to authenticated GENERAL roles via need(GENERAL).
 * - Protected against CSRF on all state-changing POST actions (`loc`, `send`, `cancel`).
 * - Validates GPS coordinate bounds (`abs(lat) <= 90`, `abs(lng) <= 180`), accuracy
 *   (`0..1000` m), emergency type allowlist, and ownership (`user_id = ?`).
 */

require 'config.php';

// Enforce authentication for general user roles (Student, Faculty, Resident)
need(GENERAL);

$currentUser = user();

/** Permitted emergency categories for SOS alerts. */
const SOS_TYPES = ['Medical', 'Fire', 'Security threat', 'Accident', 'Other'];

/**
 * Builds the human-readable responder status message displayed to the sender.
 *
 * @param string      $status        Current alert status ('Active' or 'Responding').
 * @param int         $responderCount Number of assigned responders.
 * @param string|null $responderName  Full name of the first responder to join.
 * @return string
 */
function formatSosStatusText(string $status, int $responderCount, ?string $responderName): string
{
    if ($status === 'Active') {
        return 'Alert sent. Responders have been notified.';
    }

    if ($responderCount > 1) {
        return 'Multiple responders are on the way.';
    }

    return 'A responder is on the way.' . ($responderName ? ' (' . $responderName . ')' : '');
}

// -------------------------------------------------------------------------
// 1. Query User's Most Recent SOS Alert & Determine Active State
// -------------------------------------------------------------------------
$latestAlertStmt = $pdo->prepare('
    SELECT 
        a.*,
        (
            SELECT COUNT(*) 
            FROM alert_responders x 
            WHERE x.alert_id = a.alert_id
        ) AS rc,
        (
            SELECT u.full_name 
            FROM alert_responders x 
            JOIN users u ON u.user_id = x.user_id 
            WHERE x.alert_id = a.alert_id 
            ORDER BY x.joined_at, x.user_id 
            LIMIT 1
        ) AS responder
    FROM emergency_alerts a
    WHERE a.user_id = ?
    ORDER BY a.alert_id DESC
    LIMIT 1
');
$latestAlertStmt->execute([$currentUser['id']]);
$latestAlert = $latestAlertStmt->fetch();

$activeAlert = ($latestAlert && in_array($latestAlert['status'], ['Active', 'Responding'], true))
    ? $latestAlert
    : null;

// -------------------------------------------------------------------------
// 2. Handle JSON Status Polling (`GET ?status=1`)
// -------------------------------------------------------------------------
if (isset($_GET['status'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');

    echo json_encode([
        'status'    => $latestAlert['status'] ?? 'None',
        'responder' => $latestAlert['responder'] ?? null,
        'count'     => (int)($latestAlert['rc'] ?? 0),
    ]);
    exit;
}

// -------------------------------------------------------------------------
// 3. Handle POST Actions (`loc`, `send`, `cancel`)
// -------------------------------------------------------------------------
$errorMsg = '';
$flashMsg = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    chk(); // Verify CSRF token

    $action = $_POST['a'] ?? '';

    // Action A: Stream live GPS telemetry from sender's device while alert is open
    if ($action === 'loc') {
        header('Content-Type: application/json');

        $liveLat      = $_POST['lat'] ?? '';
        $liveLng      = $_POST['lng'] ?? '';
        $liveAccuracy = (int)($_POST['acc'] ?? 0);

        $isValidTelemetry = $activeAlert
            && is_numeric($liveLat)
            && is_numeric($liveLng)
            && abs((float)$liveLat) <= 90
            && abs((float)$liveLng) <= 180
            && $liveAccuracy >= 0
            && $liveAccuracy <= 1000;

        if ($isValidTelemetry) {
            $telemetryStmt = $pdo->prepare("
                UPDATE emergency_alerts 
                SET live_lat = ?, live_lng = ?, live_accuracy = ?, live_at = NOW() 
                WHERE alert_id = ? 
                  AND user_id = ? 
                  AND status IN ('Active', 'Responding')
            ");
            $telemetryStmt->execute([
                $liveLat,
                $liveLng,
                $liveAccuracy,
                $activeAlert['alert_id'],
                $currentUser['id'],
            ]);

            echo '{"ok":true}';
        } else {
            echo '{"ok":false}';
        }
        exit;
    }

    // Action B: Create and dispatch a new emergency SOS alert
    if ($action === 'send' && !$activeAlert) {
        $type = $_POST['type'] ?? '';
        $note = trim($_POST['note'] ?? '');
        $lat  = $_POST['lat'] ?? '';
        $lng  = $_POST['lng'] ?? '';

        if (!in_array($type, SOS_TYPES, true)) {
            $errorMsg = 'Choose the type of emergency.';
        } elseif (
            !is_numeric($lat) ||
            !is_numeric($lng) ||
            abs((float)$lat) > 90 ||
            abs((float)$lng) > 180
        ) {
            $errorMsg = 'Pin your location on the map first.';
        } elseif (strlen($note) > 300) {
            $errorMsg = 'Keep the note under 300 characters.';
        } else {
            try {
                $insertStmt = $pdo->prepare('
                    INSERT INTO emergency_alerts (user_id, type, note, latitude, longitude) 
                    VALUES (?, ?, ?, ?, ?)
                ');
                $insertStmt->execute([
                    $currentUser['id'],
                    $type,
                    $note !== '' ? $note : null,
                    $lat,
                    $lng,
                ]);

                $newAlertId = $pdo->lastInsertId();
                logit($currentUser['id'], null, 'SOS alert #' . $newAlertId . ' sent (' . $type . ')');

                header('Location: sos.php');
                exit;

            } catch (PDOException $e) {
                $errorMsg = 'The alert could not be sent. Call 911 or the campus emergency line now.';
            }
        }

    // Action C: Cancel an active or responding SOS alert (false alarm)
    } elseif ($action === 'cancel' && $activeAlert) {
        $cancelStmt = $pdo->prepare("
            UPDATE emergency_alerts 
            SET status = 'Cancelled', live_lat = NULL, live_lng = NULL, live_accuracy = NULL, live_at = NULL 
            WHERE alert_id = ? 
              AND user_id = ? 
              AND status IN ('Active', 'Responding')
        ");
        $cancelStmt->execute([$activeAlert['alert_id'], $currentUser['id']]);

        logit($currentUser['id'], null, 'SOS alert #' . $activeAlert['alert_id'] . ' cancelled by sender');

        $_SESSION['flash'] = 'Your alert was cancelled.';
        header('Location: sos.php');
        exit;
    }
}

// -------------------------------------------------------------------------
// 4. Render Active SOS Status Card or Pre-Alert Dispatch Form
// -------------------------------------------------------------------------
head('Emergency SOS');

if ($flashMsg !== '') {
    echo '<p class="ok card">' . e($flashMsg) . '</p>';
}
if ($errorMsg !== '') {
    echo '<p class="err">' . e($errorMsg) . '</p>';
}

if ($activeAlert): ?>

    <!-- Active Emergency SOS Status & Live Telemetry Card -->
    <div class="card sosbox">
        <p id="sosstatus" class="sosstate <?= strtolower($activeAlert['status']) ?>">
            <?= e(formatSosStatusText($activeAlert['status'], (int)$activeAlert['rc'], $activeAlert['responder'])) ?>
        </p>

        <p id="livestate" class="muted">Sharing your live location with responders. Keep this page open.</p>

        <p><b><?= e($activeAlert['type']) ?></b> &middot; sent <?= e($activeAlert['created_at']) ?></p>

        <?= map_div($activeAlert['latitude'], $activeAlert['longitude']) ?>

        <p class="muted">Stay where you are if it is safe. In a life-threatening emergency, also call 911.</p>

        <form method="post" onsubmit="return confirm('Cancel this alert? Only do this if help is no longer needed.')">
            <?= csrf() ?>
            <input type="hidden" name="a" value="cancel">
            <button class="ghost">Cancel alert (false alarm)</button>
        </form>
    </div>

<?php else: ?>

    <!-- Pre-Alert Emergency Warning & SOS Trigger Form -->
    <p class="card warnbox">
        In a life-threatening emergency, also call <b>911</b>. This button alerts the school's responders inside SIRMS.
    </p>

    <form method="post" id="sosform" class="card">
        <?= csrf() ?>
        <input type="hidden" name="a" value="send">

        <label>Type of emergency
            <select name="type" required>
                <?php foreach (SOS_TYPES as $sosType): ?>
                    <option><?= e($sosType) ?></option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>Your location is used automatically. Tap the map to move the pin if help is needed somewhere else.</label>

        <?= map_div(null, null, true) ?>
        <input type="hidden" name="lat" id="lat">
        <input type="hidden" name="lng" id="lng">

        <div class="row mapbar">
            <span id="pinstat" class="muted">Getting your location...</span>
        </div>

        <label>What is happening? <span class="muted">(optional)</span>
            <textarea name="note" maxlength="300" rows="2"></textarea>
        </label>

        <button type="button" id="sosbtn" class="sosbtn" disabled>SOS: Send emergency alert</button>
    </form>

    <!-- Confirmation Dialog (Controlled by assets/sos.js) -->
    <dialog id="confirm">
        <h2>Send emergency responders to your pinned location?</h2>
        <p class="muted">
            Use this for real emergencies only. Responders will see your name, email and pin, and while the alert is open your phone shares its live location with them. The alert is saved under your account and shows in your Recent incidents.
        </p>
        <div class="row">
            <button type="button" class="ghost" id="no">Cancel</button>
            <button type="submit" form="sosform" class="sosbtn">Yes, send help</button>
        </div>
    </dialog>

<?php endif;

map_scripts();
echo '<script src="assets/sos.js?v=23"></script>';
foot();
?>