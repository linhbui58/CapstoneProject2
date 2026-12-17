<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);
header('Content-Type: text/plain; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$stage = 'initializing';
register_shutdown_function(static function () use (&$stage): void {
    $error = error_get_last();
    if ($error === null
        || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        return;
    }

    echo "\nFatal error during {$stage}: {$error['message']}\nFile: {$error['file']}\nLine: {$error['line']}\n";
});

echo "Diagnostic started.\n";
flush();

try {
    $stage = 'loading authentication';
    require_once __DIR__ . '/includes/auth.php';
    if (!isLoggedIn()) {
        exit("Not signed in. Log in as Manager, then open /check.php.\n");
    }
    if (($_SESSION['user_role'] ?? '') !== 'manager') {
        exit("Wrong role: " . (string) ($_SESSION['user_role'] ?? 'unknown') . ". Sign in as Manager.\n");
    }
    echo "Authentication and Manager role: OK.\n";
    flush();

    $stage = 'connecting to the database';
    $db = getApplicationDB();
    echo "Database connection: OK.\n";
    flush();

    $stage = 'loading and running the risk counter used by the Manager header';
    require_once __DIR__ . '/includes/transaction_risk.php';
    $flaggedCount = countPendingFlaggedTransactions($db);
    echo "Manager risk counter: OK ({$flaggedCount}).\n";
    flush();

    $stage = 'computing Manager dashboard KPIs';
    require_once __DIR__ . '/includes/kpi_helper.php';
    computeDashboardKpis($db, null, null);
    echo "Manager dashboard KPIs: OK.\n";
    flush();

    $stage = 'rendering the Manager dashboard';
    $baseBufferLevel = ob_get_level();
    ob_start();
    require __DIR__ . '/manager/dashboard.php';
    while (ob_get_level() > $baseBufferLevel) {
        ob_end_clean();
    }
    echo "Manager dashboard render: OK.\n";
} catch (Throwable $error) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    echo "Failure during {$stage}: " . get_class($error) . ': ' . $error->getMessage()
        . "\nFile: " . $error->getFile()
        . "\nLine: " . $error->getLine() . "\n";
}
