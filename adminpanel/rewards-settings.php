<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/owner-guard.php';
require_once __DIR__ . '/../rewards-settings.php';

$isOwner = false;
try {
    $isOwner = isset($pdo) && $pdo instanceof PDO && vs_is_owner($pdo);
} catch (Throwable $e) {
    error_log('Rewards settings owner check failed: ' . $e->getMessage());
}
if (!$isOwner) {
    http_response_code(403);
    exit('Only the owner can change rewards settings.');
}

if (empty($_SESSION['rs_csrf'])) {
    $_SESSION['rs_csrf'] = bin2hex(random_bytes(16));
}
$message = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['rs_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Session expired. Reload the page and try again.';
    } else {
        $err = vs_rewards_settings_save($_POST);
        if ($err === null) {
            $message = 'Saved. New points use these values straight away. Points already earned do not change.';
        } else {
            $error = $err;
        }
    }
}

// read fresh from disk (the saved file may have just changed)
$s = vs_rewards_settings();
if ($message !== '') {
    $file = vs_rewards_settings_file();
    $saved = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (is_array($saved)) {
        $s['upload_cap'] = (int)($saved['upload_cap'] ?? $s['upload_cap']);
        $s['quest_bonus'] = (int)($saved['quest_bonus'] ?? $s['quest_bonus']);
        foreach ($s['quests'] as $name => $q) {
            $s['quests'][$name] = [
                'cap' => (int)($saved['quests'][$name]['cap'] ?? $q['cap']),
                'points' => (int)($saved['quests'][$name]['points'] ?? $q['points']),
            ];
        }
    }
}
$h = static function ($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$labels = ['watch' => 'Watch a video', 'like' => 'Like a video', 'comment' => 'Comment (10+ characters)'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rewards settings</title>
<style>
  body{margin:0;min-height:100vh;background:#070914;color:#f4f5ff;font-family:system-ui,-apple-system,"Segoe UI",sans-serif}
  .wrap{max-width:640px;margin:0 auto;padding:32px 18px 56px}
  a{color:#a98bff}
  h1{margin:6px 0 4px;font-size:28px}
  .sub{color:#9aa0c3;margin:0 0 20px}
  .card{border:1px solid rgba(139,111,255,.3);border-radius:18px;background:#0e1224;padding:20px 22px;margin-bottom:16px}
  .card h2{margin:0 0 12px;font-size:17px}
  .row{display:grid;grid-template-columns:1fr 110px 110px;gap:10px;align-items:center;margin-bottom:10px}
  .row.head{color:#9aa0c3;font-size:12px;text-transform:uppercase;letter-spacing:.06em}
  .row2{display:grid;grid-template-columns:1fr 110px;gap:10px;align-items:center;margin-bottom:10px}
  input[type=number]{width:100%;box-sizing:border-box;padding:9px 10px;border:1px solid rgba(139,111,255,.35);border-radius:10px;background:#141a38;color:#fff;font:inherit}
  button{padding:12px 22px;border:0;border-radius:999px;background:linear-gradient(90deg,#7b2ff7,#4a4bff);color:#fff;font:inherit;font-weight:700;cursor:pointer}
  .ok{padding:12px 14px;border:1px solid rgba(34,224,138,.4);border-radius:12px;background:rgba(34,224,138,.1);color:#7df0b8;margin-bottom:14px}
  .err{padding:12px 14px;border:1px solid rgba(255,120,120,.4);border-radius:12px;background:rgba(180,45,45,.18);color:#ffb0b0;margin-bottom:14px}
  small{color:#9aa0c3}
</style>
</head>
<body>
<main class="wrap">
  <a href="index.php">&larr; Back to dashboard</a>
  <h1>Rewards settings</h1>
  <p class="sub">Change how many points daily quests and uploads earn. Limits keep every number in a safe range.</p>
  <?php if ($message): ?><div class="ok" role="status"><?= $h($message) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="err" role="alert"><?= $h($error) ?></div><?php endif; ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= $h($_SESSION['rs_csrf']) ?>">
    <div class="card">
      <h2>Daily quests</h2>
      <div class="row head"><span>Quest</span><span>Counts per day</span><span>Points each</span></div>
      <?php foreach ($labels as $name => $label): ?>
        <div class="row">
          <label for="<?= $h($name) ?>_cap"><?= $h($label) ?></label>
          <input type="number" id="<?= $h($name) ?>_cap" name="<?= $h($name) ?>_cap" min="1" max="20" value="<?= (int)$s['quests'][$name]['cap'] ?>">
          <input type="number" name="<?= $h($name) ?>_points" min="0" max="50" value="<?= (int)$s['quests'][$name]['points'] ?>" aria-label="<?= $h($label) ?> points">
        </div>
      <?php endforeach; ?>
      <div class="row2">
        <label for="quest_bonus">Bonus for finishing every quest</label>
        <input type="number" id="quest_bonus" name="quest_bonus" min="0" max="100" value="<?= (int)$s['quest_bonus'] ?>">
      </div>
    </div>
    <div class="card">
      <h2>Uploads</h2>
      <div class="row2">
        <label for="upload_cap">Uploads that earn points per day (5 points each)</label>
        <input type="number" id="upload_cap" name="upload_cap" min="1" max="50" value="<?= (int)$s['upload_cap'] ?>">
      </div>
      <small>The 5 points per upload and the daily check-in amounts are not changed here.</small>
    </div>
    <button type="submit">Save settings</button>
  </form>
</main>
</body>
</html>
