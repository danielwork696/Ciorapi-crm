<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../db/config.php';
require_once __DIR__ . '/../../includes/logger.php';

function admin_require_login(): void {
    if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
        header('Location: /admin/index.php');
        exit;
    }
}

function admin_require_api_login(): void {
    if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
        crm_log('WARN', 'Unauthorized API access attempt', ['uri' => $_SERVER['REQUEST_URI'] ?? '', 'ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Neautorizat']);
        exit;
    }
}

function admin_verify_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
            crm_log('WARN', 'CSRF token mismatch', ['uri' => $_SERVER['REQUEST_URI'] ?? '', 'ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'CSRF token invalid']);
            exit;
        }
    }
}
