<?php
session_start();
ob_start();
include_once('../../config.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_SESSION['user_id']) || empty($_SESSION['shop_id'])) {
    http_response_code(403);
    $_SESSION['msg'] = 'Não foi possível validar a loja para selecionar o plano.';
    header('Location: ' . INCLUDE_PATH_DASHBOARD . 'login');
    exit;
}

$sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
$submittedToken = (string) ($_POST['csrf_token'] ?? '');
if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    http_response_code(419);
    $_SESSION['msg'] = 'Sua sessão expirou. Atualize a página e tente novamente.';
    header('Location: ' . INCLUDE_PATH_DASHBOARD . 'planos');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$shopId = (int) $_SESSION['shop_id'];
$planIntervalId = filter_input(INPUT_POST, 'plan_interval_id', FILTER_VALIDATE_INT);

if (!$planIntervalId || $planIntervalId < 1) {
    $_SESSION['msg'] = 'Selecione um plano válido.';
    header('Location: ' . INCLUDE_PATH_DASHBOARD . 'planos');
    exit;
}

$shopStmt = $conn_pdo->prepare(
    'SELECT s.id, s.onboarding_status
     FROM tb_shop s
     INNER JOIN tb_shop_users su ON su.shop_id = s.id
     WHERE s.id = :shop_id AND su.user_id = :user_id
     LIMIT 1'
);
$shopStmt->execute([
    ':shop_id' => $shopId,
    ':user_id' => $userId
]);
$shop = $shopStmt->fetch(PDO::FETCH_ASSOC);

if (!$shop || !in_array($shop['onboarding_status'], ['plan_required', 'plan_selected'], true)) {
    http_response_code(403);
    $_SESSION['msg'] = 'Esta loja não está aguardando a seleção de um plano.';
    header('Location: ' . INCLUDE_PATH_DASHBOARD);
    exit;
}

$planStmt = $conn_pdo->prepare(
    "SELECT i.id
     FROM tb_plans_interval i
     INNER JOIN tb_plans p ON p.id = i.plan_id
     WHERE i.id = :plan_interval_id
       AND p.status = 1
       AND i.price > 0
       AND i.billing_interval IN ('monthly', 'yearly')
     LIMIT 1"
);
$planStmt->execute([':plan_interval_id' => $planIntervalId]);

if (!$planStmt->fetch(PDO::FETCH_ASSOC)) {
    $_SESSION['msg'] = 'O plano selecionado não está disponível para contratação.';
    header('Location: ' . INCLUDE_PATH_DASHBOARD . 'planos');
    exit;
}

$updateStmt = $conn_pdo->prepare(
    "UPDATE tb_shop
     SET onboarding_plan_interval_id = :plan_interval_id,
         onboarding_status = 'plan_selected'
     WHERE id = :shop_id
       AND onboarding_status IN ('plan_required', 'plan_selected')"
);
$updateStmt->execute([
    ':plan_interval_id' => $planIntervalId,
    ':shop_id' => $shopId
]);

header('Location: ' . INCLUDE_PATH_DASHBOARD . 'assinar-plano-asaas?p=' . $planIntervalId);
exit;
