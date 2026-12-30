<?php

// Serve the public developer documentation without initializing the application
// or connecting to the database. Preserve all existing API router behavior.
$docsMethod = $_SERVER['REQUEST_METHOD'] ?? '';
$docsPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (in_array($docsMethod, ['GET', 'HEAD'], true) && $docsPath === '/' && !isset($_GET['url'])) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
    if ($docsMethod === 'GET') {
        readfile(__DIR__ . '/docs/index.html');
    }
    exit;
}

error_reporting(0);
require_once __DIR__ . '/../app/bootstrap.php';

// Init Core MVC Router
$init = new Core();
