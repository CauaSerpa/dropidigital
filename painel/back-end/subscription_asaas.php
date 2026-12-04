<?php
session_start();
include_once('../../config.php');

header('Content-Type: application/json; charset=utf-8');

function respondWithError($message, $statusCode)
{
    http_response_code($statusCode);
    echo json_encode([
        'status' => $statusCode,
        'errors' => [['description' => $message]]
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_SESSION['user_id']) || empty($_SESSION['shop_id'])) {
    respondWithError('Faça login novamente para continuar.', 403);
}

$method = $_POST['method'] ?? '';
if (!in_array($method, ['creditCard', 'pix'], true)) {
    respondWithError('Método de pagamento inválido.', 400);
}

$encodedParams = $_POST['params'] ?? '';
$decodedParams = base64_decode((string) $encodedParams, true);
if ($decodedParams === false) {
    respondWithError('Não foi possível validar os dados do pagamento.', 400);
}

$dataForm = [];
parse_str($decodedParams, $dataForm);

$userId = (int) $_SESSION['user_id'];
$shopId = (int) $_SESSION['shop_id'];
$shopStmt = $conn_pdo->prepare(
    'SELECT s.id, s.onboarding_status, s.onboarding_plan_interval_id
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

if (!$shop || $shop['onboarding_status'] !== 'plan_selected' || empty($shop['onboarding_plan_interval_id'])) {
    respondWithError('Esta loja não está pronta para iniciar uma assinatura.', 403);
}

$requestedIntervalId = filter_var($dataForm['plan_id'] ?? null, FILTER_VALIDATE_INT);
if (!$requestedIntervalId || $requestedIntervalId < 1) {
    respondWithError('Selecione um intervalo de plano válido.', 400);
}

$intervalStmt = $conn_pdo->prepare(
    'SELECT selected.plan_id
     FROM tb_plans_interval selected
     WHERE selected.id = :selected_interval_id
     LIMIT 1'
);
$intervalStmt->execute([
    ':selected_interval_id' => (int) $shop['onboarding_plan_interval_id']
]);
$selectedInterval = $intervalStmt->fetch(PDO::FETCH_ASSOC);

if (!$selectedInterval) {
    respondWithError('O plano selecionado não está mais disponível.', 400);
}

$planStmt = $conn_pdo->prepare(
    "SELECT i.id, i.plan_id, i.price, i.billing_interval
     FROM tb_plans_interval i
     INNER JOIN tb_plans p ON p.id = i.plan_id
     WHERE i.id = :interval_id
       AND i.plan_id = :plan_id
       AND i.price > 0
       AND i.billing_interval IN ('monthly', 'yearly')
     LIMIT 1"
);
$planStmt->execute([
    ':interval_id' => $requestedIntervalId,
    ':plan_id' => (int) $selectedInterval['plan_id']
]);
$plan = $planStmt->fetch(PDO::FETCH_ASSOC);

if (!$plan) {
    respondWithError('O intervalo selecionado não pertence ao plano escolhido ou não está disponível.', 400);
}

$invoiceStmt = $conn_pdo->prepare('SELECT * FROM tb_invoice_info WHERE shop_id = :shop_id LIMIT 1');
$invoiceStmt->execute([':shop_id' => $shopId]);
$invoiceInfo = $invoiceStmt->fetch(PDO::FETCH_ASSOC);

if (!$invoiceInfo) {
    respondWithError('Preencha os dados de faturamento da loja antes de continuar.', 400);
}

if ($method === 'creditCard') {
    foreach (['credit_card_number', 'credit_card_owner', 'credit_card_expiration', 'credit_card_ccv'] as $requiredField) {
        if (empty($dataForm[$requiredField])) {
            respondWithError('Preencha todos os dados obrigatórios do cartão.', 400);
        }
    }
}

$rewardStmt = $conn_pdo->prepare(
    'SELECT COUNT(*)
     FROM tb_rewards
     WHERE indicator_id = :user_id AND due_date >= :today'
);
$rewardStmt->execute([
    ':user_id' => $userId,
    ':today' => date('Y-m-d')
]);
$discountPercent = min((int) $rewardStmt->fetchColumn() * 10, 100);
$value = round((float) $plan['price'] * (1 - ($discountPercent / 100)), 2);
$value = max($value, 0.01);

$dataForm['shop_id'] = $shopId;
$dataForm['plan_id'] = (int) $plan['id'];
$dataForm['value'] = number_format($value, 2, '.', '');
$dataForm['period'] = $plan['billing_interval'] === 'monthly' ? 'MONTHLY' : 'YEARLY';
$dataForm['name'] = $invoiceInfo['name'];
$dataForm['email'] = $invoiceInfo['email'];
$dataForm['docType'] = $invoiceInfo['docType'];
$dataForm['docNumber'] = $invoiceInfo['docNumber'];
$dataForm['mobilePhone'] = $invoiceInfo['phone'];
$dataForm['postalCode'] = $invoiceInfo['cep'];
$dataForm['address'] = $invoiceInfo['endereco'];
$dataForm['addressNumber'] = $invoiceInfo['numero'];
$dataForm['complement'] = $invoiceInfo['complemento'];
$dataForm['province'] = $invoiceInfo['bairro'];
$dataForm['city'] = $invoiceInfo['cidade'];
$dataForm['state'] = $invoiceInfo['estado'];

$config['asaas_api_url'] = $asaas_url;
$config['asaas_api_key'] = $asaas_key;

include_once('./asaas/criar_cliente.php');
include_once('./asaas/assinatura_cartao.php');
include_once('./asaas/assinatura_pix.php');
include_once('./asaas/listar_cobranca_assinatura.php');
include_once('./asaas/qr_code.php');

$customerId = asaas_CriarCliente($dataForm, $config);

if ($method === 'creditCard') {
    $subscriptionId = asaas_CriarAssinaturaCartao($customerId, $dataForm, $config);
} else {
    $subscriptionId = asaas_CriarAssinaturaPix($customerId, $dataForm, $config);
    $paymentId = asaas_ObterIdPagamento($subscriptionId, $config);
    asaas_ObterQRCodePix($subscriptionId, $paymentId, $config);
}

if (empty($subscriptionId) || !is_string($subscriptionId)) {
    respondWithError('O Asaas não confirmou a criação da assinatura.', 502);
}

$updateStmt = $conn_pdo->prepare(
    "UPDATE tb_shop
     SET onboarding_plan_interval_id = :interval_id,
         onboarding_status = 'payment_pending'
     WHERE id = :shop_id
       AND onboarding_status = 'plan_selected'"
);
$updateStmt->execute([
    ':interval_id' => (int) $plan['id'],
    ':shop_id' => $shopId
]);

if ($updateStmt->rowCount() !== 1) {
    respondWithError('A assinatura foi criada, mas o estado da loja mudou. Entre em contato com o suporte.', 409);
}

echo json_encode([
    'status' => 200,
    'code' => $subscriptionId,
    'id' => $customerId
]);
