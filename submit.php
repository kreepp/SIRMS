<?php require 'config.php'; need(GENERAL); $u = user(); $err = []; $done = null;
$cats = $pdo->query('SELECT * FROM categories ORDER BY category_name')->fetchAll();
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
  chk();
  $cat = (int)($_POST['category'] ?? 0); $ts = strtotime($_POST['when'] ?? ''); $loc = trim($_POST['location'] ?? ''); $lat = trim($_POST['lat'] ?? ''); $lng = trim($_POST['lng'] ?? ''); $pin = $lat !== '' && $lng !== ''; $desc = trim($_POST['description'] ?? '');
  if (!in_array($cat, array_column($cats, 'category_id'))) $err[] = 'Choose an incident category.';
  if (!$ts || $ts > time() + 300) $err[] = 'Enter the date and time the incident happened (not in the future).';
  if ($pin && (!is_numeric($lat) || !is_numeric($lng) || abs($lat) > 90 || abs($lng) > 180)) $err[] = 'The pinned location is not valid. Tap the map again.';
  elseif (!$pin && $loc === '') $err[] = 'Drop a pin on the map or type where the incident happened.';
  if ($pin && $loc === '') $loc = 'Pinned on map';
  if (strlen($desc) < 10) $err[] = 'Describe what happened in at least 10 characters.';
  if (!$err) {
    try {
      $pdo->prepare('INSERT INTO incident_reports(reporter_id,category_id,incident_datetime,location,latitude,longitude,description) VALUES(?,?,?,?,?,?,?)')
          ->execute([$u['id'], $cat, date('Y-m-d H:i:s', $ts), $loc, $pin ? $lat : null, $pin ? $lng : null, $desc]);
      $done = $pdo->lastInsertId(); logit($u['id'], $done, 'Submitted incident report');
    } catch (PDOException $x) { $err[] = 'The report could not be saved. Try again.'; }
  }
}
head('Submit an incident');
if ($done) { echo '<div class="card ok">Report submitted. Your report ID is <b>' . rid($done) . '</b>. <a href="my_reports.php?id=' . $done . '">Track it</a></div>'; foot(); exit; }
foreach ($err as $m) echo '<p class="err">' . e($m) . '</p>'; ?>
<form method="post" class="card" novalidate><?= csrf() ?>
  <label>Incident category<select name="category" required><option value="">Select a category</option>
  <?php foreach ($cats as $c) echo '<option value="' . $c['category_id'] . '"' . (($_POST['category'] ?? '') == $c['category_id'] ? ' selected' : '') . '>' . e($c['category_name']) . '</option>'; ?></select></label>
  <label>Date and time of incident<input type="datetime-local" name="when" value="<?= e($_POST['when'] ?? '') ?>" required></label>
  <label>Incident location (starts at your current location; tap the map to move the pin)</label>
  <?= map_div(null, null, true) ?>
  <input type="hidden" name="lat" id="lat" value="<?= e($_POST['lat'] ?? '') ?>"><input type="hidden" name="lng" id="lng" value="<?= e($_POST['lng'] ?? '') ?>">
  <div class="row mapbar"><span id="pinstat" class="muted">Getting your location...</span></div>
  <label>Location details <span class="muted">(building or room; optional if you dropped a pin)</span><input name="location" maxlength="255" value="<?= e($_POST['location'] ?? '') ?>"></label>
  <label>Incident description<textarea name="description" rows="5" required><?= e($_POST['description'] ?? '') ?></textarea></label>
  <p class="muted">Reporter: <?= e($u['name']) ?> (<?= e($u['email']) ?>)</p>
  <button>Submit report</button>
</form>
<?php map_scripts(); foot();
