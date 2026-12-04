<?php
session_start();
include_once('../../../config.php');

header('Content-Type: application/json; charset=utf-8');

function respondPaymentStatus($statusCode, $message)
{
    http_response_code($statusCode);
    echo json_encode(['status' => $message]);
    exit;
}

if (empty($_SESSION['user_id']) || empty($_SESSION['shop_id'])) {
    respondPaymentStatus(403, 'unauthorized');
}

$userId = (int) $_SESSION['user_id'];
$shopId = (int) $_SESSION['shop_id'];
$isSubscription = isset($_POST['subscription_id']);
$asaasId = trim((string) ($isSubscription ? $_POST['subscription_id'] : ($_POST['payment_id'] ?? '')));

if ($asaasId === '') {
    respondPaymentStatus(400, 'invalid_payment');
}

if ($isSubscription) {
    $ownershipStmt = $conn_pdo->prepare(
        'SELECT sub.id, sub.plan_id, shop.onboarding_status, shop.onboarding_plan_interval_id
         FROM tb_subscriptions sub
         INNER JOIN tb_shop_users su ON su.shop_id = sub.shop_id
         INNER JOIN tb_shop shop ON shop.id = sub.shop_id
         WHERE sub.subscription_id = :asaas_id
           AND sub.shop_id = :shop_id
           AND su.user_id = :user_id
         LIMIT 1'
    );
} else {
    $ownershipStmt = $conn_pdo->prepare(
        'SELECT payment.id
         FROM tb_payments payment
         INNER JOIN tb_shop_users su ON su.shop_id = payment.shop_id
         WHERE payment.payment_id = :asaas_id
           AND payment.shop_id = :shop_id
           AND su.user_id = :user_id
         LIMIT 1'
    );
}

$ownershipStmt->execute([
    ':asaas_id' => $asaasId,
    ':shop_id' => $shopId,
    ':user_id' => $userId
]);
$localPayment = $ownershipStmt->fetch(PDO::FETCH_ASSOC);

if (!$localPayment) {
    respondPaymentStatus(404, 'payment_not_found');
}

$curl = curl_init();
curl_setopt_array($curl, [
    CURLOPT_URL => $asaas_url . 'payments?invoice=' . rawurlencode($asaasId),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'access_token: ' . $asaas_key
    ]
]);
$response = curl_exec($curl);
$curlError = curl_error($curl);
$httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
curl_close($curl);

if ($response === false || $httpStatus < 200 || $httpStatus >= 300) {
    error_log('Asaas payment status request failed: ' . $curlError);
    respondPaymentStatus(502, 'verification_unavailable');
}

$payments = json_decode($response, true);
if (!is_array($payments) || !isset($payments['data']) || !is_array($payments['data'])) {
    respondPaymentStatus(502, 'invalid_gateway_response');
}

$paymentReceived = false;
foreach ($payments['data'] as $payment) {
    $gatewayId = $isSubscription
        ? ($payment['subscription'] ?? '')
        : ($payment['id'] ?? '');

    if ($gatewayId === $asaasId && ($payment['status'] ?? '') === 'RECEIVED') {
        $paymentReceived = true;
        break;
    }
}

if (!$paymentReceived) {
    echo json_encode(['status' => '']);
    exit;
}

if ($isSubscription) {
    $updateStmt = $conn_pdo->prepare(
        "UPDATE tb_subscriptions
         SET status = 'RECEIVED'
         WHERE subscription_id = :asaas_id AND shop_id = :shop_id"
    );
    $updateStmt->execute([
        ':asaas_id' => $asaasId,
        ':shop_id' => $shopId
    ]);

    if (
        $localPayment['onboarding_status'] === 'payment_pending'
        && (int) $localPayment['plan_id'] === (int) $localPayment['onboarding_plan_interval_id']
    ) {
        $activateStmt = $conn_pdo->prepare(
            "UPDATE tb_shop
             SET onboarding_status = 'active'
             WHERE id = :shop_id AND onboarding_status = 'payment_pending'"
        );
        $activateStmt->execute([':shop_id' => $shopId]);

        if ($activateStmt->rowCount() === 1) {
            include_once('efetuou_compra.php');
            efetuouCompra();
        }
    }
} else {
    $updateStmt = $conn_pdo->prepare(
        "UPDATE tb_payments
         SET status = 'RECEIVED'
         WHERE payment_id = :asaas_id AND shop_id = :shop_id"
    );
    $updateStmt->execute([
        ':asaas_id' => $asaasId,
        ':shop_id' => $shopId
    ]);
}

echo json_encode(['status' => 'pago']);
