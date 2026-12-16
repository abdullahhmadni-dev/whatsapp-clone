<?php
require_once __DIR__ . '/../config/database.php';

if (empty($_SESSION['user_id'])) {
    redirect('../auth/login.php');
}

$userId = (int)$_SESSION['user_id'];

$stmt = $conn->prepare(
    "SELECT c.id, c.call_type, c.call_status, c.started_at,
            c.answered_at, c.ended_at, c.duration_seconds,
            c.caller_id,
            u.id AS other_user_id, u.username, u.display_name, u.profile_picture
     FROM calls c
     INNER JOIN call_participants mine
        ON mine.call_id = c.id AND mine.user_id = ?
     INNER JOIN call_participants theirs
        ON theirs.call_id = c.id AND theirs.user_id <> ?
     INNER JOIN users u ON u.id = theirs.user_id
     ORDER BY c.id DESC
     LIMIT 100"
);
$stmt->execute([$userId, $userId]);
$calls = $stmt->fetchAll(PDO::FETCH_ASSOC);

function historyEscape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Call history | WhatsApp Clone</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f0f2f5;font-family:Arial,sans-serif;color:#202c33}
.wrap{max-width:850px;margin:35px auto;background:#fff;border-radius:12px;overflow:hidden}
header{padding:20px 24px;background:#008069;color:#fff;display:flex;justify-content:space-between;align-items:center}
header a{color:#fff;text-decoration:none}.item{padding:17px 22px;border-bottom:1px solid #eee;display:flex;gap:14px;align-items:center}
.avatar{width:45px;height:45px;border-radius:50%;background:#d9fdd3;display:grid;place-items:center;font-weight:bold;color:#087b65}
.info{flex:1}.name{font-weight:bold}.meta{font-size:13px;color:#667781;margin-top:5px}
.kind{font-size:13px;color:#54656f}.empty{padding:35px;text-align:center;color:#667781}
</style>
</head>
<body>
<div class="wrap">
<header><h2>Call history</h2><a href="../index.php">Home</a></header>
<?php if (!$calls): ?>
<div class="empty">No calls yet.</div>
<?php else: ?>
<?php foreach ($calls as $call):
$name = $call['display_name'] ?: $call['username'];
$mine = (int)$call['caller_id'] === $userId;
$direction = $mine ? 'Outgoing' : 'Incoming';
$duration = (int)$call['duration_seconds'];
?>
<div class="item">
    <div class="avatar"><?= historyEscape(strtoupper(substr($name, 0, 1))) ?></div>
    <div class="info">
        <div class="name"><?= historyEscape($name) ?></div>
        <div class="meta">
            <?= historyEscape($direction) ?> ·
            <?= historyEscape(ucfirst($call['call_type'])) ?> ·
            <?= historyEscape(ucfirst($call['call_status'])) ?>
        </div>
    </div>
    <div class="kind">
        <?= $call['started_at'] ? historyEscape(date('d M Y, h:i A', strtotime($call['started_at']))) : '' ?>
        <?php if ($duration > 0): ?><br><?= floor($duration/60) ?>m <?= $duration%60 ?>s<?php endif; ?>
    </div>
</div>
<?php endforeach; ?>
<?php endif; ?>
</div>
</body>
</html>
