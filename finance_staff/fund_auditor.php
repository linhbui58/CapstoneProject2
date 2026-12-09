<?php
$pageTitle  = 'AI Fund Use Auditor';
$activePage = 'fund_auditor';
require_once dirname(__DIR__) . '/includes/header.php';
requireRole('finance_staff');
require dirname(__DIR__) . '/includes/auditor_page.php';
