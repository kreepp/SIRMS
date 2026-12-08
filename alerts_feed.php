<?php
/**
 * ALERTS_FEED.PHP - Live SOS Alerts & Real-Time Location JSON Feed
 *
 * Purpose:
 * Returns all currently active or ongoing emergency alerts, their assigned
 * responders, and recent live GPS telemetry (if updated within the last
 * 10 minutes / 600 seconds) as a JSON payload polled by alerts.js.
 *
 * Security:
 * - Restricted strictly to authenticated 'School Authority' users via need().
 * - Sets Cache-Control: no-store to prevent browsers from serving stale data.
 */

require 'config.php';

// Enforce authentication and School Authority role access
need(['School Authority']);

// Configure JSON response headers and disable browser caching
header('Content-Type: application/json');
header('Cache-Control: no-store');

$currentUserId = (int)user()['id'];
$alerts        = [];

// -------------------------------------------------------------------------
// 1. Fetch Active and Responding Emergency Alerts (with Live GPS Telemetry)
// -------------------------------------------------------------------------
$alertsQuery = "
    SELECT 
        a.alert_id AS id,
        a.type,
        a.note,
        a.latitude AS lat,
        a.longitude AS lng,
        a.status,
        TIMESTAMPDIFF(SECOND, a.created_at, NOW()) AS ago,
        u.full_name AS name,
        u.email,
        a.live_lat,
        a.live_lng,
        a.live_accuracy,
        TIMESTAMPDIFF(SECOND, a.live_at, NOW()) AS live_age
    FROM emergency_alerts a
    JOIN users u ON u.user_id = a.user_id
    WHERE a.status IN ('Active', 'Responding')
    ORDER BY a.created_at
";

foreach ($pdo->query($alertsQuery) as $row) {
    $alertId = (int)$row['id'];

    // Include live GPS coordinates only if reported within the last 600 seconds (10 minutes)
    $hasFreshLiveLocation = (
        $row['live_lat'] !== null &&
        $row['live_age'] !== null &&
        (int)$row['live_age'] <= 600
    );

    $liveTelemetry = $hasFreshLiveLocation
        ? [
            'lat' => (float)$row['live_lat'],
            'lng' => (float)$row['live_lng'],
            'acc' => (int)$row['live_accuracy'],
            'age' => (int)$row['live_age'],
        ]
        : null;

    $alerts[$alertId] = [
        'id'         => $alertId,
        'type'       => $row['type'],
        'note'       => $row['note'],
        'lat'        => (float)$row['lat'],
        'lng'        => (float)$row['lng'],
        'status'     => $row['status'],
        'ago'        => (int)$row['ago'],
        'name'       => $row['name'],
        'email'      => $row['email'],
        'responders' => [],
        'mine'       => false,
        'live'       => $liveTelemetry,
    ];
}

// -------------------------------------------------------------------------
// 2. Attach Assigned Responders to Each Alert
// -------------------------------------------------------------------------
$respondersQuery = "
    SELECT 
        ar.alert_id,
        ar.user_id,
        u.full_name
    FROM alert_responders ar
    JOIN users u ON u.user_id = ar.user_id
    JOIN emergency_alerts a ON a.alert_id = ar.alert_id
    WHERE a.status IN ('Active', 'Responding')
    ORDER BY ar.joined_at, ar.user_id
";

foreach ($pdo->query($respondersQuery) as $row) {
    $alertId = (int)$row['alert_id'];

    if (!isset($alerts[$alertId])) {
        continue;
    }

    $isCurrentUser = ((int)$row['user_id'] === $currentUserId);

    $alerts[$alertId]['responders'][] = [
        'name' => $row['full_name'],
        'you'  => $isCurrentUser,
    ];

    if ($isCurrentUser) {
        $alerts[$alertId]['mine'] = true;
    }
}

// -------------------------------------------------------------------------
// 3. Output Indexed JSON Response
// -------------------------------------------------------------------------
echo json_encode(['alerts' => array_values($alerts)]);