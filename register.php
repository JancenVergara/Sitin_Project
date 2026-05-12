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
    <title>Register - CCS Sit-in Monitoring System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
</head>
<body class="register-page">

<!-- Video Background -->
<video autoplay muted loop playsinline id="bgVideo">
    <source src="<?= htmlspecialchars($video_url) ?>" type="video/mp4">
</video>

<div class="register-wrapper">
    <a href="login.php" class="btn-back">Back</a>

    <h2 class="signup-title">Sign up</h2>

    <?php if ($error): ?>
        <div class="alert alert-danger py-2"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert alert-success py-2"><?= $success ?></div>
    <?php endif; ?>

    <div class="row">
        <!-- Form Column -->
        <div class="col-md-6">
            <form method="POST" action="register.php">

                <div class="form-group">
                    <label class="form-label">ID Number</label>
                    <input type="text" class="form-control" name="id_number"
                           value="<?= htmlspecialchars($_POST['id_number'] ?? '') ?>" required>
                </div>

                <div class="form-group">
                    <label class="form-label">First Name</label>
                    <input type="text" class="form-control" name="first_name"
                           value="<?= htmlspecialchars($_POST['first_name'] ?? '') ?>" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Middle Name <span class="text-muted" style="font-size:12px;">(Optional)</span></label>
                    <input type="text" class="form-control" name="middle_name"
                           value="<?= htmlspecialchars($_POST['middle_name'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label class="form-label">Last Name</label>
                    <input type="text" class="form-control" name="last_name"
                           value="<?= htmlspecialchars($_POST['last_name'] ?? '') ?>" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Home Address</label>
                    <input type="text" class="form-control" name="address"
                           value="<?= htmlspecialchars($_POST['address'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label class="form-label">Course</label>
                    <select class="form-control" name="course" required>
                        <option value="" disabled <?= empty($_POST['course']) ? 'selected' : '' ?>>-- Select Course --</option>
                        <option value="BSIT" <?= ($_POST['course'] ?? '') === 'BSIT' ? 'selected' : '' ?>>BSIT - Bachelor of Science in Information Technology</option>
                        <option value="BSCS" <?= ($_POST['course'] ?? '') === 'BSCS' ? 'selected' : '' ?>>BSCS - Bachelor of Science in Computer Science</option>
                        <option value="BSCE" <?= ($_POST['course'] ?? '') === 'BSCE' ? 'selected' : '' ?>>BSCE - Bachelor of Science in Computer Engineering</option>
                        <option value="BSIS" <?= ($_POST['course'] ?? '') === 'BSIS' ? 'selected' : '' ?>>BSIS - Bachelor of Science in Information Systems</option>
                        <option value="ACT"  <?= ($_POST['course'] ?? '') === 'ACT'  ? 'selected' : '' ?>>ACT - Associate in Computer Technology</option>
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label">Course Level</label>
                    <select class="form-control" name="course_level" required>
                        <option value="" disabled <?= empty($_POST['course_level']) ? 'selected' : '' ?>>-- Select Year Level --</option>
                        <option value="1" <?= ($_POST['course_level'] ?? '') === '1' ? 'selected' : '' ?>>1st Year</option>
                        <option value="2" <?= ($_POST['course_level'] ?? '') === '2' ? 'selected' : '' ?>>2nd Year</option>
                        <option value="3" <?= ($_POST['course_level'] ?? '') === '3' ? 'selected' : '' ?>>3rd Year</option>
                        <option value="4" <?= ($_POST['course_level'] ?? '') === '4' ? 'selected' : '' ?>>4th Year</option>
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label">Email Address</label>
                    <input type="email" class="form-control" name="email"
                           value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Password <span class="text-muted" style="font-size:12px;">(min. 8 characters)</span></label>
                    <input type="password" class="form-control" name="password" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Verify Password</label>
                    <input type="password" class="form-control" name="repeat_password" required>
                </div>

                <div class="text-center mt-3">
                    <button type="submit" class="btn btn-register">Register</button>
                </div>
            </form>
        </div>

        <!-- Illustration Column -->
        <div class="col-md-6 illustration">
            <img src="images/ccs-logo.png"
                 alt="Sign up illustration"
                 onerror="this.src='https://via.placeholder.com/200x250?text=Sign+Up'">
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const vid = document.getElementById('bgVideo');
    vid.play().catch(() => { vid.muted = true; vid.play(); });

</script>
</body>
</html>