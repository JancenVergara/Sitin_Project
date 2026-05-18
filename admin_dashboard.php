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

// ── AJAX: student search for individual report export ─────────────────────────
if (isset($_GET['report_search_ajax'])) {
    $q    = '%' . trim($_GET['q'] ?? '') . '%';
    $rows = $pdo->prepare("
        SELECT id, id_number, first_name, middle_name, last_name, course, remaining_sessions
        FROM students
        WHERE id_number LIKE ? OR first_name LIKE ? OR last_name LIKE ?
        LIMIT 10
    ");
    $rows->execute([$q, $q, $q]);
    $out = [];
    foreach ($rows->fetchAll() as $r) {
        $out[] = [
            'id'        => $r['id'],
            'id_number' => $r['id_number'],
            'name'      => trim($r['first_name'] . ' ' . ($r['middle_name'] ? $r['middle_name'] . ' ' : '') . $r['last_name']),
            'course'    => $r['course'],
            'remaining' => (int)$r['remaining_sessions'],
        ];
    }
    header('Content-Type: application/json');
    echo json_encode($out);
    exit;
}

// ── AJAX: student sit-in history report CSV data ──────────────────────────────
if (isset($_GET['student_csv_ajax'])) {
    $studentId = (int)$_GET['student_id'];
    $stmt = $pdo->prepare("
        SELECT id, purpose, lab, pc_number, created_at, logged_out, logged_out_at,
               TIMESTAMPDIFF(SECOND, created_at, COALESCE(logged_out_at, NOW())) AS duration_seconds
        FROM sit_in_sessions
        WHERE student_id = ?
        ORDER BY created_at DESC
    ");
    $stmt->execute([$studentId]);
    $sessions = $stmt->fetchAll();
    
    $out = [];
    foreach ($sessions as $i => $s) {
        $minutes = round($s['duration_seconds'] / 60);
        $points  = $s['logged_out'] ? (10 + $minutes) : 0;
        $hours   = round($s['duration_seconds'] / 3600, 2);
        
        $out[] = [
            'num'           => $i + 1,
            'lab'           => $s['lab'],
            'pc'            => $s['pc_number'] ? 'PC ' . $s['pc_number'] : '—',
            'purpose'       => $s['purpose'],
            'created_at'    => date('Y-m-d g:i A', strtotime($s['created_at'])),
            'logged_out_at' => $s['logged_out'] ? date('Y-m-d g:i A', strtotime($s['logged_out_at'])) : '—',
            'status'        => $s['logged_out'] ? 'Done' : 'Active',
            'duration'      => $hours . ' hrs',
            'points'        => $points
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

// ── Ensure points column exists on students ──────────────────────────────────
try {
    $pdo->exec("ALTER TABLE students ADD COLUMN points INT NOT NULL DEFAULT 0");
} catch (PDOException $e) { /* already exists */ }

// ── Ensure feedbacks table exists ────────────────────────────────────────────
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

// ── Ensure pc_number column exists ───────────────────────────────────────────
try {
    $pdo->exec("ALTER TABLE sit_in_sessions ADD COLUMN pc_number TINYINT UNSIGNED NULL DEFAULT NULL");
} catch (PDOException $e) { /* already exists */ }

// ── Handle Sit-in Form Submission (POST) ─────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sitin_student_id'])) {
    $sid      = (int)($_POST['sitin_student_id'] ?? 0);
    $purpose  = trim($_POST['purpose']   ?? '');
    $lab      = trim($_POST['lab']       ?? '');
    $pc_num   = isset($_POST['pc_number']) && $_POST['pc_number'] !== ''
                ? (int)$_POST['pc_number'] : null;
    $pc_num   = ($pc_num >= 1 && $pc_num <= 50) ? $pc_num : null;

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
            $pdo->prepare("INSERT INTO sit_in_sessions (student_id, purpose, lab, pc_number) VALUES (?, ?, ?, ?)")
                ->execute([$sid, $purpose, $lab, $pc_num]);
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
    
    // Fetch the created_at timestamp for the active sit-in session to calculate points
    $sessStmt = $pdo->prepare("
        SELECT created_at FROM sit_in_sessions
        WHERE student_id = ? AND logged_out = 0
        ORDER BY created_at DESC LIMIT 1
    ");
    $sessStmt->execute([$logout_id]);
    $sess = $sessStmt->fetch();

    $pointsEarned = 10; // Default base points
    if ($sess) {
        $elapsedSeconds = time() - strtotime($sess['created_at']);
        if ($elapsedSeconds < 0) $elapsedSeconds = 0;
        $elapsedMinutes = ceil($elapsedSeconds / 60);
        // 10 base points + 1 point per minute of sit-in
        $pointsEarned = 10 + $elapsedMinutes;
    }

    // Mark the active sit-in record as logged out
    $pdo->prepare("
        UPDATE sit_in_sessions
        SET logged_out = 1, logged_out_at = NOW()
        WHERE student_id = ? AND logged_out = 0
    ")->execute([$logout_id]);
    
    // Deduct session and award points!
    $pdo->prepare("
        UPDATE students
        SET active_sitin = 0,
            remaining_sessions = GREATEST(remaining_sessions - 1, 0),
            points = points + ?
        WHERE id = ?
    ")->execute([$pointsEarned, $logout_id]);
    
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

// ── Ensure announcements table exists & has correct columns ──────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS announcements (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        title      VARCHAR(200) NOT NULL DEFAULT 'Announcement',
        body       TEXT NOT NULL,
        created_by VARCHAR(100) NOT NULL DEFAULT 'Administrator',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
");

// Verify and add missing columns to ensure backwards compatibility with legacy database
$annCols = $pdo->query("SHOW COLUMNS FROM announcements")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('title', $annCols)) {
    $pdo->exec("ALTER TABLE announcements ADD COLUMN title VARCHAR(200) NOT NULL DEFAULT 'Announcement'");
}
if (!in_array('body', $annCols)) {
    if (in_array('content', $annCols)) {
        // If 'content' exists, copy its value to 'body' after creating it
        $pdo->exec("ALTER TABLE announcements ADD COLUMN body TEXT NULL");
        $pdo->exec("UPDATE announcements SET body = content WHERE body IS NULL OR body = ''");
    } else {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN body TEXT NOT NULL");
    }
}
if (!in_array('created_by', $annCols)) {
    if (in_array('admin_name', $annCols)) {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN created_by VARCHAR(100) NOT NULL DEFAULT 'Administrator'");
        $pdo->exec("UPDATE announcements SET created_by = admin_name");
    } else {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN created_by VARCHAR(100) NOT NULL DEFAULT 'Administrator'");
    }
}

// Synchronize legacy and standardized columns to guarantee complete parity across all pages
if (in_array('content', $annCols)) {
    $pdo->exec("UPDATE announcements SET content = body WHERE (content IS NULL OR TRIM(content) = '') AND body IS NOT NULL AND TRIM(body) != ''");
    $pdo->exec("UPDATE announcements SET body = content WHERE (body IS NULL OR TRIM(body) = '') AND content IS NOT NULL AND TRIM(content) != ''");
}
if (in_array('admin_name', $annCols)) {
    $pdo->exec("UPDATE announcements SET admin_name = created_by WHERE (admin_name IS NULL OR TRIM(admin_name) = '') AND created_by IS NOT NULL AND TRIM(created_by) != ''");
    $pdo->exec("UPDATE announcements SET created_by = admin_name WHERE (created_by IS NULL OR TRIM(created_by) = '') AND admin_name IS NOT NULL AND TRIM(admin_name) != ''");
}

// ── Handle Announcement Submission ───────────────────────────────────────────
$ann_success = '';
$ann_error   = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ann_title'])) {
    $ann_title = trim($_POST['ann_title'] ?? '');
    $ann_body  = trim($_POST['ann_body']  ?? '');
    if ($ann_title === '' || $ann_body === '') {
        $ann_error = 'Please fill in both the title and body.';
    } else {
        // Fetch all columns in the announcements table to support both legacy and standardized schemas
        $annCols = $pdo->query("SHOW COLUMNS FROM announcements")->fetchAll(PDO::FETCH_COLUMN);
        
        $insertCols = ['title', 'body', 'created_by'];
        $insertVals = [$ann_title, $ann_body, $adminName];
        
        if (in_array('content', $annCols)) {
            $insertCols[] = 'content';
            $insertVals[] = $ann_body;
        }
        if (in_array('admin_name', $annCols)) {
            $insertCols[] = 'admin_name';
            $insertVals[] = $adminName;
        }
        
        $placeholders = array_fill(0, count($insertCols), '?');
        $sql = "INSERT INTO announcements (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $placeholders) . ")";
        
        $pdo->prepare($sql)->execute($insertVals);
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
// ── Ensure pc_number column exists on reservations ────────────────────────────
try {
    $pdo->exec("ALTER TABLE reservations ADD COLUMN pc_number TINYINT UNSIGNED NULL DEFAULT NULL");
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
// ── Handle Feedback Actions ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fb_action'])) {
    $fbId = (int)$_POST['fb_id'];
    $act  = $_POST['fb_action'];
    if ($act === 'read') {
        $pdo->prepare("UPDATE feedbacks SET status='read' WHERE id=?")->execute([$fbId]);
        header("Location: admin_dashboard.php?tab=feedback_reports&fb_read=1");
        exit;
    } elseif ($act === 'delete') {
        $pdo->prepare("DELETE FROM feedbacks WHERE id=?")->execute([$fbId]);
        header("Location: admin_dashboard.php?tab=feedback_reports&fb_deleted=1");
        exit;
    }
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

// Leaderboard — top students ranked by: Score = (Points * 0.5) + (Hours * 0.3) + (Sessions * 0.2)
$leaderboard = $pdo->query("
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
// ── Fetch feedbacks (for tab) ────────────────────────────────────────────────
$feedbacks = [];
try {
    $feedbacks = $pdo->query("
        SELECT f.id, f.category, f.message, f.created_at, f.status,
               s.first_name, s.last_name, s.id_number, s.course
        FROM feedbacks f
        JOIN students s ON s.id = f.student_id
        ORDER BY f.created_at DESC
    ")->fetchAll();
} catch (PDOException $e) {}

// ── Fetch counts for sidebar badges ───────────────────────────────────────────
$pendingReservationsCount = (int)$pdo->query("SELECT COUNT(*) FROM reservations WHERE status='pending'")->fetchColumn();
$currentSitinsCount = count($currentSitins);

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
        .ai-thinking { color:var(--text-muted); font-size:13px; font-style:italic; }
    </style>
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
        <span class="navbar-brand-text">CCS <span class="gold-text">Sit-in</span> Monitoring <span style="opacity:.4;margin:0 4px;">·</span> <span style="color:rgba(255,255,255,.55);font-size:12px;font-weight:400;">Admin</span></span>
        <div class="navbar-spacer"></div>
        <button class="btn-nav-action" data-bs-toggle="modal" data-bs-target="#navSitinModal">🪑 Sit-in</button>
        <span class="nav-link-item" style="pointer-events:none;opacity:.7;">🛡️ <?= htmlspecialchars($adminName) ?></span>
        <a class="btn-nav-action" href="admin_logout.php">🚪 Logout</a>
        <button class="btn-dark-mode ms-2" id="darkToggle" title="Toggle dark mode">🌙</button>
    </div>
</nav>

<div class="admin-layout">

    <!-- ══ Sidebar ══ -->
    <aside class="sidebar">
        <div class="sidebar-header">
            <img src="images/ccs-logo.png" alt="CCS">
            <div class="sidebar-brand">Admin Panel<span>CCS Sit-in Monitor</span></div>
        </div>
        <ul class="sidebar-nav">
            <li><a href="admin_dashboard.php?tab=dashboard"      class="<?= $active_tab === 'dashboard'      ? 'active' : '' ?>"><span class="nav-icon">🏠</span> Dashboard</a></li>
            <li><a href="admin_dashboard.php?tab=students"        class="<?= $active_tab === 'students'        ? 'active' : '' ?>"><span class="nav-icon">👥</span> Students</a></li>
            <li><a href="admin_dashboard.php?tab=current_sitin"   class="<?= $active_tab === 'current_sitin'   ? 'active' : '' ?>">
                    <span class="nav-icon">🟢</span> Current Sit-in
                    <?php if ($currentSitinsCount > 0): ?>
                    <span style="margin-left: auto; font-size: 11px; font-weight: 700; padding: 2px 7px; border-radius: 10px; background: #16a34a; color: #fff; line-height: 1;">
                        <?= $currentSitinsCount ?>
                    </span>
                    <?php endif; ?>
                </a>
            </li>
            <li><a href="admin_dashboard.php?tab=sitin_records"   class="<?= $active_tab === 'sitin_records'   ? 'active' : '' ?>"><span class="nav-icon">📋</span> Sit-in Records</a></li>
            <li style="border-top:1px solid rgba(255,255,255,.08);margin-top:6px;padding-top:6px;">
                <a href="admin_dashboard.php?tab=reservations"   class="<?= $active_tab === 'reservations'   ? 'active' : '' ?>">
                    <span class="nav-icon">📅</span> View Reservations
                    <?php if ($pendingReservationsCount > 0): ?>
                    <span style="margin-left: auto; font-size: 11px; font-weight: 700; padding: 2px 7px; border-radius: 10px; background: #eab308; color: #1e293b; line-height: 1;">
                        <?= $pendingReservationsCount ?>
                    </span>
                    <?php endif; ?>
                </a>
            </li>
            <li><a href="admin_dashboard.php?tab=leaderboard"    class="<?= $active_tab === 'leaderboard'    ? 'active' : '' ?>"><span class="nav-icon">🏆</span> Leaderboard</a></li>
            <li><a href="admin_dashboard.php?tab=reports"        class="<?= $active_tab === 'reports'        ? 'active' : '' ?>"><span class="nav-icon">📄</span> Generate Reports</a></li>
            <li><a href="admin_dashboard.php?tab=feedback_reports" class="<?= $active_tab === 'feedback_reports' ? 'active' : '' ?>"><span class="nav-icon">💬</span> Feedback Reports</a></li>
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
                <h6 style="font-family:'DM Sans',sans-serif;font-size:15px;font-weight:700;color:var(--navy);margin-bottom:12px;">📋 Posted Announcements</h6>

                <?php if (empty($announcements)): ?>
                    <div class="section-card" style="padding:16px 20px;">
                        <p style="font-size:13px;color:var(--text-muted);margin:0;">No announcements yet. Create one on the left.</p>
                    </div>
                <?php else: ?>
                    <div style="max-height:75vh;overflow-y:auto;padding-right:4px;">
                    <?php foreach ($announcements as $ann): ?>
                    <div class="ann-admin-item">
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
                                                 alt=""
                                                 style="width:34px;height:34px;border-radius:50%;object-fit:cover;border:1.5px solid var(--border);flex-shrink:0;">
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
                                        <span style="background:var(--green-bg);color:var(--green);font-size:10px;font-weight:700;padding:2px 7px;border-radius:20px;margin-top:3px;display:inline-block;cursor:pointer;"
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
                            <th style="text-align:center;">PC #</th>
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
                            <td style="text-align:center;">
                                <?php if (!empty($cs['pc_number'])): ?>
                                    <span class="badge-navy" style="font-size:11px;font-weight:700;">PC <?= (int)$cs['pc_number'] ?></span>
                                <?php else: ?>
                                    <span style="color:var(--text-muted);">—</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;font-size:13px;color:var(--text-secondary);"><?= date('g:i a', strtotime($cs['created_at'])) ?></td>
                            <td style="text-align:center;">
                                <span style="background:var(--amber-bg);color:var(--amber);font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;">
                                    ⏱ <?= $duration ?>
                                </span>
                            </td>
                            <td style="text-align:center;">
                                <span style="background:var(--green-bg);color:var(--green);font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;cursor:pointer;"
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
                            <th style="text-align:center;">PC #</th>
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
                            <td style="text-align:center;">
                                <?php if (!empty($sr['pc_number'])): ?>
                                    <span class="badge-navy" style="font-size:11px;font-weight:700;">PC <?= (int)$sr['pc_number'] ?></span>
                                <?php else: ?>
                                    <span style="color:var(--text-muted);">—</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;font-size:12px;color:var(--text-secondary);"><?= date('M d, Y g:i a', strtotime($sr['created_at'])) ?></td>
                            <td style="text-align:center;font-size:12px;color:var(--text-secondary);">
                                <?= $sr['logged_out'] && $sr['logged_out_at']
                                    ? date('M d, Y g:i a', strtotime($sr['logged_out_at']))
                                    : '<span style="color:var(--text-muted);">—</span>' ?>
                            </td>
                            <td style="text-align:center;">
                                <?php if ($sr['logged_out']): ?>
                                    <span style="background:var(--green-bg);color:var(--green);font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;">✅ Done</span>
                                <?php else: ?>
                                    <span style="background:var(--green-bg);color:var(--green);font-size:11px;font-weight:700;padding:3px 9px;border-radius:20px;">🟢 Active</span>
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
                    <p style="font-size:13px;color:var(--text-secondary);margin:0 0 8px;">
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
                            <th style="text-align:center;">PC #</th>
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
                            $statusMap = [
                                'pending'   => ['badge-pending',   'Pending'],
                                'approved'  => ['badge-approved',  'Approved'],
                                'cancelled' => ['badge-cancelled', 'Cancelled'],
                            ];
                            [$badgeClass, $badgeLabel] = $statusMap[$res['status']] ?? ['badge-gray', ucfirst($res['status'])];
                        ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td style="font-weight:600;"><?= $resName ?></td>
                            <td><?= htmlspecialchars($res['id_number']) ?></td>
                            <td><span class="badge-course"><?= htmlspecialchars($res['course']) ?></span></td>
                            <td><span class="badge-year"><?= htmlspecialchars($res['lab']) ?></span></td>
                            <td style="text-align:center;">
                                <?php if (!empty($res['pc_number'])): ?>
                                    <span class="badge-navy" style="font-size:11px;font-weight:700;">PC <?= (int)$res['pc_number'] ?></span>
                                <?php else: ?>
                                    <span style="color:var(--text-muted);">—</span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size:13px;"><?= htmlspecialchars($res['purpose']) ?></td>
                            <td style="text-align:center;font-size:13px;font-weight:600;color:var(--text-primary);"><?= $resDateFmt ?></td>
                            <td style="text-align:center;font-size:13px;color:var(--text-secondary);"><?= $resTimeFmt ?></td>
                            <td style="text-align:center;font-size:12px;color:var(--text-muted);"><?= $submittedFmt ?></td>
                            <td style="text-align:center;">
                                <span class="badge-pill <?= $badgeClass ?>">
                                    <?= $badgeLabel ?>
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
                                <span style="font-size:12px;color:var(--text-muted);">—</span>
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
                            <th style="text-align:center;">Hours</th>
                            <th style="text-align:center;">Points</th>
                            <th style="text-align:center;">Score Basis</th>
                            <th style="text-align:center;">Performance</th>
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
                                <span style="font-weight:700;font-size:14px;color:var(--gold);"><?= $lb['sitin_count'] ?></span>
                            </td>
                            <td style="text-align:center;">
                                <span style="font-weight:600;font-size:14px;color:var(--text-secondary);"><?= number_format($lb['total_hours'], 2) ?> hrs</span>
                            </td>
                            <td style="text-align:center;">
                                <span style="font-weight:700;font-size:14px;color:var(--green);"><?= (int)$lb['points'] ?></span>
                            </td>
                            <td style="text-align:center;">
                                <span class="badge bg-primary" style="font-size:13.5px;font-weight:700;padding:4px 8px;border-radius:6px;"><?= number_format($score, 2) ?></span>
                            </td>
                            <td style="min-width:120px;">
                                <div style="background:var(--border);border-radius:4px;height:8px;overflow:hidden;">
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
        <?php endif; /* end leaderboard tab */ ?>

        <!-- ══════════════════════════════════════════════════════════════════════
             GENERATE REPORTS TAB
        ════════════════════════════════════════════════════════════════════════ -->
        <?php if ($active_tab === 'reports'): ?>
        <div style="margin-bottom:18px;">
            <h5 style="font-family:'DM Sans',sans-serif;font-weight:700;color:var(--navy);">📄 Generate Reports</h5>
            <p style="color:var(--text-muted);font-size:13px;">Export sit-in and student data in your preferred format.</p>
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

        <!-- 🔍 Individual Student Report Search -->
        <div class="row g-4 mt-2">
            <div class="col-12">
                <div class="section-card">
                    <div class="section-card-head" style="background:var(--navy);border-top-left-radius:12px;border-top-right-radius:12px;padding:12px 20px;">
                        <div class="section-card-title" style="color:#fff;font-weight:700;display:flex;align-items:center;gap:8px;">
                            <span>🔍</span> Search &amp; Export Individual Student Report
                        </div>
                    </div>
                    <div style="padding:22px;">
                        <p style="font-size:13px;color:var(--text-secondary);margin-bottom:18px;">
                            Search for any registered student by name or ID number to fetch their dynamic history and export a customized CSV report of their complete sit-in records.
                        </p>
                        
                        <div class="d-flex gap-2" style="max-width:550px;margin-bottom:20px;">
                            <input type="text" id="reportSearchQuery" class="form-control" 
                                   placeholder="Enter Student Name or ID Number..." 
                                   style="height:42px;font-size:13.5px;border:1.5px solid var(--border);border-radius:8px;padding:0 14px;"
                                   onkeypress="if(event.key === 'Enter') searchStudentForReport()">
                            <button class="btn" onclick="searchStudentForReport()" 
                                    style="background:var(--navy);color:#fff;font-weight:700;padding:0 24px;height:42px;border:none;border-radius:8px;font-size:13.5px;display:flex;align-items:center;gap:6px;">
                                🔍 Search
                            </button>
                        </div>
                        
                        <!-- Search Results -->
                        <div id="reportSearchResults" class="table-responsive" style="display:none;max-height:350px;border:1px solid var(--border);border-radius:10px;box-shadow: 0 4px 12px rgba(0,0,0,0.02);">
                            <table class="table table-hover mb-0 align-middle" style="font-size:13px;">
                                <thead style="background:var(--border-light);position:sticky;top:0;z-index:2;border-bottom:1px solid var(--border);">
                                    <tr>
                                        <th style="padding:12px 16px;font-weight:700;color:var(--navy);">Student Name</th>
                                        <th style="padding:12px 16px;font-weight:700;color:var(--navy);">ID Number</th>
                                        <th style="padding:12px 16px;font-weight:700;color:var(--navy);">Course</th>
                                        <th style="padding:12px 16px;font-weight:700;color:var(--navy);">Remaining Sessions</th>
                                        <th style="padding:12px 16px;text-align:center;width:180px;font-weight:700;color:var(--navy);">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="reportSearchResultsBody">
                                    <!-- Populated dynamically -->
                                </tbody>
                            </table>
                        </div>
                        
                        <div id="reportSearchEmpty" class="text-center py-4 text-muted" style="display:none;font-size:13.5px;">
                            📭 No students found matching your query.
                        </div>
                    </div>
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
                    headers: ['Rank','Student Name','ID Number','Course','Year Level','Total Sit-ins','Total Hours','Points','Score Basis'],
                    data: <?= json_encode(array_map(function($r, $i) {
                        return [$i+1,
                            $r['first_name'].' '.$r['last_name'],
                            $r['id_number'], $r['course'],
                            $r['course_level'].'th Year',
                            $r['sitin_count'],
                            number_format($r['total_hours'], 2).' hrs',
                            (int)($r['points'] ?? 0),
                            number_format($r['leaderboard_score'], 2)];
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

        function searchStudentForReport() {
            const query = document.getElementById('reportSearchQuery').value.trim();
            if (!query) { alert('Please enter a student name or ID number to search.'); return; }
            
            const btn = document.querySelector('button[onclick="searchStudentForReport()"]');
            const originalText = btn.innerHTML;
            btn.innerHTML = '⏳ Searching...';
            btn.disabled = true;

            fetch('admin_dashboard.php?report_search_ajax=1&q=' + encodeURIComponent(query))
                .then(res => res.json())
                .then(data => {
                    btn.innerHTML = originalText;
                    btn.disabled = false;

                    const resultsDiv = document.getElementById('reportSearchResults');
                    const tbody      = document.getElementById('reportSearchResultsBody');
                    const emptyDiv   = document.getElementById('reportSearchEmpty');
                    
                    tbody.innerHTML = '';
                    if (data.length === 0) {
                        resultsDiv.style.display = 'none';
                        emptyDiv.style.display = 'block';
                    } else {
                        emptyDiv.style.display = 'none';
                        resultsDiv.style.display = 'block';
                        data.forEach(s => {
                            const tr = document.createElement('tr');
                            tr.innerHTML = `
                                <td style="padding:12px 16px;font-weight:600;color:var(--text-primary);">${escapeHtml(s.name)}</td>
                                <td style="padding:12px 16px;">${escapeHtml(s.id_number)}</td>
                                <td style="padding:12px 16px;"><span class="badge-course">${escapeHtml(s.course)}</span></td>
                                <td style="padding:12px 16px;color:var(--text-secondary);font-weight:500;">${s.remaining} sessions</td>
                                <td style="padding:12px 16px;text-align:center;">
                                    <button class="btn btn-sm btn-outline-success" style="font-size:12px;font-weight:700;border-radius:6px;" onclick="downloadStudentCSV(${s.id}, '${escapeHtml(s.name).replace(/'/g, "\\'")}', '${escapeHtml(s.id_number)}')">
                                        📥 Download CSV
                                    </button>
                                </td>
                            `;
                            tbody.appendChild(tr);
                        });
                    }
                })
                .catch(err => {
                    btn.innerHTML = originalText;
                    btn.disabled = false;
                    alert('An error occurred during search.');
                });
        }

        function downloadStudentCSV(studentId, studentName, idNumber) {
            const btn = event.currentTarget;
            const originalText = btn.innerHTML;
            btn.innerHTML = '⏳ Loading...';
            btn.disabled = true;

            fetch('admin_dashboard.php?student_csv_ajax=1&student_id=' + studentId)
                .then(res => res.json())
                .then(data => {
                    btn.innerHTML = originalText;
                    btn.disabled = false;

                    if (data.length === 0) {
                        alert('No sit-in sessions found for this student.');
                        return;
                    }
                    
                    const filename = `sitin_report_${idNumber}_${studentName.toLowerCase().replace(/\s+/g, '_')}.csv`;
                    const headers = ['#', 'Lab', 'PC Number', 'Purpose', 'Time In', 'Time Out', 'Status', 'Duration (Hours)', 'Points Earned'];
                    
                    let csv = headers.join(',') + '\n';
                    data.forEach(row => {
                        const arr = [
                            row.num,
                            row.lab,
                            row.pc,
                            row.purpose,
                            row.created_at,
                            row.logged_out_at,
                            row.status,
                            row.duration,
                            row.points
                        ];
                        csv += arr.map(v => '"' + String(v).replace(/"/g, '""') + '"').join(',') + '\n';
                    });
                    
                    const blob = new Blob([csv], { type: 'text/csv' });
                    const url  = URL.createObjectURL(blob);
                    const a    = document.createElement('a');
                    a.href = url; a.download = filename;
                    document.body.appendChild(a); a.click();
                    document.body.removeChild(a);
                    URL.revokeObjectURL(url);
                })
                .catch(err => {
                    btn.innerHTML = originalText;
                    btn.disabled = false;
                    alert('An error occurred while generating the CSV.');
                });
        }

        function escapeHtml(str) {
            if (!str) return '';
            return str.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
        }
        </script>
        <?php endif; /* end reports tab */ ?>

        <!-- ══════════════════════════════════════════════════════════════════════
             FEEDBACK REPORTS TAB
        ════════════════════════════════════════════════════════════════════════ -->
        <?php if ($active_tab === 'feedback_reports'): ?>
        <div style="margin-bottom:18px;">
            <h5 style="font-family:'DM Sans',sans-serif;font-weight:700;color:var(--navy);">💬 Student Feedback &amp; Issue Reports</h5>
            <p style="color:var(--text-muted);font-size:13px;">Review and manage feedbacks, bug reports, and complaints submitted by students.</p>
        </div>

        <?php if (isset($_GET['fb_read'])): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 mb-3">
            ✅ Feedback marked as read.
            <button class="btn-close btn-sm" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        <?php if (isset($_GET['fb_deleted'])): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 mb-3">
            🗑️ Feedback record deleted successfully.
            <button class="btn-close btn-sm" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>

        <div class="section-card">
            <div class="section-card-head" style="padding:12px 20px;">
                <div class="section-card-title"><span>💬</span> Student Submissions</div>
            </div>
            <div style="padding:0;">
                <?php if (empty($feedbacks)): ?>
                    <div class="text-center py-5 text-muted">
                        <span style="font-size:32px;">📭</span>
                        <p style="font-size:14px;margin-top:10px;">No student feedbacks or issue reports submitted yet.</p>
                    </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" style="font-size:13px;">
                        <thead style="background:var(--border-light);border-bottom:1px solid var(--border);">
                            <tr>
                                <th style="padding:12px 16px;width:200px;">Student Info</th>
                                <th style="padding:12px 16px;width:150px;">Category</th>
                                <th style="padding:12px 16px;">Message</th>
                                <th style="padding:12px 16px;width:160px;text-align:center;">Date Submitted</th>
                                <th style="padding:12px 16px;width:120px;text-align:center;">Status</th>
                                <th style="padding:12px 16px;width:200px;text-align:center;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($feedbacks as $fb):
                                $isUnread = $fb['status'] === 'unread';
                                $badgeClass = match($fb['category']) {
                                    'Lab Issue' => 'badge-course bg-danger-subtle text-danger',
                                    'Complaint' => 'badge-course bg-warning-subtle text-warning',
                                    'Software Request' => 'badge-course bg-info-subtle text-info',
                                    default => 'badge-course bg-success-subtle text-success'
                                };
                            ?>
                            <tr style="<?= $isUnread ? 'background:rgba(var(--gold-rgb), 0.03);font-weight:500;' : '' ?>">
                                <td style="padding:12px 16px;">
                                    <strong style="color:var(--navy);"><?= htmlspecialchars($fb['first_name'] . ' ' . $fb['last_name']) ?></strong>
                                    <div style="font-size:11.5px;color:var(--text-secondary);margin-top:2px;">
                                        ID: <?= htmlspecialchars($fb['id_number']) ?> &middot; <?= htmlspecialchars($fb['course']) ?>
                                    </div>
                                </td>
                                <td style="padding:12px 16px;">
                                    <span class="<?= $badgeClass ?>" style="padding:3px 8px;font-size:11px;font-weight:700;">
                                        <?= htmlspecialchars($fb['category']) ?>
                                    </span>
                                </td>
                                <td style="padding:12px 16px;max-width:350px;white-space:normal;word-break:break-word;">
                                    <?= htmlspecialchars($fb['message']) ?>
                                </td>
                                <td style="padding:12px 16px;text-align:center;color:var(--text-secondary);font-size:12px;">
                                    <?= date('M d, Y', strtotime($fb['created_at'])) ?>
                                    <div style="font-size:11px;opacity:.8;margin-top:2px;"><?= date('g:i A', strtotime($fb['created_at'])) ?></div>
                                </td>
                                <td style="padding:12px 16px;text-align:center;">
                                    <span class="badge" style="font-size:11px;padding:4px 8px;border-radius:6px;font-weight:700;
                                                 background:<?= $isUnread ? 'rgba(239, 68, 68, 0.1);color:#ef4444;' : 'rgba(34, 197, 94, 0.1);color:#22c55e;' ?>">
                                        <?= ucfirst($fb['status']) ?>
                                    </span>
                                </td>
                                <td style="padding:12px 16px;text-align:center;">
                                    <div class="d-flex justify-content-center gap-2">
                                        <?php if ($isUnread): ?>
                                        <form method="POST" action="admin_dashboard.php?tab=feedback_reports">
                                            <input type="hidden" name="fb_id" value="<?= $fb['id'] ?>">
                                            <input type="hidden" name="fb_action" value="read">
                                            <button class="btn btn-sm btn-outline-primary" style="font-size:11.5px;font-weight:700;padding:4px 10px;border-radius:6px;">
                                                ✔️ Mark Read
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                        <form method="POST" action="admin_dashboard.php?tab=feedback_reports"
                                              onsubmit="return confirm('Delete this feedback permanently?');">
                                            <input type="hidden" name="fb_id" value="<?= $fb['id'] ?>">
                                            <input type="hidden" name="fb_action" value="delete">
                                            <button class="btn btn-sm btn-outline-danger" style="font-size:11.5px;font-weight:700;padding:4px 10px;border-radius:6px;">
                                                🗑️ Delete
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; /* end feedback_reports tab */ ?>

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
                <p style="color:var(--text-muted);font-size:13px;margin:0;">Toggle availability per lab — students see live updates immediately.</p>
            </div>
        </div>

        <!-- Lab Tabs -->
        <div class="d-flex flex-wrap gap-2 mb-4">
            <?php foreach ($allLabs as $labOpt): ?>
            <a href="admin_dashboard.php?tab=software&sw_lab=<?= urlencode($labOpt) ?>"
               class="btn btn-sm <?= $activeSWLab === $labOpt ? 'btn-primary' : 'btn-outline-light' ?>"
               style="font-weight:600;font-size:13px;<?= $activeSWLab === $labOpt ? 'background:var(--navy);border-color:var(--navy);' : '' ?>">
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
                            <span style="color:var(--green);font-weight:700;"><?= $availCount ?> available</span>
                            &nbsp;/&nbsp;
                            <span style="color:var(--red);font-weight:700;"><?= $totalCount - $availCount ?> unavailable</span>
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
                                    <td style="color:var(--text-muted);"><?= $i + 1 ?></td>
                                    <td style="font-weight:600;font-size:14px;">
                                        <?= htmlspecialchars($sw['name']) ?>
                                    </td>
                                    <td style="text-align:center;">
                                        <?php if ($sw['available']): ?>
                                        <span style="background:var(--green-bg);color:var(--green);font-size:11px;font-weight:700;padding:4px 12px;border-radius:20px;">
                                            🟢 Available
                                        </span>
                                        <?php else: ?>
                                        <span style="background:var(--red-bg);color:var(--red);font-size:11px;font-weight:700;padding:4px 12px;border-radius:20px;">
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
                                    <td style="text-align:center;font-size:12px;color:var(--text-muted);">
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
                <div class="section-card">
                    <div class="section-card-head"><div class="section-card-title"><span>➕</span> Add Software to Lab</div></div>
                    <div style="padding:20px;">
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
                    <h6 style="font-weight:700;color:var(--navy);margin-bottom:12px;">📊 All Labs Summary</h6>
                    <?php foreach ($allLabs as $labOpt):
                        $labRows   = $labSoftwareByLab[$labOpt] ?? [];
                        $labAvail  = count(array_filter($labRows, fn($r) => $r['available']));
                        $labTotal  = count($labRows);
                        $labPct    = $labTotal > 0 ? round(($labAvail / $labTotal) * 100) : 0;
                    ?>
                    <div style="margin-bottom:10px;">
                        <div style="display:flex;justify-content:space-between;font-size:13px;font-weight:600;margin-bottom:3px;">
                            <span><?= htmlspecialchars($labOpt) ?></span>
                            <span style="color:var(--gold);"><?= $labAvail ?>/<?= $labTotal ?></span>
                        </div>
                        <div style="background:var(--border);border-radius:4px;height:7px;">
                            <div style="width:<?= $labPct ?>%;height:7px;border-radius:4px;background:var(--navy);"></div>
                        </div>
                        <div style="font-size:10px;color:var(--text-muted);margin-top:2px;"><?= $labPct ?>% available</div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div><!-- /col-lg-4 -->
        </div><!-- /row g-4 software -->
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
            leaderboardTop5:  <?= json_encode(array_map(fn($r) => $r['first_name'].' '.$r['last_name'].': '.number_format($r['leaderboard_score'], 2).' score ('.$r['points'].' pts, '.$r['sitin_count'].' sit-ins)', array_slice($leaderboard, 0, 5))) ?>,
            pendingReservations: <?= json_encode(count(array_filter($reservations, fn($r) => $r['status']==='pending'))) ?>
        };
        </script>

        <div class="ai-card">
            <div class="d-flex align-items-center justify-content-between mb-4">
                <div>
                    <h5 style="color:var(--navy);font-weight:700;margin-bottom:4px;">🤖 AI Recommendation Engine</h5>
                    <p style="color:var(--text-secondary);font-size:13px;margin:0;">Get AI-powered insights and recommendations based on your sit-in monitoring data.</p>
                </div>
                <span style="background:var(--gold-pale);color:var(--gold);padding:6px 14px;border-radius:20px;font-size:12px;font-weight:700;">Powered by Claude</span>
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
                <div style="font-weight:700;color:var(--navy);margin-bottom:10px;">📋 AI Analysis &amp; Recommendations</div>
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
                resp.innerHTML = '<span style="color:var(--red);">⚠️ Could not connect to AI service. Please check your network or try again later.</span>';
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
                <h5 class="modal-title" style="font-weight:700;color:var(--navy);">🪑 Sit-in Management</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body px-4 pb-3" style="max-height:85vh;overflow-y:auto;">

                <!-- ── Stat Cards ── -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-md-3">
                        <div class="stat-card">
                            <div class="stat-icon-box navy">👥</div>
                            <div>
                                <div class="stat-val"><?= number_format($total_students) ?></div>
                                <div class="stat-lbl">Registered Students</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card">
                            <div class="stat-icon-box navy">🪑</div>
                            <div>
                                <div class="stat-val"><?= number_format($total_sitins) ?></div>
                                <div class="stat-lbl">Total Sit-ins</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card">
                            <div class="stat-icon-box gold">📅</div>
                            <div>
                                <div class="stat-val"><?= number_format($sitins_today) ?></div>
                                <div class="stat-lbl">Sit-ins Today</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-card">
                            <div class="stat-icon-box green">🟢</div>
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
                        <div class="section-card">
                            <div class="section-card-head"><div class="section-card-title"><span>🎯</span> Sit-ins by Purpose</div></div>
                            <div style="padding:14px 18px;">
                            <?php if (empty($purposeRows)): ?>
                                <p class="text-muted mb-0" style="font-size:13px;">No sit-in records yet.</p>
                            <?php else:
                                $maxPurpose = (int)$purposeRows[0]['cnt'];
                                foreach ($purposeRows as $pr):
                                    $pct = $maxPurpose > 0 ? round(($pr['cnt'] / $maxPurpose) * 100) : 0;
                            ?>
                                <div class="breakdown-row">
                                    <span style="min-width:130px;font-weight:600;color:var(--text-primary);"><?= htmlspecialchars($pr['purpose']) ?></span>
                                    <div class="breakdown-bar-bg"><div class="breakdown-bar-fill" style="width:<?= $pct ?>%"></div></div>
                                    <span class="breakdown-count"><?= $pr['cnt'] ?></span>
                                </div>
                            <?php endforeach; endif; ?>
                            </div><!-- /padding -->
                        </div><!-- /section-card -->
                    </div>
                    <div class="col-md-6">
                        <div class="section-card">
                            <div class="section-card-head"><div class="section-card-title"><span>🖥️</span> Sit-ins by Lab</div></div>
                            <div style="padding:14px 18px;">
                            <?php if (empty($labRows)): ?>
                                <p class="text-muted mb-0" style="font-size:13px;">No lab records yet.</p>
                            <?php else:
                                $maxLab = (int)$labRows[0]['cnt'];
                                foreach ($labRows as $lr):
                                    $lpct = $maxLab > 0 ? round(($lr['cnt'] / $maxLab) * 100) : 0;
                            ?>
                                <div class="breakdown-row">
                                    <span style="min-width:90px;font-weight:600;color:var(--text-primary);"><?= htmlspecialchars($lr['lab']) ?></span>
                                    <div class="breakdown-bar-bg"><div class="breakdown-bar-fill" style="width:<?= $lpct ?>%;background:var(--navy);"></div></div>
                                    <span class="breakdown-count"><?= $lr['cnt'] ?></span>
                                </div>
                            <?php endforeach; endif; ?>
                            </div><!-- /padding -->
                        </div><!-- /section-card -->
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
                                        <div style="font-size:11px;color:var(--text-muted);"><?= htmlspecialchars($rs['id_number']) ?></div>
                                    </td>
                                    <td><span class="badge-course"><?= htmlspecialchars($rs['course']) ?></span></td>
                                    <td><?= htmlspecialchars($rs['purpose']) ?></td>
                                    <td><?= htmlspecialchars($rs['lab']) ?></td>
                                    <td style="font-size:12px;color:var(--text-secondary);"><?= date('M d, g:i a', strtotime($rs['created_at'])) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>

                <hr>

                <!-- ── Record a New Sit-in ── -->
                <h6 style="font-weight:700;color:var(--navy);margin-bottom:14px;">➕ Record New Sit-in</h6>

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
                            <div class="col-md-6">
                                <label class="form-label" style="font-weight:600;">Computer Number <span style="color:var(--text-muted);font-weight:400;">(1–50)</span></label>
                                <select class="form-control" name="pc_number" id="navSitinPC" required>
                                    <option value="" disabled selected>-- Select Computer --</option>
                                    <?php for ($i = 1; $i <= 50; $i++): ?>
                                    <option value="<?= $i ?>">PC <?= $i ?></option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                        </div>
                        <div class="mt-3">
                            <button type="submit" class="btn btn-sitin" id="navSitinSubmitBtn">✅ Confirm Sit-in</button>
                            <div class="text-center mt-2" id="navSitinNoSessMsg"
                                 style="display:none;color:var(--red);font-size:13px;font-weight:600;">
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
            <div class="modal-body" style="font-size:14px;color:var(--text-secondary);">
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
                <h5 class="modal-title" style="color:var(--amber); font-weight:700;">🚪 End Sit-in Session</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body pt-2 pb-2" style="font-size:14px; color:var(--text-secondary); line-height:1.6;">
                Are you sure you want to log out
                <strong id="sitinLogoutName"></strong>?<br>
                <span style="color:var(--red); font-weight:600;">Their session will be deducted.</span>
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
                <h5 class="modal-title" style="color:var(--navy); font-weight:700;">🔄 Reset Session</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body pt-2 pb-2" style="font-size:14px; color:var(--text-secondary); line-height:1.7;">
                <div style="background:var(--off-white);border-left:4px solid var(--navy);border-radius:6px;padding:10px 14px;margin-bottom:12px;">
                    <strong id="resetStudentName"></strong><br>
                    <span style="font-size:12px;color:var(--text-secondary);">Current sessions left: <strong id="resetCurrentSessions"></strong></span>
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
                <h5 class="modal-title" style="color:var(--green); font-weight:700;">➕ Add New Student</h5>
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
                            <label class="form-label" style="font-weight:600; color:var(--text-muted);">Default Sessions</label>
                            <input type="text" class="form-control" value="30 sessions" disabled
                                   style="background:var(--off-white);color:var(--text-muted);">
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
    // ── Dark mode ─────────────────────────────────────────────────────────────
    const darkToggle = document.getElementById('darkToggle');
    if (localStorage.getItem('darkMode') === '1') { document.body.classList.add('dark-mode'); if(darkToggle) darkToggle.textContent = '☀️'; }
    if (darkToggle) darkToggle.addEventListener('click', () => {
        document.body.classList.toggle('dark-mode');
        const on = document.body.classList.contains('dark-mode');
        localStorage.setItem('darkMode', on ? '1' : '0');
        darkToggle.textContent = on ? '☀️' : '🌙';
    });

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
        resultsEl.innerHTML = '<div style="font-size:13px;color:var(--text-muted);">Searching…</div>';
        fetch('admin_dashboard.php?sitin_ajax=1&q=' + encodeURIComponent(q))
            .then(r => r.json())
            .then(data => {
                if (!data.length) {
                    resultsEl.innerHTML = '<div style="font-size:13px;color:var(--red);">No students found.</div>';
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