<?php
/**
 * admin/includes/head.php
 * Shared HTML <head> for all admin pages.
 *
 * Variables to set BEFORE including:
 *   $page_title      (string)  — Browser tab title.     Default: 'Socks CRM'
 *   $page_extra_head (string)  — Extra tags injected inside <head> before </head>
 *                                 (e.g. Chart.js <script>, page-specific <style>).
 *                                 Default: ''
 */
$page_title      ??= 'Socks CRM';
$page_extra_head ??= '';
?><!DOCTYPE html>
<html lang="ro">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?></title>
    <meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/admin.css?v=<?= time() ?>">
    <?= $page_extra_head ?>
</head>
<body>
<script>
(function(){
    const origFetch = window.fetch;
    const meta = document.querySelector('meta[name="csrf-token"]');
    const csrfToken = meta ? meta.getAttribute('content') : '';
    window.fetch = function(url, opts) {
        opts = opts || {};
        if (csrfToken && opts.method && opts.method.toUpperCase() !== 'GET') {
            opts.headers = opts.headers || {};
            opts.headers['X-CSRF-Token'] = csrfToken;
        }
        return origFetch.call(this, url, opts);
    };
})();
</script>
