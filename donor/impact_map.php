<?php
$pageTitle='Impact Map';
$activePage='impact_map';
require_once dirname(__DIR__).'/includes/header.php';
requireRole('donor');
require dirname(__DIR__).'/includes/impact_map_page.php';
require_once dirname(__DIR__).'/includes/footer.php';
