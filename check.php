<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/includes/auth.php';

if (!isLoggedIn()) {
    http_response_code(401);
    exit('Sign in first, then open this temporary diagnostic page.');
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
