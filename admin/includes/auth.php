<?php
/**
 * admin/includes/auth.php
 * Include la începutul fiecărei pagini admin în loc de duplicarea manuală a session_start + verificări.
 * Utilizare: require_once __DIR__ . '/includes/auth.php';
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}
