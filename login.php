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
<body>

<!-- Video Background -->
<video autoplay muted loop playsinline id="bgVideo">
    <source src="<?= htmlspecialchars($video_url) ?>" type="video/mp4">
</video>

<!-- Navbar -->
<nav class="navbar navbar-expand-lg">
    <div class="container-fluid px-4">
        <div class="navbar-logo">
            <img src="images/ccs-logo.png" alt="CCS Logo">
        </div>
        <a class="navbar-brand" href="#">College of Computer Studies Sit-in Monitoring System</a>
        <div class="ms-auto d-flex gap-3 align-items-center">
            <a class="nav-link" href="#">Home</a>
            <div class="nav-item dropdown">
                <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">Community</a>
                <ul class="dropdown-menu">
                    <li><a class="dropdown-item" href="#">Forum</a></li>
                    <li><a class="dropdown-item" href="#">Announcements</a></li>
                </ul>
            </div>
            <a class="nav-link" href="#">About</a>
            <a class="nav-link" href="login.php">Login</a>
            <a class="nav-link" href="register.php">Register</a>

        </div>
    </div>
</nav>

<!-- Main Content -->
<div class="login-wrapper">

    <!-- Logo -->
    <div class="logo-container">
        <img src="images/uc-logo.png" alt="University of Cebu Logo">
    </div>

    <!-- Login Form -->
    <div class="login-card">

        <?php if ($error): ?>
            <div class="alert alert-danger py-2 mb-3"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST" action="login.php">
            <div class="mb-3">
                <input type="text" class="form-control" name="id_number"
                       placeholder="Enter a valid id number"
                       value="<?= htmlspecialchars($remembered_id) ?>" required>
                <div class="form-label mt-1">ID Number</div>
            </div>

            <div class="mb-3">
                <input type="password" class="form-control" name="password"
                       placeholder="Enter password" required>
                <div class="form-label mt-1">Password</div>
            </div>

            <div class="d-flex justify-content-between align-items-center mb-3">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="remember" id="remember">
                    <label class="form-check-label" for="remember" style="font-size:14px;">Remember me</label>
                </div>
                <a href="forgot_password.php" class="forgot-password">Forgot password?</a>
            </div>

            <button type="submit" class="btn btn-login">Login</button>

            <p class="text-center mt-3 mb-0" style="font-size:14px;">
                Don't have an account? <a href="register.php" class="register-link">Register</a>
            </p>
        </form>
    </div>

</div>

<?php if ($just_logged_out): ?>
<!-- ══ Logout Success Toast ══ -->
<div class="toast-container position-fixed bottom-0 end-0 p-3" style="z-index:9999;">
    <div id="logoutToast" class="toast align-items-center text-bg-success border-0 shadow-lg" role="alert" aria-live="assertive" aria-atomic="true" data-bs-delay="4000">
        <div class="d-flex">
            <div class="toast-body" style="font-size:14px; font-weight:500;">
                ✅ You have been successfully logged out.
            </div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const vid = document.getElementById('bgVideo');
    vid.play().catch(() => { vid.muted = true; vid.play(); });

    <?php if ($just_logged_out): ?>
    document.addEventListener('DOMContentLoaded', function () {
        const toastEl = document.getElementById('logoutToast');
        if (toastEl) new bootstrap.Toast(toastEl).show();
    });
    <?php endif; ?>
</script>
</body>
</html>