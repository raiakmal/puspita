<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (!empty($_SESSION['user_id'])) {
    logAktivitas(getConnection(), (int)$_SESSION['user_id'], 'Logout dari sistem', 'users');
}
doLogout();
header('Location: login.php');
exit;
