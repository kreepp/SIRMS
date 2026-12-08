<?php
/**
 * DASHBOARD.PHP - Role-Based Overview & Active Incident Queue
 *
 * Purpose:
 * - System Administrator: Displays total registered users and total reports, plus a link to admin.php.
 * - General Users (Student/Faculty/Resident): Displays summary counts for their own active reports,
 *   a live SOS banner if an alert is active, a submit button, and a filterable list of their open reports.
 * - School Authority: Displays system-wide counts of unreviewed/under-review reports and a prioritized,
 *   searchable queue of all active reports requiring action.
 *
 * Security:
 * - Requires an authenticated session via need().
 * - Restricts general users to viewing only their own records via reporter_id filtering.
 * - Uses parameterized prepared statements for all status and ID search filters.
 */

require 'config.php';

// Enforce authentication for any signed-in user
need();

$currentUser = user();
$role        = $currentUser['role'];

head('Dashboard');

// -------------------------------------------------------------------------
// 1. System Administrator View (Early Exit)
// -------------------------------------------------------------------------
if ($role === 'System Administrator') {
    $totalUsers   = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $totalReports = (int)$pdo->query('SELECT COUNT(*) FROM incident_reports')->fetchColumn();
    ?>
    <div class="cards">
        <div class="stat a"><b><?= $totalUsers ?></b>Registered users</div>
        <div class="stat b"><b><?= $totalReports ?></b>Total reports</div>
    </div>
    <a class="btn" href="admin.php">Open administration</a>
    <?php
    foot();
    exit;
}

// -------------------------------------------------------------------------
// 2. Determine Scope & Sanitize Query Filters (General vs. School Authority)
// -------------------------------------------------------------------------
$isGeneralUser = in_array($role, GENERAL, true);
$detailPage    = $isGeneralUser ? 'my_reports.php' : 'manage.php';

// Validate optional status filter ('Submitted' or 'Under Review')
$statusFilter = $_GET['status'] ?? '';
if (!in_array($statusFilter, ['Submitted', 'Under Review'], true)) {
    $statusFilter = '';
}

// Strip non-numeric characters so inputs like "RPT-012" or "12" both search ID 12
$searchQuery = preg_replace('/\D/', '', $_GET['q'] ?? '');

// -------------------------------------------------------------------------
// 3. Fetch Summary Counts & Render Stat Cards / Quick Actions
// -------------------------------------------------------------------------
$countSql = "
    SELECT 
        COALESCE(SUM(status = 'Submitted'), 0) AS unreviewed_count,
        COALESCE(SUM(status = 'Under Review'), 0) AS under_review_count
    FROM incident_reports
" . ($isGeneralUser ? ' WHERE reporter_id = ?' : '');

$countStmt = $pdo->prepare($countSql);
$countStmt->execute($isGeneralUser ? [$currentUser['id']] : []);
$counts = $countStmt->fetch();
?>

<div class="cards">
    <a class="stat a" href="dashboard.php?status=Submitted#list">
        <b><?= (int)$counts['unreviewed_count'] ?></b>
        Not yet reviewed
        <small>View reports &rsaquo;</small>
    </a>
    <a class="stat b" href="dashboard.php?status=Under+Review#list">
        <b><?= (int)$counts['under_review_count'] ?></b>
        Under review
        <small>View reports &rsaquo;</small>
    </a>
</div>

<?php if ($isGeneralUser): ?>
    <a class="btn" href="submit.php">+ Submit incident report</a>

    <?php
    // Check if the current user has an active or ongoing SOS alert
    $liveSosStmt = $pdo->prepare("
        SELECT status 
        FROM emergency_alerts 
        WHERE user_id = ? 
          AND status IN ('Active', 'Responding') 
        LIMIT 1
    ");
    $liveSosStmt->execute([$currentUser['id']]);
    $liveSosStatus = $liveSosStmt->fetchColumn();
    ?>

    <?php if ($liveSosStatus): ?>
        <a class="card livesos" href="sos.php">
            Your SOS alert is live (<?= e($liveSosStatus) ?>). View status &rsaquo;
        </a>
    <?php endif; ?>
<?php endif; ?>

<?php
// -------------------------------------------------------------------------
// 4. Query Filtered Active Reports (Submitted or Under Review)
// -------------------------------------------------------------------------
$reportsSql = "
    SELECT 
        i.report_id,
        c.category_name,
        i.status,
        i.created_at,
        u.full_name
    FROM incident_reports i
    JOIN categories c ON c.category_id = i.category_id
    JOIN users u ON u.user_id = i.reporter_id
    WHERE i.status IN ('Submitted', 'Under Review')
";
$params = [];

if ($isGeneralUser) {
    $reportsSql .= ' AND i.reporter_id = ?';
    $params[]    = $currentUser['id'];
}

if ($statusFilter !== '') {
    $reportsSql .= ' AND i.status = ?';
    $params[]    = $statusFilter;
}

if ($searchQuery !== '') {
    $reportsSql .= ' AND i.report_id = ?';
    $params[]    = (int)$searchQuery;
}

// General users see newest first; School Authority sees unreviewed ('Submitted') prioritized first
$reportsSql .= $isGeneralUser
    ? ' ORDER BY i.created_at DESC'
    : " ORDER BY (i.status = 'Submitted') DESC, i.created_at DESC";

$reportsStmt = $pdo->prepare($reportsSql . ' LIMIT 100');
$reportsStmt->execute($params);
$reports = $reportsStmt->fetchAll();

/**
 * Renders a filter chip link for the reports list header.
 *
 * @param string $label Display text on the chip.
 * @param string $value Status value for the query parameter ('' for all).
 * @return string HTML anchor element.
 */
$renderFilterChip = function (string $label, string $value) use ($statusFilter): string {
    $activeClass = ($statusFilter === $value) ? ' on' : '';
    $queryString = ($value !== '') ? '?status=' . urlencode($value) : '';
    return '<a class="chip' . $activeClass . '" href="dashboard.php' . $queryString . '#list">' . e($label) . '</a>';
};

// -------------------------------------------------------------------------
// 5. Render Filterable Reports Table & History Link
// -------------------------------------------------------------------------
?>
<div class="card" id="list">
    <h2>Reports</h2>

    <div class="chips">
        <?= $renderFilterChip('All', '') ?>
        <?= $renderFilterChip('Not yet reviewed', 'Submitted') ?>
        <?= $renderFilterChip('Under review', 'Under Review') ?>
    </div>

    <form class="row" method="get" action="dashboard.php#list">
        <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
        <input type="search" name="q" placeholder="Search report ID" value="<?= e($_GET['q'] ?? '') ?>">
        <button>Search</button>
    </form>

    <?php if (!$reports): ?>
        <p class="muted">No reports match.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Report ID</th>
                    <?php if (!$isGeneralUser): ?>
                        <th>Reported by</th>
                    <?php endif; ?>
                    <th>Category</th>
                    <th>Status</th>
                    <th>Submitted</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reports as $report): ?>
                    <tr>
                        <td>
                            <a href="<?= $detailPage ?>?id=<?= (int)$report['report_id'] ?>">
                                <?= rid($report['report_id']) ?>
                            </a>
                        </td>
                        <?php if (!$isGeneralUser): ?>
                            <td><?= e($report['full_name']) ?></td>
                        <?php endif; ?>
                        <td><?= e($report['category_name']) ?></td>
                        <td><?= badge($report['status']) ?></td>
                        <td><?= e($report['created_at']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<a class="btn light" href="history.php">Report history (resolved reports and SOS alerts)</a>

<?php foot(); ?>