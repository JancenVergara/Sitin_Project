<?php
session_start();
require_once __DIR__ . '/dbconfig.php';

if (!isset($_SESSION['student_id'])) {
    header('Location: login.php');
    exit;
}

$pdo = getDBConnection();

// ── Ensure forum_posts table exists ─────────────────────────────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS forum_posts (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        student_id  INT NOT NULL,
        title       VARCHAR(255) NOT NULL,
        content     LONGTEXT NOT NULL,
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
");

// ── Ensure forum_replies table exists ───────────────────────────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS forum_replies (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        post_id     INT NOT NULL,
        student_id  INT NOT NULL,
        content     LONGTEXT NOT NULL,
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (post_id) REFERENCES forum_posts(id) ON DELETE CASCADE,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        INDEX idx_post (post_id),
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
");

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

// ── Handle new post submission ──────────────────────────────────────────────
$postError = $postSuccess = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['forum_title'])) {
    $title = trim($_POST['forum_title'] ?? '');
    $content = trim($_POST['forum_content'] ?? '');
    
    if ($title && $content) {
        try {
            $pdo->prepare("INSERT INTO forum_posts (student_id, title, content) VALUES (?,?,?)")
                ->execute([$_SESSION['student_id'], $title, $content]);
            header('Location: forum.php?posted=1');
            exit;
        } catch (PDOException $e) {
            $postError = 'Error posting. Please try again.';
        }
    } else {
        $postError = 'Please fill in all fields.';
    }
}

// ── Fetch all forum posts with reply count ──────────────────────────────────
$postsStmt = $pdo->prepare("
    SELECT 
        fp.id,
        fp.title,
        fp.content,
        fp.created_at,
        fp.student_id,
        s.first_name,
        s.last_name,
        (SELECT COUNT(*) FROM forum_replies WHERE post_id = fp.id) as reply_count
    FROM forum_posts fp
    JOIN students s ON fp.student_id = s.id
    ORDER BY fp.created_at DESC
    LIMIT 50
");
$postsStmt->execute();
$forumPosts = $postsStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Community Forum — CCS Sit-in Monitoring System</title>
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
        <h1>💬 Community Forum</h1>
        <p>Share ideas, ask questions, and connect with your peers</p>
    </div>

    <?php if (isset($_GET['posted'])): ?>
    <div class="dash-alert active-sitin mb-3"><span>✅</span> Your post has been published successfully!</div>
    <?php endif; ?>
    <?php if ($postError): ?>
    <div class="dash-alert no-sessions mb-3"><span>❌</span> <?= htmlspecialchars($postError) ?></div>
    <?php endif; ?>

    <!-- New Post Form -->
    <div class="ann-page-card mb-4" style="border-left-color:var(--navy);">
        <div style="font-family:'DM Sans',sans-serif;font-size:14px;font-weight:700;color:var(--navy);margin-bottom:14px;">✏️ Start a New Discussion</div>
        <form method="POST" action="forum.php">
            <div class="form-group">
                <label class="form-label">Title</label>
                <input type="text" class="form-control" name="forum_title" placeholder="What would you like to discuss?" required>
            </div>
            <div class="form-group">
                <label class="form-label">Message</label>
                <textarea class="form-control" name="forum_content" rows="4"
                          placeholder="Share your thoughts, ask a question, or help others..." required></textarea>
            </div>
            <button type="submit" class="btn-primary-solid mt-1">📤 Post Discussion</button>
        </form>
    </div>

    <!-- Forum Posts -->
    <div style="font-family:'DM Sans',sans-serif;font-size:13px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.06em;margin-bottom:14px;">
        Recent Discussions
    </div>

    <?php if (empty($forumPosts)): ?>
        <div style="text-align:center;padding:50px 20px;color:var(--text-muted);">
            <div style="font-size:36px;margin-bottom:12px;">🚀</div>
            <p>No discussions yet. Be the first to start one!</p>
        </div>
    <?php else: ?>
        <?php foreach ($forumPosts as $post): ?>
        <div class="forum-post-card">
            <div class="forum-post-title"><?= htmlspecialchars($post['title']) ?></div>
            <div class="forum-post-meta">
                👤 <strong><?= htmlspecialchars($post['first_name'] . ' ' . $post['last_name']) ?></strong>
                &nbsp;·&nbsp; <?= date('M d, Y g:i a', strtotime($post['created_at'])) ?>
            </div>
            <div class="forum-post-excerpt">
                <?= htmlspecialchars(substr($post['content'], 0, 180)) ?><?= strlen($post['content']) > 180 ? '…' : '' ?>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;margin-top:12px;">
                <span class="forum-reply-badge">💬 <?= $post['reply_count'] ?> <?= $post['reply_count'] == 1 ? 'reply' : 'replies' ?></span>
                <a href="#" style="font-size:12.5px;font-weight:600;color:var(--navy);">View Discussion →</a>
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