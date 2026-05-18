<?php
session_start();
require_once __DIR__ . '/dbconfig.php';

// ── Auth guard ────────────────────────────────────────────────────────────────
if (!isset($_SESSION['student_id'])) {
    header('Location: login.php');
    exit;
}

$pdo = getDBConnection();
$sid = (int)$_SESSION['student_id'];

// ── Fetch current student ─────────────────────────────────────────────────────
$stmt = $pdo->prepare("SELECT * FROM students WHERE id = ? LIMIT 1");
$stmt->execute([$sid]);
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

if (!$student) {
    session_destroy();
    header('Location: login.php');
    exit;
}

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

// ── Messages ──────────────────────────────────────────────────────────────────
$success = '';
$errors  = [];

// ── Handle POST ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? 'profile';

    /* ── 1. Profile info update ─────────────────────────────────────────── */
    if ($action === 'profile') {
        $first_name   = trim($_POST['first_name']   ?? '');
        $middle_name  = trim($_POST['middle_name']  ?? '');
        $last_name    = trim($_POST['last_name']    ?? '');
        $address      = trim($_POST['address']      ?? '');
        $email        = trim($_POST['email']        ?? '');
        $course       = trim($_POST['course']       ?? '');
        $course_level = trim($_POST['course_level'] ?? '');

        if (!$first_name)   $errors[] = 'First name is required.';
        if (!$last_name)    $errors[] = 'Last name is required.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email address.';
        if (!$course)       $errors[] = 'Course is required.';
        if (!$course_level) $errors[] = 'Year level is required.';

        // Check email uniqueness (exclude self)
        if (empty($errors)) {
            $chk = $pdo->prepare("SELECT id FROM students WHERE email = ? AND id != ? LIMIT 1");
            $chk->execute([$email, $sid]);
            if ($chk->fetch()) $errors[] = 'That email address is already used by another account.';
        }

        if (empty($errors)) {
            $pdo->prepare("
                UPDATE students
                SET first_name=?, middle_name=?, last_name=?,
                    address=?, email=?, course=?, course_level=?
                WHERE id=?
            ")->execute([
                $first_name, $middle_name, $last_name,
                $address, $email, $course, $course_level, $sid
            ]);
            // Refresh student data
            $stmt->execute([$sid]);
            $student = $stmt->fetch();
            $success = 'profile';
        }
    }

    /* ── 2. Password change ─────────────────────────────────────────────── */
    elseif ($action === 'password') {
        $current  = $_POST['current_password']  ?? '';
        $new      = $_POST['new_password']      ?? '';
        $confirm  = $_POST['confirm_password']  ?? '';

        if (!$current) $errors[] = 'Current password is required.';
        if (strlen($new) < 8) $errors[] = 'New password must be at least 8 characters.';
        if ($new !== $confirm) $errors[] = 'Passwords do not match.';

        if (empty($errors)) {
            if (!password_verify($current, $student['password'])) {
                $errors[] = 'Current password is incorrect.';
            } else {
                $pdo->prepare("UPDATE students SET password=? WHERE id=?")
                    ->execute([password_hash($new, PASSWORD_DEFAULT), $sid]);
                $success = 'password';
            }
        }
    }

    /* ── 3. Profile picture upload ──────────────────────────────────────── */
    elseif ($action === 'photo') {
        if (!isset($_FILES['profile_picture']) || $_FILES['profile_picture']['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'Please select a valid image file.';
        } else {
            $file     = $_FILES['profile_picture'];
            $allowed  = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            $maxBytes = 3 * 1024 * 1024; // 3 MB

            $finfo    = finfo_open(FILEINFO_MIME_TYPE);
            $mime     = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);

            if (!in_array($mime, $allowed))    $errors[] = 'Only JPEG, PNG, GIF or WEBP images are allowed.';
            if ($file['size'] > $maxBytes)     $errors[] = 'Image must be under 3 MB.';

            if (empty($errors)) {
                $uploadDir = __DIR__ . '/uploads/profiles/';
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

                // Delete old picture
                if ($hasPicture) @unlink(__DIR__ . '/' . $student['profile_picture']);

                $ext      = pathinfo($file['name'], PATHINFO_EXTENSION) ?: 'jpg';
                $filename = 'profile_' . $sid . '_' . time() . '.' . strtolower($ext);
                $dest     = $uploadDir . $filename;

                if (move_uploaded_file($file['tmp_name'], $dest)) {
                    $relativePath = 'uploads/profiles/' . $filename;
                    $pdo->prepare("UPDATE students SET profile_picture=? WHERE id=?")
                        ->execute([$relativePath, $sid]);
                    // Refresh
                    $stmt->execute([$sid]);
                    $student  = $stmt->fetch();
                    $hasPicture = true;
                    $avatarSrc  = htmlspecialchars($relativePath) . '?v=' . time();
                    $success    = 'photo';
                } else {
                    $errors[] = 'Failed to save the image. Check server permissions.';
                }
            }
        }
    }

    /* ── 4. Remove profile picture ──────────────────────────────────────── */
    elseif ($action === 'remove_photo') {
        if ($hasPicture) {
            @unlink(__DIR__ . '/' . $student['profile_picture']);
            $pdo->prepare("UPDATE students SET profile_picture=NULL WHERE id=?")
                ->execute([$sid]);
            $stmt->execute([$sid]);
            $student    = $stmt->fetch();
            $hasPicture = false;
            $avatarSrc  = '';
            $initials   = strtoupper(
                substr($student['first_name'] ?? '', 0, 1) .
                substr($student['last_name']  ?? '', 0, 1)
            );
        }
        $success = 'photo_removed';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Profile — CCS Sit-in Monitoring System</title>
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
        <a href="dashboard.php" class="nav-link-item">← Back to Dashboard</a>
        <div class="nav-item dropdown ms-2">
            <div class="nav-user-pill dropdown-toggle" role="button" data-bs-toggle="dropdown">
                <div class="nav-user-avatar">
                    <?php if ($hasPicture): ?>
                        <img src="<?= $avatarSrc ?>" alt="">
                    <?php else: ?>
                        <?= $initials ?>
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

<!-- ── Page Content ── -->
<div style="max-width:900px;margin:0 auto;padding:32px 24px 64px;">

    <!-- Page title -->
    <div style="margin-bottom:24px;">
        <h1 style="font-family:'DM Sans',sans-serif;font-size:22px;font-weight:700;color:var(--navy);margin-bottom:3px;">
            Edit Profile
        </h1>
        <p style="font-size:13px;color:var(--text-muted);margin:0;">
            Manage your personal information, photo and password.
        </p>
    </div>

    <!-- ── Success / Error Alerts ── -->
    <?php if ($success === 'profile'): ?>
    <div class="dash-alert active-sitin mb-3"><span>✅</span> <span><strong>Profile updated</strong> successfully.</span></div>
    <?php elseif ($success === 'password'): ?>
    <div class="dash-alert active-sitin mb-3"><span>✅</span> <span><strong>Password changed</strong> successfully.</span></div>
    <?php elseif ($success === 'photo'): ?>
    <div class="dash-alert active-sitin mb-3"><span>✅</span> <span><strong>Profile photo updated</strong> successfully.</span></div>
    <?php elseif ($success === 'photo_removed'): ?>
    <div class="dash-alert low-sessions mb-3"><span>🗑️</span> <span>Profile photo removed.</span></div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
    <div class="dash-alert no-sessions mb-3">
        <span>⚠️</span>
        <span>
            <?php foreach ($errors as $e): ?>
                <?= htmlspecialchars($e) ?><br>
            <?php endforeach; ?>
        </span>
    </div>
    <?php endif; ?>

    <div class="row g-4">

        <!-- ══ LEFT: Avatar Card ══ -->
        <div class="col-lg-4">
            <div class="edit-card">
                <div class="edit-card-head">
                    <h5>Profile Photo</h5>
                </div>
                <div class="edit-card-body" style="text-align:center;">

                    <!-- Avatar display -->
                    <div style="margin-bottom:18px;">
                        <?php if ($hasPicture): ?>
                        <img src="<?= $avatarSrc ?>"
                             alt="Profile Picture"
                             style="width:110px;height:110px;border-radius:50%;object-fit:cover;
                                    border:3px solid var(--gold);display:block;margin:0 auto 12px;">
                        <?php else: ?>
                        <div style="width:110px;height:110px;border-radius:50%;
                                    background:var(--navy);
                                    display:flex;align-items:center;justify-content:center;
                                    margin:0 auto 12px;
                                    border:3px solid var(--gold);">
                            <span style="font-family:'DM Sans',sans-serif;font-size:36px;
                                         font-weight:700;color:var(--gold-light);"><?= $initials ?></span>
                        </div>
                        <?php endif; ?>
                        <div style="font-family:'DM Sans',sans-serif;font-size:16px;font-weight:700;color:var(--navy);">
                            <?= htmlspecialchars(trim($student['first_name'] . ' ' . $student['last_name'])) ?>
                        </div>
                        <div style="font-size:12.5px;color:var(--text-muted);margin-top:3px;">
                            <?= htmlspecialchars($student['id_number']) ?> &nbsp;·&nbsp; <?= htmlspecialchars($student['course']) ?>
                        </div>
                    </div>

                    <!-- Upload photo form -->
                    <form method="POST" action="editprofile.php" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="photo">
                        <label for="profile_picture"
                               style="display:block;cursor:pointer;border:1.5px dashed var(--border);
                                      border-radius:var(--radius-md);padding:14px 10px;
                                      font-size:13px;color:var(--text-muted);
                                      transition:var(--transition);margin-bottom:10px;"
                               id="photoDropLabel">
                            📷 Click to choose a photo<br>
                            <span style="font-size:11px;">JPEG, PNG, WEBP · max 3 MB</span>
                        </label>
                        <input type="file" id="profile_picture" name="profile_picture"
                               accept="image/jpeg,image/png,image/gif,image/webp"
                               style="display:none;" onchange="previewPhoto(this)">

                        <!-- Live preview -->
                        <div id="photoPreviewWrap" style="display:none;margin-bottom:10px;">
                            <img id="photoPreview"
                                 src="" alt="Preview"
                                 style="width:90px;height:90px;border-radius:50%;object-fit:cover;
                                        border:2px solid var(--gold);margin:0 auto;display:block;">
                            <div id="photoPreviewName" style="font-size:11.5px;color:var(--text-muted);margin-top:6px;"></div>
                        </div>

                        <button type="submit" class="btn-primary-solid"
                                style="width:100%;justify-content:center;font-size:13.5px;">
                            Upload Photo
                        </button>
                    </form>

                    <!-- Remove photo -->
                    <?php if ($hasPicture): ?>
                    <form method="POST" action="editprofile.php" style="margin-top:8px;">
                        <input type="hidden" name="action" value="remove_photo">
                        <button type="submit" class="btn-outline"
                                style="width:100%;justify-content:center;font-size:13px;color:var(--red);border-color:#fecaca;"
                                onclick="return confirm('Remove your profile photo?')">
                            🗑️ Remove Photo
                        </button>
                    </form>
                    <?php endif; ?>

                </div>
            </div>

            <!-- Sessions remaining info -->
            <div class="edit-card mt-3">
                <div class="edit-card-body" style="padding:18px 22px;">
                    <div style="display:flex;align-items:center;justify-content:space-between;">
                        <span style="font-size:12.5px;font-weight:700;text-transform:uppercase;
                                     letter-spacing:.05em;color:var(--text-muted);">Sessions Remaining</span>
                        <?php
                        $rem = (int)($student['remaining_sessions'] ?? 30);
                        $sc  = $rem <= 0 ? 'badge-red' : ($rem <= 5 ? 'badge-amber' : 'badge-green');
                        ?>
                        <span class="badge-pill <?= $sc ?>"><?= $rem ?></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- ══ RIGHT: Forms ══ -->
        <div class="col-lg-8">

            <!-- Profile Info Form -->
            <div class="edit-card mb-4">
                <div class="edit-card-head">
                    <h5>Personal Information</h5>
                </div>
                <div class="edit-card-body">
                    <form method="POST" action="editprofile.php">
                        <input type="hidden" name="action" value="profile">

                        <div class="row g-3">
                            <!-- ID Number (read-only) -->
                            <div class="col-12">
                                <div class="form-group">
                                    <label class="form-label">ID Number</label>
                                    <input type="text" class="form-control"
                                           value="<?= htmlspecialchars($student['id_number']) ?>"
                                           disabled>
                                    <div style="font-size:11.5px;color:var(--text-muted);margin-top:4px;">
                                        ID number cannot be changed. Contact admin if incorrect.
                                    </div>
                                </div>
                            </div>

                            <!-- First Name -->
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label class="form-label" for="first_name">
                                        First Name <span style="color:var(--red);">*</span>
                                    </label>
                                    <input type="text" class="form-control" id="first_name"
                                           name="first_name"
                                           value="<?= htmlspecialchars($student['first_name']) ?>"
                                           required>
                                </div>
                            </div>

                            <!-- Middle Name -->
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label class="form-label" for="middle_name">
                                        Middle Name
                                        <span style="color:var(--text-muted);font-weight:400;">(optional)</span>
                                    </label>
                                    <input type="text" class="form-control" id="middle_name"
                                           name="middle_name"
                                           value="<?= htmlspecialchars($student['middle_name'] ?? '') ?>">
                                </div>
                            </div>

                            <!-- Last Name -->
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label class="form-label" for="last_name">
                                        Last Name <span style="color:var(--red);">*</span>
                                    </label>
                                    <input type="text" class="form-control" id="last_name"
                                           name="last_name"
                                           value="<?= htmlspecialchars($student['last_name']) ?>"
                                           required>
                                </div>
                            </div>

                            <!-- Email -->
                            <div class="col-12">
                                <div class="form-group">
                                    <label class="form-label" for="email">
                                        Email Address <span style="color:var(--red);">*</span>
                                    </label>
                                    <input type="email" class="form-control" id="email"
                                           name="email"
                                           value="<?= htmlspecialchars($student['email']) ?>"
                                           required>
                                </div>
                            </div>

                            <!-- Address -->
                            <div class="col-12">
                                <div class="form-group">
                                    <label class="form-label" for="address">Home Address</label>
                                    <input type="text" class="form-control" id="address"
                                           name="address"
                                           placeholder="e.g. 123 Cebu Street, Cebu City"
                                           value="<?= htmlspecialchars($student['address'] ?? '') ?>">
                                </div>
                            </div>

                            <!-- Course -->
                            <div class="col-md-8">
                                <div class="form-group">
                                    <label class="form-label" for="course">
                                        Course <span style="color:var(--red);">*</span>
                                    </label>
                                    <select class="form-control" id="course" name="course" required>
                                        <option value="" disabled>— Select Course —</option>
                                        <?php foreach ([
                                            'BSIT' => 'BSIT — Bachelor of Science in Information Technology',
                                            'BSCS' => 'BSCS — Bachelor of Science in Computer Science',
                                            'BSCE' => 'BSCE — Bachelor of Science in Computer Engineering',
                                            'BSIS' => 'BSIS — Bachelor of Science in Information Systems',
                                            'ACT'  => 'ACT — Associate in Computer Technology',
                                        ] as $val => $label): ?>
                                        <option value="<?= $val ?>"
                                            <?= ($student['course'] ?? '') === $val ? 'selected' : '' ?>>
                                            <?= $label ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <!-- Year Level -->
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label class="form-label" for="course_level">
                                        Year Level <span style="color:var(--red);">*</span>
                                    </label>
                                    <select class="form-control" id="course_level"
                                            name="course_level" required>
                                        <option value="" disabled>—</option>
                                        <?php foreach (['1'=>'1st Year','2'=>'2nd Year','3'=>'3rd Year','4'=>'4th Year'] as $v => $l): ?>
                                        <option value="<?= $v ?>"
                                            <?= ((string)($student['course_level'] ?? '')) === $v ? 'selected' : '' ?>>
                                            <?= $l ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div class="mt-3 d-flex gap-2">
                            <button type="submit" class="btn-primary-solid">
                                💾 Save Changes
                            </button>
                            <a href="dashboard.php" class="btn-outline">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Change Password Form -->
            <div class="edit-card">
                <div class="edit-card-head">
                    <h5>Change Password</h5>
                </div>
                <div class="edit-card-body">
                    <form method="POST" action="editprofile.php" id="pwForm">
                        <input type="hidden" name="action" value="password">

                        <div class="row g-3">
                            <div class="col-12">
                                <div class="form-group">
                                    <label class="form-label" for="current_password">Current Password</label>
                                    <div style="position:relative;">
                                        <input type="password" class="form-control"
                                               id="current_password" name="current_password"
                                               placeholder="Enter your current password"
                                               autocomplete="current-password" required>
                                        <button type="button" class="pw-toggle" onclick="togglePw('current_password',this)"
                                                style="position:absolute;right:10px;top:50%;transform:translateY(-50%);
                                                       background:none;border:none;cursor:pointer;font-size:16px;color:var(--text-muted);
                                                       padding:0;line-height:1;">👁</button>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <div class="form-group">
                                    <label class="form-label" for="new_password">
                                        New Password
                                        <span style="color:var(--text-muted);font-weight:400;">(min. 8 chars)</span>
                                    </label>
                                    <div style="position:relative;">
                                        <input type="password" class="form-control"
                                               id="new_password" name="new_password"
                                               placeholder="Enter new password"
                                               autocomplete="new-password"
                                               oninput="checkPwStrength(this.value)"
                                               required>
                                        <button type="button" class="pw-toggle" onclick="togglePw('new_password',this)"
                                                style="position:absolute;right:10px;top:50%;transform:translateY(-50%);
                                                       background:none;border:none;cursor:pointer;font-size:16px;color:var(--text-muted);
                                                       padding:0;line-height:1;">👁</button>
                                    </div>
                                    <!-- Strength bar -->
                                    <div id="pwStrengthBar"
                                         style="height:3px;border-radius:2px;margin-top:6px;
                                                background:var(--border);overflow:hidden;">
                                        <div id="pwStrengthFill"
                                             style="height:3px;width:0%;border-radius:2px;
                                                    transition:width .3s,background .3s;"></div>
                                    </div>
                                    <div id="pwStrengthText"
                                         style="font-size:11px;color:var(--text-muted);margin-top:3px;"></div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <div class="form-group">
                                    <label class="form-label" for="confirm_password">Confirm New Password</label>
                                    <div style="position:relative;">
                                        <input type="password" class="form-control"
                                               id="confirm_password" name="confirm_password"
                                               placeholder="Repeat new password"
                                               autocomplete="new-password"
                                               oninput="checkPwMatch()"
                                               required>
                                        <button type="button" class="pw-toggle" onclick="togglePw('confirm_password',this)"
                                                style="position:absolute;right:10px;top:50%;transform:translateY(-50%);
                                                       background:none;border:none;cursor:pointer;font-size:16px;color:var(--text-muted);
                                                       padding:0;line-height:1;">👁</button>
                                    </div>
                                    <div id="pwMatchText"
                                         style="font-size:11px;margin-top:3px;"></div>
                                </div>
                            </div>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn-primary-solid"
                                    onclick="return confirmPwChange()">
                                🔒 Update Password
                            </button>
                        </div>
                    </form>
                </div>
            </div>

        </div><!-- /col-lg-8 -->
    </div><!-- /row -->

</div><!-- /container -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Dark mode ─────────────────────────────────────────────────────────────────
const darkToggle = document.getElementById('darkToggle');
if (localStorage.getItem('darkMode') === '1') {
    document.body.classList.add('dark-mode');
    if (darkToggle) darkToggle.textContent = '☀️';
}
if (darkToggle) darkToggle.addEventListener('click', () => {
    document.body.classList.toggle('dark-mode');
    const on = document.body.classList.contains('dark-mode');
    localStorage.setItem('darkMode', on ? '1' : '0');
    darkToggle.textContent = on ? '☀️' : '🌙';
});

// ── Photo preview ─────────────────────────────────────────────────────────────
function previewPhoto(input) {
    const wrap  = document.getElementById('photoPreviewWrap');
    const img   = document.getElementById('photoPreview');
    const name  = document.getElementById('photoPreviewName');
    const label = document.getElementById('photoDropLabel');

    if (input.files && input.files[0]) {
        const reader = new FileReader();
        reader.onload = e => {
            img.src = e.target.result;
            wrap.style.display = 'block';
            name.textContent   = input.files[0].name;
            label.style.borderColor = 'var(--navy)';
            label.style.color       = 'var(--navy)';
        };
        reader.readAsDataURL(input.files[0]);
    }
}

// Click-to-upload label styling
document.getElementById('photoDropLabel').addEventListener('mouseenter', function() {
    this.style.borderColor = 'var(--navy)';
    this.style.color       = 'var(--navy)';
});
document.getElementById('photoDropLabel').addEventListener('mouseleave', function() {
    if (!document.getElementById('profile_picture').files.length) {
        this.style.borderColor = '';
        this.style.color       = '';
    }
});

// ── Password toggle ───────────────────────────────────────────────────────────
function togglePw(id, btn) {
    const inp = document.getElementById(id);
    if (inp.type === 'password') {
        inp.type    = 'text';
        btn.textContent = '🙈';
    } else {
        inp.type    = 'password';
        btn.textContent = '👁';
    }
}

// ── Password strength meter ───────────────────────────────────────────────────
function checkPwStrength(val) {
    const fill = document.getElementById('pwStrengthFill');
    const text = document.getElementById('pwStrengthText');
    let score  = 0;
    if (val.length >= 8)                        score++;
    if (/[A-Z]/.test(val))                      score++;
    if (/[0-9]/.test(val))                      score++;
    if (/[^A-Za-z0-9]/.test(val))              score++;
    if (val.length >= 12)                       score++;

    const levels = [
        { w: '0%',   bg: 'var(--border)',  lbl: '' },
        { w: '25%',  bg: 'var(--red)',     lbl: '⚠️ Weak' },
        { w: '50%',  bg: 'var(--amber)',   lbl: '📊 Fair' },
        { w: '75%',  bg: 'var(--gold)',    lbl: '👍 Good' },
        { w: '100%', bg: 'var(--green)',   lbl: '✅ Strong' },
        { w: '100%', bg: 'var(--green)',   lbl: '✅ Very strong' },
    ];
    const lvl = levels[Math.min(score, levels.length - 1)];
    fill.style.width      = lvl.w;
    fill.style.background = lvl.bg;
    text.textContent      = lvl.lbl;
    text.style.color      = lvl.bg;
}

// ── Password match indicator ──────────────────────────────────────────────────
function checkPwMatch() {
    const nw  = document.getElementById('new_password').value;
    const cfm = document.getElementById('confirm_password').value;
    const el  = document.getElementById('pwMatchText');
    if (!cfm) { el.textContent = ''; return; }
    if (nw === cfm) {
        el.textContent = '✅ Passwords match';
        el.style.color = 'var(--green)';
    } else {
        el.textContent = '❌ Passwords do not match';
        el.style.color = 'var(--red)';
    }
}

// ── Password change confirmation ──────────────────────────────────────────────
function confirmPwChange() {
    const nw  = document.getElementById('new_password').value;
    const cfm = document.getElementById('confirm_password').value;
    if (nw !== cfm) {
        alert('Passwords do not match. Please check and try again.');
        return false;
    }
    if (nw.length < 8) {
        alert('Password must be at least 8 characters long.');
        return false;
    }
    return confirm('Are you sure you want to change your password?');
}
</script>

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

</body>
</html>