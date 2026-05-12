<?php
session_start();
require_once __DIR__ . '/dbconfig.php';

// Auth guard
if (!isset($_SESSION['admin_id'])) {
    header('Location: admin_login.php');
    exit;
}

$pdo       = getDBConnection();
$adminName = $_SESSION['admin_name'] ?? 'Administrator';

// ── AJAX: student search for navbar sit-in modal ──────────────────────────────
if (isset($_GET['sitin_ajax'])) {
    $q    = '%' . trim($_GET['q'] ?? '') . '%';
    $rows = $pdo->prepare("
        SELECT id, id_number, first_name, middle_name, last_name, course, remaining_sessions, active_sitin
        FROM students
        WHERE id_number LIKE ? OR first_name LIKE ? OR last_name LIKE ?
        LIMIT 8
    ");
    $rows->execute([$q, $q, $q]);
    $out = [];
    foreach ($rows->fetchAll() as $r) {
        $out[] = [
            'id'           => $r['id'],
            'id_number'    => $r['id_number'],
            'name'         => trim($r['first_name'] . ' ' . ($r['middle_name'] ? $r['middle_name'] . ' ' : '') . $r['last_name']),
            'course'       => $r['course'],
            'remaining'    => (int)$r['remaining_sessions'],
            'active_sitin' => (int)$r['active_sitin'],
        ];
    }
    header('Content-Type: application/json');
    echo json_encode($out);
    exit;
}

// ── Ensure remaining_sessions column exists on students ──────────────────────
try {
    $pdo->exec("ALTER TABLE students ADD COLUMN remaining_sessions INT NOT NULL DEFAULT 30");
} catch (PDOException $e) { /* column already exists — ignore */ }

// ── Ensure active_sitin column exists on students ────────────────────────────
try {
    $pdo->exec("ALTER TABLE students ADD COLUMN active_sitin TINYINT(1) NOT NULL DEFAULT 0");
} catch (PDOException $e) { /* already exists */ }

// ── Ensure lab column exists on sit_in_sessions (for existing installs) ─────
try {
    $pdo->exec("ALTER TABLE sit_in_sessions ADD COLUMN lab VARCHAR(20) NOT NULL DEFAULT ''");
} catch (PDOException $e) { /* already exists */ }

// ── Ensure sit_in_sessions table exists ──────────────────────────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS sit_in_sessions (
        id                 INT AUTO_INCREMENT PRIMARY KEY,
        student_id         INT NOT NULL,
        purpose            VARCHAR(100) NOT NULL,
        lab                VARCHAR(20)  NOT NULL DEFAULT '',
        logged_out         TINYINT(1)   NOT NULL DEFAULT 0,
        logged_out_at      DATETIME     DEFAULT NULL,
        created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
");

// ── Ensure logged_out columns exist on existing installs ─────────────────────
try {
    $pdo->exec("ALTER TABLE sit_in_sessions ADD COLUMN logged_out TINYINT(1) NOT NULL DEFAULT 0");
} catch (PDOException $e) { /* already exists */ }
try {
    $pdo->exec("ALTER TABLE sit_in_sessions ADD COLUMN logged_out_at DATETIME DEFAULT NULL");
} catch (PDOException $e) { /* already exists */ }

// ── Handle Sit-in Form Submission (POST) ─────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sitin_student_id'])) {
    $sid     = (int)($_POST['sitin_student_id'] ?? 0);
    $purpose = trim($_POST['purpose'] ?? '');
    $lab     = trim($_POST['lab']     ?? '');

    if ($sid > 0 && $purpose !== '' && $lab !== '') {
        // Check remaining sessions AND active sit-in status
        $chk = $pdo->prepare("SELECT remaining_sessions, active_sitin FROM students WHERE id = ? LIMIT 1");
        $chk->execute([$sid]);
        $row        = $chk->fetch();
        $rem        = (int)($row['remaining_sessions'] ?? 0);
        $already_in = (int)($row['active_sitin']       ?? 0);

        if ($already_in) {
            $sitin_error = 'This student is currently sitting in and cannot sit in again until they log out.';
        } elseif ($rem > 0) {
            // Insert sit-in record — session is deducted only when the student logs out
            $pdo->prepare("INSERT INTO sit_in_sessions (student_id, purpose, lab) VALUES (?, ?, ?)")
                ->execute([$sid, $purpose, $lab]);
            $pdo->prepare("UPDATE students SET active_sitin = 1 WHERE id = ?")
                ->execute([$sid]);
            $sitin_success = 'Sit-in recorded successfully. Session will be deducted upon logout.';
        } else {
            $sitin_error = 'This student has no remaining sessions.';
        }
    } else {
        $sitin_error = 'Invalid sit-in submission.';
    }

    // After processing, rebuild query string and redirect to avoid re-submit
    $qs = http_build_query([
        'search'       => $_GET['search'] ?? '',
        'course'       => $_GET['course'] ?? '',
        'year'         => $_GET['year']   ?? '',
        'page'         => $_GET['page']   ?? 1,
        'open_student' => $sid,
        'sitin_done'   => isset($sitin_success) ? '1' : '0',
    ]);
    header("Location: admin_dashboard.php?$qs");
    exit;
}

// ── Handle Admin Sit-in Log Out (POST) ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sitin_logout_id'])) {
    $logout_id = (int)$_POST['sitin_logout_id'];
    // Mark the active sit-in record as logged out
    $pdo->prepare("
        UPDATE sit_in_sessions
        SET logged_out = 1, logged_out_at = NOW()
        WHERE student_id = ? AND logged_out = 0
    ")->execute([$logout_id]);
    // Deduct session now that the student has finished sitting in
    $pdo->prepare("
        UPDATE students
        SET active_sitin = 0,
            remaining_sessions = GREATEST(remaining_sessions - 1, 0)
        WHERE id = ?
    ")->execute([$logout_id]);
    $qs = http_build_query(['tab' => 'students', 'search' => $_GET['search'] ?? '', 'course' => $_GET['course'] ?? '', 'year' => $_GET['year'] ?? '', 'page' => $_GET['page'] ?? 1]);
    header("Location: admin_dashboard.php?$qs&sitin_logout=1");
    exit;
}

// ── Handle Delete (POST) ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    $del_id = (int)$_POST['delete_id'];
    $s = $pdo->prepare("SELECT profile_picture FROM students WHERE id = ?");
    $s->execute([$del_id]);
    $row = $s->fetch();
    if ($row && !empty($row['profile_picture'])) {
        $path = __DIR__ . '/' . $row['profile_picture'];
        if (file_exists($path)) unlink($path);
    }
    $pdo->prepare("DELETE FROM students WHERE id = ?")->execute([$del_id]);
    $qs = http_build_query(['search' => $_GET['search'] ?? '', 'course' => $_GET['course'] ?? '', 'year' => $_GET['year'] ?? '', 'page' => $_GET['page'] ?? 1]);
    header("Location: admin_dashboard.php?$qs&deleted=1");
    exit;
}

// ── Handle Reset Session (POST) ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_session_id'])) {
    $reset_id = (int)$_POST['reset_session_id'];
    $pdo->prepare("UPDATE students SET remaining_sessions = 30 WHERE id = ?")
        ->execute([$reset_id]);
    $qs = http_build_query(['tab' => 'students', 'search' => $_GET['search'] ?? '', 'course' => $_GET['course'] ?? '', 'year' => $_GET['year'] ?? '', 'page' => $_GET['page'] ?? 1]);
    header("Location: admin_dashboard.php?$qs&session_reset=1");
    exit;
}

// ── Handle Add Student (POST) ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_student'])) {
    $as_id_number    = trim($_POST['as_id_number']    ?? '');
    $as_first_name   = trim($_POST['as_first_name']   ?? '');
    $as_middle_name  = trim($_POST['as_middle_name']  ?? '');
    $as_last_name    = trim($_POST['as_last_name']    ?? '');
    $as_address      = trim($_POST['as_address']      ?? '');
    $as_course       = trim($_POST['as_course']       ?? '');
    $as_course_level = trim($_POST['as_course_level'] ?? '');
    $as_email        = trim($_POST['as_email']        ?? '');
    $as_password     = $_POST['as_password']          ?? '';
    $add_error       = '';

    if (!$as_id_number || !$as_first_name || !$as_last_name || !$as_course || !$as_course_level || !$as_email || !$as_password) {
        $add_error = 'Please fill in all required fields.';
    } elseif (!filter_var($as_email, FILTER_VALIDATE_EMAIL)) {
        $add_error = 'Please enter a valid email address.';
    } elseif (strlen($as_password) < 8) {
        $add_error = 'Password must be at least 8 characters.';
    } else {
        $chk = $pdo->prepare("SELECT id FROM students WHERE id_number = ? OR email = ? LIMIT 1");
        $chk->execute([$as_id_number, $as_email]);
        if ($chk->fetch()) {
            $add_error = 'A student with that ID number or email already exists.';
        } else {
            $pdo->prepare("
                INSERT INTO students (id_number, first_name, middle_name, last_name, address, course, course_level, email, password)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([$as_id_number, $as_first_name, $as_middle_name, $as_last_name, $as_address, $as_course, $as_course_level, $as_email, password_hash($as_password, PASSWORD_DEFAULT)]);
            $qs = http_build_query(['tab' => 'students', 'search' => $_GET['search'] ?? '', 'course' => $_GET['course'] ?? '', 'year' => $_GET['year'] ?? '', 'page' => $_GET['page'] ?? 1]);
            header("Location: admin_dashboard.php?$qs&student_added=1");
            exit;
        }
    }
}

// ── Search / filter parameters ────────────────────────────────────────────────
$search        = trim($_GET['search'] ?? '');
$filter_course = trim($_GET['course'] ?? '');
$filter_year   = trim($_GET['year']   ?? '');
$page          = max(1, (int)($_GET['page'] ?? 1));
$per_page      = 10;
$offset        = ($page - 1) * $per_page;
$open_student  = (int)($_GET['open_student'] ?? 0);
$sitin_done    = ($_GET['sitin_done'] ?? '') === '1';

// ── Build query ───────────────────────────────────────────────────────────────
$where  = [];
$params = [];

if ($search !== '') {
    $where[]  = "(id_number LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR email LIKE ?)";
    $like     = '%' . $search . '%';
    $params   = array_merge($params, [$like, $like, $like, $like]);
}
if ($filter_course !== '') {
    $where[]  = "course = ?";
    $params[] = $filter_course;
}
if ($filter_year !== '') {
    $where[]  = "course_level = ?";
    $params[] = $filter_year;
}

$whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// Total count
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM students $whereSQL");
$countStmt->execute($params);
$total_rows  = (int)$countStmt->fetchColumn();
$total_pages = max(1, (int)ceil($total_rows / $per_page));
$page        = min($page, $total_pages);
$offset      = ($page - 1) * $per_page;

// Fetch students (include remaining_sessions and active_sitin)
$dataStmt = $pdo->prepare("
    SELECT id, id_number, first_name, middle_name, last_name,
           course, course_level, email, address, profile_picture, remaining_sessions, active_sitin
    FROM students
    $whereSQL
    ORDER BY last_name ASC, first_name ASC
    LIMIT $per_page OFFSET $offset
");
$dataStmt->execute($params);
$students = $dataStmt->fetchAll();

// If we need to auto-open a modal, fetch that student's fresh data
$open_student_data = null;
if ($open_student > 0) {
    $os = $pdo->prepare("
        SELECT id, id_number, first_name, middle_name, last_name,
               course, course_level, email, address, profile_picture, remaining_sessions, active_sitin
        FROM students WHERE id = ? LIMIT 1
    ");
    $os->execute([$open_student]);
    $open_student_data = $os->fetch();
}

$total_students = (int)$pdo->query("SELECT COUNT(*) FROM students")->fetchColumn();

// ── Ensure announcements table exists ────────────────────────────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS announcements (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        title      VARCHAR(200) NOT NULL,
        body       TEXT NOT NULL,
        created_by VARCHAR(100) NOT NULL DEFAULT 'Administrator',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
");

// ── Handle Announcement Submission ───────────────────────────────────────────
$ann_success = '';
$ann_error   = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ann_title'])) {
    $ann_title = trim($_POST['ann_title'] ?? '');
    $ann_body  = trim($_POST['ann_body']  ?? '');
    if ($ann_title === '' || $ann_body === '') {
        $ann_error = 'Please fill in both the title and body.';
    } else {
        $pdo->prepare("INSERT INTO announcements (title, body, created_by) VALUES (?, ?, ?)")
            ->execute([$ann_title, $ann_body, $adminName]);
        header("Location: admin_dashboard.php?tab=dashboard&ann_posted=1");
        exit;
    }
}

// ── Handle Announcement Delete ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_ann_id'])) {
    $pdo->prepare("DELETE FROM announcements WHERE id = ?")->execute([(int)$_POST['delete_ann_id']]);
    header("Location: admin_dashboard.php?tab=dashboard&ann_deleted=1");
    exit;
}

// ── Ensure reservations table exists (matches student dashboard schema) ───────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS reservations (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        student_id  INT NOT NULL,
        lab         VARCHAR(20)  NOT NULL,
        purpose     VARCHAR(100) NOT NULL,
        reserved_at DATETIME     NOT NULL,
        status      ENUM('pending','approved','cancelled') NOT NULL DEFAULT 'pending',
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
");
// ── Ensure updated_at column exists for notification tracking ─────────────────
try {
    $pdo->exec("ALTER TABLE reservations ADD COLUMN updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP");
} catch (PDOException $e) { /* already exists */ }
// ── Migrate old schema: add reserved_at if missing (date+time_slot → reserved_at) ─
try {
    $pdo->exec("ALTER TABLE reservations ADD COLUMN reserved_at DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'");
    // Migrate existing rows that have old date/time_slot columns
    try {
        $pdo->exec("UPDATE reservations SET reserved_at = CONCAT(date, ' ', IFNULL(time_slot, '00:00'), ':00') WHERE reserved_at = '2000-01-01 00:00:00'");
        $pdo->exec("ALTER TABLE reservations DROP COLUMN date");
        $pdo->exec("ALTER TABLE reservations DROP COLUMN time_slot");
    } catch (PDOException $e) { /* old columns may not exist */ }
} catch (PDOException $e) { /* reserved_at already exists */ }
// ── Normalise status ENUM (add 'cancelled' if the column was created with 'rejected') ─
try {
    $pdo->exec("ALTER TABLE reservations MODIFY status ENUM('pending','approved','cancelled','rejected') NOT NULL DEFAULT 'pending'");
    $pdo->exec("UPDATE reservations SET status='cancelled' WHERE status='rejected'");
    $pdo->exec("ALTER TABLE reservations MODIFY status ENUM('pending','approved','cancelled') NOT NULL DEFAULT 'pending'");
} catch (PDOException $e) { /* ignore */ }

