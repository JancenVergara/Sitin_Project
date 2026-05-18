<?php
session_start();
require_once __DIR__ . '/dbconfig.php';

// Redirect if already logged in
if (isset($_SESSION['student_id'])) {
    header('Location: dashboard.php');
    exit;
}

$error   = '';
$success = '';
$video_url = 'https://motionbgs.com/media/997/windows-colorful-waves.1920x1080.mp4';

// ── Handle Registration Submission ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id_number       = trim($_POST['id_number']       ?? '');
    $first_name      = trim($_POST['first_name']      ?? '');
    $middle_name     = trim($_POST['middle_name']     ?? '');
    $last_name       = trim($_POST['last_name']       ?? '');
    $address         = trim($_POST['address']         ?? '');
    $course          = trim($_POST['course']          ?? '');
    $course_level    = trim($_POST['course_level']    ?? '');
    $email           = trim($_POST['email']           ?? '');
    $password        = $_POST['password']             ?? '';
    $repeat_password = $_POST['repeat_password']      ?? '';

    // ── Validation ────────────────────────────────────────────────────────
    if (!$id_number || !$first_name || !$last_name || !$course || !$course_level || !$email || !$password) {
        $error = 'Please fill in all required fields.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters long.';
    } elseif ($password !== $repeat_password) {
        $error = 'Passwords do not match.';
    } else {
        $pdo = getDBConnection();

        // Check for duplicate ID number or email
        $check = $pdo->prepare("SELECT id FROM students WHERE id_number = ? OR email = ? LIMIT 1");
        $check->execute([$id_number, $email]);

        if ($check->fetch()) {
            $error = 'An account with that ID number or email already exists.';
        } else {
            // Insert new student
            $hashed = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $pdo->prepare("
                INSERT INTO students
                    (id_number, first_name, middle_name, last_name, address, course, course_level, email, password)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $id_number,
                $first_name,
                $middle_name,
                $last_name,
                $address,
                $course,
                $course_level,
                $email,
                $hashed,
            ]);

            $success = 'Registration successful! <a href="login.php">Click here to login</a>.';

            // Clear POST data so the form resets
            $_POST = [];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register — CCS Sit-in Monitoring System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
</head>
<body class="register-page">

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
        <a href="login.php" class="nav-link-item">Back to Login</a>
    </div>
</nav>

<div class="register-outer">
    <div class="register-card">

        <!-- Card header with logos -->
        <div class="register-card-head">
            <img src="images/uc-logo.png" alt="UC Logo">
            <img src="images/ccs-logo.png" alt="CCS Logo">
            <div class="register-card-head-text">
                <h2>Create Account</h2>
                <p>University of Cebu — College of Computer Studies</p>
            </div>
        </div>

        <div class="register-card-body">

            <?php if ($error): ?>
            <div class="dash-alert no-sessions mb-3">
                <span>⚠️</span> <?= htmlspecialchars($error) ?>
            </div>
            <?php endif; ?>
            <?php if ($success): ?>
            <div class="dash-alert active-sitin mb-3">
                <span>✅</span> <?= $success ?>
            </div>
            <?php endif; ?>

            <div class="row g-4">
                <!-- Form -->
                <div class="col-md-7">
                    <form method="POST" action="register.php">
                        <div class="row g-3">
                            <div class="col-12">
                                <div class="form-group">
                                    <label class="form-label">ID Number <span style="color:var(--red);">*</span></label>
                                    <input type="text" class="form-control" name="id_number"
                                           placeholder="e.g. 2021-00001"
                                           value="<?= htmlspecialchars($_POST['id_number'] ?? '') ?>" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label class="form-label">First Name <span style="color:var(--red);">*</span></label>
                                    <input type="text" class="form-control" name="first_name"
                                           value="<?= htmlspecialchars($_POST['first_name'] ?? '') ?>" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label class="form-label">Middle Name <span style="color:var(--text-muted);font-weight:400;">(optional)</span></label>
                                    <input type="text" class="form-control" name="middle_name"
                                           value="<?= htmlspecialchars($_POST['middle_name'] ?? '') ?>">
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group">
                                    <label class="form-label">Last Name <span style="color:var(--red);">*</span></label>
                                    <input type="text" class="form-control" name="last_name"
                                           value="<?= htmlspecialchars($_POST['last_name'] ?? '') ?>" required>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group">
                                    <label class="form-label">Home Address</label>
                                    <input type="text" class="form-control" name="address"
                                           value="<?= htmlspecialchars($_POST['address'] ?? '') ?>">
                                </div>
                            </div>
                            <div class="col-md-8">
                                <div class="form-group">
                                    <label class="form-label">Course <span style="color:var(--red);">*</span></label>
                                    <select class="form-control" name="course" required>
                                        <option value="" disabled <?= empty($_POST['course']) ? 'selected' : '' ?>>— Select Course —</option>
                                        <option value="BSIT" <?= ($_POST['course'] ?? '') === 'BSIT' ? 'selected' : '' ?>>BSIT</option>
                                        <option value="BSCS" <?= ($_POST['course'] ?? '') === 'BSCS' ? 'selected' : '' ?>>BSCS</option>
                                        <option value="BSCE" <?= ($_POST['course'] ?? '') === 'BSCE' ? 'selected' : '' ?>>BSCE</option>
                                        <option value="BSIS" <?= ($_POST['course'] ?? '') === 'BSIS' ? 'selected' : '' ?>>BSIS</option>
                                        <option value="ACT"  <?= ($_POST['course'] ?? '') === 'ACT'  ? 'selected' : '' ?>>ACT</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label class="form-label">Year Level <span style="color:var(--red);">*</span></label>
                                    <select class="form-control" name="course_level" required>
                                        <option value="" disabled <?= empty($_POST['course_level']) ? 'selected' : '' ?>>—</option>
                                        <option value="1" <?= ($_POST['course_level'] ?? '') === '1' ? 'selected' : '' ?>>1st Year</option>
                                        <option value="2" <?= ($_POST['course_level'] ?? '') === '2' ? 'selected' : '' ?>>2nd Year</option>
                                        <option value="3" <?= ($_POST['course_level'] ?? '') === '3' ? 'selected' : '' ?>>3rd Year</option>
                                        <option value="4" <?= ($_POST['course_level'] ?? '') === '4' ? 'selected' : '' ?>>4th Year</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-group">
                                    <label class="form-label">Email Address <span style="color:var(--red);">*</span></label>
                                    <input type="email" class="form-control" name="email"
                                           value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label class="form-label">Password <span style="color:var(--red);">*</span> <span style="color:var(--text-muted);font-weight:400;">(min. 8 chars)</span></label>
                                    <input type="password" class="form-control" name="password" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label class="form-label">Confirm Password <span style="color:var(--red);">*</span></label>
                                    <input type="password" class="form-control" name="repeat_password" required>
                                </div>
                            </div>
                        </div>

                        <div class="mt-4 d-flex align-items-center gap-3">
                            <button type="submit" class="btn-register">Create Account</button>
                            <span style="font-size:13px;color:var(--text-muted);">
                                Already registered? <a href="login.php" class="register-link">Sign in</a>
                            </span>
                        </div>
                    </form>
                </div>

                <!-- Right side info -->
                <div class="col-md-5 d-flex flex-column justify-content-center align-items-center" style="border-left:1px solid var(--border);padding-left:32px;">
                    <img src="images/ccs-logo.png" alt="CCS Logo" style="height:90px;width:auto;margin-bottom:20px;opacity:.85;" onerror="this.style.display='none'">
                    <p style="font-size:13px;color:var(--text-muted);text-align:center;line-height:1.7;">
                        Register with your University of Cebu student ID to access the CCS laboratory sit-in monitoring system.
                    </p>
                    <div style="margin-top:20px;background:var(--gold-pale);border-radius:var(--radius-md);padding:14px 18px;width:100%;">
                        <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--gold);margin-bottom:8px;">New students receive</div>
                        <div style="font-size:13.5px;font-weight:700;color:var(--navy);">30 sit-in sessions</div>
                        <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">on registration</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>