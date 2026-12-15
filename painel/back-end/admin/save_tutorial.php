<?php

require_once __DIR__ . '/../../../config.php';
require_once __DIR__ . '/tutorial_catalog.php';
session_start();

$admin = $conn_pdo->prepare('SELECT permissions FROM tb_users WHERE id = ?');
$admin->execute([(int) ($_SESSION['user_id'] ?? 0)]);
if (!tutorialAdminAllowed($admin->fetchColumn())) {
    http_response_code(403);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
$token = $_POST['csrf_token'] ?? null;
if (!is_string($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    http_response_code(403);
    exit;
}

$target = '';
try {
    $message = tutorialSave($conn_pdo, $_POST, $_FILES['banner'] ?? null);
    $_SESSION['tutorial_notice'] = ['success', $message];
} catch (Throwable $exception) {
    if ($exception instanceof InvalidArgumentException) {
        $message = $exception->getMessage();
    } else {
        error_log('[TUTORIALS] Falha ao salvar tutorial.');
        $message = 'Não foi possível salvar a alteração. Tente novamente.';
    }
    $_SESSION['tutorial_notice'] = ['danger', $message];
    if (($_POST['action'] ?? '') === 'create') {
        $target = '?novo=1';
    } elseif (($_POST['action'] ?? '') === 'edit' && ($id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT))) {
        $target = '?editar=' . $id;
    }
}
header('Location: ' . INCLUDE_PATH_DASHBOARD . 'tutoriais' . $target, true, 303);
exit;