// ── Ensure lab_software table exists ──────────────────────────────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS lab_software (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        lab         VARCHAR(20)  NOT NULL,
        name        VARCHAR(100) NOT NULL,
        available   TINYINT(1)   NOT NULL DEFAULT 1,
        updated_by  VARCHAR(100) NOT NULL DEFAULT 'Administrator',
        updated_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_lab_name (lab, name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
");

// ── Seed default software list if table is empty ──────────────────────────────
$swCount = (int)$pdo->query("SELECT COUNT(*) FROM lab_software")->fetchColumn();
if ($swCount === 0) {
    $defaultSoftware = [
        'Lab 526' => [
            ['Microsoft Office', 1], ['Visual Studio Code', 1], ['NetBeans IDE', 1],
            ['XAMPP', 1], ['Eclipse IDE', 1], ['Python 3', 1], ['Java JDK', 1],
            ['MySQL Workbench', 1], ['Adobe Photoshop', 0], ['Android Studio', 0],
            ['Cisco Packet Tracer', 1], ['VirtualBox', 0],
        ],
        'Lab 528' => [
            ['Microsoft Office', 1], ['Visual Studio Code', 1], ['NetBeans IDE', 0],
            ['XAMPP', 1], ['Eclipse IDE', 1], ['Python 3', 1], ['Java JDK', 1],
            ['MySQL Workbench', 1], ['Adobe Photoshop', 1], ['Android Studio', 1],
            ['Cisco Packet Tracer', 0], ['VirtualBox', 1],
        ],
        'Lab 530' => [
            ['Microsoft Office', 1], ['Visual Studio Code', 1], ['NetBeans IDE', 1],
            ['XAMPP', 0], ['Eclipse IDE', 0], ['Python 3', 1], ['Java JDK', 1],
            ['MySQL Workbench', 0], ['Adobe Photoshop', 1], ['Android Studio', 1],
            ['Cisco Packet Tracer', 1], ['VirtualBox', 1],
        ],
        'Lab 544' => [
            ['Microsoft Office', 1], ['Visual Studio Code', 0], ['NetBeans IDE', 1],
            ['XAMPP', 1], ['Eclipse IDE', 1], ['Python 3', 0], ['Java JDK', 1],
            ['MySQL Workbench', 1], ['Adobe Photoshop', 0], ['Android Studio', 0],
            ['Cisco Packet Tracer', 1], ['VirtualBox', 1],
        ],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO lab_software (lab, name, available) VALUES (?,?,?)");
    foreach ($defaultSoftware as $lab => $apps) {
        foreach ($apps as [$appName, $avail]) {
            $ins->execute([$lab, $appName, $avail]);
        }
    }
}

// ── Handle Software Availability Toggle ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_sw_id'])) {
    $toggleId = (int)$_POST['toggle_sw_id'];
    $pdo->prepare("UPDATE lab_software SET available = 1 - available, updated_by = ? WHERE id = ?")
        ->execute([$adminName, $toggleId]);
    header("Location: admin_dashboard.php?tab=software&sw_toggled=1&sw_lab=" . urlencode($_POST['sw_lab'] ?? ''));
    exit;
}

// ── Handle Add Software to Lab ────────────────────────────────────────────────
$sw_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_sw_name'])) {
    $addLab  = trim($_POST['add_sw_lab']  ?? '');
    $addName = trim($_POST['add_sw_name'] ?? '');
    if ($addLab && $addName) {
        try {
            $pdo->prepare("INSERT INTO lab_software (lab, name, available, updated_by) VALUES (?,?,1,?)")
                ->execute([$addLab, $addName, $adminName]);
            header("Location: admin_dashboard.php?tab=software&sw_added=1&sw_lab=" . urlencode($addLab));
            exit;
        } catch (PDOException $e) {
            $sw_error = '"' . htmlspecialchars($addName) . '" already exists in ' . htmlspecialchars($addLab) . '.';
        }
    } else {
        $sw_error = 'Please provide both a lab and a software name.';
    }
}

// ── Handle Delete Software from Lab ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_sw_id'])) {
    $delId = (int)$_POST['delete_sw_id'];
    $delLab = $_POST['sw_lab'] ?? '';
    $pdo->prepare("DELETE FROM lab_software WHERE id = ?")->execute([$delId]);
    header("Location: admin_dashboard.php?tab=software&sw_deleted=1&sw_lab=" . urlencode($delLab));
    exit;
}

// ── Ensure reservation_settings table exists ──────────────────────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS reservation_settings (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        setting_key VARCHAR(50) NOT NULL UNIQUE,
        setting_val VARCHAR(10) NOT NULL DEFAULT '1'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
");
// Seed default enabled setting
$pdo->exec("INSERT IGNORE INTO reservation_settings (setting_key, setting_val) VALUES ('reservations_enabled', '1')");

// ── Handle Reservation Toggle ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_reservations'])) {
    $cur = (string)$pdo->query("SELECT setting_val FROM reservation_settings WHERE setting_key='reservations_enabled'")->fetchColumn();
    $new = $cur === '1' ? '0' : '1';
    $pdo->prepare("UPDATE reservation_settings SET setting_val=? WHERE setting_key='reservations_enabled'")->execute([$new]);
    header("Location: admin_dashboard.php?tab=reservations&toggled=" . ($new === '1' ? 'on' : 'off'));
    exit;
}

// ── Handle Reservation Status Update ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['res_action'], $_POST['res_id'])) {
    $action = $_POST['res_action'];
    $resId  = (int)$_POST['res_id'];
    if (in_array($action, ['approved','cancelled'])) {
        $pdo->prepare("UPDATE reservations SET status=?, updated_at=NOW() WHERE id=?")->execute([$action, $resId]);
    }
    header("Location: admin_dashboard.php?tab=reservations&res_updated=1");
    exit;
}

// ── Fetch lab software grouped by lab ────────────────────────────────────────
$labSoftwareRows = $pdo->query("SELECT * FROM lab_software ORDER BY lab ASC, name ASC")->fetchAll();
$labSoftwareByLab = [];
foreach ($labSoftwareRows as $row) {
    $labSoftwareByLab[$row['lab']][] = $row;
}
$allLabs = ['Lab 526', 'Lab 528', 'Lab 530', 'Lab 544'];
// Active lab tab from GET (persisted across toggle/add/delete redirects)
$activeSWLab = $_GET['sw_lab'] ?? $allLabs[0];
if (!in_array($activeSWLab, $allLabs)) $activeSWLab = $allLabs[0];

