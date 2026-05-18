<?php
session_start();
require_once __DIR__ . '/dbconfig.php';

if (!isset($_SESSION['student_id'])) {
    header('Location: login.php');
    exit;
}

$pdo = getDBConnection();

// ── Get current student info ────────────────────────────────────────────────
$stmt = $pdo->prepare("SELECT * FROM students WHERE id = ?");
$stmt->execute([$_SESSION['student_id']]);
$student = $stmt->fetch();

// ── Notification: Active sit-in ───────────────────────────────────────────────
$activeSitin = null;
if ($student) {
    try {
        $asSmt = $pdo->prepare("
            SELECT id, purpose, lab, pc_number, created_at FROM sit_in_sessions
            WHERE student_id = ? AND logged_out = 0
            ORDER BY created_at DESC LIMIT 1
        ");
        $asSmt->execute([$student['id']]);
        $activeSitin = $asSmt->fetch() ?: null;
    } catch (PDOException $e) {}
}

// ── Fetch all announcements ─────────────────────────────────────────────────
try {
    $cols     = $pdo->query("SHOW COLUMNS FROM announcements")->fetchAll(PDO::FETCH_COLUMN);
    $content  = in_array('content', $cols)  ? 'content'  : (in_array('message', $cols)  ? 'message'  : 'content');
    $author   = in_array('author', $cols)   ? 'author'   : (in_array('admin_name', $cols)? 'admin_name': "'CCS Admin'");
    $date_col = in_array('created_at', $cols)? 'created_at':(in_array('date', $cols)     ? 'date'      : 'created_at');

    $aStmt = $pdo->query("
        SELECT $author AS author, $content AS content, $date_col AS created_at
        FROM announcements
        ORDER BY $date_col DESC
        LIMIT 50
    ");
    $announcements = $aStmt->fetchAll();
} catch (PDOException $e) {
    $announcements = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Announcements — CCS Sit-in Monitoring System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
</head>
<body>

<nav class="navbar">
    <div class="navbar-inner">
        <div class="navbar-logos">
            <img src="images/ccs-logo.png" alt="CCS Logo">
            <div class="navbar-v-divider"></div>
            <img src="images/uc-logo.png" alt="UC Logo">
        </div>
        <div class="navbar-v-divider" style="margin:0 8px;"></div>
        <span class="navbar-brand-text">CCS <span class="gold-text">Sit-in</span> Monitoring</span>
        <div class="navbar-spacer"></div>
        <a href="dashboard.php" class="nav-link-item">Home</a>
        <div class="nav-item dropdown">
            <a class="nav-link-item dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">Community</a>
            <ul class="dropdown-menu">
                <li><a class="dropdown-item" href="forum.php">Forum</a></li>
                <li><a class="dropdown-item" href="announcements.php">Announcements</a></li>
            </ul>
        </div>
        <a href="editprofile.php" class="btn-nav-gold ms-1">✏️ Edit Profile</a>
        <div class="nav-item dropdown ms-1">
            <div class="nav-user-pill dropdown-toggle" role="button" data-bs-toggle="dropdown">
                <div class="nav-user-avatar"><?= strtoupper(substr($student['first_name'],0,1).substr($student['last_name'],0,1)) ?></div>
                <?= htmlspecialchars($student['first_name']) ?>
            </div>
            <ul class="dropdown-menu dropdown-menu-end">
                <?php if ($activeSitin): ?>
                    <li><a class="dropdown-item text-danger" href="#" id="logoutBtn"
                           data-bs-toggle="modal" data-bs-target="#logoutWarningModal">🚪 Logout</a></li>
                <?php else: ?>
                    <li><a class="dropdown-item text-danger" href="student_logout.php">🚪 Logout</a></li>
                <?php endif; ?>
            </ul>
        </div>
    </div>
</nav>

<div style="max-width:860px;margin:0 auto;padding:28px 24px 64px;">

    <div class="page-header">
        <h1>📢 Announcements</h1>
        <p>Stay updated with the latest news and updates from CCS</p>
    </div>

    <?php if (empty($announcements)): ?>
        <div style="text-align:center;padding:60px 20px;color:var(--text-muted);">
            <div style="font-size:40px;margin-bottom:12px;">📭</div>
            <p>No announcements yet. Check back later!</p>
        </div>
    <?php else: ?>
        <?php foreach ($announcements as $index => $ann): ?>
        <div class="ann-page-card">
            <div style="margin-bottom:10px;display:flex;align-items:center;flex-wrap:wrap;gap:4px;">
                <span class="ann-page-author">📌 <?= htmlspecialchars($ann['author'] ?? 'CCS Admin') ?></span>
                <span class="ann-page-date"><?= htmlspecialchars(!empty($ann['created_at']) ? date('M d, Y g:i a', strtotime($ann['created_at'])) : '') ?></span>
                <?php if ($index === 0): ?>
                <span class="badge-pill badge-red" style="margin-left:4px;">NEW</span>
                <?php endif; ?>
            </div>
            <div class="ann-page-body">
                <?= nl2br(htmlspecialchars($ann['content'] ?? '')) ?>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- ══ Logout Warning Modal (shown only when student is sitting in) ══ -->
<?php if ($activeSitin): ?>
<div class="modal fade" id="logoutWarningModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content" style="border-top: 4px solid var(--red); border-radius: 10px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title" style="color:var(--red); font-weight:700;">
                    ⚠️ You're Still Sitting In!
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body pt-2 pb-2" style="font-size:14px; color:var(--text-secondary); line-height:1.6;">
                <div style="background:var(--amber-bg); border-left:4px solid var(--amber); border-radius:6px; padding:10px 14px; margin-bottom:12px;">
                    🟢 <strong><?= htmlspecialchars($activeSitin['lab']) ?></strong>
                    &nbsp;·&nbsp; <?= htmlspecialchars($activeSitin['purpose']) ?><br>
                    <span style="font-size:12px; color:var(--text-muted);">
                        Started at <?= date('g:i a', strtotime($activeSitin['created_at'])) ?>
                    </span>
                </div>
                Are you sure you want to log out? You're still sitting-in.<br>
                <strong style="color:var(--red);">Once you log out, your session will be deducted.</strong>
            </div>
            <div class="modal-footer border-0 pt-0 gap-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">
                    Cancel
                </button>
                <a href="student_logout.php" class="btn btn-danger btn-sm">
                    Yes, Log Out &amp; End Session
                </a>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>