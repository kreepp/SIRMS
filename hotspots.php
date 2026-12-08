<?php
/**
 * HOTSPOTS.PHP - Active Incident Coordinates JSON Endpoint
 *
 * Purpose:
 * Returns geographic coordinates for all active incident reports ('Submitted' or
 * 'Under Review') that have a saved map pin so map.js can render campus hotspot
 * clusters. To protect reporter privacy, report IDs are masked as `0` for general
 * users and exposed only to authenticated 'School Authority' staff.
 *
 * Security:
 * - Requires an active authenticated session via need().
 * - Sets Cache-Control: no-store to ensure map clusters reflect live report statuses.
 */

require 'config.php';

// Enforce authentication for any signed-in user
need();

// Configure JSON response headers and disable browser caching
header('Content-Type: application/json');
header('Cache-Control: no-store');

$isStaff = (user()['role'] === 'School Authority');
$points  = [];

// -------------------------------------------------------------------------
// 1. Query Active Pinned Incident Reports
// -------------------------------------------------------------------------
$hotspotsQuery = "
    SELECT 
        report_id, 
        latitude, 
        longitude 
    FROM incident_reports 
    WHERE latitude IS NOT NULL 
      AND status IN ('Submitted', 'Under Review')
";

foreach ($pdo->query($hotspotsQuery) as $row) {
    $points[] = [
        (float)$row['latitude'],
        (float)$row['longitude'],
        $isStaff ? (int)$row['report_id'] : 0,
    ];
}

// -------------------------------------------------------------------------
// 2. Output JSON Payload
// -------------------------------------------------------------------------
echo json_encode([
    'staff'  => $isStaff,
    'points' => $points,
]);