// ── Fetch extra data for new tabs ─────────────────────────────────────────────
// Reservations
$reservationsEnabled = $pdo->query("SELECT setting_val FROM reservation_settings WHERE setting_key='reservations_enabled'")->fetchColumn();
$reservations = $pdo->query("
    SELECT r.id, r.lab, r.purpose, r.reserved_at, r.status, r.created_at,
           s.first_name, s.last_name, s.id_number, s.course
    FROM reservations r
    JOIN students s ON s.id = r.student_id
    ORDER BY r.reserved_at DESC
    LIMIT 50
")->fetchAll();

// Analytics — daily sit-ins last 14 days
$dailyStats = $pdo->query("
    SELECT DATE(created_at) AS day, COUNT(*) AS cnt
    FROM sit_in_sessions
    WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
    GROUP BY DATE(created_at)
    ORDER BY day ASC
")->fetchAll();

// Analytics — course breakdown
$courseStats = $pdo->query("
    SELECT s.course, COUNT(ss.id) AS cnt
    FROM sit_in_sessions ss
    JOIN students s ON s.id = ss.student_id
    GROUP BY s.course ORDER BY cnt DESC
")->fetchAll();

// Leaderboard — top students by sit-in count
$leaderboard = $pdo->query("
    SELECT s.first_name, s.last_name, s.id_number, s.course, s.course_level,
           COUNT(ss.id) AS sitin_count
    FROM sit_in_sessions ss
    JOIN students s ON s.id = ss.student_id
    GROUP BY s.id
    ORDER BY sitin_count DESC
    LIMIT 20
")->fetchAll();

// ── Sit-in Statistics ─────────────────────────────────────────────────────────
$total_sitins   = (int)$pdo->query("SELECT COUNT(*) FROM sit_in_sessions")->fetchColumn();
$active_sitins  = (int)$pdo->query("SELECT COUNT(DISTINCT student_id) FROM sit_in_sessions WHERE DATE(created_at) = CURDATE()")->fetchColumn();
$sitins_today   = (int)$pdo->query("SELECT COUNT(*) FROM sit_in_sessions WHERE DATE(created_at) = CURDATE()")->fetchColumn();

// Per-purpose breakdown
$purposeRows = $pdo->query("SELECT purpose, COUNT(*) AS cnt FROM sit_in_sessions GROUP BY purpose ORDER BY cnt DESC")->fetchAll();

// Per-lab breakdown
$labRows = $pdo->query("SELECT lab, COUNT(*) AS cnt FROM sit_in_sessions WHERE lab != '' GROUP BY lab ORDER BY cnt DESC")->fetchAll();

// Recent sit-in records (last 10)
$recentSitins = $pdo->query("
    SELECT s.first_name, s.last_name, s.id_number, s.course,
           ss.purpose, ss.lab, ss.created_at
    FROM sit_in_sessions ss
    JOIN students s ON s.id = ss.student_id
    ORDER BY ss.created_at DESC
    LIMIT 10
")->fetchAll();

// Announcements list
$announcements = $pdo->query("SELECT * FROM announcements ORDER BY created_at DESC LIMIT 20")->fetchAll();

// Current active sit-ins (for tab)
$currentSitins = $pdo->query("
    SELECT s.id, s.id_number, s.first_name, s.middle_name, s.last_name,
           s.course, s.course_level, s.remaining_sessions,
           ss.id AS session_id, ss.purpose, ss.lab, ss.created_at
    FROM sit_in_sessions ss
    JOIN students s ON s.id = ss.student_id
    WHERE ss.logged_out = 0
    ORDER BY ss.created_at ASC
")->fetchAll();

// All sit-in records (for tab) — paginated
$rec_page     = max(1, (int)($_GET['rec_page'] ?? 1));
$rec_per_page = 15;
$rec_offset   = ($rec_page - 1) * $rec_per_page;
$rec_total    = (int)$pdo->query("SELECT COUNT(*) FROM sit_in_sessions")->fetchColumn();
$rec_pages    = max(1, (int)ceil($rec_total / $rec_per_page));
$sitinRecords = $pdo->query("
    SELECT s.id_number, s.first_name, s.last_name, s.course,
           ss.purpose, ss.lab, ss.created_at,
           ss.logged_out, ss.logged_out_at
    FROM sit_in_sessions ss
    JOIN students s ON s.id = ss.student_id
    ORDER BY ss.created_at DESC
    LIMIT $rec_per_page OFFSET $rec_offset
")->fetchAll();

// Active tab
$active_tab = $_GET['tab'] ?? 'students';

function yearSuffix(int $n): string {
    return match($n) { 1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th' };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard – CCS Sit-in Monitoring System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
    <style>
        body.dashboard-page { background: transparent; }

        /* ── Sidebar ── */
        .admin-layout { display: flex; min-height: calc(100vh - 56px); position: relative; z-index: 2; }

        .sidebar {
            width: 230px; flex-shrink: 0;
            background: rgba(26, 58, 107, 0.96);
            backdrop-filter: blur(10px);
            padding: 24px 0 16px;
            display: flex; flex-direction: column;
        }

        .sidebar-brand {
            text-align: center; color: #fff; font-size: 13px; font-weight: 700;
            padding: 0 20px 20px;
            border-bottom: 1px solid rgba(255,255,255,.15);
            margin-bottom: 12px; line-height: 1.4;
        }
        .sidebar-brand span {
            display: block; font-size: 10px; font-weight: 400;
            color: rgba(255,255,255,.6); margin-top: 3px;
            text-transform: uppercase; letter-spacing: 1px;
        }

        .sidebar-nav { list-style: none; padding: 0; margin: 0; flex: 1; }
        .sidebar-nav li a {
            display: flex; align-items: center; gap: 10px;
            padding: 11px 22px; color: rgba(255,255,255,.78);
            text-decoration: none; font-size: 14px;
            transition: background .15s, color .15s;
        }
        .sidebar-nav li a:hover,
        .sidebar-nav li a.active { background: rgba(255,255,255,.12); color: #fff; }
        .sidebar-nav li a .nav-icon { font-size: 16px; }

        .sidebar-footer {
            padding: 16px 22px 8px;
            border-top: 1px solid rgba(255,255,255,.15);
        }
        .sidebar-footer a {
            color: rgba(255,255,255,.6); font-size: 13px;
            text-decoration: none; display: flex; align-items: center; gap: 8px;
        }
        .sidebar-footer a:hover { color: #fff; }

        /* ── Main content ── */
        .admin-main { flex: 1; padding: 28px 32px; overflow-x: auto; }

        /* ── Stat cards ── */
        .stat-card {
            background: rgba(255,255,255,.93); backdrop-filter: blur(8px);
            border-radius: 10px; padding: 22px 26px;
            display: flex; align-items: center; gap: 18px;
            box-shadow: 0 2px 12px rgba(0,0,0,.08);
        }
        .stat-icon {
            width: 52px; height: 52px; border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            font-size: 24px; flex-shrink: 0;
        }
        .stat-icon.blue   { background: #e8f0fe; }
        .stat-icon.purple { background: #f3e8fd; }
        .stat-icon.gold   { background: #fef9e7; }
        .stat-val  { font-size: 28px; font-weight: 700; color: #1a3a6b; line-height: 1; }
        .stat-lbl  { font-size: 13px; color: #777; margin-top: 4px; }

        /* ── Search panel ── */
        .search-panel {
            background: rgba(255,255,255,.93); backdrop-filter: blur(8px);
            border-radius: 10px; padding: 22px 26px;
            box-shadow: 0 2px 12px rgba(0,0,0,.08);
        }
        .search-panel h6 { font-weight: 700; color: #1a3a6b; margin-bottom: 16px; font-size: 16px; }

        /* ── Table ── */
        .student-table-wrap {
            background: rgba(255,255,255,.93); backdrop-filter: blur(8px);
            border-radius: 10px; box-shadow: 0 2px 12px rgba(0,0,0,.08); overflow: hidden;
        }
        .table-header-bar {
            display: flex; align-items: center; justify-content: space-between;
            padding: 16px 22px; border-bottom: 1px solid #f0f0f0;
        }
        .table-title  { font-weight: 700; font-size: 15px; color: #1a3a6b; }
        .result-count { font-size: 12px; color: #888; }

        table.students-tbl { margin: 0; }
        table.students-tbl thead th {
            background: #1a3a6b; color: #fff; font-size: 12.5px;
            font-weight: 600; padding: 12px 16px; border: none; white-space: nowrap;
        }
        table.students-tbl tbody tr:hover { background: #f5f0ff; }
        table.students-tbl tbody td {
            font-size: 13.5px; padding: 11px 16px;
            vertical-align: middle; color: #333;
        }

        .student-avatar-sm {
            width: 36px; height: 36px; border-radius: 50%;
            object-fit: cover; border: 2px solid #6a0dad;
        }
        .student-initials-sm {
            width: 36px; height: 36px; border-radius: 50%;
            background: linear-gradient(135deg, #6a0dad, #f5c518);
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 13px; font-weight: 700; color: #fff; flex-shrink: 0;
        }

        .badge-course { background:#e8f0fe; color:#1a3a6b; font-size:11px; font-weight:700; padding:3px 9px; border-radius:20px; }
        .badge-year   { background:#f3e8fd; color:#6a0dad; font-size:11px; font-weight:700; padding:3px 9px; border-radius:20px; }
        .badge-sessions-ok  { background:#d4edda; color:#155724; font-size:11px; font-weight:700; padding:3px 9px; border-radius:20px; }
        .badge-sessions-low { background:#fff3cd; color:#856404; font-size:11px; font-weight:700; padding:3px 9px; border-radius:20px; }
        .badge-sessions-out { background:#f8d7da; color:#721c24; font-size:11px; font-weight:700; padding:3px 9px; border-radius:20px; }

        /* Pagination */
        .pagination .page-link { color: #1a3a6b; font-size: 13px; }
        .pagination .page-item.active .page-link { background: #1a3a6b; border-color: #1a3a6b; color: #fff; }

        /* ── View modal ── */
        .modal-student-name { font-size: 20px; font-weight: 700; color: #1a3a6b; }
        .info-row { display: flex; gap: 8px; margin-bottom: 9px; font-size: 14px; }
        .info-label { font-weight: 600; color: #555; min-width: 130px; }
        .info-value { color: #222; }

        /* ── Sit-in form section ── */
        .sitin-section {
            margin-top: 20px;
            padding-top: 18px;
            border-top: 2px solid #e9ecef;
        }
        .sitin-section h6 {
            font-weight: 700; color: #1a3a6b; font-size: 15px; margin-bottom: 14px;
        }
        .sessions-badge-lg {
            display: inline-flex; align-items: center; gap: 6px;
            font-size: 13px; font-weight: 600; padding: 6px 14px;
            border-radius: 20px; margin-bottom: 14px;
        }
        .sessions-badge-lg.ok  { background: #d4edda; color: #155724; }
        .sessions-badge-lg.low { background: #fff3cd; color: #856404; }
        .sessions-badge-lg.out { background: #f8d7da; color: #721c24; }
        .btn-sitin {
            background: linear-gradient(to right, #6a0dad, #f5c518);
            color: #fff; border: none; border-radius: 4px;
            padding: 9px 24px; font-size: 14px; font-weight: 600; width: 100%;
        }
        .btn-sitin:hover { background: linear-gradient(to right, #550a9e, #e0b010); color: #fff; }
        .btn-sitin:disabled { opacity: .55; cursor: not-allowed; }

        /* ── Dashboard Overview Panel ── */
        .overview-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 24px;
        }
        @media (max-width: 900px) { .overview-grid { grid-template-columns: 1fr; } }

        .panel-card {
            background: rgba(255,255,255,.93); backdrop-filter: blur(8px);
            border-radius: 10px; padding: 22px 24px;
            box-shadow: 0 2px 12px rgba(0,0,0,.08);
        }
        .panel-card h6 {
            font-weight: 700; color: #1a3a6b; font-size: 15px;
            margin-bottom: 16px; border-bottom: 2px solid #e9ecef; padding-bottom: 8px;
        }

        .breakdown-row {
            display: flex; align-items: center; justify-content: space-between;
            padding: 7px 0; border-bottom: 1px solid #f0f0f0; font-size: 13.5px;
        }
        .breakdown-row:last-child { border-bottom: none; }
        .breakdown-bar-wrap { flex: 1; margin: 0 12px; background: #e9ecef; border-radius: 4px; height: 8px; }
        .breakdown-bar { height: 8px; border-radius: 4px; background: linear-gradient(to right, #6a0dad, #f5c518); }
        .breakdown-count { font-weight: 700; color: #1a3a6b; min-width: 32px; text-align: right; }

        .recent-sitin-table th { background: #1a3a6b; color: #fff; font-size: 12px; padding: 9px 12px; }
        .recent-sitin-table td { font-size: 13px; padding: 8px 12px; vertical-align: middle; }
        .recent-sitin-table tr:hover td { background: #f5f0ff; }

        /* ── Announcement Form ── */
        .ann-form-card {
            background: rgba(255,255,255,.93); backdrop-filter: blur(8px);
            border-radius: 10px; padding: 26px 30px;
            box-shadow: 0 2px 12px rgba(0,0,0,.08);
            margin-bottom: 22px;
        }
        .ann-form-card h6 { font-weight: 700; color: #1a3a6b; font-size: 15px; margin-bottom: 16px; }

        .ann-item {
            background: rgba(255,255,255,.93); backdrop-filter: blur(8px);
            border-radius: 10px; padding: 18px 22px;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
            margin-bottom: 14px; border-left: 4px solid #6a0dad;
        }
        .ann-item-title { font-weight: 700; color: #1a3a6b; font-size: 15px; }
        .ann-item-meta  { font-size: 12px; color: #888; margin: 3px 0 8px; }
        .ann-item-body  { font-size: 14px; color: #333; white-space: pre-wrap; }

        /* ── Navbar Sit-in Button ── */
        .btn-sitin-nav {
            background: linear-gradient(to right, #6a0dad, #f5c518);
            color: #fff; border: none; border-radius: 6px;
            padding: 6px 18px; font-size: 14px; font-weight: 600;
            transition: opacity .15s;
        }
        .btn-sitin-nav:hover { opacity: .88; color: #fff; }

        /* ── Navbar Sit-in Modal ── */
        #navSitinModal .student-result-card {
            background: #f5f0ff; border-radius: 8px; padding: 12px 16px;
            margin-top: 12px; border-left: 4px solid #6a0dad; font-size: 13.5px;
        }

        /* ── Reports Tab ── */
        .report-card {
            background: rgba(255,255,255,.93); backdrop-filter: blur(8px);
            border-radius: 10px; padding: 28px 30px;
            box-shadow: 0 2px 12px rgba(0,0,0,.08);
            border-left: 4px solid #6a0dad;
            transition: box-shadow .2s;
        }
        .report-card:hover { box-shadow: 0 4px 20px rgba(106,13,173,.15); }
        .report-card h6 { font-weight: 700; color: #1a3a6b; font-size: 15px; margin-bottom: 8px; }
        .report-card p  { font-size: 13px; color: #666; margin-bottom: 16px; }
        .btn-report { background: linear-gradient(135deg,#6a0dad,#f5c518); color:#fff; border:none;
                      border-radius:6px; padding:8px 20px; font-size:13.5px; font-weight:600; }
        .btn-report:hover { opacity:.88; color:#fff; }

        /* ── Leaderboard ── */
        .lb-medal-1 { background: linear-gradient(135deg,#ffd700,#ffb700); color:#7a5800; }
        .lb-medal-2 { background: linear-gradient(135deg,#c0c0c0,#a8a8a8); color:#444; }
        .lb-medal-3 { background: linear-gradient(135deg,#cd7f32,#b06020); color:#fff; }
        .lb-rank-badge {
            width:30px; height:30px; border-radius:50%; display:inline-flex;
            align-items:center; justify-content:center; font-size:13px; font-weight:700;
            background:#e9ecef; color:#555;
        }

        /* ── Analytics bar chart ── */
        .analytics-bar-wrap { display:flex; align-items:flex-end; gap:4px; height:140px; margin-top:10px; }
        .analytics-bar-col  { display:flex; flex-direction:column; align-items:center; flex:1; }
        .analytics-bar      { width:100%; border-radius:4px 4px 0 0;
                              background:linear-gradient(to top,#6a0dad,#f5c518); min-height:4px; }
        .analytics-bar-label{ font-size:10px; color:#888; margin-top:4px; transform:rotate(-45deg);
                               transform-origin:top left; white-space:nowrap; }

        /* ── Toggle switch ── */
        .toggle-switch { position:relative; display:inline-block; width:52px; height:28px; }
        .toggle-switch input { opacity:0; width:0; height:0; }
        .toggle-slider {
            position:absolute; cursor:pointer; top:0; left:0; right:0; bottom:0;
            background:#ccc; border-radius:28px; transition:.3s;
        }
        .toggle-slider:before {
            content:""; position:absolute; width:20px; height:20px;
            left:4px; bottom:4px; background:#fff; border-radius:50%; transition:.3s;
        }
        input:checked + .toggle-slider { background:#28a745; }
        input:checked + .toggle-slider:before { transform:translateX(24px); }

        /* ── Software upload ── */
        .sw-card {
            background:rgba(255,255,255,.93); backdrop-filter:blur(8px);
            border-radius:10px; padding:18px 20px;
            box-shadow:0 2px 8px rgba(0,0,0,.08);
            border-left:4px solid #1a3a6b; margin-bottom:12px;
            display:flex; align-items:center; justify-content:space-between; gap:12px;
        }
        .sw-icon { font-size:28px; }
        .sw-name { font-weight:700; color:#1a3a6b; font-size:14px; }
        .sw-meta { font-size:12px; color:#888; }

        /* ── AI Recommend ── */
        .ai-card {
            background:rgba(255,255,255,.93); backdrop-filter:blur(8px);
            border-radius:10px; padding:28px 30px;
            box-shadow:0 2px 12px rgba(0,0,0,.08);
        }
        .ai-response {
            background:#f5f0ff; border-left:4px solid #6a0dad;
            border-radius:8px; padding:18px 20px;
            font-size:14px; color:#333; line-height:1.8; white-space:pre-wrap;
        }
        .ai-thinking { color:#888; font-size:13px; font-style:italic; }
    </style>
</head>
<body class="dashboard-page">

<!-- Video Background -->
<video autoplay muted loop playsinline id="bgVideo">
    <source src="https://motionbgs.com/media/997/windows-colorful-waves.1920x1080.mp4" type="video/mp4">
</video>

<!-- Navbar -->
<nav class="navbar navbar-expand-lg">
    <div class="container-fluid px-4">
        <div class="navbar-logo">
            <img src="images/ccs-logo.png" alt="CCS Logo">
        </div>
        <a class="navbar-brand" href="#">College of Computer Studies Sit-in Monitoring System</a>
        <div class="ms-auto d-flex gap-3 align-items-center">
            <button class="btn btn-sitin-nav" data-bs-toggle="modal" data-bs-target="#navSitinModal">
                🪑 Sit-in
            </button>
            <span class="nav-link" style="opacity:.8;font-size:13px;">
                🛡️ <?= htmlspecialchars($adminName) ?>
            </span>
            <a class="nav-link" href="admin_logout.php">🚪 Logout</a>
        </div>
    </div>
</nav>

<div class="admin-layout">

    <!-- ══ Sidebar ══ -->
    <aside class="sidebar">
        <div class="sidebar-brand">
            🛡️ Admin Panel
            <span>CCS Sit-in Monitor</span>
        </div>
        <ul class="sidebar-nav">
            <li><a href="admin_dashboard.php?tab=dashboard"      class="<?= $active_tab === 'dashboard'      ? 'active' : '' ?>"><span class="nav-icon">🏠</span> Dashboard</a></li>
            <li><a href="admin_dashboard.php?tab=students"        class="<?= $active_tab === 'students'        ? 'active' : '' ?>"><span class="nav-icon">👥</span> Students</a></li>
            <li><a href="admin_dashboard.php?tab=current_sitin"   class="<?= $active_tab === 'current_sitin'   ? 'active' : '' ?>"><span class="nav-icon">🟢</span> Current Sit-in</a></li>
            <li><a href="admin_dashboard.php?tab=sitin_records"   class="<?= $active_tab === 'sitin_records'   ? 'active' : '' ?>"><span class="nav-icon">📋</span> Sit-in Records</a></li>
            <li style="border-top:1px solid rgba(255,255,255,.1);margin-top:6px;padding-top:6px;">
                <a href="admin_dashboard.php?tab=reservations"   class="<?= $active_tab === 'reservations'   ? 'active' : '' ?>"><span class="nav-icon">📅</span> View Reservations</a>
            </li>
            <li><a href="admin_dashboard.php?tab=leaderboard"    class="<?= $active_tab === 'leaderboard'    ? 'active' : '' ?>"><span class="nav-icon">🏆</span> Leaderboard</a></li>
            <li><a href="admin_dashboard.php?tab=analytics"      class="<?= $active_tab === 'analytics'      ? 'active' : '' ?>"><span class="nav-icon">📊</span> Analytics</a></li>
            <li><a href="admin_dashboard.php?tab=reports"        class="<?= $active_tab === 'reports'        ? 'active' : '' ?>"><span class="nav-icon">📄</span> Generate Reports</a></li>
            <li><a href="admin_dashboard.php?tab=software"       class="<?= $active_tab === 'software'       ? 'active' : '' ?>"><span class="nav-icon">💻</span> Software Availability</a></li>
            <li><a href="admin_dashboard.php?tab=ai_recommend"   class="<?= $active_tab === 'ai_recommend'   ? 'active' : '' ?>"><span class="nav-icon">🤖</span> AI Recommendation</a></li>
        </ul>
        <div class="sidebar-footer">
            <a href="admin_logout.php">🚪 Logout</a>
        </div>
    </aside>

    <!-- ══ Main ══ -->
    <main class="admin-main">

        <?php if (isset($_GET['sitin_logout_done'])): ?>
            <div class="alert alert-success alert-dismissible fade show py-2 mb-3" role="alert">
                ✅ Student sit-in session ended successfully.
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['sitin_logout'])): ?>
            <div class="alert alert-info alert-dismissible fade show py-2 mb-3" role="alert">
                🚪 Student sit-in session ended successfully.
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['deleted'])): ?>
            <div class="alert alert-success alert-dismissible fade show py-2 mb-3" role="alert">
                ✅ Student record deleted successfully.
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if ($sitin_done): ?>
            <div class="alert alert-success alert-dismissible fade show py-2 mb-3" role="alert">
                ✅ Sit-in recorded successfully. Remaining sessions updated.
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['sitin_done']) && $_GET['sitin_done'] === '0'): ?>
            <div class="alert alert-danger alert-dismissible fade show py-2 mb-3" role="alert">
                ❌ Sit-in could not be recorded. The student may have no remaining sessions.
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['session_reset'])): ?>
            <div class="alert alert-success alert-dismissible fade show py-2 mb-3" role="alert">
                🔄 Student session has been reset to 30.
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['student_added'])): ?>
            <div class="alert alert-success alert-dismissible fade show py-2 mb-3" role="alert">
                ✅ New student added successfully.
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($add_error) && $add_error): ?>
            <div class="alert alert-danger alert-dismissible fade show py-2 mb-3" role="alert">
                ❌ <?= htmlspecialchars($add_error) ?>
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>
        <?php if (isset($_GET['ann_posted'])): ?>
            <div class="alert alert-success alert-dismissible fade show py-2 mb-3" role="alert">
                📢 Announcement posted successfully.
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>
        <?php if (isset($_GET['ann_deleted'])): ?>
            <div class="alert alert-warning alert-dismissible fade show py-2 mb-3" role="alert">
                🗑 Announcement deleted.
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if ($active_tab === 'dashboard'): ?>
        <!-- ══════════════════════════════════════════════════════════════════════
             DASHBOARD TAB — Announcements (full width)
        ════════════════════════════════════════════════════════════════════════ -->

        <div class="row g-4">

            <!-- Create Announcement Form -->
            <div class="col-lg-5">
                <div class="ann-form-card h-100">
                    <h6>📢 Create Announcement</h6>

                    <?php if ($ann_error): ?>
                        <div class="alert alert-danger py-2 mb-3"><?= htmlspecialchars($ann_error) ?></div>
                    <?php endif; ?>

                    <form method="POST" action="admin_dashboard.php?tab=dashboard">
                        <div class="mb-3">
                            <label class="form-label" style="font-weight:600;">Title</label>
                            <input type="text" class="form-control" name="ann_title"
                                   placeholder="e.g. Lab Maintenance Notice"
                                   value="<?= htmlspecialchars($_POST['ann_title'] ?? '') ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" style="font-weight:600;">Body</label>
                            <textarea class="form-control" name="ann_body" rows="6"
                                      placeholder="Write your announcement here…" required><?= htmlspecialchars($_POST['ann_body'] ?? '') ?></textarea>
                        </div>
                        <button type="submit" class="btn btn-save" style="min-width:160px;">📤 Post Announcement</button>
                    </form>
                </div>
            </div>

            <!-- Posted Announcements -->
            <div class="col-lg-7">
                <h6 style="color:#fff;font-weight:700;margin-bottom:12px;">📋 Posted Announcements</h6>

                <?php if (empty($announcements)): ?>
                    <div class="panel-card">
                        <p class="text-muted mb-0" style="font-size:13px;">No announcements yet. Create one on the left.</p>
                    </div>
                <?php else: ?>
                    <div style="max-height:75vh;overflow-y:auto;padding-right:4px;">
                    <?php foreach ($announcements as $ann): ?>
                    <div class="ann-item">
                        <div class="d-flex justify-content-between align-items-start">
                            <div class="ann-item-title"><?= htmlspecialchars($ann['title']) ?></div>
                            <form method="POST" action="admin_dashboard.php?tab=dashboard"
                                  onsubmit="return confirm('Delete this announcement?')">
                                <input type="hidden" name="delete_ann_id" value="<?= $ann['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"
                                        style="font-size:11px;padding:2px 8px;">🗑</button>
                            </form>
                        </div>
                        <div class="ann-item-meta">
                            By <?= htmlspecialchars($ann['created_by']) ?> &nbsp;·&nbsp;
                            <?= date('M d, Y g:i a', strtotime($ann['created_at'])) ?>
                        </div>
                        <div class="ann-item-body"><?= htmlspecialchars($ann['body']) ?></div>
                    </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

        </div><!-- /row -->

        <?php elseif ($active_tab === 'students'): /* STUDENTS TAB */?>
        <!-- ══════════════════════════════════════════════════════════════════════
             STUDENTS TAB — Search & Filter + Student Records only
        ════════════════════════════════════════════════════════════════════════ -->

        <!-- ══ Search Panel ══ -->
        <div class="search-panel mb-4">
            <h6>🔍 Search &amp; Filter Students</h6>
            <form method="GET" action="admin_dashboard.php">
                <input type="hidden" name="tab" value="students">
                <div class="row g-3 align-items-end">
                    <div class="col-12 col-lg-5">
                        <label class="form-label">Search by Name / ID / Email</label>
                        <div class="input-group">
                            <span class="input-group-text bg-white">🔍</span>
                            <input type="text" class="form-control" name="search"
                                   placeholder="e.g. Juan Dela Cruz or 20-1234"
                                   value="<?= htmlspecialchars($search) ?>">
                        </div>
                    </div>
                    <div class="col-6 col-lg-2">
                        <label class="form-label">Course</label>
                        <select class="form-control" name="course">
                            <option value="">All Courses</option>
                            <?php foreach (['BSIT','BSCS','BSCE','BSIS','ACT'] as $c): ?>
                                <option value="<?= $c ?>" <?= $filter_course === $c ? 'selected' : '' ?>><?= $c ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-lg-2">
                        <label class="form-label">Year Level</label>
                        <select class="form-control" name="year">
                            <option value="">All Levels</option>
                            <?php for ($y = 1; $y <= 4; $y++): ?>
                                <option value="<?= $y ?>" <?= $filter_year == $y ? 'selected' : '' ?>>
                                    <?= $y ?><?= yearSuffix($y) ?> Year
                                </option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-12 col-lg-3 d-flex gap-2">
                        <button type="submit" class="btn btn-save" style="min-width:90px;">Search</button>
                        <a href="admin_dashboard.php?tab=students" class="btn btn-secondary" style="min-width:80px;">Reset</a>
                    </div>
                </div>
            </form>
        </div>

        <!-- ══ Student Table ══ -->
        <div class="student-table-wrap">
            <div class="table-header-bar">
                <span class="table-title">👥 Student Records</span>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="result-count">
                        Showing <?= $total_rows > 0 ? $offset + 1 : 0 ?>–<?= min($offset + $per_page, $total_rows) ?>
                        of <?= number_format($total_rows) ?> students
                    </span>
                    <button type="button" class="btn btn-sm btn-success"
                            style="font-size:12px;font-weight:600;padding:5px 14px;"
                            data-bs-toggle="modal" data-bs-target="#addStudentModal">
                        ➕ Add Student
                    </button>
                </div>
            </div>

            <?php if (empty($students)): ?>
                <div class="text-center py-5 text-muted">
                    <div style="font-size:40px;">🔍</div>
                    <div class="mt-2">No students found matching your criteria.</div>
                    <a href="admin_dashboard.php?tab=students" class="btn btn-sm btn-outline-secondary mt-3">Clear Filters</a>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table students-tbl table-hover mb-0">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Student</th>
                                <th>ID Number</th>
                                <th>Course</th>
                                <th>Year</th>
                                <th>Email</th>
                                <th style="text-align:center;">Sessions Left</th>
                                <th style="text-align:center;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($students as $i => $s):
                                $initials  = strtoupper(substr($s['first_name'], 0, 1) . substr($s['last_name'], 0, 1));
                                $hasPic    = !empty($s['profile_picture']) && file_exists(__DIR__ . '/' . $s['profile_picture']);
                                $lvl       = (int)$s['course_level'];
                                $fullName  = trim($s['first_name'] . ' ' . ($s['middle_name'] ? $s['middle_name'] . ' ' : '') . $s['last_name']);
                                $rem       = (int)$s['remaining_sessions'];
                                $sessBadge = $rem <= 0 ? 'badge-sessions-out' : ($rem <= 5 ? 'badge-sessions-low' : 'badge-sessions-ok');
                                $isActive  = (int)($s['active_sitin'] ?? 0) > 0;
                            ?>
                            <tr>
                                <td><?= $offset + $i + 1 ?></td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <?php if ($hasPic): ?>
                                            <img class="student-avatar-sm"
                                                 src="<?= htmlspecialchars($s['profile_picture']) ?>?v=<?= time() ?>"
                                                 alt="">
                                        <?php else: ?>
                                            <div class="student-initials-sm"><?= htmlspecialchars($initials) ?></div>
                                        <?php endif; ?>
                                        <span style="font-weight:600;"><?= htmlspecialchars($fullName) ?></span>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars($s['id_number']) ?></td>
                                <td><span class="badge-course"><?= htmlspecialchars($s['course']) ?></span></td>
                                <td><span class="badge-year"><?= $lvl . yearSuffix($lvl) ?> Yr</span></td>
                                <td><?= htmlspecialchars($s['email']) ?></td>
                                <td style="text-align:center;">
                                    <span class="<?= $sessBadge ?>">
                                        <?= $rem ?> <?= $rem === 1 ? 'session' : 'sessions' ?>
                                    </span>
                                    <?php if ($isActive): ?>
                                        <br>
                                        <span style="background:#d4edda;color:#155724;font-size:10px;font-weight:700;padding:2px 7px;border-radius:20px;margin-top:3px;display:inline-block;cursor:pointer;"
                                              title="Click to log out this student's sit-in"
                                              data-bs-toggle="modal"
                                              data-bs-target="#sitinLogoutModal"
                                              data-sitin-id="<?= $s['id'] ?>"
                                              data-sitin-name="<?= htmlspecialchars($fullName, ENT_QUOTES) ?>">
                                            🟢 Active
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:center; white-space:nowrap;">
                                    <!-- Reset Session button -->
                                    <button type="button"
                                            class="btn btn-sm btn-warning ms-1"
                                            style="font-size:12px;padding:4px 12px;font-weight:600;"
                                            data-bs-toggle="modal"
                                            data-bs-target="#resetSessionModal"
                                            data-reset-id="<?= $s['id'] ?>"
                                            data-reset-name="<?= htmlspecialchars($fullName, ENT_QUOTES) ?>"
                                            data-reset-rem="<?= $rem ?>">
                                        🔄 Reset
                                    </button>
                                    <!-- Delete button -->
                                    <button type="button"
                                            class="btn btn-sm btn-danger ms-1"
                                            style="font-size:12px;padding:4px 12px;"
                                            data-bs-toggle="modal"
                                            data-bs-target="#deleteModal"
                                            data-del-id="<?= $s['id'] ?>"
                                            data-del-name="<?= htmlspecialchars($fullName, ENT_QUOTES) ?>">
                                        🗑 Delete
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <?php if ($total_pages > 1): ?>
                <div class="d-flex justify-content-center py-3">
                    <nav>
                        <ul class="pagination pagination-sm mb-0">
                            <?php
                            $qs_base = http_build_query(['tab' => 'students', 'search' => $search, 'course' => $filter_course, 'year' => $filter_year]);
                            for ($p = 1; $p <= $total_pages; $p++):
                            ?>
                            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                                <a class="page-link" href="admin_dashboard.php?<?= $qs_base ?>&page=<?= $p ?>"><?= $p ?></a>
                            </li>
                            <?php endfor; ?>
                        </ul>
                    </nav>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php endif; /* end students tab */ ?>

        <?php if ($active_tab === 'current_sitin'): ?>
        <!-- ══════════════════════════════════════════════════════════════════════
             CURRENT SIT-IN TAB
        ════════════════════════════════════════════════════════════════════════ -->
        <div class="student-table-wrap">
            <div class="table-header-bar">
                <span class="table-title">🟢 Current Sit-in</span>
                <span class="result-count"><?= count($currentSitins) ?> student<?= count($currentSitins) !== 1 ? 's' : '' ?> currently sitting in</span>
            </div>

            <?php if (empty($currentSitins)): ?>
                <div class="text-center py-5 text-muted">
                    <div style="font-size:48px;">🪑</div>
                    <div class="mt-2 fw-semibold">No students are currently sitting in.</div>
                </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table students-tbl table-hover mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Student</th>
                            <th>ID Number</th>
                            <th>Course</th>
                            <th>Purpose</th>
                            <th>Lab</th>
                            <th style="text-align:center;">Time In</th>
                            <th style="text-align:center;">Duration</th>
                            <th style="text-align:center;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($currentSitins as $i => $cs):
                            $csName     = trim($cs['first_name'] . ' ' . ($cs['middle_name'] ? $cs['middle_name'] . ' ' : '') . $cs['last_name']);
                            $csLvl      = (int)$cs['course_level'];
                            $timeIn     = new DateTime($cs['created_at']);
                            $now        = new DateTime();
                            $diff       = $now->diff($timeIn);
                            $duration   = $diff->h > 0
                                            ? $diff->h . 'h ' . $diff->i . 'm'
                                            : $diff->i . 'm';
                        ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td>
                                <span style="font-weight:600;"><?= htmlspecialchars($csName) ?></span>
                            </td>
                            <td><?= htmlspecialchars($cs['id_number']) ?></td>
                            <td><span class="badge-course"><?= htmlspecialchars($cs['course']) ?></span></td>
                            <td><?= htmlspecialchars($cs['purpose']) ?></td>
                            <td><span class="badge-year"><?= htmlspecialchars($cs['lab']) ?></span></td>
                            <td style="text-align:center;font-size:13px;color:#555;"><?= date('g:i a', strtotime($cs['created_at'])) ?></td>
                            <td style="text-align:center;">
                                <span style="background:#fff3cd;color:#856404;font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;">
                                    ⏱ <?= $duration ?>
                                </span>
                            </td>
                            <td style="text-align:center;">
                                <span style="background:#d4edda;color:#155724;font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;cursor:pointer;"
                                      title="Click to end this sit-in session"
                                      data-bs-toggle="modal"
                                      data-bs-target="#sitinLogoutModal"
                                      data-sitin-id="<?= $cs['id'] ?>"
                                      data-sitin-name="<?= htmlspecialchars($csName, ENT_QUOTES) ?>">
                                    🚪 Log Out
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; /* end current_sitin tab */ ?>

        <?php if ($active_tab === 'sitin_records'): ?>
        <!-- ══════════════════════════════════════════════════════════════════════
             SIT-IN RECORDS TAB
        ════════════════════════════════════════════════════════════════════════ -->
        <div class="student-table-wrap">
            <div class="table-header-bar">
                <span class="table-title">📋 Sit-in Records</span>
                <span class="result-count">
                    Showing <?= $rec_total > 0 ? $rec_offset + 1 : 0 ?>–<?= min($rec_offset + $rec_per_page, $rec_total) ?>
                    of <?= number_format($rec_total) ?> records
                </span>
            </div>

            <?php if (empty($sitinRecords)): ?>
                <div class="text-center py-5 text-muted">
                    <div style="font-size:48px;">📋</div>
                    <div class="mt-2 fw-semibold">No sit-in records found.</div>
                </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table students-tbl table-hover mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Student</th>
                            <th>ID Number</th>
                            <th>Course</th>
                            <th>Purpose</th>
                            <th>Lab</th>
                            <th style="text-align:center;">Time In</th>
                            <th style="text-align:center;">Time Out</th>
                            <th style="text-align:center;">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sitinRecords as $i => $sr): ?>
                        <tr>
                            <td><?= $rec_offset + $i + 1 ?></td>
                            <td style="font-weight:600;"><?= htmlspecialchars($sr['first_name'] . ' ' . $sr['last_name']) ?></td>
                            <td><?= htmlspecialchars($sr['id_number']) ?></td>
                            <td><span class="badge-course"><?= htmlspecialchars($sr['course']) ?></span></td>
                            <td><?= htmlspecialchars($sr['purpose']) ?></td>
                            <td><span class="badge-year"><?= htmlspecialchars($sr['lab']) ?></span></td>
                            <td style="text-align:center;font-size:12px;color:#555;"><?= date('M d, Y g:i a', strtotime($sr['created_at'])) ?></td>
                            <td style="text-align:center;font-size:12px;color:#555;">
                                <?= $sr['logged_out'] && $sr['logged_out_at']
                                    ? date('M d, Y g:i a', strtotime($sr['logged_out_at']))
                                    : '<span style="color:#aaa;">—</span>' ?>
                            </td>
                            <td style="text-align:center;">
                                <?php if ($sr['logged_out']): ?>
                                    <span style="background:#e2e8f0;color:#555;font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;">✅ Done</span>
                                <?php else: ?>
                                    <span style="background:#d4edda;color:#155724;font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;">🟢 Active</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            <?php if ($rec_pages > 1): ?>
            <div class="d-flex justify-content-center py-3">
                <nav>
                    <ul class="pagination pagination-sm mb-0">
                        <?php for ($p = 1; $p <= $rec_pages; $p++): ?>
                        <li class="page-item <?= $p === $rec_page ? 'active' : '' ?>">
                            <a class="page-link" href="admin_dashboard.php?tab=sitin_records&rec_page=<?= $p ?>"><?= $p ?></a>
                        </li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php endif; /* end sitin_records tab */ ?>

        <!-- ══════════════════════════════════════════════════════════════════════
             VIEW RESERVATIONS TAB
        ════════════════════════════════════════════════════════════════════════ -->
        <?php if ($active_tab === 'reservations'): ?>

        <?php if (isset($_GET['res_updated'])): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 mb-3">
            ✅ Reservation status updated.
            <button class="btn-close btn-sm" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        <?php if (isset($_GET['toggled'])): ?>
        <div class="alert alert-<?= $_GET['toggled'] === 'on' ? 'success' : 'warning' ?> alert-dismissible fade show py-2 mb-3">
            <?= $_GET['toggled'] === 'on' ? '✅ Reservations have been <strong>enabled</strong>. Students can now submit reservations.' : '🔒 Reservations have been <strong>disabled</strong>. Students cannot submit new reservations.' ?>
            <button class="btn-close btn-sm" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <!-- Enable/Disable Toggle Card -->
        <div class="panel-card mb-4" style="border-left: 4px solid <?= $reservationsEnabled ? '#28a745' : '#dc3545' ?>;">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
                <div>
                    <h6 style="margin-bottom:6px;">📅 Reservation System Control</h6>
                    <p style="font-size:13px;color:#666;margin:0 0 8px;">
                        Toggle whether students can submit lab reservation requests.
                    </p>
                    <span style="display:inline-block;padding:4px 14px;border-radius:20px;font-size:12px;font-weight:700;
                                 background:<?= $reservationsEnabled ? '#d4edda' : '#f8d7da' ?>;
                                 color:<?= $reservationsEnabled ? '#155724' : '#721c24' ?>;">
                        <?= $reservationsEnabled ? '🟢 RESERVATIONS ARE OPEN' : '🔴 RESERVATIONS ARE CLOSED' ?>
                    </span>
                </div>
                <form method="POST" action="admin_dashboard.php?tab=reservations">
                    <input type="hidden" name="toggle_reservations" value="1">
                    <div class="d-flex align-items-center gap-3">
                        <label class="toggle-switch" title="<?= $reservationsEnabled ? 'Click to disable' : 'Click to enable' ?>">
                            <input type="checkbox" onchange="this.form.submit()" <?= $reservationsEnabled ? 'checked' : '' ?>>
                            <span class="toggle-slider"></span>
                        </label>
                        <span style="font-size:14px;font-weight:700;color:<?= $reservationsEnabled ? '#28a745' : '#dc3545' ?>;">
                            <?= $reservationsEnabled ? 'ON' : 'OFF' ?>
                        </span>
                        <button type="submit" class="btn btn-sm"
                                style="background:<?= $reservationsEnabled ? '#dc3545' : '#28a745' ?>;color:#fff;font-weight:600;font-size:13px;border:none;border-radius:6px;padding:6px 18px;">
                            <?= $reservationsEnabled ? '🔒 Disable' : '🔓 Enable' ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <div class="student-table-wrap">
            <div class="table-header-bar">
                <span class="table-title">📅 Student Reservations</span>
                <span class="result-count"><?= count($reservations) ?> reservation<?= count($reservations) !== 1 ? 's' : '' ?></span>
            </div>
            <?php if (empty($reservations)): ?>
                <div class="text-center py-5 text-muted">
                    <div style="font-size:48px;">📅</div>
                    <div class="mt-2 fw-semibold">No reservations found.</div>
                    <p style="font-size:13px;">Students can submit lab reservations from their dashboard.</p>
                </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table students-tbl table-hover mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Student</th>
                            <th>ID Number</th>
                            <th>Course</th>
                            <th>Lab</th>
                            <th>Purpose</th>
                            <th style="text-align:center;">Reserved Date</th>
                            <th style="text-align:center;">Time</th>
                            <th style="text-align:center;">Submitted</th>
                            <th style="text-align:center;">Status</th>
                            <th style="text-align:center;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reservations as $i => $res):
                            $resName = htmlspecialchars($res['first_name'] . ' ' . $res['last_name']);
                            // Parse reserved_at into date and time parts
                            $resDateTime  = !empty($res['reserved_at']) ? new DateTime($res['reserved_at']) : null;
                            $resDateFmt   = $resDateTime ? $resDateTime->format('M d, Y') : '—';
                            $resTimeFmt   = $resDateTime ? $resDateTime->format('g:i A')  : '—';
                            $submittedFmt = !empty($res['created_at']) ? date('M d, Y', strtotime($res['created_at'])) : '—';
                            $statusColors = ['pending'=>'#fff3cd','approved'=>'#d4edda','cancelled'=>'#f8d7da'];
                            $statusText   = ['pending'=>'#856404','approved'=>'#155724','cancelled'=>'#721c24'];
                            $sc = $statusColors[$res['status']] ?? '#e9ecef';
                            $st = $statusText[$res['status']] ?? '#555';
                        ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td style="font-weight:600;"><?= $resName ?></td>
                            <td><?= htmlspecialchars($res['id_number']) ?></td>
                            <td><span class="badge-course"><?= htmlspecialchars($res['course']) ?></span></td>
                            <td><span class="badge-year"><?= htmlspecialchars($res['lab']) ?></span></td>
                            <td style="font-size:13px;"><?= htmlspecialchars($res['purpose']) ?></td>
                            <td style="text-align:center;font-size:13px;font-weight:600;color:#1a3a6b;"><?= $resDateFmt ?></td>
                            <td style="text-align:center;font-size:13px;color:#555;"><?= $resTimeFmt ?></td>
                            <td style="text-align:center;font-size:12px;color:#888;"><?= $submittedFmt ?></td>
                            <td style="text-align:center;">
                                <span style="background:<?= $sc ?>;color:<?= $st ?>;font-size:11px;font-weight:700;padding:3px 10px;border-radius:20px;">
                                    <?= ucfirst($res['status']) ?>
                                </span>
                            </td>
                            <td style="text-align:center;white-space:nowrap;">
                                <?php if ($res['status'] === 'pending'): ?>
                                <form method="POST" action="admin_dashboard.php?tab=reservations" style="display:inline;">
                                    <input type="hidden" name="res_id" value="<?= $res['id'] ?>">
                                    <input type="hidden" name="res_action" value="approved">
                                    <button class="btn btn-sm btn-success" style="font-size:11px;padding:3px 10px;">✅ Approve</button>
                                </form>
                                <form method="POST" action="admin_dashboard.php?tab=reservations" style="display:inline;margin-left:4px;">
                                    <input type="hidden" name="res_id" value="<?= $res['id'] ?>">
                                    <input type="hidden" name="res_action" value="cancelled">
                                    <button class="btn btn-sm btn-danger" style="font-size:11px;padding:3px 10px;">❌ Cancel</button>
                                </form>
                                <?php else: ?>
                                <span style="font-size:12px;color:#aaa;">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; /* end reservations tab */ ?>

        <!-- ══════════════════════════════════════════════════════════════════════
             LEADERBOARD TAB
        ════════════════════════════════════════════════════════════════════════ -->
        <?php if ($active_tab === 'leaderboard'): ?>
        <div class="student-table-wrap">
            <div class="table-header-bar">
                <span class="table-title">🏆 Student Leaderboard</span>
                <span class="result-count">Top students by sit-in frequency</span>
            </div>
            <?php if (empty($leaderboard)): ?>
                <div class="text-center py-5 text-muted">
                    <div style="font-size:48px;">🏆</div>
                    <div class="mt-2 fw-semibold">No sit-in data yet to build a leaderboard.</div>
                </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table students-tbl table-hover mb-0">
                    <thead>
                        <tr>
                            <th style="text-align:center; width:60px;">Rank</th>
                            <th>Student</th>
                            <th>ID Number</th>
                            <th>Course</th>
                            <th>Year</th>
                            <th style="text-align:center;">Total Sit-ins</th>
                            <th style="text-align:center;">Performance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $maxSitins = !empty($leaderboard) ? (int)$leaderboard[0]['sitin_count'] : 1;
                        foreach ($leaderboard as $i => $lb):
                            $rank = $i + 1;
                            $pct  = $maxSitins > 0 ? round(($lb['sitin_count'] / $maxSitins) * 100) : 0;
                            $lvl  = (int)$lb['course_level'];
                            $medalClass = $rank === 1 ? 'lb-medal-1' : ($rank === 2 ? 'lb-medal-2' : ($rank === 3 ? 'lb-medal-3' : ''));
                        ?>
                        <tr>
                            <td style="text-align:center;">
                                <span class="lb-rank-badge <?= $medalClass ?>">
                                    <?= $rank <= 3 ? ['🥇','🥈','🥉'][$rank-1] : $rank ?>
                                </span>
                            </td>
                            <td style="font-weight:600;"><?= htmlspecialchars($lb['first_name'] . ' ' . $lb['last_name']) ?></td>
                            <td><?= htmlspecialchars($lb['id_number']) ?></td>
                            <td><span class="badge-course"><?= htmlspecialchars($lb['course']) ?></span></td>
                            <td><span class="badge-year"><?= $lvl . yearSuffix($lvl) ?> Yr</span></td>
                            <td style="text-align:center;">
                                <span style="font-weight:700;font-size:15px;color:#6a0dad;"><?= $lb['sitin_count'] ?></span>
                            </td>
                            <td style="min-width:120px;">
                                <div style="background:#e9ecef;border-radius:4px;height:8px;overflow:hidden;">
                                    <div style="width:<?= $pct ?>%;height:8px;border-radius:4px;background:linear-gradient(to right,#6a0dad,#f5c518);"></div>
                                </div>
                                <div style="font-size:10px;color:#888;margin-top:2px;"><?= $pct ?>% of top</div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; /* end leaderboard tab */ ?>

        <!-- ══════════════════════════════════════════════════════════════════════
             ANALYTICS TAB
        ════════════════════════════════════════════════════════════════════════ -->
        <?php if ($active_tab === 'analytics'): ?>
        <div class="row g-4 mb-4">
            <!-- Stat Cards -->
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon blue">👥</div>
                    <div><div class="stat-val"><?= number_format($total_students) ?></div><div class="stat-lbl">Total Students</div></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon purple">🪑</div>
                    <div><div class="stat-val"><?= number_format($total_sitins) ?></div><div class="stat-lbl">All-time Sit-ins</div></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon gold">📅</div>
                    <div><div class="stat-val"><?= number_format($sitins_today) ?></div><div class="stat-lbl">Sit-ins Today</div></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:#e8fdf0;">📋</div>
                    <div><div class="stat-val"><?= number_format(count($reservations)) ?></div><div class="stat-lbl">Reservations</div></div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <!-- Daily Sit-in Chart -->
            <div class="col-lg-8">
                <div class="panel-card">
                    <h6>📈 Daily Sit-ins (Last 14 Days)</h6>
                    <?php if (empty($dailyStats)): ?>
                        <p class="text-muted" style="font-size:13px;">No data available yet.</p>
                    <?php else:
                        $maxDaily = max(array_column($dailyStats, 'cnt'));
                    ?>
                    <div class="analytics-bar-wrap">
                        <?php foreach ($dailyStats as $ds):
                            $barH = $maxDaily > 0 ? round(($ds['cnt'] / $maxDaily) * 120) : 4;
                        ?>
                        <div class="analytics-bar-col">
                            <span style="font-size:10px;color:#6a0dad;font-weight:700;"><?= $ds['cnt'] ?></span>
                            <div class="analytics-bar" style="height:<?= $barH ?>px;"></div>
                            <span class="analytics-bar-label"><?= date('M d', strtotime($ds['day'])) ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Course Breakdown -->
            <div class="col-lg-4">
                <div class="panel-card">
                    <h6>🎓 Sit-ins by Course</h6>
                    <?php if (empty($courseStats)): ?>
                        <p class="text-muted" style="font-size:13px;">No data yet.</p>
                    <?php else:
                        $maxCourse = (int)$courseStats[0]['cnt'];
                        foreach ($courseStats as $cs):
                            $cpct = $maxCourse > 0 ? round(($cs['cnt'] / $maxCourse) * 100) : 0;
                    ?>
                    <div class="breakdown-row">
                        <span style="min-width:60px;font-weight:600;font-size:13px;"><?= htmlspecialchars($cs['course']) ?></span>
                        <div class="breakdown-bar-wrap">
                            <div class="breakdown-bar" style="width:<?= $cpct ?>%;background:linear-gradient(to right,#1a3a6b,#1e6fbd);"></div>
                        </div>
                        <span class="breakdown-count"><?= $cs['cnt'] ?></span>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>

            <!-- Purpose Breakdown -->
            <div class="col-lg-6">
                <div class="panel-card">
                    <h6>🎯 Sit-ins by Purpose</h6>
                    <?php if (empty($purposeRows)): ?>
                        <p class="text-muted" style="font-size:13px;">No data yet.</p>
                    <?php else:
                        $maxP = (int)$purposeRows[0]['cnt'];
                        foreach ($purposeRows as $pr):
                            $ppct = $maxP > 0 ? round(($pr['cnt'] / $maxP) * 100) : 0;
                    ?>
                    <div class="breakdown-row">
                        <span style="min-width:130px;font-weight:600;font-size:13px;"><?= htmlspecialchars($pr['purpose']) ?></span>
                        <div class="breakdown-bar-wrap"><div class="breakdown-bar" style="width:<?= $ppct ?>%"></div></div>
                        <span class="breakdown-count"><?= $pr['cnt'] ?></span>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>

            <!-- Lab Breakdown -->
            <div class="col-lg-6">
                <div class="panel-card">
                    <h6>🖥️ Sit-ins by Lab</h6>
                    <?php if (empty($labRows)): ?>
                        <p class="text-muted" style="font-size:13px;">No data yet.</p>
                    <?php else:
                        $maxL = (int)$labRows[0]['cnt'];
                        foreach ($labRows as $lr):
                            $lpct = $maxL > 0 ? round(($lr['cnt'] / $maxL) * 100) : 0;
                    ?>
                    <div class="breakdown-row">
                        <span style="min-width:80px;font-weight:600;font-size:13px;"><?= htmlspecialchars($lr['lab']) ?></span>
                        <div class="breakdown-bar-wrap">
                            <div class="breakdown-bar" style="width:<?= $lpct ?>%;background:linear-gradient(to right,#6a0dad,#9b59b6);"></div>
                        </div>
                        <span class="breakdown-count"><?= $lr['cnt'] ?></span>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>
        </div>
        <?php endif; /* end analytics tab */ ?>

        <!-- ══════════════════════════════════════════════════════════════════════
             GENERATE REPORTS TAB
        ════════════════════════════════════════════════════════════════════════ -->
        <?php if ($active_tab === 'reports'): ?>
        <div style="margin-bottom:18px;">
            <h5 style="color:#fff;font-weight:700;">📄 Generate Reports</h5>
            <p style="color:rgba(255,255,255,.7);font-size:13px;">Export sit-in and student data in your preferred format.</p>
        </div>
        <div class="row g-4">
            <div class="col-md-6 col-lg-4">
                <div class="report-card">
                    <h6>📊 All Sit-in Records</h6>
                    <p>Export a complete list of all sit-in sessions with student info, purpose, lab, and timestamps.</p>
                    <button class="btn-report" onclick="generateReport('sitin_all')">⬇️ Export CSV</button>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="report-card">
                    <h6>📅 Today's Sit-ins</h6>
                    <p>Export only today's sit-in sessions for a quick daily summary report.</p>
                    <button class="btn-report" onclick="generateReport('sitin_today')">⬇️ Export CSV</button>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="report-card">
                    <h6>👥 Student Directory</h6>
                    <p>Export the full list of registered students with their course, year level, and remaining sessions.</p>
                    <button class="btn-report" onclick="generateReport('students')">⬇️ Export CSV</button>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="report-card">
                    <h6>🏆 Leaderboard Report</h6>
                    <p>Export the student leaderboard ranked by total sit-in count.</p>
                    <button class="btn-report" onclick="generateReport('leaderboard')">⬇️ Export CSV</button>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="report-card">
                    <h6>📋 Pending Reservations</h6>
                    <p>Export all pending reservation requests awaiting admin approval.</p>
                    <button class="btn-report" onclick="generateReport('reservations_pending')">⬇️ Export CSV</button>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="report-card">
                    <h6>📈 Monthly Summary</h6>
                    <p>Export a month-by-month breakdown of sit-in counts for trend analysis.</p>
                    <button class="btn-report" onclick="generateReport('monthly')">⬇️ Export CSV</button>
                </div>
            </div>
        </div>

        <script>
        function generateReport(type) {
            // Build CSV data from PHP-rendered JSON
            const reports = {
                sitin_all: {
                    filename: 'sitin_all_records.csv',
                    headers: ['#','Student Name','ID Number','Course','Purpose','Lab','Date In','Date Out','Status'],
                    data: <?= json_encode(array_map(function($r, $i) {
                        return [$i+1,
                            $r['first_name'].' '.$r['last_name'],
                            $r['id_number'], $r['course'],
                            $r['purpose'], $r['lab'],
                            $r['created_at'],
                            $r['logged_out_at'] ?? '—',
                            $r['logged_out'] ? 'Done' : 'Active'];
                    }, $sitinRecords, array_keys($sitinRecords))) ?>
                },
                sitin_today: {
                    filename: 'sitin_today.csv',
                    headers: ['#','Student Name','ID Number','Course','Purpose','Lab','Time In'],
                    data: <?= json_encode(array_values(array_map(function($r, $i) {
                        return [$i+1,
                            $r['first_name'].' '.$r['last_name'],
                            $r['id_number'], $r['course'],
                            $r['purpose'], $r['lab'],
                            $r['created_at']];
                    }, array_filter($sitinRecords, function($r){ return date('Y-m-d', strtotime($r['created_at'])) === date('Y-m-d'); }), array_keys(array_filter($sitinRecords, function($r){ return date('Y-m-d', strtotime($r['created_at'])) === date('Y-m-d'); }))))) ?>
                },
                leaderboard: {
                    filename: 'leaderboard.csv',
                    headers: ['Rank','Student Name','ID Number','Course','Year Level','Total Sit-ins'],
                    data: <?= json_encode(array_map(function($r, $i) {
                        return [$i+1,
                            $r['first_name'].' '.$r['last_name'],
                            $r['id_number'], $r['course'],
                            $r['course_level'].'th Year',
                            $r['sitin_count']];
                    }, $leaderboard, array_keys($leaderboard))) ?>
                },
                reservations_pending: {
                    filename: 'pending_reservations.csv',
                    headers: ['#','Student Name','ID Number','Course','Lab','Purpose','Reserved Date','Time','Submitted','Status'],
                    data: <?= json_encode(array_values(array_map(function($r, $i) {
                        $dt = !empty($r['reserved_at']) ? new DateTime($r['reserved_at']) : null;
                        return [$i+1,
                            $r['first_name'].' '.$r['last_name'],
                            $r['id_number'], $r['course'],
                            $r['lab'], $r['purpose'],
                            $dt ? $dt->format('M d, Y') : '—',
                            $dt ? $dt->format('g:i A')  : '—',
                            !empty($r['created_at']) ? date('M d, Y', strtotime($r['created_at'])) : '—',
                            $r['status']];
                    }, array_filter($reservations, function($r){ return $r['status']==='pending'; }), array_keys(array_filter($reservations, function($r){ return $r['status']==='pending'; }))))) ?>
                }
            };

            let report = reports[type];
            if (!report) { alert('This report type is not yet available.'); return; }

            let csv = report.headers.join(',') + '\n';
            report.data.forEach(row => {
                csv += row.map(v => '"' + String(v).replace(/"/g,'""') + '"').join(',') + '\n';
            });

            const blob = new Blob([csv], { type: 'text/csv' });
            const url  = URL.createObjectURL(blob);
            const a    = document.createElement('a');
            a.href = url; a.download = report.filename;
            document.body.appendChild(a); a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        }
        </script>
        <?php endif; /* end reports tab */ ?>

        <!-- ══════════════════════════════════════════════════════════════════════
             SOFTWARE AVAILABILITY TAB
        ════════════════════════════════════════════════════════════════════════ -->
        <?php if ($active_tab === 'software'): ?>

        <?php if (isset($_GET['sw_toggled'])): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 mb-3">
            ✅ Software availability updated.
            <button class="btn-close btn-sm" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        <?php if (isset($_GET['sw_added'])): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 mb-3">
            ✅ Software added to lab.
            <button class="btn-close btn-sm" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        <?php if (isset($_GET['sw_deleted'])): ?>
        <div class="alert alert-warning alert-dismissible fade show py-2 mb-3">
            🗑 Software removed from lab.
            <button class="btn-close btn-sm" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        <?php if ($sw_error): ?>
        <div class="alert alert-danger alert-dismissible fade show py-2 mb-3">
            ❌ <?= htmlspecialchars($sw_error) ?>
            <button class="btn-close btn-sm" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <!-- Page heading -->
        <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
            <div>
                <h5 style="color:#fff;font-weight:700;margin-bottom:2px;">💻 Lab Software Availability</h5>
                <p style="color:rgba(255,255,255,.7);font-size:13px;margin:0;">Toggle availability per lab — students see live updates immediately.</p>
            </div>
        </div>

        <!-- Lab Tabs -->
        <div class="d-flex flex-wrap gap-2 mb-4">
            <?php foreach ($allLabs as $labOpt): ?>
            <a href="admin_dashboard.php?tab=software&sw_lab=<?= urlencode($labOpt) ?>"
               class="btn btn-sm <?= $activeSWLab === $labOpt ? 'btn-primary' : 'btn-outline-light' ?>"
               style="font-weight:600;font-size:13px;<?= $activeSWLab === $labOpt ? 'background:#1a3a6b;border-color:#1a3a6b;' : '' ?>">
                🖥️ <?= htmlspecialchars($labOpt) ?>
            </a>
            <?php endforeach; ?>
        </div>

        <div class="row g-4">
            <!-- Software List for active lab -->
            <div class="col-lg-8">
                <?php
                $currentLabSw = $labSoftwareByLab[$activeSWLab] ?? [];
                $availCount   = count(array_filter($currentLabSw, fn($r) => $r['available']));
                $totalCount   = count($currentLabSw);
                ?>
                <div class="student-table-wrap">
                    <div class="table-header-bar">
                        <span class="table-title">🖥️ <?= htmlspecialchars($activeSWLab) ?></span>
                        <span class="result-count">
                            <span style="color:#28a745;font-weight:700;"><?= $availCount ?> available</span>
                            &nbsp;/&nbsp;
                            <span style="color:#dc3545;font-weight:700;"><?= $totalCount - $availCount ?> unavailable</span>
                            &nbsp;of <?= $totalCount ?> total
                        </span>
                    </div>

                    <?php if (empty($currentLabSw)): ?>
                    <div class="text-center py-4 text-muted">
                        <div style="font-size:36px;">💾</div>
                        <div class="mt-2">No software listed for this lab yet.</div>
                    </div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table students-tbl table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Software Name</th>
                                    <th style="text-align:center;">Availability</th>
                                    <th style="text-align:center;">Toggle</th>
                                    <th style="text-align:center;">Last Updated</th>
                                    <th style="text-align:center;">Remove</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($currentLabSw as $i => $sw): ?>
                                <tr>
                                    <td style="color:#888;"><?= $i + 1 ?></td>
                                    <td style="font-weight:600;font-size:14px;">
                                        <?= htmlspecialchars($sw['name']) ?>
                                    </td>
                                    <td style="text-align:center;">
                                        <?php if ($sw['available']): ?>
                                        <span style="background:#d4edda;color:#155724;font-size:11px;font-weight:700;padding:4px 12px;border-radius:20px;">
                                            🟢 Available
                                        </span>
                                        <?php else: ?>
                                        <span style="background:#f8d7da;color:#721c24;font-size:11px;font-weight:700;padding:4px 12px;border-radius:20px;">
                                            🔴 Unavailable
                                        </span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align:center;">
                                        <form method="POST" action="admin_dashboard.php?tab=software" style="display:inline;">
                                            <input type="hidden" name="toggle_sw_id" value="<?= $sw['id'] ?>">
                                            <input type="hidden" name="sw_lab" value="<?= htmlspecialchars($activeSWLab) ?>">
                                            <label class="toggle-switch" title="Toggle availability">
                                                <input type="checkbox" onchange="this.form.submit()" <?= $sw['available'] ? 'checked' : '' ?>>
                                                <span class="toggle-slider"></span>
                                            </label>
                                        </form>
                                    </td>
                                    <td style="text-align:center;font-size:12px;color:#888;">
                                        <?= date('M d, Y g:i a', strtotime($sw['updated_at'])) ?>
                                        <br>
                                        <span style="font-size:11px;">by <?= htmlspecialchars($sw['updated_by']) ?></span>
                                    </td>
                                    <td style="text-align:center;">
                                        <form method="POST" action="admin_dashboard.php?tab=software"
                                              onsubmit="return confirm('Remove <?= htmlspecialchars(addslashes($sw['name']), ENT_QUOTES) ?> from <?= htmlspecialchars(addslashes($activeSWLab)) ?>?');">
                                            <input type="hidden" name="delete_sw_id" value="<?= $sw['id'] ?>">
                                            <input type="hidden" name="sw_lab" value="<?= htmlspecialchars($activeSWLab) ?>">
                                            <button class="btn btn-sm btn-outline-danger" style="font-size:11px;padding:3px 10px;">🗑 Remove</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Add Software Form -->
            <div class="col-lg-4">
                <div class="panel-card" style="padding:24px;">
                    <h6 style="font-weight:700;color:#1a3a6b;margin-bottom:16px;">➕ Add Software to Lab</h6>
                    <form method="POST" action="admin_dashboard.php?tab=software">
                        <input type="hidden" name="sw_lab" value="<?= htmlspecialchars($activeSWLab) ?>">
                        <div class="mb-3">
                            <label class="form-label" style="font-weight:600;">Lab</label>
                            <select class="form-control" name="add_sw_lab" required>
                                <?php foreach ($allLabs as $labOpt): ?>
                                <option value="<?= htmlspecialchars($labOpt) ?>"
                                    <?= $activeSWLab === $labOpt ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($labOpt) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" style="font-weight:600;">Software Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="add_sw_name"
                                   placeholder="e.g. Sublime Text" required>
                        </div>
                        <button type="submit" class="btn btn-save" style="width:100%;">➕ Add Software</button>
                    </form>

                    <!-- Summary cards per lab -->
                    <hr style="margin:20px 0;">
                    <h6 style="font-weight:700;color:#1a3a6b;margin-bottom:12px;">📊 All Labs Summary</h6>
                    <?php foreach ($allLabs as $labOpt):
                        $labRows   = $labSoftwareByLab[$labOpt] ?? [];
                        $labAvail  = count(array_filter($labRows, fn($r) => $r['available']));
                        $labTotal  = count($labRows);
                        $labPct    = $labTotal > 0 ? round(($labAvail / $labTotal) * 100) : 0;
                    ?>
                    <div style="margin-bottom:10px;">
                        <div style="display:flex;justify-content:space-between;font-size:13px;font-weight:600;margin-bottom:3px;">
                            <span><?= htmlspecialchars($labOpt) ?></span>
                            <span style="color:#6a0dad;"><?= $labAvail ?>/<?= $labTotal ?></span>
                        </div>
                        <div style="background:#e9ecef;border-radius:4px;height:7px;">
                            <div style="width:<?= $labPct ?>%;height:7px;border-radius:4px;background:linear-gradient(to right,#6a0dad,#f5c518);"></div>
                        </div>
                        <div style="font-size:10px;color:#888;margin-top:2px;"><?= $labPct ?>% available</div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; /* end software tab */ ?>

        <!-- ══════════════════════════════════════════════════════════════════════
             AI RECOMMENDATION TAB
        ════════════════════════════════════════════════════════════════════════ -->
        <?php if ($active_tab === 'ai_recommend'): ?>

        <!-- Pass PHP data to JS -->
        <script>
        const adminAiData = {
            totalStudents: <?= $total_students ?>,
            totalSitins:   <?= $total_sitins ?>,
            sitinsToday:   <?= $sitins_today ?>,
            activeSitins:  <?= count($currentSitins) ?>,
            purposeBreakdown: <?= json_encode(array_map(fn($r) => ['purpose'=>$r['purpose'],'count'=>(int)$r['cnt']], $purposeRows)) ?>,
            labBreakdown:     <?= json_encode(array_map(fn($r) => ['lab'=>$r['lab'],'count'=>(int)$r['cnt']], $labRows)) ?>,
            courseBreakdown:  <?= json_encode(array_map(fn($r) => ['course'=>$r['course'],'count'=>(int)$r['cnt']], $courseStats)) ?>,
            leaderboardTop5:  <?= json_encode(array_map(fn($r) => $r['first_name'].' '.$r['last_name'].': '.$r['sitin_count'].' sit-ins', array_slice($leaderboard, 0, 5))) ?>,
            pendingReservations: <?= json_encode(count(array_filter($reservations, fn($r) => $r['status']==='pending'))) ?>
        };
        </script>

        <div class="ai-card">
            <div class="d-flex align-items-center justify-content-between mb-4">
                <div>
                    <h5 style="color:#1a3a6b;font-weight:700;margin-bottom:4px;">🤖 AI Recommendation Engine</h5>
                    <p style="color:#666;font-size:13px;margin:0;">Get AI-powered insights and recommendations based on your sit-in monitoring data.</p>
                </div>
                <span style="background:#f3e8fd;color:#6a0dad;padding:6px 14px;border-radius:20px;font-size:12px;font-weight:700;">Powered by Claude</span>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label" style="font-weight:600;">Topic / Question</label>
                    <select id="aiTopic" class="form-control">
                        <option value="general">📊 General Overview & Recommendations</option>
                        <option value="lab_usage">🖥️ Lab Utilization & Scheduling</option>
                        <option value="student_engagement">👥 Student Engagement Analysis</option>
                        <option value="peak_hours">⏰ Peak Hours & Capacity Planning</option>
                        <option value="course_trends">🎓 Course-wise Trend Analysis</option>
                        <option value="reservations">📅 Reservation System Insights</option>
                        <option value="custom">✏️ Custom Question</option>
                    </select>
                </div>
                <div class="col-md-6" id="customQuestionWrap" style="display:none;">
                    <label class="form-label" style="font-weight:600;">Your Question</label>
                    <input type="text" id="customQuestion" class="form-control" placeholder="e.g. Which lab should I prioritize expanding?">
                </div>
            </div>

            <button id="aiAskBtn" class="btn-report mb-4" onclick="askAI()">🤖 Get AI Insights</button>

            <div id="aiResponseArea" style="display:none;">
                <div style="font-weight:700;color:#1a3a6b;margin-bottom:10px;">📋 AI Analysis &amp; Recommendations</div>
                <div id="aiResponse" class="ai-response">
                    <span class="ai-thinking">Analyzing your data…</span>
                </div>
            </div>
        </div>

        <script>
        document.getElementById('aiTopic').addEventListener('change', function() {
            document.getElementById('customQuestionWrap').style.display =
                this.value === 'custom' ? 'block' : 'none';
        });

        async function askAI() {
            const topic = document.getElementById('aiTopic').value;
            const custom = document.getElementById('customQuestion').value.trim();
            const btn = document.getElementById('aiAskBtn');
            const area = document.getElementById('aiResponseArea');
            const resp = document.getElementById('aiResponse');

            area.style.display = 'block';
            resp.innerHTML = '<span class="ai-thinking">🤖 Analyzing your CCS lab data, please wait…</span>';
            btn.disabled = true;
            btn.textContent = '⏳ Analyzing…';

            const d = adminAiData;

            const topicPrompts = {
                general: `Give an overall analysis and 5 actionable recommendations for the CCS sit-in monitoring system.`,
                lab_usage: `Analyze lab utilization patterns and suggest an optimal lab scheduling or allocation strategy.`,
                student_engagement: `Analyze student engagement with the sit-in system. Identify patterns and suggest ways to improve student participation.`,
                peak_hours: `Based on the sit-in data, discuss expected peak usage hours and capacity planning recommendations.`,
                course_trends: `Analyze which courses use the CCS labs most and suggest course-specific support or scheduling improvements.`,
                reservations: `Analyze the reservation system usage and give recommendations for improving reservation management.`,
                custom: custom || 'Give general recommendations.'
            };

            const prompt = `You are an expert education technology consultant analyzing data from a College of Computer Studies (CCS) sit-in monitoring system in the Philippines.

Here is the current system data:
- Total registered students: ${d.totalStudents}
- All-time sit-in sessions: ${d.totalSitins}
- Sit-ins today: ${d.sitinsToday}
- Students currently in lab: ${d.activeSitins}
- Pending reservations: ${d.pendingReservations}

Top 5 students by sit-in count:
${d.leaderboardTop5.map((s, i) => `  ${i+1}. ${s}`).join('\n')}

Sit-in breakdown by purpose:
${d.purposeBreakdown.map(p => `  - ${p.purpose}: ${p.count} sessions`).join('\n')}

Sit-in breakdown by lab:
${d.labBreakdown.map(l => `  - ${l.lab}: ${l.count} sessions`).join('\n')}

Sit-in breakdown by course:
${d.courseBreakdown.map(c => `  - ${c.course}: ${c.count} sessions`).join('\n')}

Task: ${topicPrompts[topic]}

Provide a clear, structured response with:
1. Key observations
2. Specific, actionable recommendations
3. Any concerns or areas to watch

Keep the response practical and relevant to a Philippine university CCS computer lab setting.`;

            try {
                const response = await fetch('https://api.anthropic.com/v1/messages', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        model: 'claude-sonnet-4-20250514',
                        max_tokens: 1000,
                        messages: [{ role: 'user', content: prompt }]
                    })
                });
                const data = await response.json();
                const text = data.content?.find(b => b.type === 'text')?.text || 'No response received.';
                resp.textContent = text;
            } catch (err) {
                resp.innerHTML = '<span style="color:#dc3545;">⚠️ Could not connect to AI service. Please check your network or try again later.</span>';
            }

            btn.disabled = false;
            btn.textContent = '🤖 Get AI Insights';
        }
        </script>
        <?php endif; /* end ai_recommend tab */ ?>

    </main>
</div>

<!-- ══ Navbar Quick Sit-in Modal ══ -->
<div class="modal fade" id="navSitinModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title" style="font-weight:700;color:#1a3a6b;">🪑 Sit-in Management</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body px-4 pb-3" style="max-height:85vh;overflow-y:auto;">

                <!-- ── Stat Cards ── -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-md-3">
                        <div class="stat-card">
                            <div class="stat-icon blue">👥</div>
                            <div>
                                <div class="stat-val"><?= number_format($total_students) ?></div>
                                <div class="stat-lbl">Registered Students</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card">
                            <div class="stat-icon purple">🪑</div>
                            <div>
                                <div class="stat-val"><?= number_format($total_sitins) ?></div>
                                <div class="stat-lbl">Total Sit-ins</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card">
                            <div class="stat-icon gold">📅</div>
                            <div>
                                <div class="stat-val"><?= number_format($sitins_today) ?></div>
                                <div class="stat-lbl">Sit-ins Today</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card">
                            <div class="stat-icon" style="background:#e8fdf0;">🟢</div>
                            <div>
                                <div class="stat-val"><?= number_format($active_sitins) ?></div>
                                <div class="stat-lbl">Unique Students Today</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ── Purpose + Lab Breakdowns ── -->
                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <div class="panel-card">
                            <h6>🎯 Sit-ins by Purpose</h6>
                            <?php if (empty($purposeRows)): ?>
                                <p class="text-muted mb-0" style="font-size:13px;">No sit-in records yet.</p>
                            <?php else:
                                $maxPurpose = (int)$purposeRows[0]['cnt'];
                                foreach ($purposeRows as $pr):
                                    $pct = $maxPurpose > 0 ? round(($pr['cnt'] / $maxPurpose) * 100) : 0;
                            ?>
                                <div class="breakdown-row">
                                    <span style="min-width:130px;font-weight:600;color:#333;"><?= htmlspecialchars($pr['purpose']) ?></span>
                                    <div class="breakdown-bar-wrap"><div class="breakdown-bar" style="width:<?= $pct ?>%"></div></div>
                                    <span class="breakdown-count"><?= $pr['cnt'] ?></span>
                                </div>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="panel-card">
                            <h6>🖥️ Sit-ins by Lab</h6>
                            <?php if (empty($labRows)): ?>
                                <p class="text-muted mb-0" style="font-size:13px;">No lab records yet.</p>
                            <?php else:
                                $maxLab = (int)$labRows[0]['cnt'];
                                foreach ($labRows as $lr):
                                    $lpct = $maxLab > 0 ? round(($lr['cnt'] / $maxLab) * 100) : 0;
                            ?>
                                <div class="breakdown-row">
                                    <span style="min-width:90px;font-weight:600;color:#333;"><?= htmlspecialchars($lr['lab']) ?></span>
                                    <div class="breakdown-bar-wrap"><div class="breakdown-bar" style="width:<?= $lpct ?>%;background:linear-gradient(to right,#1a3a6b,#1e6fbd);"></div></div>
                                    <span class="breakdown-count"><?= $lr['cnt'] ?></span>
                                </div>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                </div>

                <!-- ── Current Sit-ins ── -->
                <div class="panel-card mb-4">
                    <h6>🕐 Current Sit-ins</h6>
                    <?php if (empty($recentSitins)): ?>
                        <p class="text-muted mb-0" style="font-size:13px;">No sit-in records yet.</p>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm recent-sitin-table mb-0">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Course</th>
                                    <th>Purpose</th>
                                    <th>Lab</th>
                                    <th>Time</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentSitins as $rs): ?>
                                <tr>
                                    <td>
                                        <div style="font-weight:600;"><?= htmlspecialchars($rs['first_name'] . ' ' . $rs['last_name']) ?></div>
                                        <div style="font-size:11px;color:#888;"><?= htmlspecialchars($rs['id_number']) ?></div>
                                    </td>
                                    <td><span class="badge-course"><?= htmlspecialchars($rs['course']) ?></span></td>
                                    <td><?= htmlspecialchars($rs['purpose']) ?></td>
                                    <td><?= htmlspecialchars($rs['lab']) ?></td>
                                    <td style="font-size:12px;color:#666;"><?= date('M d, g:i a', strtotime($rs['created_at'])) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>

                <hr>

                <!-- ── Record a New Sit-in ── -->
                <h6 style="font-weight:700;color:#1a3a6b;margin-bottom:14px;">➕ Record New Sit-in</h6>

                <!-- Student Search -->
                <div class="mb-3">
                    <label class="form-label" style="font-weight:600;">Search Student by ID Number or Name</label>
                    <div class="input-group">
                        <span class="input-group-text bg-white">🔍</span>
                        <input type="text" class="form-control" id="navSitinSearch"
                               placeholder="e.g. 20-1234 or Juan Dela Cruz" autocomplete="off">
                        <button class="btn btn-save px-3" type="button" id="navSitinSearchBtn">Search</button>
                    </div>
                    <div id="navSitinSearchResults" class="mt-2"></div>
                </div>

                <!-- Sit-in Form (hidden until student selected) -->
                <div id="navSitinFormWrap" style="display:none;">
                    <div id="navSitinStudentCard" class="student-result-card mb-3"></div>

                    <form method="POST" action="admin_dashboard.php?tab=students">
                        <input type="hidden" name="sitin_student_id" id="navSitinStudentId">
                        <div class="row g-3">
                            <div class="col-md-5">
                                <label class="form-label" style="font-weight:600;">Purpose</label>
                                <select class="form-control" name="purpose" id="navSitinPurpose" required>
                                    <option value="" disabled selected>-- Select Purpose --</option>
                                    <option>C Programming</option>
                                    <option>Java Programming</option>
                                    <option>Systems Programming</option>
                                    <option>Embedded Systems & IoT</option>
                                    <option>Digital Logic & Design</option>
                                    <option>Computer Application</option>
                                    <option>Database</option>
                                    <option>Project Management</option>
                                    <option>Python Programming</option>
                                    <option>Mobile Application</option>
                                    <option>Web Design</option>
                                    <option>PHP Programming</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" style="font-weight:600;">Lab</label>
                                <select class="form-control" name="lab" id="navSitinLab" required>
                                    <option value="" disabled selected>-- Select Lab --</option>
                                    <option value="Lab 526">Lab 526</option>
                                    <option value="Lab 528">Lab 528</option>
                                    <option value="Lab 530">Lab 530</option>
                                    <option value="Lab 544">Lab 544</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" style="font-weight:600;">Sessions Left</label>
                                <input type="text" class="form-control" id="navSitinRemaining" disabled
                                       style="font-weight:700;text-align:center;">
                            </div>
                        </div>
                        <div class="mt-3">
                            <button type="submit" class="btn btn-sitin" id="navSitinSubmitBtn">✅ Confirm Sit-in</button>
                            <div class="text-center mt-2" id="navSitinNoSessMsg"
                                 style="display:none;color:#721c24;font-size:13px;font-weight:600;">
                                ⛔ This student has no remaining sessions and cannot sit in.
                            </div>
                        </div>
                    </form>
                </div>

            </div>
            <div class="modal-footer border-0 pt-0">
                <button class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- ══ Delete Confirmation Modal ══ -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title text-danger">🗑 Delete Student</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" style="font-size:14px;color:#555;">
                Are you sure you want to permanently delete
                <strong id="delStudentName"></strong>?
                This action cannot be undone.
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <form method="POST" action="admin_dashboard.php?<?= htmlspecialchars(http_build_query(['search'=>$search,'course'=>$filter_course,'year'=>$filter_year,'page'=>$page])) ?>">
                    <input type="hidden" name="delete_id" id="delStudentId">
                    <button type="submit" class="btn btn-danger btn-sm">Yes, Delete</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- ══ Sit-in Log Out Confirmation Modal ══ -->
<div class="modal fade" id="sitinLogoutModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content" style="border-top:4px solid #ffc107; border-radius:10px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title" style="color:#856404; font-weight:700;">🚪 End Sit-in Session</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body pt-2 pb-2" style="font-size:14px; color:#444; line-height:1.6;">
                Are you sure you want to log out
                <strong id="sitinLogoutName"></strong>?<br>
                <span style="color:#dc3545; font-weight:600;">Their session will be deducted.</span>
            </div>
            <div class="modal-footer border-0 pt-0 gap-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <form method="POST" action="admin_dashboard.php?tab=students" style="display:inline;">
                    <input type="hidden" name="sitin_logout_id" id="sitinLogoutId">
                    <button type="submit" class="btn btn-warning btn-sm" style="font-weight:600;">Yes, Log Out</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- ══ Reset Session Modal ══ -->
<div class="modal fade" id="resetSessionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content" style="border-top:4px solid #0d6efd; border-radius:10px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title" style="color:#0d6efd; font-weight:700;">🔄 Reset Session</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body pt-2 pb-2" style="font-size:14px; color:#444; line-height:1.7;">
                <div style="background:#e7f1ff;border-left:4px solid #0d6efd;border-radius:6px;padding:10px 14px;margin-bottom:12px;">
                    <strong id="resetStudentName"></strong><br>
                    <span style="font-size:12px;color:#666;">Current sessions left: <strong id="resetCurrentSessions"></strong></span>
                </div>
                This will reset the student's remaining sessions back to <strong>30</strong>.<br>
                Are you sure you want to continue?
            </div>
            <div class="modal-footer border-0 pt-0 gap-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <form method="POST" action="admin_dashboard.php?tab=students" style="display:inline;">
                    <input type="hidden" name="reset_session_id" id="resetSessionId">
                    <button type="submit" class="btn btn-primary btn-sm" style="font-weight:600;">Yes, Reset</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- ══ Add Student Modal ══ -->
<div class="modal fade" id="addStudentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content" style="border-top:4px solid #198754; border-radius:10px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title" style="color:#198754; font-weight:700;">➕ Add New Student</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="admin_dashboard.php?tab=students">
                <input type="hidden" name="add_student" value="1">
                <div class="modal-body px-4 pb-2" style="max-height:75vh;overflow-y:auto;">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" style="font-weight:600;">ID Number <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="as_id_number" placeholder="e.g. 20-1234" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" style="font-weight:600;">Email Address <span class="text-danger">*</span></label>
                            <input type="email" class="form-control" name="as_email" placeholder="e.g. juan@email.com" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" style="font-weight:600;">First Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="as_first_name" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" style="font-weight:600;">Middle Name <span class="text-muted" style="font-size:11px;">(optional)</span></label>
                            <input type="text" class="form-control" name="as_middle_name">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" style="font-weight:600;">Last Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="as_last_name" required>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label" style="font-weight:600;">Home Address</label>
                            <input type="text" class="form-control" name="as_address" placeholder="Optional">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" style="font-weight:600;">Course <span class="text-danger">*</span></label>
                            <select class="form-control" name="as_course" required>
                                <option value="" disabled selected>-- Select Course --</option>
                                <option value="BSIT">BSIT - Bachelor of Science in Information Technology</option>
                                <option value="BSCS">BSCS - Bachelor of Science in Computer Science</option>
                                <option value="BSCE">BSCE - Bachelor of Science in Computer Engineering</option>
                                <option value="BSIS">BSIS - Bachelor of Science in Information Systems</option>
                                <option value="ACT">ACT - Associate in Computer Technology</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" style="font-weight:600;">Year Level <span class="text-danger">*</span></label>
                            <select class="form-control" name="as_course_level" required>
                                <option value="" disabled selected>-- Select Year --</option>
                                <option value="1">1st Year</option>
                                <option value="2">2nd Year</option>
                                <option value="3">3rd Year</option>
                                <option value="4">4th Year</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" style="font-weight:600;">Password <span class="text-danger">*</span></label>
                            <input type="password" class="form-control" name="as_password" placeholder="Min. 8 characters" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" style="font-weight:600; color:#888;">Default Sessions</label>
                            <input type="text" class="form-control" value="30 sessions" disabled
                                   style="background:#f8f9fa;color:#888;">
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-2 gap-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success btn-sm" style="font-weight:600;">✅ Add Student</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
// No longer needed — View modal removed
?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Video bg
    const vid = document.getElementById('bgVideo');
    vid.play().catch(() => { vid.muted = true; vid.play(); });

    // ── Delete Modal ──────────────────────────────────────────────────────────
    document.getElementById('deleteModal').addEventListener('show.bs.modal', function (e) {
        const btn = e.relatedTarget;
        document.getElementById('delStudentName').textContent = btn.dataset.delName;
        document.getElementById('delStudentId').value         = btn.dataset.delId;
    });

    // ── Sit-in Log Out Modal ──────────────────────────────────────────────────
    document.getElementById('sitinLogoutModal').addEventListener('show.bs.modal', function (e) {
        const trigger = e.relatedTarget;
        document.getElementById('sitinLogoutName').textContent = trigger.dataset.sitinName;
        document.getElementById('sitinLogoutId').value         = trigger.dataset.sitinId;
    });

    // ── Reset Session Modal ───────────────────────────────────────────────────
    document.getElementById('resetSessionModal').addEventListener('show.bs.modal', function (e) {
        const btn = e.relatedTarget;
        document.getElementById('resetStudentName').textContent    = btn.dataset.resetName;
        document.getElementById('resetCurrentSessions').textContent = btn.dataset.resetRem;
        document.getElementById('resetSessionId').value            = btn.dataset.resetId;
    });

    // ── Re-open Add Student Modal on server-side validation error ────────────
    <?php if (isset($add_error) && $add_error): ?>
    document.addEventListener('DOMContentLoaded', function () {
        new bootstrap.Modal(document.getElementById('addStudentModal')).show();
    });
    <?php endif; ?>

    // ── Navbar Sit-in Modal — Student Search ─────────────────────────────────
    function navSitinSearch() {
        const q = document.getElementById('navSitinSearch').value.trim();
        if (q.length < 2) return;
        const resultsEl = document.getElementById('navSitinSearchResults');
        resultsEl.innerHTML = '<div style="font-size:13px;color:#888;">Searching…</div>';
        fetch('admin_dashboard.php?sitin_ajax=1&q=' + encodeURIComponent(q))
            .then(r => r.json())
            .then(data => {
                if (!data.length) {
                    resultsEl.innerHTML = '<div style="font-size:13px;color:#c00;">No students found.</div>';
                    return;
                }
                resultsEl.innerHTML = data.map(s =>
                    `<div class="student-result-card" style="cursor:pointer;margin-bottom:6px;${s.active_sitin ? 'opacity:.6;' : ''}"
                          onclick="navSitinSelect(${JSON.stringify(s).replace(/"/g,'&quot;')})">
                        <strong>${s.name}</strong> &nbsp;·&nbsp; ${s.id_number}
                        &nbsp;·&nbsp; <span class="badge-course">${s.course}</span>
                        &nbsp;·&nbsp; ${s.active_sitin
                            ? '<span class="badge-sessions-out">🟢 Currently Sitting In</span>'
                            : s.remaining + ' session(s) left'}
                    </div>`
                ).join('');
            });
    }

    function navSitinSelect(s) {
        document.getElementById('navSitinSearchResults').innerHTML = '';
        document.getElementById('navSitinStudentId').value  = s.id;
        document.getElementById('navSitinRemaining').value  = s.remaining + ' session(s)';
        document.getElementById('navSitinPurpose').value    = '';
        document.getElementById('navSitinLab').value        = '';

        const rem       = parseInt(s.remaining);
        const activeIn  = !!s.active_sitin;

        document.getElementById('navSitinStudentCard').innerHTML =
            `<strong>${s.name}</strong> &nbsp;·&nbsp; ${s.id_number}
             &nbsp;·&nbsp; <span class="badge-course">${s.course}</span>
             &nbsp;·&nbsp;
             ${activeIn
                ? '<span class="badge-sessions-out">🟢 Currently Sitting In</span>'
                : `<span class="${rem <= 0 ? 'badge-sessions-out' : rem <= 5 ? 'badge-sessions-low' : 'badge-sessions-ok'}">${rem} session(s) left</span>`
             }`;

        const btn = document.getElementById('navSitinSubmitBtn');
        const msg = document.getElementById('navSitinNoSessMsg');

        if (activeIn) {
            btn.disabled      = true;
            msg.style.display = 'block';
            msg.innerHTML     = '🟢 This student is <strong>currently sitting in</strong> and cannot sit in again until they log out.';
        } else if (rem <= 0) {
            btn.disabled      = true;
            msg.style.display = 'block';
            msg.innerHTML     = '⛔ This student has no remaining sessions and cannot sit in.';
        } else {
            btn.disabled      = false;
            msg.style.display = 'none';
        }

        document.getElementById('navSitinFormWrap').style.display = 'block';
    }

    document.getElementById('navSitinSearchBtn').addEventListener('click', navSitinSearch);
    document.getElementById('navSitinSearch').addEventListener('keydown', e => {
        if (e.key === 'Enter') navSitinSearch();
    });

    // Reset modal on close
    document.getElementById('navSitinModal').addEventListener('hidden.bs.modal', () => {
        document.getElementById('navSitinSearch').value       = '';
        document.getElementById('navSitinSearchResults').innerHTML = '';
        document.getElementById('navSitinFormWrap').style.display  = 'none';
    });
</script>
</body>
</html>