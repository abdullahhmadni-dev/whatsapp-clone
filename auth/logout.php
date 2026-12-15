
<?php

require_once __DIR__ . '/../config/database.php';

// Logout only through POST request.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('login.php');
}

// Verify CSRF token.
verify_csrf();

// Clear session data.
$_SESSION = [];

// Delete session cookie.
if (ini_get('session.use_cookies')) {

    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

// Destroy session.
session_destroy();

// Return to login page.
redirect('login.php');
