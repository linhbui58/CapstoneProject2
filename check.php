<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

ob_start();
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error === null
        || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        return;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "PHP fatal error: {$error['message']}\nFile: {$error['file']}\nLine: {$error['line']}\n";
});

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

try {
    require_once __DIR__ . '/includes/auth.php';

    if (!isLoggedIn()) {
        http_response_code(401);
        exit('Not signed in. Log in first, then open this temporary diagnostic page.');
    }

    $dashboardByRole = [
        'donor' => 'donor/dashboard.php',
        'finance_staff' => 'finance_staff/dashboard.php',
        'campaign_staff' => 'campaign_staff/dashboard.php',
        'manager' => 'manager/dashboard.php',
    ];
    $dashboard = $dashboardByRole[$_SESSION['user_role'] ?? ''] ?? null;

    if ($dashboard === null) {
        http_response_code(403);
        exit('The signed-in account does not have a supported dashboard role.');
    }

    require __DIR__ . '/' . $dashboard;
} catch (Throwable $error) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo get_class($error) . ': ' . $error->getMessage()
        . "\nFile: " . $error->getFile()
        . "\nLine: " . $error->getLine() . "\n";
}
