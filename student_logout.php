<?php
/**
 * student_logout.php
 *
 * Handles the student logout sequence:
 *  1. If the student has an active sit-in session:
 *     a. Mark it logged_out = 1, logged_out_at = NOW()
 *     b. Decrement remaining_sessions by the number of sessions closed
 *     c. Set active_sitin = 0
 *  2. Destroy PHP session and clear cookies
 *  3. Redirect to login page with ?logged_out=1
 *
 * Called instead of logout.php whenever active_sitin = 1,
 * ensuring every student walk-out (direct sit-in OR approved
 * reservation check-in) is properly closed and counted.
 */

session_start();
require_once __DIR__ . '/dbconfig.php';

if (isset($_SESSION['student_id'])) {
    $pdo = getDBConnection();
    $sid = (int)$_SESSION['student_id'];

    try {
        // How many open sit-in records does this student have?
        $openStmt = $pdo->prepare("
            SELECT COUNT(*) FROM sit_in_sessions
            WHERE student_id = ? AND logged_out = 0
        ");
        $openStmt->execute([$sid]);
        $openCount = (int)$openStmt->fetchColumn();

        if ($openCount > 0) {
            // Fetch the created_at timestamp for open sit-in sessions to calculate points
            $sessStmt = $pdo->prepare("
                SELECT created_at FROM sit_in_sessions
                WHERE student_id = ? AND logged_out = 0
            ");
            $sessStmt->execute([$sid]);
            $sessions = $sessStmt->fetchAll();

            $totalPoints = 0;
            foreach ($sessions as $sess) {
                $elapsedSeconds = time() - strtotime($sess['created_at']);
                if ($elapsedSeconds < 0) $elapsedSeconds = 0;
                $elapsedMinutes = ceil($elapsedSeconds / 60);
                // 10 base points + 1 point per minute of sit-in
                $totalPoints += 10 + $elapsedMinutes;
            }

            // Close all open sit-in records and capture how many were actually closed
            $closeStmt = $pdo->prepare("
                UPDATE sit_in_sessions
                SET    logged_out    = 1,
                       logged_out_at = NOW()
                WHERE  student_id   = ?
                  AND  logged_out   = 0
            ");
            $closeStmt->execute([$sid]);
            $closedCount = $closeStmt->rowCount(); // actual rows closed

            // Deduct exactly as many sessions as were closed, floor at 0
            $deduct = $closedCount > 0 ? $closedCount : $openCount;
            $pdo->prepare("
                UPDATE students
                SET    active_sitin       = 0,
                       remaining_sessions = GREATEST(remaining_sessions - ?, 0),
                       points             = points + ?
                WHERE  id = ?
            ")->execute([$deduct, $totalPoints, $sid]);

        } else {
            // No open sit-in — just clear the flag in case of drift
            $pdo->prepare("
                UPDATE students SET active_sitin = 0 WHERE id = ?
            ")->execute([$sid]);
        }

    } catch (PDOException $e) {
        // DB error — still proceed with logout
    }
}

// Destroy PHP session
session_destroy();

// Clear remember-me cookie
setcookie('remember_id', '', time() - 3600, '/');

// Redirect to login with logged-out toast
header('Location: login.php?logged_out=1');
exit;