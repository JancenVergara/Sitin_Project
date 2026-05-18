<?php
session_start();
require_once __DIR__ . '/dbconfig.php';

if (!isset($_SESSION['student_id'])) {
    header('Location: login.php');
    exit;
}

$pdo     = getDBConnection();
$stmt    = $pdo->prepare("SELECT * FROM students WHERE id = ?");
$stmt->execute([$_SESSION['student_id']]);
$student = $stmt->fetch();

// ── Avatar helpers ────────────────────────────────────────────────────────────
$hasPicture = !empty($student['profile_picture'])
              && file_exists(__DIR__ . '/' . $student['profile_picture']);
$avatarSrc  = $hasPicture
              ? htmlspecialchars($student['profile_picture']) . '?v=' . time()
              : '';
$initials   = strtoupper(
                  substr($student['first_name'] ?? '', 0, 1) .
                  substr($student['last_name']  ?? '', 0, 1)
              );

// ── Year level suffix ─────────────────────────────────────────────────────────
$level  = (int)($student['course_level'] ?? 0);
$suffix = match($level) { 1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th' };

// ── Fetch announcements ───────────────────────────────────────────────────────
$announcements = [];
try {
    $cols     = $pdo->query("SHOW COLUMNS FROM announcements")->fetchAll(PDO::FETCH_COLUMN);
    $content  = in_array('content', $cols)  ? 'content'  : (in_array('message', $cols)  ? 'message'  : 'content');
    $author   = in_array('author', $cols)   ? 'author'   : (in_array('admin_name', $cols)? 'admin_name': "'CCS Admin'");
    $date_col = in_array('created_at', $cols)? 'created_at':(in_array('date', $cols)     ? 'date'      : 'created_at');

    $aStmt = $pdo->query("
        SELECT $author AS author, $content AS content, $date_col AS created_at
        FROM announcements
        ORDER BY $date_col DESC
        LIMIT 10
    ");
    $announcements = $aStmt->fetchAll();
} catch (PDOException $e) {
    $announcements = [
        [
            'author'     => 'CCS Admin',
            'created_at' => '2026-02-11',
            'content'    => '',
        ],
        [
            'author'     => 'CCS Admin',
            'created_at' => '2024-05-08',
            'content'    => 'Important Announcement We are excited to announce the launch of our new website! 🎉 Explore our latest products and services now!',
        ],
    ];
}
// ── Ensure reservations table exists ─────────────────────────────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS reservations (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        student_id  INT NOT NULL,
        lab         VARCHAR(20)  NOT NULL,
        purpose     VARCHAR(100) NOT NULL,
        reserved_at DATETIME     NOT NULL,
        status      ENUM('pending','approved','cancelled') NOT NULL DEFAULT 'pending',
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at  TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
");
// ── Ensure updated_at column exists on older installs ────────────────────────
try {
    $pdo->exec("ALTER TABLE reservations ADD COLUMN updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP");
} catch (PDOException $e) { /* already exists */ }
// ── Ensure pc_number column exists on reservations ────────────────────────────
try {
    $pdo->exec("ALTER TABLE reservations ADD COLUMN pc_number TINYINT UNSIGNED NULL DEFAULT NULL");
} catch (PDOException $e) { /* already exists */ }

// ── Ensure reservation_id column exists on sit_in_sessions ───────────────────
// Links a sit-in to the approved reservation that created it
try {
    $pdo->exec("ALTER TABLE sit_in_sessions ADD COLUMN reservation_id INT NULL DEFAULT NULL");
} catch (PDOException $e) { /* already exists */ }

// ── Ensure pc_number column exists on sit_in_sessions ────────────────────────
try {
    $pdo->exec("ALTER TABLE sit_in_sessions ADD COLUMN pc_number TINYINT UNSIGNED NULL DEFAULT NULL");
} catch (PDOException $e) { /* already exists */ }

// ── Ensure points column exists on students ──────────────────────────────────
try {
    $pdo->exec("ALTER TABLE students ADD COLUMN points INT NOT NULL DEFAULT 0");
} catch (PDOException $e) { /* already exists */ }

// ── Handle Reservation Check-In (student checks in on an approved reservation) ─
$checkin_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['checkin_reservation_id'])) {
    $resId  = (int)$_POST['checkin_reservation_id'];
    $studId = (int)$_SESSION['student_id'];

    // Verify this reservation belongs to this student and is approved
    $resCheck = $pdo->prepare("
        SELECT id, lab, purpose, reserved_at, pc_number
        FROM   reservations
        WHERE  id = ? AND student_id = ? AND status = 'approved'
        LIMIT  1
    ");
    $resCheck->execute([$resId, $studId]);
    $resRow = $resCheck->fetch();

    if (!$resRow) {
        $checkin_error = 'This reservation cannot be used for check-in.';
    } else {
        $pc_num = !empty($resRow['pc_number']) ? (int)$resRow['pc_number'] : null;
        // Check not already sitting in
        $alreadyIn = (int)$pdo->prepare("
            SELECT active_sitin FROM students WHERE id = ?
        ")->execute([$studId]) ? $pdo->query("SELECT active_sitin FROM students WHERE id=$studId")->fetchColumn() : 0;

        // Re-fetch active_sitin properly
        $activeCheck = $pdo->prepare("SELECT active_sitin, remaining_sessions FROM students WHERE id = ? LIMIT 1");
        $activeCheck->execute([$studId]);
        $activeRow = $activeCheck->fetch();
        $alreadyIn = (int)($activeRow['active_sitin'] ?? 0);
        $remSess   = (int)($activeRow['remaining_sessions'] ?? 0);

        if ($alreadyIn) {
            // Already sitting in — delete this reservation to prevent future double check-in
            $pdo->prepare("DELETE FROM reservations WHERE id = ? AND student_id = ?")
                ->execute([$resId, $studId]);
            $checkin_error = 'You are already sitting in. Please log out first.';
        } elseif ($remSess <= 0) {
            $checkin_error = 'You have no remaining sessions.';
        } else {
            // Create sit-in record linked to the reservation, with selected PC
            $pdo->prepare("
                INSERT INTO sit_in_sessions (student_id, purpose, lab, reservation_id, pc_number)
                VALUES (?, ?, ?, ?, ?)
            ")->execute([$studId, $resRow['purpose'], $resRow['lab'], $resId, $pc_num]);

            // Mark student as active
            $pdo->prepare("
                UPDATE students SET active_sitin = 1 WHERE id = ?
            ")->execute([$studId]);

            // Delete the reservation so it no longer appears in My Reservations
            $pdo->prepare("DELETE FROM reservations WHERE id = ? AND student_id = ?")
                ->execute([$resId, $studId]);

            header('Location: dashboard.php?checkin_ok=1');
            exit;
        }
    }
}

// ── Check if reservations are enabled by admin ────────────────────────────────
$reservationsEnabled = true;
try {
    $reSetting = $pdo->query("SELECT setting_val FROM reservation_settings WHERE setting_key='reservations_enabled' LIMIT 1")->fetchColumn();
    $reservationsEnabled = ($reSetting !== false && (string)$reSetting === '1');
} catch (PDOException $e) {
    $reservationsEnabled = false;
}

// ── Handle Reservation Submission ─────────────────────────────────────────────
$res_error = $res_success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['res_lab'])) {
    if (!$reservationsEnabled) {
        $res_error = 'Reservations are currently disabled by the administrator.';
    } else {
        $res_lab     = trim($_POST['res_lab']     ?? '');
        $res_purpose = trim($_POST['res_purpose'] ?? '');
        $res_date    = trim($_POST['res_date']    ?? '');
        $res_time    = trim($_POST['res_time']    ?? '');
        $res_pc      = isset($_POST['res_pc_number']) && $_POST['res_pc_number'] !== ''
                       ? (int)$_POST['res_pc_number'] : null;
        $res_pc      = ($res_pc >= 1 && $res_pc <= 50) ? $res_pc : null;
        if ($res_lab && $res_purpose && $res_date && $res_time) {
            $reserved_at = $res_date . ' ' . $res_time . ':00';
            $pdo->prepare("INSERT INTO reservations (student_id, lab, purpose, reserved_at, pc_number) VALUES (?,?,?,?,?)")
                ->execute([$_SESSION['student_id'], $res_lab, $res_purpose, $reserved_at, $res_pc]);
            header('Location: dashboard.php?res_ok=1');
            exit;
        } else {
            $res_error = 'Please fill in all reservation fields.';
        }
    }
}

// ── Handle Feedback Submission ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_feedback'])) {
    $fb_category = trim($_POST['fb_category'] ?? '');
    $fb_message  = trim($_POST['fb_message'] ?? '');
    
    if ($fb_category && $fb_message) {
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS feedbacks (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    student_id INT NOT NULL,
                    category VARCHAR(50) NOT NULL,
                    message TEXT NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    status VARCHAR(20) NOT NULL DEFAULT 'unread',
                    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
            ");
        } catch (PDOException $e) {}
        
        $pdo->prepare("INSERT INTO feedbacks (student_id, category, message) VALUES (?, ?, ?)")
            ->execute([$_SESSION['student_id'], $fb_category, $fb_message]);
            
        header('Location: dashboard.php?feedback_ok=1');
        exit;
    }
}

// ── Fetch sit-in history for this student ─────────────────────────────────────
$history = $pdo->prepare("
    SELECT purpose, lab, created_at
    FROM sit_in_sessions
    WHERE student_id = ?
    ORDER BY created_at DESC
    LIMIT 50
");
$history->execute([$student['id']]);
$history = $history->fetchAll();

// ── Fetch detailed sessions with stats ────────────────────────────────────────
$sessionsStmt = $pdo->prepare("
    SELECT 
        id,
        purpose,
        lab,
        created_at,
        logged_out,
        TIMESTAMPDIFF(HOUR, created_at, IF(logged_out = 1, 
            (SELECT MAX(created_at) FROM sit_in_sessions s2 WHERE s2.student_id = sit_in_sessions.student_id AND s2.created_at > sit_in_sessions.created_at LIMIT 1),
            NOW()
        )) as duration_hours
    FROM sit_in_sessions
    WHERE student_id = ?
    ORDER BY created_at DESC
    LIMIT 100
");
$sessionsStmt->execute([$student['id']]);
$detailedSessions = $sessionsStmt->fetchAll();

// ── Calculate total sessions and hours ────────────────────────────────────────
$totalSessions = count($detailedSessions);
$completedSessions = 0;
$totalHours = 0;
$longestSession = 0;
$durations = [];

foreach ($detailedSessions as $session) {
    $duration = (int)($session['duration_hours'] ?? 0);
    $durations[] = $duration;
    if ($session['logged_out'] == 1) {
        $completedSessions++;
        $totalHours += $duration;
        $longestSession = max($longestSession, $duration);
    }
}

// ── Calculate average session duration ────────────────────────────────────────
$averageSessionDuration = $totalSessions > 0 ? round($totalHours / $totalSessions, 2) : 0;

// ── Fetch reservations for this student (exclude any already linked to a sit-in) ──
$reservations = $pdo->prepare("
    SELECT id, lab, purpose, reserved_at, status, created_at, pc_number
    FROM reservations
    WHERE student_id = ?
      AND id NOT IN (
          SELECT reservation_id FROM sit_in_sessions
          WHERE student_id = ? AND reservation_id IS NOT NULL
      )
    ORDER BY reserved_at DESC
    LIMIT 20
");
$reservations->execute([$student['id'], $student['id']]);
$reservations = $reservations->fetchAll();

// ── Notification: Active sit-in ───────────────────────────────────────────────
$activeSitin = null;
try {
    $asSmt = $pdo->prepare("
        SELECT id, purpose, lab, pc_number, created_at, TIMESTAMPDIFF(SECOND, created_at, NOW()) as elapsed_seconds FROM sit_in_sessions
        WHERE student_id = ? AND logged_out = 0
        ORDER BY created_at DESC LIMIT 1
    ");
    $asSmt->execute([$student['id']]);
    $activeSitin = $asSmt->fetch() ?: null;
} catch (PDOException $e) {}

// ── Notification: Sessions remaining ──────────────────────────────────────────
$rem = (int)($student['remaining_sessions'] ?? 30);

// ── Notification: Profile incomplete ──────────────────────────────────────────
$profileIncomplete = empty($student['profile_picture']) || empty($student['address']);

// ── Notification: New announcements since last visit ──────────────────────────
$lastVisit = $_COOKIE['last_visit'] ?? null;
$newAnnouncements = 0;
if ($lastVisit) {
    try {
        $navStmt = $pdo->prepare("SELECT COUNT(*) FROM announcements WHERE created_at > ?");
        $navStmt->execute([date('Y-m-d H:i:s', (int)$lastVisit)]);
        $newAnnouncements = (int)$navStmt->fetchColumn();
    } catch (PDOException $e) {}
}

// ── Notification: Reservation status changes since last visit ─────────────────
$resChanges = [];
if ($lastVisit) {
    try {
        $rcStmt = $pdo->prepare("
            SELECT lab, purpose, status FROM reservations
            WHERE student_id = ? AND status != 'pending'
            AND updated_at > ? LIMIT 5
        ");
        $rcStmt->execute([$student['id'], date('Y-m-d H:i:s', (int)$lastVisit)]);
        $resChanges = $rcStmt->fetchAll();
    } catch (PDOException $e) {
        // updated_at column may not exist yet — skip silently
    }
}

// ── Update last visit cookie (set after reading) ──────────────────────────────
setcookie('last_visit', time(), time() + (365 * 24 * 3600), '/');

// ── Fetch software availability from DB ───────────────────────────────────────
$labSoftwareByLab = [];
try {
    $swStmt = $pdo->query("SELECT lab, name, available, updated_at FROM lab_software ORDER BY lab ASC, name ASC");
    foreach ($swStmt->fetchAll() as $swRow) {
        $labSoftwareByLab[$swRow['lab']][] = $swRow;
    }
} catch (PDOException $e) {
    // Table may not exist yet — student sees empty list until admin creates it
}
$allLabsList = ['Lab 526', 'Lab 528', 'Lab 530', 'Lab 544'];

// ── Fetch student leaderboard rankings (top 20) ──────────────────────────────
$leaderboard = [];
try {
    $lbStmt = $pdo->query("
        SELECT s.first_name, s.last_name, s.id_number, s.course, s.course_level, s.points,
               SUM(CASE WHEN ss.logged_out = 1 THEN 1 ELSE 0 END) AS sitin_count,
               COALESCE(SUM(CASE WHEN ss.logged_out = 1 THEN TIMESTAMPDIFF(SECOND, ss.created_at, ss.logged_out_at) ELSE 0 END), 0) / 3600.0 AS total_hours,
               (s.points * 0.5) + 
               (COALESCE(SUM(CASE WHEN ss.logged_out = 1 THEN TIMESTAMPDIFF(SECOND, ss.created_at, ss.logged_out_at) ELSE 0 END), 0) / 3600.0 * 0.3) + 
               (SUM(CASE WHEN ss.logged_out = 1 THEN 1 ELSE 0 END) * 0.2) AS leaderboard_score
        FROM sit_in_sessions ss
        JOIN students s ON s.id = ss.student_id
        GROUP BY s.id
        ORDER BY leaderboard_score DESC, s.points DESC
        LIMIT 20
    ");
    $leaderboard = $lbStmt->fetchAll();
} catch (PDOException $e) {
    // Fallback if sit_in_sessions table or schema is not populated yet
}

// ── First login welcome (session flag) ───────────────────────────────────────
$showWelcome = !isset($_SESSION['welcomed']);
$_SESSION['welcomed'] = true;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Dashboard — CCS Sit-in Monitoring System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
</head>
<body class="dashboard-page">

<!-- ── Navbar ── -->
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

        <button class="btn-nav-action" data-bs-toggle="modal" data-bs-target="#historyModal">📋 History</button>
        <button class="btn-nav-action" data-bs-toggle="modal" data-bs-target="#sessionsModal">🪑 Sessions</button>
        <button class="btn-nav-action" data-bs-toggle="modal" data-bs-target="#reservationModal">📅 Reservation</button>
        <button class="btn-nav-action" data-bs-toggle="modal" data-bs-target="#feedbackModal">💬 Feedback</button>
        <button class="btn-nav-action" data-bs-toggle="modal" data-bs-target="#leaderboardModal">🏆 Leaderboard</button>
        <a href="editprofile.php" class="btn-nav-gold ms-1">✏️ Edit Profile</a>

        <div class="nav-item dropdown ms-1">
            <div class="nav-user-pill dropdown-toggle" role="button" data-bs-toggle="dropdown">
                <div class="nav-user-avatar">
                    <?php if (!empty($student['profile_picture'])): ?>
                        <img src="<?= htmlspecialchars($student['profile_picture']) ?>" alt="">
                    <?php else: ?>
                        <?= strtoupper(substr($student['first_name'],0,1) . substr($student['last_name'],0,1)) ?>
                    <?php endif; ?>
                </div>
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

        <button class="btn-dark-mode ms-2" id="darkToggle" title="Toggle dark mode">🌙</button>
    </div>
</nav>

<!-- ── Toast Stack ── -->
<div class="toast-stack" id="toastStack"></div>

<div class="container-fluid px-4 pt-3" style="max-width:1400px;margin:0 auto;">

    <!-- ── Active Sit-in Live Tracker ── -->
    <?php if ($activeSitin):
        $startTs  = strtotime($activeSitin['created_at']);
        $startFmt = date('g:i a', $startTs);
        $pcNum    = !empty($activeSitin['pc_number']) ? (int)$activeSitin['pc_number'] : null;
    ?>
    <div id="sitin-tracker"
         style="background:var(--white);border:1.5px solid var(--green);border-radius:var(--radius-lg);
                padding:18px 24px;margin-bottom:16px;box-shadow:0 2px 12px rgba(22,163,74,.10);
                display:flex;align-items:center;gap:20px;flex-wrap:wrap;">

        <!-- Pulse dot -->
        <div style="position:relative;flex-shrink:0;">
            <div style="width:14px;height:14px;border-radius:50%;background:var(--green);"></div>
            <div id="pulse-ring"
                 style="position:absolute;top:-4px;left:-4px;width:22px;height:22px;
                        border-radius:50%;border:2px solid var(--green);
                        animation:sitin-pulse 2s ease-out infinite;opacity:.6;"></div>
        </div>

        <!-- Lab + Purpose -->
        <div style="flex:1;min-width:160px;">
            <div style="font-family:'DM Sans',sans-serif;font-size:13px;font-weight:700;
                        color:var(--green);text-transform:uppercase;letter-spacing:.05em;margin-bottom:2px;">
                Active Sit-in
            </div>
            <div style="font-size:15px;font-weight:700;color:var(--text-primary);">
                <?= htmlspecialchars($activeSitin['lab']) ?>
            </div>
            <div style="font-size:12.5px;color:var(--text-muted);margin-top:1px;">
                <?= htmlspecialchars($activeSitin['purpose']) ?>
            </div>
        </div>

        <!-- PC Number -->
        <?php if ($pcNum): ?>
        <div style="text-align:center;flex-shrink:0;
                    background:var(--off-white);border:1.5px solid var(--border);
                    border-radius:var(--radius-md);padding:10px 18px;">
            <div style="font-size:10px;font-weight:700;text-transform:uppercase;
                        letter-spacing:.07em;color:var(--text-muted);margin-bottom:2px;">Computer</div>
            <div style="font-family:'DM Sans',sans-serif;font-size:22px;font-weight:700;
                        color:var(--navy);line-height:1;">
                PC <?= $pcNum ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Live timer -->
        <div style="text-align:center;flex-shrink:0;
                    background:var(--off-white);border:1.5px solid var(--border);
                    border-radius:var(--radius-md);padding:10px 18px;">
            <div style="font-size:10px;font-weight:700;text-transform:uppercase;
                        letter-spacing:.07em;color:var(--text-muted);margin-bottom:2px;">Duration</div>
            <div id="sitin-timer"
                 style="font-family:'DM Sans',sans-serif;font-size:22px;font-weight:700;
                        color:var(--navy);line-height:1;letter-spacing:.03em;">
                00:00:00
            </div>
        </div>

        <!-- Started at -->
        <div style="text-align:center;flex-shrink:0;
                    background:var(--off-white);border:1.5px solid var(--border);
                    border-radius:var(--radius-md);padding:10px 18px;">
            <div style="font-size:10px;font-weight:700;text-transform:uppercase;
                        letter-spacing:.07em;color:var(--text-muted);margin-bottom:2px;">Started</div>
            <div style="font-family:'DM Sans',sans-serif;font-size:17px;font-weight:700;
                        color:var(--navy);line-height:1;">
                <?= $startFmt ?>
            </div>
        </div>

    </div>

    <!-- Timer + pulse CSS + JS (inline so it loads immediately) -->
    <style>
    @keyframes sitin-pulse {
        0%   { transform:scale(1);   opacity:.7; }
        70%  { transform:scale(1.7); opacity:0;  }
        100% { transform:scale(1);   opacity:0;  }
    }
    </style>
    <script>
    (function() {
        var duration = <?= isset($activeSitin['elapsed_seconds']) ? (int)$activeSitin['elapsed_seconds'] : 0 ?>;
        var el = document.getElementById('sitin-timer');
        function pad(n) { return n < 10 ? '0' + n : n; }
        function tick() {
            var h = Math.floor(duration / 3600);
            var m = Math.floor((duration % 3600) / 60);
            var s = duration % 60;
            if (el) el.textContent = pad(h) + ':' + pad(m) + ':' + pad(s);
            duration++;
        }
        tick();
        setInterval(tick, 1000);
    })();
    </script>

    <?php elseif ($rem <= 0): ?>
    <div class="dash-alert no-sessions">
        <span>⛔</span>
        <span><strong>No remaining sessions.</strong> You have used all your sit-in sessions. Please contact the lab administrator.</span>
    </div>

        /* ── Fix navbar dropdown z-index ── */
        .navbar {
            position: relative;
            z-index: 1050;
        }
        .navbar .dropdown-menu {
            z-index: 1051;
        }

        .dashboard-card {
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            border-radius: 10px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            padding: 24px;
            border-top: 4px solid #6a0dad;
        }

        .dashboard-card table th {
            color: #6a0dad !important;
        }

        /* ── Profile Header ── */
        .profile-header {
            display: flex;
            align-items: center;
            gap: 24px;
            padding-bottom: 20px;
            margin-bottom: 20px;
            border-bottom: 2px solid #e4d0f7;
        }

        .profile-avatar {
            flex-shrink: 0;
            width: 100px;
            height: 100px;
            border-radius: 50%;
            object-fit: cover;
            border: 4px solid #6a0dad;
            box-shadow: 0 4px 16px rgba(106, 13, 173, 0.25);
            display: block;
        }

        .profile-avatar-initials {
            flex-shrink: 0;
            width: 100px;
            height: 100px;
            border-radius: 50%;
            background: linear-gradient(135deg, #6a0dad 0%, #f5c518 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 32px;
            font-weight: 700;
            color: #fff;
            letter-spacing: 2px;
            border: 4px solid #6a0dad;
            box-shadow: 0 4px 16px rgba(106, 13, 173, 0.25);
            user-select: none;
        }

        .profile-welcome {
            font-size: 21px;
            font-weight: 700;
            color: #6a0dad;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* ── Shared Panel Styles ── */
        .panel-card {
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            border-radius: 10px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            height: 100%;
            display: flex;
            flex-direction: column;
        }

        .panel-header {
            color: #fff;
            font-size: 15px;
            font-weight: 700;
            padding: 14px 20px;
            border-radius: 10px 10px 0 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .panel-header.announcements { background: #6a0dad; }
        .panel-header.rules         { background: #6a0dad; }

        .panel-body {
            padding: 0;
            flex: 1;
            overflow-y: auto;
            max-height: 520px;
        }

        /* ── Announcements ── */
        .announcement-item {
            padding: 16px 20px;
            border-bottom: 1px solid #e9ecef;
        }
        .announcement-item:last-child { border-bottom: none; }

        .announcement-meta {
            font-size: 13px;
            font-weight: 700;
            color: #6a0dad;
            margin-bottom: 8px;
        }

        .announcement-content {
            background: #f4f6f9;
            border-radius: 6px;
            padding: 10px 14px;
            font-size: 13px;
            color: #444;
            line-height: 1.5;
            min-height: 38px;
        }

        .panel-empty {
            padding: 30px 20px;
            text-align: center;
            color: #aaa;
            font-size: 14px;
        }

        /* ── Rules & Regulations ── */
        .rules-intro {
            padding: 14px 18px 12px;
            border-bottom: 2px solid #e4d0f7;
            text-align: center;
            background: #faf5ff;
        }

        .rules-intro .uni-name {
            font-size: 13px;
            font-weight: 700;
            color: #6a0dad;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            line-height: 1.4;
        }

        .rules-intro .college-name {
            font-size: 11.5px;
            font-weight: 700;
            color: #1a3a6b;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            line-height: 1.5;
            margin-top: 2px;
        }

        .rules-intro .rules-subtitle {
            font-size: 11.5px;
            color: #666;
            margin-top: 8px;
            line-height: 1.55;
            font-style: italic;
        }

        .rule-item {
            display: flex;
            gap: 12px;
            align-items: flex-start;
            padding: 11px 18px;
            border-bottom: 1px solid #f0f0f0;
        }
        .rule-item:last-child { border-bottom: none; }

        .rule-number {
            flex-shrink: 0;
            width: 24px;
            height: 24px;
            border-radius: 50%;
            background: linear-gradient(135deg, #6a0dad, #f5c518);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-top: 1px;
        }

        .rule-text {
            font-size: 12.5px;
            color: #333;
            line-height: 1.55;
        }

        .rule-sub-list {
            margin: 6px 0 0 0;
            padding: 0;
            list-style: none;
        }

        .rule-sub-list li {
            font-size: 12px;
            color: #555;
            padding: 3px 0 3px 16px;
            position: relative;
            line-height: 1.5;
        }

        .rule-sub-list li::before {
            content: '›';
            position: absolute;
            left: 2px;
            color: #6a0dad;
            font-weight: 700;
            font-size: 14px;
            line-height: 1.2;
        }

        /* ── Disciplinary Action ── */
        .disciplinary-section {
            background: #fdf4ff;
            border-top: 2px solid #e4d0f7;
            padding: 13px 18px 16px;
        }

        .disciplinary-title {
            font-size: 12px;
            font-weight: 700;
            color: #6a0dad;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 10px;
        }

        .disciplinary-item {
            display: flex;
            gap: 10px;
            align-items: flex-start;
            margin-bottom: 8px;
        }
        .disciplinary-item:last-child { margin-bottom: 0; }

        .disciplinary-dot {
            flex-shrink: 0;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #6a0dad;
            margin-top: 5px;
        }

        .disciplinary-text {
            font-size: 12px;
            color: #444;
            line-height: 1.55;
        }

        .disciplinary-text strong {
            color: #6a0dad;
        }

        /* ── Navbar action buttons ── */
        .btn-nav-action {
            background: transparent;
            color: #fff; border: none;
            padding: 6px 4px; font-size: 13.5px; font-weight: 500;
            transition: color .15s; white-space: nowrap;
        }
        .btn-nav-action:hover { color: #d0d8e8; background: transparent; }

        /* ── Toast Container ── */
        .toast-stack {
            position: fixed;
            top: 72px;
            right: 20px;
            z-index: 9999;
            display: flex;
            flex-direction: column;
            gap: 10px;
            max-width: 360px;
        }
        .notif-toast {
            background: rgba(255,255,255,0.97);
            border-radius: 10px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.18);
            padding: 14px 16px 12px;
            display: flex;
            gap: 12px;
            align-items: flex-start;
            border-left: 5px solid #6a0dad;
            animation: slideIn .3s ease;
            position: relative;
        }
        .notif-toast.success { border-color: #28a745; }
        .notif-toast.warning { border-color: #ffc107; }
        .notif-toast.danger  { border-color: #dc3545; }
        .notif-toast.info    { border-color: #1a3a6b; }
        @keyframes slideIn {
            from { opacity: 0; transform: translateX(40px); }
            to   { opacity: 1; transform: translateX(0); }
        }
        .notif-icon  { font-size: 22px; flex-shrink: 0; line-height: 1; }
        .notif-body  { flex: 1; }
        .notif-title { font-weight: 700; font-size: 13.5px; color: #1a3a6b; margin-bottom: 2px; }
        .notif-msg   { font-size: 12.5px; color: #555; line-height: 1.4; }
        .notif-close {
            position: absolute; top: 8px; right: 10px;
            background: none; border: none; font-size: 16px;
            color: #aaa; cursor: pointer; line-height: 1;
        }
        .notif-close:hover { color: #333; }

        /* ── Persistent alert banners ── */
        .dash-alert {
            border-radius: 8px; padding: 10px 16px;
            font-size: 13.5px; font-weight: 500;
            display: flex; align-items: center; gap: 10px;
            margin-bottom: 10px;
        }
        .dash-alert.active-sitin { background:var(--green-bg); color:var(--green); border-left:4px solid var(--green); }
        .dash-alert.low-sessions  { background:var(--amber-bg); color:var(--amber); border-left:4px solid var(--amber); }
        .dash-alert.no-sessions   { background:var(--red-bg); color:var(--red); border-left:4px solid var(--red); }
        .dash-alert.incomplete    { background:#e8edf8; color:var(--navy); border-left:4px solid var(--navy); }

        /* ── History table ── */
        .history-tbl thead th { background: var(--navy); color: #fff; font-size: 12px; padding: 9px 12px; }
        .history-tbl tbody td { font-size: 13px; padding: 8px 12px; vertical-align: middle; }
        .history-tbl tbody tr:hover td { background: var(--off-white); }

        /* ── Status badges ── */
        .badge-pending   { background:var(--amber-bg); color:var(--amber); font-size:11px; font-weight:700; padding:3px 9px; border-radius:20px; }
        .badge-approved  { background:var(--green-bg); color:var(--green); font-size:11px; font-weight:700; padding:3px 9px; border-radius:20px; }
        .badge-cancelled { background:var(--red-bg); color:var(--red); font-size:11px; font-weight:700; padding:3px 9px; border-radius:20px; }

        /* ── Reservation cards ── */
        .res-card {
            background: var(--off-white); border-radius: 8px; padding: 14px 16px;
            border-left: 4px solid var(--navy); margin-bottom: 10px; font-size: 13.5px;
        }
        .res-card-title { font-weight: 700; color: var(--navy); margin-bottom: 4px; }
        .res-card-meta  { font-size: 12px; color: var(--text-muted); }

        /* ── Sessions Table Styling ── */
        .sessions-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 12px;
            margin-bottom: 20px;
        }

        .stat-card {
            background: linear-gradient(135deg, var(--navy) 0%, var(--navy-muted) 100%);
            border-radius: 8px;
            padding: 16px;
            color: #fff;
            text-align: center;
            box-shadow: 0 2px 10px rgba(15,32,68,.25);
        }

        .stat-value {
            font-size: 28px;
            font-weight: 700;
            line-height: 1.2;
            margin-bottom: 4px;
        }

        .stat-label {
            font-size: 12px;
            font-weight: 600;
            opacity: 0.9;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .sessions-tbl thead th {
            background: var(--navy);
            color: #fff;
            font-size: 12px;
            padding: 11px 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        .sessions-tbl tbody td {
            font-size: 13px;
            padding: 10px 12px;
            vertical-align: middle;
        }

        .sessions-tbl tbody tr:hover td {
            background: var(--off-white);
        }

        .sessions-tbl tbody tr:last-child td {
            border-bottom: none;
        }

        .session-status-badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        .session-status-active {
            background: var(--green-bg);
            color: var(--green);
        }

        .session-status-completed {
            background: #e8edf8;
            color: var(--navy);
        }

        .session-time {
            color: var(--text-muted);
            font-size: 12px;
        }

        .session-lab-badge {
            background: #e8edf8;
            color: var(--navy);
            font-size: 11px;
            font-weight: 700;
            padding: 3px 9px;
            border-radius: 20px;
        }

        /* ── Sit-In Summary ── */
        .summary-card {
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            border-radius: 10px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            padding: 20px;
            border-top: 4px solid #6a0dad;
            margin-top: 20px;
        }

        .summary-title {
            font-size: 15px;
            font-weight: 700;
            color: #6a0dad;
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 14px;
        }

        .summary-item {
            background: linear-gradient(135deg, #f5f0ff 0%, #faf5ff 100%);
            border-left: 4px solid #6a0dad;
            border-radius: 6px;
            padding: 14px;
            text-align: left;
        }

        .summary-value {
            font-size: 24px;
            font-weight: 700;
            color: #6a0dad;
            line-height: 1.2;
            margin-bottom: 4px;
        }

        .summary-label {
            font-size: 12px;
            color: #666;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        /* ── Software Availability ── */
        .software-lab-tab {
            border: none;
            background: #f0e6ff;
            color: #6a0dad;
            font-weight: 600;
            font-size: 13px;
            padding: 7px 16px;
            border-radius: 20px;
            cursor: pointer;
            transition: all 0.2s;
        }
        .software-lab-tab.active, .software-lab-tab:hover {
            background: #6a0dad;
            color: #fff;
        }
        .software-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
            gap: 12px;
            margin-top: 16px;
        }
        .software-item {
            background: #f9f5ff;
            border-radius: 8px;
            padding: 12px 14px;
            border-left: 4px solid #6a0dad;
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 13px;
            font-weight: 600;
            color: #1a3a6b;
        }
        .software-item.unavailable {
            border-left-color: #dc3545;
            background: #fff5f5;
            color: #888;
        }
        .sw-dot {
            width: 10px; height: 10px;
            border-radius: 50%;
            flex-shrink: 0;
        }
        .sw-dot.available   { background: #28a745; }
        .sw-dot.unavailable { background: #dc3545; }
    <?php elseif ($rem <= 5): ?>
    <div class="dash-alert low-sessions">
        <span>⚠️</span>
        <span><strong>Low sessions warning:</strong> You only have <strong><?= $rem ?></strong> sit-in session<?= $rem === 1 ? '' : 's' ?> remaining.</span>
    </div>
    <?php endif; ?>

    <?php if ($profileIncomplete): ?>
    <div class="dash-alert incomplete">
        <span>🖊️</span>
        <span><strong>Profile incomplete.</strong> Please <a href="editprofile.php" style="font-weight:700;">update your profile</a>.</span>
    </div>
    <?php endif; ?>

    <?php if (isset($_GET['res_ok'])): ?>
    <div class="dash-alert active-sitin"><span>✅</span> <span><strong>Reservation submitted!</strong> Your lab reservation is now pending approval.</span></div>
    <?php endif; ?>

    <?php if (isset($_GET['checkin_ok'])): ?>
    <div class="dash-alert active-sitin">
        🟢 <strong>Checked in successfully!</strong> Your sit-in session has started. Remember to log out when you leave — your session will be deducted then.
    </div>
    <?php endif; ?>

    <?php if ($checkin_error): ?>
    <div class="dash-alert no-sessions">
        ❌ <?= htmlspecialchars($checkin_error) ?>
    </div>
    <?php endif; ?>

</div>

<div class="container-fluid px-4 pb-5" style="max-width:1400px;margin:0 auto;">
    <div class="row g-4 align-items-start">

        <!-- ══ LEFT: Student Profile ══ -->
        <div class="col-lg-4">
            <div class="profile-card">
                <div class="profile-top">
                    <div class="profile-avatar-wrap">
                        <?php if ($hasPicture): ?>
                            <img src="<?= $avatarSrc ?>" alt="Profile Picture">
                        <?php else: ?>
                            <div class="profile-initials"><?= htmlspecialchars($initials) ?></div>
                        <?php endif; ?>
                    </div>
                    <div>
                        <div class="profile-welcome">Welcome, <?= htmlspecialchars($student['first_name']) ?>!</div>
                        <div class="profile-sub-text"><?= htmlspecialchars($student['course']) ?> · <?= $level . $suffix ?> Year</div>
                    </div>
                </div>
                <div class="profile-body">
                    <div class="profile-row">
                        <span class="profile-key">ID Number</span>
                        <span class="profile-val"><?= htmlspecialchars($student['id_number']) ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-key">Full Name</span>
                        <span class="profile-val"><?= htmlspecialchars(trim($student['first_name'] . ' ' . ($student['middle_name'] ? $student['middle_name'] . ' ' : '') . $student['last_name'])) ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-key">Email</span>
                        <span class="profile-val" style="font-size:13px;"><?= htmlspecialchars($student['email']) ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-key">Address</span>
                        <span class="profile-val"><?= htmlspecialchars($student['address'] ?: 'N/A') ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-key">Sessions Left</span>
                        <span>
                            <?php
                                $rem = (int)($student['remaining_sessions'] ?? 30);
                                $sc = $rem <= 0 ? 'badge-red' : ($rem <= 5 ? 'badge-amber' : 'badge-green');
                            ?>
                            <span class="badge-pill <?= $sc ?>"><?= $rem ?> <?= $rem === 1 ? 'session' : 'sessions' ?></span>
                        </span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-key">Total Points</span>
                        <span>
                            <span class="badge-pill badge-green" style="font-weight:700;"><?= (int)($student['points'] ?? 0) ?> pts</span>
                        </span>
                    </div>
                </div>
            </div>

            <!-- Sit-In Summary -->
            <div class="stats-grid mt-3">
                <div class="stat-cell">
                    <div class="stat-num"><?= $totalHours ?></div>
                    <div class="stat-label">Total Hours</div>
                </div>
                <div class="stat-cell">
                    <div class="stat-num"><?= $totalSessions ?></div>
                    <div class="stat-label">Sessions</div>
                </div>
                <div class="stat-cell">
                    <div class="stat-num"><?= $averageSessionDuration ?></div>
                    <div class="stat-label">Avg Duration</div>
                </div>
                <div class="stat-cell">
                    <div class="stat-num"><?= $longestSession ?></div>
                    <div class="stat-label">Longest Session</div>
                </div>
            </div>
        </div>

        <!-- ══ MIDDLE: Announcements ══ -->
        <div class="col-lg-3">
            <div class="panel-card">
                <div class="panel-head">
                    <div class="panel-head-title"><div class="panel-dot"></div> Announcements</div>
                </div>
                <div class="panel-body-scroll">
                    <?php if (empty($announcements)): ?>
                        <div class="panel-empty">📭 No announcements yet.</div>
                    <?php else: ?>
                        <?php foreach ($announcements as $ann): ?>
                            <div class="ann-item">
                                <div class="ann-meta">
                                    <?= htmlspecialchars($ann['author'] ?? 'CCS Admin') ?>
                                    <span class="ann-date"><?= htmlspecialchars(!empty($ann['created_at']) ? date('M d, Y', strtotime($ann['created_at'])) : '') ?></span>
                                </div>
                                <div class="ann-content">
                                    <?= nl2br(htmlspecialchars($ann['content'] ?? '')) ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ══ RIGHT: Rules & Regulations ══ -->
        <div class="col-lg-5">
            <div class="panel-card">
                <div class="panel-head">
                    <div class="panel-head-title"><div class="panel-dot"></div> Rules &amp; Regulations</div>
                </div>
                <div class="panel-body-scroll">

                    <!-- Intro Header -->
                    <div style="padding:14px 20px 12px;border-bottom:1px solid var(--border-soft);background:var(--off-white);">
                        <div style="font-size:12px;font-weight:700;color:var(--navy);text-transform:uppercase;letter-spacing:.04em;">University of Cebu</div>
                        <div style="font-size:11.5px;font-weight:600;color:var(--text-secondary);margin-top:2px;">College of Information &amp; Computer Studies</div>
                        <div style="font-size:11.5px;font-weight:600;color:var(--text-secondary);margin-top:2px;">Laboratory Rules and Regulations</div>
                        <div style="font-size:11.5px;color:var(--text-muted);margin-top:7px;font-style:italic;line-height:1.55;">
                            To avoid embarrassment and maintain camaraderie with your friends and superiors
                            at our laboratories, please observe the following:
                        </div>
                    </div>

                    <!-- Rule 1 -->
                    <div class="rule-row">
                        <div class="rule-num">1</div>
                        <div class="rule-text">
                            Maintain silence, proper decorum, and discipline inside the laboratory. Mobile phones, walkmans and other personal pieces of equipment must be switched off.
                        </div>
                    </div>

                    <!-- Rule 2 -->
                    <div class="rule-row">
                        <div class="rule-num">2</div>
                        <div class="rule-text">
                            Games are not allowed inside the lab. This includes computer-related games, card games and other games that may disturb the operation of the lab.
                        </div>
                    </div>

                    <!-- Rule 3 -->
                    <div class="rule-row">
                        <div class="rule-num">3</div>
                        <div class="rule-text">
                            Surfing the Internet is allowed only with the permission of the instructor. Downloading and installing of software are strictly prohibited.
                        </div>
                    </div>

                    <!-- Rule 4 -->
                    <div class="rule-row">
                        <div class="rule-num">4</div>
                        <div class="rule-text">
                            Getting access to other websites not related to the course (especially pornographic and illicit sites) is strictly prohibited.
                        </div>
                    </div>

                    <!-- Rule 5 -->
                    <div class="rule-row">
                        <div class="rule-num">5</div>
                        <div class="rule-text">
                            Deleting computer files and changing the set-up of the computer is a major offense.
                        </div>
                    </div>

                    <!-- Rule 6 -->
                    <div class="rule-row">
                        <div class="rule-num">6</div>
                        <div class="rule-text">
                            Observe computer time usage carefully. A fifteen-minute allowance is given for each use. Otherwise, the unit will be given to those who wish to &ldquo;sit-in&rdquo;.
                        </div>
                    </div>

                    <!-- Rule 7 -->
                    <div class="rule-row">
                        <div class="rule-num">7</div>
                        <div class="rule-text">
                            Observe proper decorum while inside the laboratory.
                            <ul class="rule-sub">
                                <li>Do not get inside the lab unless the instructor is present.</li>
                                <li>All bags, knapsacks, and the likes must be deposited at the counter.</li>
                                <li>Follow the seating arrangement of your instructor.</li>
                                <li>At the end of class, all software programs must be closed.</li>
                                <li>Return all chairs to their proper places after using.</li>
                            </ul>
                        </div>
                    </div>

                    <!-- Rule 8 -->
                    <div class="rule-row">
                        <div class="rule-num">8</div>
                        <div class="rule-text">
                            Chewing gum, eating, drinking, smoking, and other forms of vandalism are prohibited inside the lab.
                        </div>
                    </div>

                    <!-- Rule 9 -->
                    <div class="rule-row">
                        <div class="rule-num">9</div>
                        <div class="rule-text">
                            Anyone causing a continual disturbance will be asked to leave the lab. Acts or gestures offensive to the members of the community, including public display of physical intimacy, are not tolerated.
                        </div>
                    </div>

                    <!-- Rule 10 -->
                    <div class="rule-row">
                        <div class="rule-num">10</div>
                        <div class="rule-text">
                            Persons exhibiting hostile or threatening behavior such as yelling, swearing, or disregarding requests made by lab personnel will be asked to leave the lab.
                        </div>
                    </div>

                    <!-- Rule 11 -->
                    <div class="rule-row">
                        <div class="rule-num">11</div>
                        <div class="rule-text">
                            For serious offense, the lab personnel may call the Civil Security Office (CSU) for assistance.
                        </div>
                    </div>

                    <!-- Rule 12 -->
                    <div class="rule-row">
                        <div class="rule-num">12</div>
                        <div class="rule-text">
                            Any technical problem or difficulty must be addressed to the laboratory supervisor, student assistant or instructor immediately.
                        </div>
                    </div>

                    <!-- Disciplinary Action -->
                    <div class="disciplinary-block">
                        <div class="disciplinary-label">⚠️ Disciplinary Action</div>
                        <div class="disciplinary-row">
                            <div class="disciplinary-dot"></div>
                            <div class="disciplinary-text">
                                <strong>First Offense</strong> — The Head or the Dean or OIC recommends to the Guidance Center for a suspension from classes for each offender.
                            </div>
                        </div>
                        <div class="disciplinary-row">
                            <div class="disciplinary-dot"></div>
                            <div class="disciplinary-text">
                                <strong>Second and Subsequent Offenses</strong> — A recommendation for a heavier sanction will be endorsed to the Guidance Center.
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>

    </div>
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
<script>
    // ── Dark mode ────────────────────────────────────────────────────────────
    const darkToggle = document.getElementById('darkToggle');
    if (localStorage.getItem('darkMode') === '1') { document.body.classList.add('dark-mode'); if(darkToggle) darkToggle.textContent = '☀️'; }
    if (darkToggle) darkToggle.addEventListener('click', () => {
        document.body.classList.toggle('dark-mode');
        const on = document.body.classList.contains('dark-mode');
        localStorage.setItem('darkMode', on ? '1' : '0');
        darkToggle.textContent = on ? '☀️' : '🌙';
    });

    // ── Toast Engine ─────────────────────────────────────────────────────────
    function showToast(icon, title, msg, type = 'info', delay = 6000) {
        const stack = document.getElementById('toastStack');
        const el = document.createElement('div');
        el.className = `notif-toast ${type}`;
        el.innerHTML = `
            <div class="notif-icon">${icon}</div>
            <div class="notif-body">
                <div class="notif-title">${title}</div>
                <div class="notif-msg">${msg}</div>
            </div>
            <button class="notif-close" onclick="dismissToast(this)">✕</button>`;
        stack.appendChild(el);
        if (delay > 0) setTimeout(() => dismissToast(el.querySelector('.notif-close')), delay);
    }
    function dismissToast(btn) {
        const el = btn.closest ? btn.closest('.notif-toast') : btn;
        el.style.transition = 'opacity .3s, transform .3s';
        el.style.opacity = '0';
        el.style.transform = 'translateX(40px)';
        setTimeout(() => el.remove(), 300);
    }

    // ── Software Lab Tab Switcher ─────────────────────────────────────────────
    function showLab(btn, labId) {
        document.querySelectorAll('.lab-panel').forEach(p => p.style.display = 'none');
        document.querySelectorAll('.software-lab-tab').forEach(b => b.classList.remove('active'));
        document.getElementById(labId).style.display = 'block';
        btn.classList.add('active');
    }

    // ── Dynamic Purpose Filtering ─────────────────────────────────────────────
    const labSoftwareData = <?= json_encode($labSoftwareByLab) ?>;
    const purposeSoftwareKeywords = {
        "C Programming": ["c", "c++", "code::blocks", "dev-c++", "visual studio", "gcc", "turbo c"],
        "Java Programming": ["java", "eclipse", "netbeans", "intellij", "jdk"],
        "Python Programming": ["python", "anaconda", "pycharm", "idle"],
        "PHP Programming": ["php", "xampp", "sublime", "vs code", "visual studio code"],
        "Web Design": ["html", "css", "sublime", "vs code", "visual studio code", "xampp", "dreamweaver"],
        "Database": ["mysql", "sql", "oracle", "database", "xampp", "postgres"],
        "Mobile Application": ["android", "flutter", "react native", "mobile"],
        "Embedded Systems & IoT": ["arduino", "raspberry", "iot", "embedded", "proteus"],
        "Digital Logic & Design": ["multisim", "logisim", "proteus", "digital"],
        "Systems Programming": ["linux", "assembly", "nasm", "gcc", "c", "bash"],
        "Computer Application": ["office", "word", "excel", "powerpoint", "ms office"],
        "Project Management": ["gantt", "project", "trello", "jira", "ms project"]
    };

    function updatePurposeOptions() {
        const labSelect = document.querySelector('select[name="res_lab"]');
        const purposeSelect = document.querySelector('select[name="res_purpose"]');
        if (!labSelect || !purposeSelect) return;

        const selectedLab = labSelect.value;
        const softwareList = labSoftwareData[selectedLab] || [];
        const hasAnySoftware = softwareList.length > 0;

        const options = purposeSelect.querySelectorAll('option');
        options.forEach(opt => {
            if (opt.value === "") {
                opt.style.display = 'block';
                return;
            }

            const purposeText = opt.value;
            const keywords = purposeSoftwareKeywords[purposeText] || [];

            if (!hasAnySoftware) {
                opt.style.display = 'block';
                opt.disabled = false;
            } else {
                const isAvailable = softwareList.some(sw => {
                    const swNameLower = sw.name.toLowerCase();
                    const matchesKeyword = keywords.some(keyword => swNameLower.includes(keyword.toLowerCase()));
                    return matchesKeyword && parseInt(sw.available) === 1;
                });

                if (isAvailable) {
                    opt.style.display = 'block';
                    opt.disabled = false;
                } else {
                    opt.style.display = 'none';
                    opt.disabled = true;
                }
            }
        });

        const selectedOption = purposeSelect.options[purposeSelect.selectedIndex];
        if (selectedOption && (selectedOption.disabled || selectedOption.style.display === 'none')) {
            purposeSelect.value = "";
        }
    }

    // ── Fire toasts on page load ──────────────────────────────────────────────
    window.addEventListener('DOMContentLoaded', () => {

        <?php if ($showWelcome): ?>
        showToast('👋', 'Welcome back, <?= htmlspecialchars($student['first_name']) ?>!',
            'You are logged in as <?= htmlspecialchars($student['id_number']) ?>.',
            'info', 5000);
        <?php endif; ?>

        <?php if (isset($_GET['res_ok'])): ?>
        showToast('📅', 'Reservation Submitted',
            'Your lab reservation is pending approval from the admin.',
            'success', 7000);
        new bootstrap.Modal(document.getElementById('reservationModal')).show();
        <?php endif; ?>

        <?php if (isset($_GET['feedback_ok'])): ?>
        showToast('💬', 'Feedback Submitted',
            'Thank you! Your feedback has been sent to the CCS administration.',
            'success', 6000);
        <?php endif; ?>

        <?php if ($newAnnouncements > 0): ?>
        showToast('📢', '<?= $newAnnouncements ?> New Announcement<?= $newAnnouncements > 1 ? 's' : '' ?>',
            'New announcement<?= $newAnnouncements > 1 ? 's have' : ' has' ?> been posted since your last visit.',
            'info', 8000);
        <?php endif; ?>

        <?php foreach ($resChanges as $rc): ?>
        <?php $isApproved = $rc['status'] === 'approved'; ?>
        showToast(
            '<?= $isApproved ? '✅' : '❌' ?>',
            'Reservation <?= ucfirst($rc['status']) ?>',
            'Your reservation for <?= htmlspecialchars($rc['lab']) ?> (<?= htmlspecialchars($rc['purpose']) ?>) has been <?= $rc['status'] ?>.',
            '<?= $isApproved ? 'success' : 'danger' ?>',
            9000
        );
        <?php endforeach; ?>

        <?php if ($activeSitin): ?>
        showToast('🪑', 'Active Sit-in Session',
            'You are currently sitting in at <?= htmlspecialchars($activeSitin['lab']) ?>. Your session will be counted when the admin logs you out.',
            'success', 7000);
        <?php elseif ($rem <= 0): ?>
        showToast('⛔', 'No Sessions Remaining',
            'You have used all your sit-in sessions. Contact the lab administrator.',
            'danger', 0);
        <?php elseif ($rem <= 5): ?>
        showToast('⚠️', 'Low Sessions Warning',
            'Only <?= $rem ?> sit-in session<?= $rem === 1 ? '' : 's' ?> remaining. Use them wisely!',
            'warning', 8000);
        <?php endif; ?>

        <?php if ($profileIncomplete): ?>
        showToast('🖊️', 'Profile Incomplete',
            'Please update your profile with your <?= empty($student['profile_picture']) ? 'photo' : '' ?><?= (empty($student['profile_picture']) && empty($student['address'])) ? ' and ' : '' ?><?= empty($student['address']) ? 'address' : '' ?>.',
            'info', 7000);
        <?php endif; ?>

        // Bind purpose filtering listeners
        const labSelect = document.querySelector('select[name="res_lab"]');
        if (labSelect) {
            labSelect.addEventListener('change', updatePurposeOptions);
            updatePurposeOptions(); // run initial check
        }
    });
</script>

<!-- ══ Sit-in History Modal ══ -->
<div class="modal fade" id="historyModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-white fw-bold">📋 Sit-in History</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <?php if (empty($history)): ?>
                    <div class="text-center py-5 text-muted">
                        <div style="font-size:40px;">📭</div>
                        <div class="mt-2">No sit-in records yet.</div>
                    </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0 history-tbl">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Purpose</th>
                                <th>Lab</th>
                                <th>Date &amp; Time</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($history as $i => $h): ?>
                            <tr>
                                <td style="color:var(--text-muted);font-size:12px;"><?= $i + 1 ?></td>
                                <td><?= htmlspecialchars($h['purpose']) ?></td>
                                <td>
                                    <span style="background:var(--gold-pale);color:var(--navy);font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;">
                                        <?= htmlspecialchars($h['lab']) ?>
                                    </span>
                                </td>
                                <td style="font-size:12px;color:var(--text-secondary);">
                                    <?= date('M d, Y g:i a', strtotime($h['created_at'])) ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer border-0">
                <small class="text-muted me-auto">Showing last <?= count($history) ?> record(s)</small>
                <button class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- ══ Reservation Modal ══ -->
<div class="modal fade" id="reservationModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-white fw-bold">📅 Lab Reservation</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body px-4 py-3">

                <?php if (isset($_GET['res_ok'])): ?>
                    <div class="alert alert-success py-2 mb-3">✅ Reservation submitted successfully!</div>
                <?php endif; ?>
                <?php if ($res_error): ?>
                    <div class="alert alert-danger py-2 mb-3"><?= htmlspecialchars($res_error) ?></div>
                <?php endif; ?>

                <!-- Lab Software Availability -->
                <div class="panel-card p-3 mb-4" style="border-left:4px solid var(--gold); background:rgba(0,0,0,0.02);">
                    <h6 style="font-weight:700;color:var(--navy);margin-bottom:12px;display:flex;align-items:center;gap:6px;">
                        💻 Lab Software Availability
                    </h6>
                    
                    <!-- Lab Tabs -->
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <?php foreach ($allLabsList as $idx => $labLabel):
                            $labId = 'lab' . preg_replace('/\D/', '', $labLabel); // "Lab 526" → "lab526"
                        ?>
                        <button class="software-lab-tab <?= $idx === 0 ? 'active' : '' ?>"
                                onclick="showLab(this, '<?= $labId ?>')" type="button">
                            <?= htmlspecialchars($labLabel) ?>
                        </button>
                        <?php endforeach; ?>
                    </div>

                    <p style="font-size:11.5px;color:var(--text-muted);margin-bottom:12px;">
                        🟢 Available &nbsp;|&nbsp; 🔴 Unavailable &nbsp;|&nbsp; Last updated by CCS Admin
                    </p>

                    <?php foreach ($allLabsList as $idx => $labLabel):
                        $labId   = 'lab' . preg_replace('/\D/', '', $labLabel);
                        $labRows = $labSoftwareByLab[$labLabel] ?? [];
                    ?>
                    <div id="<?= $labId ?>" class="lab-panel" <?= $idx > 0 ? 'style="display:none;"' : '' ?>>
                        <?php if (empty($labRows)): ?>
                            <div style="text-align:center;padding:15px;color:var(--text-muted);font-size:13px;">
                                No software listed for this lab yet.
                            </div>
                        <?php else: ?>
                        <div class="software-grid" style="grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 8px;">
                            <?php foreach ($labRows as $sw): ?>
                            <div class="software-item <?= $sw['available'] ? '' : 'unavailable' ?>" style="padding: 6px 10px; font-size: 12px;">
                                <span class="sw-dot <?= $sw['available'] ? 'available' : 'unavailable' ?>"></span>
                                <?= htmlspecialchars($sw['name']) ?>
                                <span class="<?= $sw['available'] ? 'sw-badge-available' : 'sw-badge-unavailable' ?>" style="font-size: 9px; padding: 2px 6px;">
                                    <?= $sw['available'] ? 'Available' : 'Unavailable' ?>
                                </span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- New Reservation Form -->
                <?php if (!$reservationsEnabled): ?>
                <div class="alert mb-4" class="dash-alert low-sessions" style="border-radius:8px;">
                    <div style="font-size:15px;font-weight:700;margin-bottom:4px;">🔒 Reservations Disabled</div>
                    <div style="font-size:13px;">Lab reservations are currently disabled by the administrator. Please check back later or contact the CCS lab admin.</div>
                </div>
                <?php else: ?>
                <div class="panel-card p-3 mb-4" style="border-left:4px solid var(--navy);">
                    <h6 style="font-weight:700;color:var(--navy);margin-bottom:14px;">➕ New Reservation</h6>
                    <form method="POST" action="dashboard.php">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" style="font-weight:600;">Lab</label>
                                <select class="form-control" name="res_lab" required>
                                    <option value="" disabled selected>-- Select Lab --</option>
                                    <option value="Lab 526">Lab 526</option>
                                    <option value="Lab 528">Lab 528</option>
                                    <option value="Lab 530">Lab 530</option>
                                    <option value="Lab 544">Lab 544</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" style="font-weight:600;">Purpose</label>
                                <select class="form-control" name="res_purpose" required>
                                    <option value="" disabled selected>-- Select Purpose --</option>
                                    <option>C Programming</option>
                                    <option>Java Programming</option>
                                    <option>Systems Programming</option>
                                    <option>Embedded Systems &amp; IoT</option>
                                    <option>Digital Logic &amp; Design</option>
                                    <option>Computer Application</option>
                                    <option>Database</option>
                                    <option>Project Management</option>
                                    <option>Python Programming</option>
                                    <option>Mobile Application</option>
                                    <option>Web Design</option>
                                    <option>PHP Programming</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" style="font-weight:600;">Date</label>
                                <input type="date" class="form-control" name="res_date"
                                       min="<?= date('Y-m-d') ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" style="font-weight:600;">Time</label>
                                <input type="time" class="form-control" name="res_time" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" style="font-weight:600;">Computer Number <span style="font-weight:400;color:var(--text-muted);">(1–50)</span></label>
                                <select class="form-control" name="res_pc_number" required>
                                    <option value="" disabled selected>-- Select Computer --</option>
                                    <?php for ($pc = 1; $pc <= 50; $pc++): ?>
                                    <option value="<?= $pc ?>">PC <?= $pc ?></option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                        </div>
                        <div class="mt-3">
                            <button type="submit" class="btn btn-save px-4">📤 Submit Reservation</button>
                        </div>
                    </form>
                </div>
                <?php endif; ?>

                <!-- Existing Reservations -->
                <h6 style="font-weight:700;color:var(--navy);margin-bottom:12px;">📋 My Reservations</h6>
                <?php if (empty($reservations)): ?>
                    <div class="text-center py-4 text-muted" style="font-size:14px;">
                        📭 No reservations yet. Create one above.
                    </div>
                <?php else: ?>
                    <?php foreach ($reservations as $r): ?>
                    <div class="res-card">
                        <div class="d-flex justify-content-between align-items-start">
                            <div class="res-card-title">
                                <?= htmlspecialchars($r['lab']) ?> — <?= htmlspecialchars($r['purpose']) ?>
                            </div>
                            <span class="badge-<?= $r['status'] ?>">
                                <?= ucfirst($r['status']) ?>
                            </span>
                        </div>
                        <div class="res-card-meta mt-1">
                            📅 <?= date('M d, Y g:i a', strtotime($r['reserved_at'])) ?>
                            &nbsp;·&nbsp; Submitted <?= date('M d, Y', strtotime($r['created_at'])) ?>
                            <?php if (!empty($r['pc_number'])): ?>
                            &nbsp;·&nbsp; <span style="font-weight:600;color:var(--navy);">PC <?= (int)$r['pc_number'] ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($r['status'] === 'approved' && !(int)($student['active_sitin'] ?? 0)): ?>
                        <form method="POST" action="dashboard.php" style="margin-top:12px;">
                            <input type="hidden" name="checkin_reservation_id" value="<?= $r['id'] ?>">
                            <div>
                                <button type="submit" class="btn btn-sm"
                                        style="background:var(--navy);color:#fff;font-size:13px;font-weight:700;border:none;border-radius:6px;padding:8px 18px;">
                                    🟢 Check In Now (PC <?= (int)$r['pc_number'] ?>)
                                </button>
                            </div>
                        </form>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>

            </div>
            <div class="modal-footer border-0">
                <button class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- ══ Sessions Modal with Statistics and Table ══ -->
<div class="modal fade" id="sessionsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-white fw-bold">🪑 My Sit-in Sessions</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body px-4 py-4">

                <!-- Session Statistics Cards -->
                <div class="sessions-stats">
                    <div class="stat-card">
                        <div class="stat-value"><?= $totalSessions ?></div>
                        <div class="stat-label">Total Sessions</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value"><?= $completedSessions ?></div>
                        <div class="stat-label">Completed</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value"><?= $totalHours ?></div>
                        <div class="stat-label">Total Hours</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value" style="color:var(--gold);"><?= $rem ?></div>
                        <div class="stat-label">Remaining</div>
                    </div>
                </div>

                <!-- Sessions Table -->
                <h6 style="font-weight:700;color:var(--navy);margin-bottom:12px;margin-top:20px;">📋 Session Details</h6>
                <?php if (empty($detailedSessions)): ?>
                    <div class="text-center py-5 text-muted">
                        <div style="font-size:40px;">📭</div>
                        <div class="mt-2">No sit-in sessions yet.</div>
                    </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0 sessions-tbl">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Lab</th>
                                <th style="text-align:center;">PC #</th>
                                <th>Purpose</th>
                                <th>Date &amp; Time</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($detailedSessions as $i => $session): ?>
                            <tr>
                                <td style="color:var(--text-muted);font-size:12px;font-weight:600;"><?= $i + 1 ?></td>
                                <td>
                                    <span class="session-lab-badge">
                                        <?= htmlspecialchars($session['lab']) ?>
                                    </span>
                                </td>
                                <td style="text-align:center;">
                                    <?php if (!empty($session['pc_number'])): ?>
                                        <span class="badge-navy" style="font-size:11px;font-weight:700;">PC <?= (int)$session['pc_number'] ?></span>
                                    <?php else: ?>
                                        <span style="color:var(--text-muted);">—</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($session['purpose']) ?></td>
                                <td class="session-time">
                                    <?= date('M d, Y g:i a', strtotime($session['created_at'])) ?>
                                </td>
                                <td>
                                    <?php if ($session['logged_out'] == 1): ?>
                                        <span class="session-status-badge session-status-completed">✓ Completed</span>
                                    <?php else: ?>
                                        <span class="session-status-badge session-status-active">🟢 Active</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>

            </div>
            <div class="modal-footer border-0">
                <small class="text-muted me-auto">Showing last <?= count($detailedSessions) ?> session(s)</small>
                <button class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- ══ Student Feedback Modal ══ -->
<div class="modal fade" id="feedbackModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-white fw-bold">💬 Submit Feedback / Report Issue</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="dashboard.php">
                <div class="modal-body px-4 py-3">
                    <p style="font-size:12.5px;color:var(--text-muted);margin-bottom:15px;">
                        Have a suggestion, found a bug, or want to request a new software? Share it with the CCS administration!
                    </p>
                    <div class="mb-3">
                        <label class="form-label" style="font-weight:600;font-size:13px;">Category <span class="text-danger">*</span></label>
                        <select class="form-control" name="fb_category" required style="font-size:13px;">
                            <option value="" disabled selected>-- Select Category --</option>
                            <option value="General Feedback">General Feedback</option>
                            <option value="Lab Issue">Lab Issue (Hardware/PC)</option>
                            <option value="Software Request">Software Request</option>
                            <option value="Complaint">Complaint</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" style="font-weight:600;font-size:13px;">Details / Message <span class="text-danger">*</span></label>
                        <textarea class="form-control" name="fb_message" rows="4" 
                                  placeholder="Describe your feedback or issue in detail..." required 
                                  style="font-size:13px;resize:none;"></textarea>
                    </div>
                </div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="submit_feedback" class="btn btn-save btn-sm" style="background:var(--navy);color:#fff;">Submit Feedback</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ══ Student Leaderboard Modal ══ -->
<div class="modal fade" id="leaderboardModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-white fw-bold">🏆 Student Leaderboards</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body px-4 py-4">
                
                <!-- Info Section / Current User Rank -->
                <?php
                $myRank = null;
                foreach ($leaderboard as $i => $lb) {
                    if ($lb['id_number'] === $student['id_number']) {
                        $myRank = $i + 1;
                        break;
                    }
                }
                ?>
                <div style="background:var(--off-white);border:1px solid var(--border);border-radius:var(--radius-lg);padding:16px 20px;margin-bottom:20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:15px;">
                    <div>
                        <h6 style="font-weight:700;color:var(--navy);margin:0 0 4px 0;font-size:14.5px;">🏆 UC CCS Leaderboards</h6>
                        <p style="font-size:12.5px;color:var(--text-muted);margin:0;">
                            Rankings are calculated using the formula: <span style="font-weight:600;color:var(--navy);">(Points × 0.5) + (Hours × 0.3) + (Sessions × 0.2)</span>.
                        </p>
                    </div>
                    <?php if ($myRank !== null): ?>
                    <div style="background:var(--white);border:1.5px solid var(--gold);padding:8px 16px;border-radius:30px;font-weight:700;font-size:13.5px;color:var(--navy);box-shadow:0 2px 8px rgba(200,153,10,.12);">
                        🎉 Your Rank: <span style="color:var(--gold);font-size:16px;font-family:'DM Sans',sans-serif;">#<?= $myRank ?></span>
                    </div>
                    <?php else: ?>
                    <div style="background:var(--white);border:1.5px solid var(--border);padding:8px 16px;border-radius:30px;font-weight:600;font-size:13px;color:var(--text-muted);">
                        Not in the top 20 rankings yet
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Leaderboard Table -->
                <?php if (empty($leaderboard)): ?>
                    <div class="text-center py-5 text-muted">
                        <div style="font-size:48px;">🏆</div>
                        <div class="mt-2 fw-semibold">No rankings available yet.</div>
                    </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0 sessions-tbl">
                        <thead>
                            <tr>
                                <th style="text-align:center; width:60px;">Rank</th>
                                <th>Student</th>
                                <th>Course</th>
                                <th>Year</th>
                                <th style="text-align:center;">Total Sit-ins</th>
                                <th style="text-align:center;">Hours</th>
                                <th style="text-align:center;">Points</th>
                                <th style="text-align:center;">Score Basis</th>
                                <th style="text-align:center; width:150px;">Performance</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $maxScore = !empty($leaderboard) ? (float)$leaderboard[0]['leaderboard_score'] : 1.0;
                            foreach ($leaderboard as $i => $lb):
                                $rank = $i + 1;
                                $score = (float)$lb['leaderboard_score'];
                                $pct  = $maxScore > 0 ? round(($score / $maxScore) * 100) : 0;
                                $lvl  = (int)$lb['course_level'];
                                $suffix = match($lvl) { 1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th' };
                                $isMe = ($lb['id_number'] === $student['id_number']);
                                $medalClass = $rank === 1 ? 'lb-medal-1' : ($rank === 2 ? 'lb-medal-2' : ($rank === 3 ? 'lb-medal-3' : ''));
                                $highlightStyle = $isMe ? 'background:rgba(200,153,10,.05); border-left:4px solid var(--gold); font-weight:700;' : '';
                            ?>
                            <tr style="<?= $highlightStyle ?>">
                                <td style="text-align:center; vertical-align:middle;">
                                    <span class="lb-medal <?= $medalClass ?>" style="width:26px;height:26px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-weight:700;font-size:12px;">
                                        <?= $rank <= 3 ? ['🥇','🥈','🥉'][$rank-1] : $rank ?>
                                    </span>
                                </td>
                                <td style="vertical-align:middle; font-weight:<?= $isMe ? '700' : '600' ?>; color:<?= $isMe ? 'var(--navy)' : 'inherit' ?>;">
                                    <?= htmlspecialchars($lb['first_name'] . ' ' . $lb['last_name']) ?>
                                    <?php if ($isMe): ?>
                                        <span class="badge bg-warning text-dark ms-1" style="font-size:10px;padding:3px 6px;border-radius:4px;vertical-align:middle;">YOU</span>
                                    <?php endif; ?>
                                </td>
                                <td style="vertical-align:middle;"><span class="badge-course"><?= htmlspecialchars($lb['course']) ?></span></td>
                                <td style="vertical-align:middle;"><span class="badge-year"><?= $lvl . $suffix ?> Yr</span></td>
                                <td style="text-align:center; vertical-align:middle;">
                                    <span style="font-weight:700;font-size:14px;color:var(--gold);"><?= $lb['sitin_count'] ?></span>
                                </td>
                                <td style="text-align:center; vertical-align:middle;">
                                    <span style="font-weight:600;font-size:14px;color:var(--text-secondary);"><?= number_format($lb['total_hours'], 2) ?> hrs</span>
                                </td>
                                <td style="text-align:center; vertical-align:middle;">
                                    <span style="font-weight:700;font-size:14px;color:var(--green);"><?= (int)$lb['points'] ?></span>
                                </td>
                                <td style="text-align:center; vertical-align:middle;">
                                    <span class="badge bg-primary" style="font-size:13px;font-weight:700;padding:4px 8px;border-radius:6px;"><?= number_format($score, 2) ?></span>
                                </td>
                                <td style="vertical-align:middle;">
                                    <div style="background:var(--border);border-radius:4px;height:8px;overflow:hidden;width:100%;">
                                        <div style="width:<?= $pct ?>%;height:8px;border-radius:4px;background:var(--navy);"></div>
                                    </div>
                                    <div style="font-size:10px;color:var(--text-muted);margin-top:2px;"><?= $pct ?>% of top</div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>

            </div>
            <div class="modal-footer border-0">
                <button class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

</body>
</html>