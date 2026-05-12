<?php
session_start();
// Only destroy admin-related session keys, leave student session intact if any
unset($_SESSION['admin_id'], $_SESSION['admin_username'], $_SESSION['admin_name']);
if (empty($_SESSION)) {
    session_destroy();
}
header('Location: login.php');
exit;