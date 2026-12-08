<?php require 'config.php'; need(); $u = user(); $msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
  chk(); $new = $_POST['new'] ?? '';
  $h = $pdo->prepare('SELECT password_hash FROM users WHERE user_id=?'); $h->execute([$u['id']]);
  if (!password_verify($_POST['current'] ?? '', $h->fetchColumn())) $err = 'Your current password is incorrect.';
  elseif (strlen($new) < 8) $err = 'The new password must be at least 8 characters.';
  elseif ($new !== ($_POST['confirm'] ?? '')) $err = 'The new passwords do not match.';
  else { $pdo->prepare('UPDATE users SET password_hash=? WHERE user_id=?')->execute([password_hash($new, PASSWORD_DEFAULT), $u['id']]); logit($u['id'], null, 'Changed own password'); $msg = 'Password changed.'; }
}
head('Settings');
if ($msg) echo '<p class="ok card">' . e($msg) . '</p>'; if ($err) echo '<p class="err">' . e($err) . '</p>'; ?>
<div class="card"><h2>Account</h2><p><b><?= e($u['name']) ?></b><br><?= e($u['email']) ?><br><span class="muted"><?= e($u['role']) ?></span></p></div>
<form method="post" class="card"><?= csrf() ?><h2>Change password</h2>
  <label>Current password<input type="password" name="current" autocomplete="current-password" required></label>
  <label>New password<input type="password" name="new" minlength="8" autocomplete="new-password" required></label>
  <label>Confirm new password<input type="password" name="confirm" minlength="8" autocomplete="new-password" required></label>
  <button>Change password</button></form>
<a class="btn out" href="logout.php">Sign out</a>
<?php foot();
