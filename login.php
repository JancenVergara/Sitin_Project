<?php
session_start();
require_once __DIR__ . '/dbconfig.php';

$just_logged_out = isset($_GET['logged_out']) && $_GET['logged_out'] === '1';

// Redirect if already logged in
if (isset($_SESSION['student_id'])) {
    header('Location: dashboard.php');
    exit;
}

$error         = '';
$remembered_id = $_COOKIE['remember_id'] ?? '';
$video_url     = 'https://motionbgs.com/media/997/windows-colorful-waves.1920x1080.mp4';

// ── Handle Login Submission ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id_number = trim($_POST['id_number'] ?? '');
    $password  = $_POST['password'] ?? '';
    $remember  = isset($_POST['remember']);

    if ($id_number === '' || $password === '') {
        $error = 'Please enter your ID number and password.';
    } else {
        $pdo  = getDBConnection();

        // ── Check admins table first ──────────────────────────────────────
        $stmt = $pdo->prepare("SELECT * FROM admins WHERE username = ? LIMIT 1");
        $stmt->execute([$id_number]);
        $admin = $stmt->fetch();

        if ($admin && password_verify($password, $admin['password'])) {
            session_regenerate_id(true);
            $_SESSION['admin_id']       = $admin['id'];
            $_SESSION['admin_username'] = $admin['username'];
            $_SESSION['admin_name']     = $admin['full_name'];
            header('Location: admin_dashboard.php');
            exit;
        }

        // ── Check students table ──────────────────────────────────────────
        $stmt = $pdo->prepare("SELECT * FROM students WHERE id_number = ? LIMIT 1");
        $stmt->execute([$id_number]);
        $student = $stmt->fetch();

        if ($student && password_verify($password, $student['password'])) {
            $_SESSION['student_id'] = $student['id'];

            if ($remember) {
                setcookie('remember_id', $id_number, time() + (7 * 24 * 3600), '/');
            } else {
                setcookie('remember_id', '', time() - 3600, '/');
            }

            header('Location: dashboard.php');
            exit;
        }

        $error = 'Invalid ID number or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CCS Sit-in Monitoring System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
</head>
<body class="login-page">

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
        <a href="login.php" class="nav-link-item">Login</a>
        <a href="register.php" class="btn-nav-gold ms-1">Register</a>
    </div>
</nav>

<!-- ── Main layout ── -->
<div class="login-layout">

    <!-- Left panel -->
    <div class="login-left">
        <div class="login-logos">
            <img src="images/uc-logo.png" alt="University of Cebu">
            <div class="login-logos-sep"></div>
            <img src="images/ccs-logo.png" alt="CCS">
        </div>
        <div class="login-hero">
            <h1>College of<br><span>Computer Studies</span><br>Sit-in Monitoring</h1>
            <p>Track and manage your laboratory sit-in sessions at the University of Cebu.</p>
        </div>
    </div>

    <!-- Right panel (form) -->
    <div class="login-right">
        <div class="login-form-wrap">
            <h2>Welcome back</h2>
            <p class="login-sub">Sign in to your student account</p>
            <div class="login-gold-bar"></div>

            <?php if ($error): ?>
            <div class="dash-alert no-sessions mb-3">
                <span>⚠️</span> <?= htmlspecialchars($error) ?>
            </div>
            <?php endif; ?>

            <?php if ($just_logged_out): ?>
            <div class="dash-alert active-sitin mb-3">
                <span>✅</span> You have been successfully logged out.
            </div>
            <?php endif; ?>

            <form method="POST" action="login.php">
                <div class="form-group">
                    <label class="form-label" for="id_number">ID Number</label>
                    <input type="text" class="form-control" id="id_number" name="id_number"
                           placeholder="e.g. 2021-00001"
                           value="<?= htmlspecialchars($remembered_id) ?>" required>
                </div>

                <div class="form-group">
                    <label class="form-label" for="password">Password</label>
                    <input type="password" class="form-control" id="password" name="password"
                           placeholder="Enter your password" required>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-4">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="remember" id="remember">
                        <label class="form-check-label" for="remember" style="font-size:13px;color:var(--text-muted);">Remember me</label>
                    </div>
                    <a href="forgot_password.php" class="forgot-password">Forgot password?</a>
                </div>

                <button type="submit" class="btn-login">Sign In</button>
            </form>

            <p class="login-footer-text mt-4">
                Don't have an account? <a href="register.php">Create one</a>
            </p>
        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>