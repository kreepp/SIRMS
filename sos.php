<?php require 'config.php'; need(GENERAL); $u = user();
const SOS_TYPES = ['Medical', 'Fire', 'Security threat', 'Accident', 'Other'];
function sos_text($status, $count, $name) {   // what the student reads about their alert
  if ($status == 'Active') return 'Alert sent. Responders have been notified.';
  return $count > 1 ? 'Multiple responders are on the way.' : 'A responder is on the way.' . ($name ? ' (' . $name . ')' : '');
}
$q = $pdo->prepare('SELECT a.*, (SELECT COUNT(*) FROM alert_responders x WHERE x.alert_id=a.alert_id) rc, (SELECT u.full_name FROM alert_responders x JOIN users u ON u.user_id=x.user_id WHERE x.alert_id=a.alert_id ORDER BY x.joined_at, x.user_id LIMIT 1) responder FROM emergency_alerts a WHERE a.user_id=? ORDER BY a.alert_id DESC LIMIT 1');
$q->execute([$u['id']]); $last = $q->fetch();
$live = ($last && in_array($last['status'], ['Active', 'Responding'])) ? $last : null;
if (isset($_GET['status'])) { header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode(['status' => $last['status'] ?? 'None', 'responder' => $last['responder'] ?? null, 'count' => (int)($last['rc'] ?? 0)]); exit; }
$err = ''; $flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
  chk(); $a = $_POST['a'] ?? '';
  if ($a == 'loc') {   // live location sent by the student's phone while the alert is open
    header('Content-Type: application/json');
    $lat = $_POST['lat'] ?? ''; $lng = $_POST['lng'] ?? ''; $acc = (int)($_POST['acc'] ?? 0);
    if ($live && is_numeric($lat) && is_numeric($lng) && abs($lat) <= 90 && abs($lng) <= 180 && $acc >= 0 && $acc <= 1000) {
      $pdo->prepare("UPDATE emergency_alerts SET live_lat=?, live_lng=?, live_accuracy=?, live_at=NOW() WHERE alert_id=? AND user_id=? AND status IN ('Active','Responding')")->execute([$lat, $lng, $acc, $live['alert_id'], $u['id']]);
      echo '{"ok":true}';
    } else echo '{"ok":false}';
    exit;
  }
  if ($a == 'send' && !$live) {
    $type = $_POST['type'] ?? ''; $note = trim($_POST['note'] ?? ''); $lat = $_POST['lat'] ?? ''; $lng = $_POST['lng'] ?? '';
    if (!in_array($type, SOS_TYPES)) $err = 'Choose the type of emergency.';
    elseif (!is_numeric($lat) || !is_numeric($lng) || abs($lat) > 90 || abs($lng) > 180) $err = 'Pin your location on the map first.';
    elseif (strlen($note) > 300) $err = 'Keep the note under 300 characters.';
    else {
      try {
        $pdo->prepare('INSERT INTO emergency_alerts(user_id,type,note,latitude,longitude) VALUES(?,?,?,?,?)')->execute([$u['id'], $type, $note ?: null, $lat, $lng]);
        logit($u['id'], null, 'SOS alert #' . $pdo->lastInsertId() . ' sent (' . $type . ')');
        header('Location: sos.php'); exit;
      } catch (PDOException $x) { $err = 'The alert could not be sent. Call 911 or the campus emergency line now.'; }
    }
  } elseif ($a == 'cancel' && $live) {
    $pdo->prepare("UPDATE emergency_alerts SET status='Cancelled', live_lat=NULL, live_lng=NULL, live_accuracy=NULL, live_at=NULL WHERE alert_id=? AND user_id=? AND status IN ('Active','Responding')")->execute([$live['alert_id'], $u['id']]);
    logit($u['id'], null, 'SOS alert #' . $live['alert_id'] . ' cancelled by sender');
    $_SESSION['flash'] = 'Your alert was cancelled.'; header('Location: sos.php'); exit;
  }
}
head('Emergency SOS');
if ($flash) echo '<p class="ok card">' . e($flash) . '</p>'; if ($err) echo '<p class="err">' . e($err) . '</p>';
if ($live) { ?>
<div class="card sosbox"><p id="sosstatus" class="sosstate <?= strtolower($live['status']) ?>"><?= e(sos_text($live['status'], (int)$live['rc'], $live['responder'])) ?></p>
  <p id="livestate" class="muted">Sharing your live location with responders. Keep this page open.</p>
  <p><b><?= e($live['type']) ?></b> &middot; sent <?= e($live['created_at']) ?></p>
  <?= map_div($live['latitude'], $live['longitude']) ?>
  <p class="muted">Stay where you are if it is safe. In a life-threatening emergency, also call 911.</p>
  <form method="post" onsubmit="return confirm('Cancel this alert? Only do this if help is no longer needed.')"><?= csrf() ?><input type="hidden" name="a" value="cancel"><button class="ghost">Cancel alert (false alarm)</button></form></div>
<?php } else { ?>
<p class="card warnbox">In a life-threatening emergency, also call <b>911</b>. This button alerts the school's responders inside SIRMS.</p>
<form method="post" id="sosform" class="card"><?= csrf() ?><input type="hidden" name="a" value="send">
  <label>Type of emergency<select name="type" required><?php foreach (SOS_TYPES as $t) echo '<option>' . e($t) . '</option>'; ?></select></label>
  <label>Your location is used automatically. Tap the map to move the pin if help is needed somewhere else.</label>
  <?= map_div(null, null, true) ?>
  <input type="hidden" name="lat" id="lat"><input type="hidden" name="lng" id="lng">
  <div class="row mapbar"><span id="pinstat" class="muted">Getting your location...</span></div>
  <label>What is happening? <span class="muted">(optional)</span><textarea name="note" maxlength="300" rows="2"></textarea></label>
  <button type="button" id="sosbtn" class="sosbtn" disabled>SOS: Send emergency alert</button>
</form>
<dialog id="confirm"><h2>Send emergency responders to your pinned location?</h2>
  <p class="muted">Use this for real emergencies only. Responders will see your name, email and pin, and while the alert is open your phone shares its live location with them. The alert is saved under your account and shows in your Recent incidents.</p>
  <div class="row"><button type="button" class="ghost" id="no">Cancel</button><button type="submit" form="sosform" class="sosbtn">Yes, send help</button></div></dialog>
<?php }
map_scripts(); echo '<script src="assets/sos.js?v=23"></script>'; foot();
