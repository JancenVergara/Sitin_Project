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
    <title>Announcements - CCS Sit-in Monitoring System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
    <style>
        body.announcements-page { background: transparent; }

        .navbar {
            position: relative;
            z-index: 1050;
        }
        .navbar .dropdown-menu {
            z-index: 1051;
        }

        .announcements-container {
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            border-radius: 10px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            padding: 30px;
            border-top: 4px solid #6a0dad;
        }

        .announcements-header {
            margin-bottom: 30px;
            border-bottom: 2px solid #e4d0f7;
            padding-bottom: 15px;
        }

        .announcements-header h1 {
            color: #6a0dad;
            font-weight: 700;
            font-size: 28px;
            margin: 0;
        }

        .announcements-header p {
            color: #666;
            font-size: 14px;
            margin: 8px 0 0 0;
        }

        .announcement-card {
            background: #f9f5ff;
            border-left: 4px solid #6a0dad;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 15px;
            transition: all 0.3s ease;
        }

        .announcement-card:hover {
            box-shadow: 0 4px 16px rgba(106, 13, 173, 0.15);
            transform: translateY(-2px);
        }

        .announcement-author {
            font-size: 12px;
            font-weight: 700;
            color: #6a0dad;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 8px;
        }

        .announcement-date {
            font-size: 11px;
            color: #999;
            margin-left: 8px;
        }

        .announcement-content {
            background: #fff;
            border-radius: 6px;
            padding: 15px;
            font-size: 13.5px;
            color: #333;
            line-height: 1.7;
            border: 1px solid #e4d0f7;
        }

        .empty-announcements {
            text-align: center;
            padding: 60px 20px;
            color: #aaa;
        }

        .empty-announcements svg {
            font-size: 60px;
            margin-bottom: 15px;
        }

        .badge-new {
            background: #dc3545;
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            padding: 3px 8px;
            border-radius: 20px;
            margin-left: 8px;
        }
    </style>
</head>
<body class="announcements-page">

<!-- Video Background -->
<video autoplay muted loop playsinline id="bgVideo">
    <source src="https://motionbgs.com/media/997/windows-colorful-waves.1920x1080.mp4" type="video/mp4">
</video>

<nav class="navbar navbar-expand-lg">
    <div class="container-fluid px-4">
        <div class="navbar-logo">
            <img src="images/ccs-logo.png" alt="CCS Logo">
        </div>
        <a class="navbar-brand" href="#">Announcements</a>
        <div class="ms-auto d-flex gap-3 align-items-center">
            <a class="nav-link" href="dashboard.php">Home</a>
            <div class="nav-item dropdown">
                <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">Community</a>
                <ul class="dropdown-menu">
                    <li><a class="dropdown-item" href="forum.php">Forum</a></li>
                    <li><a class="dropdown-item" href="announcements.php">Announcements</a></li>
                </ul>
            </div>
            <a class="nav-link" href="dashboard.php">About</a>
            <a href="editprofile.php" class="btn btn-edit-profile btn-sm">✏️ Edit Profile</a>
            <div class="nav-item dropdown">
                <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">
                    👤 <?= htmlspecialchars($student['first_name'] . ' ' . $student['last_name']) ?>
                </a>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="student_logout.php" style="color:#dc3545;font-weight:600;">🚪 Logout</a></li>
                </ul>
            </div>
        </div>
    </div>
</nav>

<div class="container-fluid px-4 mt-4 mb-5" style="position:relative;z-index:2; max-width:900px;">

    <!-- ── Announcements Header ── -->
    <div class="announcements-header">
        <h1>📢 Announcements</h1>
        <p>Stay updated with the latest news and updates from CCS</p>
    </div>

    <!-- ── Announcements List ── -->
    <?php if (empty($announcements)): ?>
        <div class="empty-announcements">
            <div>📭</div>
            <p>No announcements yet. Check back later!</p>
        </div>
    <?php else: ?>
        <?php foreach ($announcements as $index => $ann): ?>
        <div class="announcement-card">
            <div style="margin-bottom: 12px;">
                <span class="announcement-author">
                    📌 <?= htmlspecialchars($ann['author'] ?? 'CCS Admin') ?>
                </span>
                <span class="announcement-date">
                    <?= htmlspecialchars(
                        !empty($ann['created_at'])
                            ? date('M d, Y g:i a', strtotime($ann['created_at']))
                            : ''
                    ) ?>
                </span>
                <?php if ($index === 0): ?>
                <span class="badge-new">NEW</span>
                <?php endif; ?>
            </div>
            <div class="announcement-content">
                <?= nl2br(htmlspecialchars($ann['content'] ?? '')) ?>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const vid = document.getElementById('bgVideo');
    vid.play().catch(() => { vid.muted = true; vid.play(); });

</script>

</body>
</html>