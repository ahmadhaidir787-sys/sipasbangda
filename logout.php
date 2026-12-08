<?php
require __DIR__ . '/includes/bootstrap.php';

if (is_logged_in()) {
    audit_log($pdo, 'LOGOUT', 'auth', (int)$_SESSION['user']['id'], [
        'username' => $_SESSION['user']['username'] ?? '',
        'name' => $_SESSION['user']['name'] ?? ''
    ]);
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], '', $params['secure'], $params['httponly']);
}
session_destroy();
header('Location: login.php');
exit;
