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
    <title>Community Forum - CCS Sit-in Monitoring System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
    <style>
        body.forum-page { background: transparent; }

        .navbar {
            position: relative;
            z-index: 1050;
        }
        .navbar .dropdown-menu {
            z-index: 1051;
        }

        .forum-container {
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            border-radius: 10px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            padding: 30px;
            border-top: 4px solid #6a0dad;
        }

        .forum-header {
            margin-bottom: 30px;
            border-bottom: 2px solid #e4d0f7;
            padding-bottom: 15px;
        }

        .forum-header h1 {
            color: #6a0dad;
            font-weight: 700;
            font-size: 28px;
            margin: 0;
        }

        .forum-header p {
            color: #666;
            font-size: 14px;
            margin: 8px 0 0 0;
        }

        .new-post-card {
            background: #f9f5ff;
            border-left: 4px solid #6a0dad;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 25px;
        }

        .new-post-card h5 {
            color: #1a3a6b;
            font-weight: 700;
            margin-bottom: 15px;
        }

        .post-item {
            background: #f9f5ff;
            border-left: 4px solid #6a0dad;
            border-radius: 8px;
            padding: 18px;
            margin-bottom: 15px;
            transition: all 0.3s ease;
        }

        .post-item:hover {
            box-shadow: 0 4px 16px rgba(106, 13, 173, 0.15);
            transform: translateY(-2px);
        }

        .post-title {
            font-size: 16px;
            font-weight: 700;
            color: #1a3a6b;
            margin-bottom: 8px;
            text-decoration: none;
        }

        .post-title:hover {
            color: #6a0dad;
            cursor: pointer;
        }

        .post-meta {
            font-size: 12px;
            color: #777;
            margin-bottom: 10px;
            display: flex;
            gap: 15px;
            align-items: center;
            flex-wrap: wrap;
        }

        .post-author {
            color: #6a0dad;
            font-weight: 600;
        }

        .post-content {
            color: #555;
            font-size: 13px;
            line-height: 1.6;
            margin-bottom: 10px;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .post-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 12px;
        }

        .reply-badge {
            background: #d4d4f7;
            color: #1a3a6b;
            padding: 4px 10px;
            border-radius: 20px;
            font-weight: 600;
        }

        .form-label {
            font-weight: 600;
            color: #1a3a6b;
        }

        .btn-submit-post {
            background: linear-gradient(135deg, #6a0dad 0%, #f5c518 100%);
            border: none;
            color: #fff;
            font-weight: 600;
            padding: 10px 25px;
            border-radius: 6px;
            transition: all 0.3s ease;
        }

        .btn-submit-post:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(106, 13, 173, 0.3);
            color: #fff;
        }

        .empty-forum {
            text-align: center;
            padding: 60px 20px;
            color: #aaa;
        }

        .empty-forum svg {
            font-size: 60px;
            margin-bottom: 15px;
        }

        .alert-success {
            background: #d4edda;
            color: #155724;
            border: none;
            border-radius: 8px;
        }

        .alert-danger {
            background: #f8d7da;
            color: #721c24;
            border: none;
            border-radius: 8px;
        }
    </style>
</head>
<body class="forum-page">

<!-- Video Background -->
<video autoplay muted loop playsinline id="bgVideo">
    <source src="https://motionbgs.com/media/997/windows-colorful-waves.1920x1080.mp4" type="video/mp4">
</video>

<nav class="navbar navbar-expand-lg">
    <div class="container-fluid px-4">
        <div class="navbar-logo">
            <img src="images/ccs-logo.png" alt="CCS Logo">
        </div>
        <a class="navbar-brand" href="#">Community Forum</a>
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

    <!-- ── Forum Header ── -->
    <div class="forum-header">
        <h1>💬 Community Forum</h1>
        <p>Share ideas, ask questions, and connect with your peers</p>
    </div>

    <?php if (isset($_GET['posted'])): ?>
    <div class="alert alert-success" role="alert">
        ✅ Your post has been published successfully!
    </div>
    <?php endif; ?>

    <?php if ($postError): ?>
    <div class="alert alert-danger" role="alert">
        ❌ <?= htmlspecialchars($postError) ?>
    </div>
    <?php endif; ?>

    <!-- ── New Post Form ── -->
    <div class="new-post-card">
        <h5>📝 Start a New Discussion</h5>
        <form method="POST" action="forum.php">
            <div class="mb-3">
                <label class="form-label">Title</label>
                <input type="text" class="form-control" name="forum_title" 
                       placeholder="What would you like to discuss?" required>
            </div>
            <div class="mb-3">
                <label class="form-label">Your Message</label>
                <textarea class="form-control" name="forum_content" rows="5"
                          placeholder="Share your thoughts, ask a question, or help others..." required></textarea>
            </div>
            <button type="submit" class="btn btn-submit-post">📤 Post Discussion</button>
        </form>
    </div>

    <!-- ── Forum Posts ── -->
    <div style="margin-top: 30px;">
        <h5 style="color:#6a0dad;font-weight:700;margin-bottom:20px;">📋 Recent Discussions</h5>

        <?php if (empty($forumPosts)): ?>
            <div class="empty-forum">
                <div>🚀</div>
                <p>No discussions yet. Be the first to start one!</p>
            </div>
        <?php else: ?>
            <?php foreach ($forumPosts as $post): ?>
            <div class="post-item">
                <a href="#" class="post-title"><?= htmlspecialchars($post['title']) ?></a>
                
                <div class="post-meta">
                    <span class="post-author">
                        👤 <?= htmlspecialchars($post['first_name'] . ' ' . $post['last_name']) ?>
                    </span>
                    <span><?= date('M d, Y g:i a', strtotime($post['created_at'])) ?></span>
                </div>

                <div class="post-content">
                    <?= htmlspecialchars(substr($post['content'], 0, 150)) ?>...
                </div>

                <div class="post-footer">
                    <span class="reply-badge">
                        💬 <?= $post['reply_count'] ?> <?= $post['reply_count'] == 1 ? 'reply' : 'replies' ?>
                    </span>
                    <a href="#" style="color:#6a0dad;text-decoration:none;font-weight:600;">View Discussion →</a>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const vid = document.getElementById('bgVideo');
    vid.play().catch(() => { vid.muted = true; vid.play(); });

</script>

</body>
</html>