<?php
/**
 * HISTORY.PHP - Closed Incident Reports & Finished SOS Alerts Archive
 *
 * Purpose:
 * Displays a unified, reverse-chronological archive (up to 200 entries) combining
 * closed incident reports ('Resolved' or 'Dismissed') and finished SOS alerts
 * ('Resolved' or 'Cancelled'), filterable by record type ('All', 'Incident reports',
 * or 'SOS alerts').
 * - General Users (Student/Faculty/Resident): View only their own closed records.
 * - School Authority: View closed records across all users, including full responder lists.
 *
 * Security:
 * - Restricted to authenticated GENERAL and 'School Authority' roles via need().
 * - Enforces row-level ownership filtering for general users (`reporter_id` / `user_id`).
 * - Validates the `type` query filter against a strict allowlist.
 */

require 'config.php';

// Enforce authentication for general users and School Authority personnel
need(array_merge(GENERAL, ['School Authority']));

$currentUser   = user();
$isGeneralUser = in_array($currentUser['role'], GENERAL, true);
$detailPage    = $isGeneralUser ? 'my_reports.php' : 'manage.php';

// Validate optional record type filter ('reports' or 'sos')
$typeFilter = $_GET['type'] ?? '';
if (!in_array($typeFilter, ['reports', 'sos'], true)) {
    $typeFilter = '';
}

// -------------------------------------------------------------------------
// 1. Build Unified UNION ALL History Query
// -------------------------------------------------------------------------
$unionParts = [];
$params     = [];

// Branch A: Closed incident reports ('Resolved' or 'Dismissed')
if ($typeFilter !== 'sos') {
    $reportsSubquery = "
        SELECT 
            'r' AS kind,
            i.report_id AS id,
            c.category_name AS label,
            '' AS note,
            i.status,
            COALESCE(
                (SELECT MAX(h.changed_at) FROM status_history h WHERE h.report_id = i.report_id),
                i.created_at
            ) AS closed_at,
            u.full_name AS who,
            '' AS responder,
            0 AS rc
        FROM incident_reports i
        JOIN categories c ON c.category_id = i.category_id
        JOIN users u ON u.user_id = i.reporter_id
        WHERE i.status IN ('Resolved', 'Dismissed')
    ";

    if ($isGeneralUser) {
        $reportsSubquery .= ' AND i.reporter_id = ?';
        $params[]         = $currentUser['id'];
    }

    $unionParts[] = "($reportsSubquery)";
}

// Branch B: Finished SOS alerts ('Resolved' or 'Cancelled')
if ($typeFilter !== 'reports') {
    $sosSubquery = "
        SELECT 
            's' AS kind,
            a.alert_id AS id,
            a.type AS label,
            COALESCE(a.note, '') AS note,
            a.status,
            COALESCE(a.resolved_at, a.created_at) AS closed_at,
            u.full_name AS who,
            COALESCE(
                (
                    SELECT GROUP_CONCAT(u2.full_name ORDER BY ar.joined_at, ar.user_id SEPARATOR '|')
                    FROM alert_responders ar
                    JOIN users u2 ON u2.user_id = ar.user_id
                    WHERE ar.alert_id = a.alert_id
                ),
                ''
            ) AS responder,
            (SELECT COUNT(*) FROM alert_responders ar WHERE ar.alert_id = a.alert_id) AS rc
        FROM emergency_alerts a
        JOIN users u ON u.user_id = a.user_id
        WHERE a.status IN ('Resolved', 'Cancelled')
    ";

    if ($isGeneralUser) {
        $sosSubquery .= ' AND a.user_id = ?';
        $params[]     = $currentUser['id'];
    }

    $unionParts[] = "($sosSubquery)";
}

$historySql  = implode(' UNION ALL ', $unionParts) . ' ORDER BY closed_at DESC LIMIT 200';
$historyStmt = $pdo->prepare($historySql);
$historyStmt->execute($params);
$historyRows = $historyStmt->fetchAll();

// -------------------------------------------------------------------------
// 2. Prepare View Helper & Render History Table
// -------------------------------------------------------------------------

/**
 * Renders a filter chip link for the history table header.
 *
 * @param string $label Display text on the chip.
 * @param string $value Type value for the query parameter ('' for all).
 * @return string HTML anchor element.
 */
$renderFilterChip = function (string $label, string $value) use ($typeFilter): string {
    $activeClass = ($typeFilter === $value) ? ' on' : '';
    $queryString = ($value !== '') ? '?type=' . urlencode($value) : '';
    return '<a class="chip' . $activeClass . '" href="history.php' . $queryString . '">' . e($label) . '</a>';
};

head('Report history');
?>

<p class="muted">
    <?= $isGeneralUser
        ? 'Your resolved incident reports and finished SOS alerts.'
        : 'Resolved or dismissed reports and finished SOS alerts from all users.' ?>
</p>

<div class="card">
    <div class="chips">
        <?= $renderFilterChip('All', '') ?>
        <?= $renderFilterChip('Incident reports', 'reports') ?>
        <?= $renderFilterChip('SOS alerts', 'sos') ?>
    </div>

    <?php if (!$historyRows): ?>
        <p class="muted">Nothing in the history yet.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Details</th>
                    <?php if (!$isGeneralUser): ?>
                        <th>By</th>
                    <?php endif; ?>
                    <th>Status</th>
                    <th>Closed</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($historyRows as $row): ?>
                    <?php
                    // Format identifier (SOS-001 vs. clickable RPT-001 link)
                    $formattedId = ($row['kind'] === 's')
                        ? sprintf('SOS-%03d', $row['id'])
                        : '<a href="' . $detailPage . '?id=' . (int)$row['id'] . '">' . rid($row['id']) . '</a>';

                    // Build details column with category/type, responder info, and optional SOS note
                    $detailsHtml = e($row['label']);

                    if ($row['responder'] !== '') {
                        $responderText = $isGeneralUser
                            ? ((int)$row['rc'] > 1 ? 'Multiple responders' : 'Responder: ' . e($row['responder']))
                            : 'Responders:<br>' . implode('<br>', array_map('e', explode('|', $row['responder'])));

                        $detailsHtml .= '<br><span class="muted">' . $responderText . '</span>';
                    }

                    if ($row['note'] !== '') {
                        $detailsHtml .= '<br><span class="muted">' . e($row['note']) . '</span>';
                    }
                    ?>
                    <tr>
                        <td><?= $formattedId ?></td>
                        <td><?= $detailsHtml ?></td>
                        <?php if (!$isGeneralUser): ?>
                            <td><?= e($row['who']) ?></td>
                        <?php endif; ?>
                        <td><?= badge($row['status']) ?></td>
                        <td><?= e($row['closed_at']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<a class="btn light" href="dashboard.php">Back to dashboard</a>

<?php foot(); ?>