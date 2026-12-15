<?php
session_start();
include_once('../../../config.php');
require_once __DIR__ . '/subscription_onboarding.php';
require_once __DIR__ . '/../service_checkout.php';
require_once __DIR__ . '/api_client.php';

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

if (isset($_POST['attempt_token'])) {
    $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        respondPaymentStatus(419, 'csrf_expired');
    }

    $attemptToken = (string) $_POST['attempt_token'];
    if (!preg_match('/^[a-f0-9]{64}$/', $attemptToken)) {
        respondPaymentStatus(400, 'invalid_attempt');
    }

    $attempt = asaas_onboarding_find_attempt_for_user($conn_pdo, $attemptToken, $shopId, $userId);
    if (!$attempt) {
        respondPaymentStatus(404, 'attempt_not_found');
    }

    try {
        $activatedUserId = asaas_onboarding_process_pending_events($conn_pdo, (int) $attempt['id']);
        if ($activatedUserId !== null) {
            try {
                asaas_onboarding_award_referral($activatedUserId);
            } catch (Throwable $exception) {
                error_log('Referral reward processing failed after onboarding activation.');
            }
        }
    } catch (Throwable $exception) {
        error_log('Onboarding payment event processing failed.');
        respondPaymentStatus(503, 'verification_unavailable');
    }

    $attemptStmt = $conn_pdo->prepare(
        'SELECT attempt.status, attempt.initial_payment_status, attempt.authorization_status,
                shop.onboarding_status, shop.onboarding_plan_interval_id
         FROM tb_subscription_attempts attempt
         INNER JOIN tb_shop shop ON shop.id = attempt.shop_id
         INNER JOIN tb_shop_users su
             ON su.shop_id = shop.id
            AND su.user_id = :user_id
         WHERE attempt.id = :attempt_id
           AND attempt.shop_id = :shop_id
         LIMIT 1'
    );
    $attemptStmt->execute([
        ':user_id' => $userId,
        ':attempt_id' => (int) $attempt['id'],
        ':shop_id' => $shopId
    ]);
    $currentAttempt = $attemptStmt->fetch(PDO::FETCH_ASSOC);
    if (!$currentAttempt) {
        respondPaymentStatus(404, 'attempt_not_found');
    }

    $attemptStatus = $currentAttempt['status'];
    if (
        $attemptStatus === 'ACTIVE'
        && $currentAttempt['onboarding_status'] === 'active'
        && (int) $currentAttempt['onboarding_plan_interval_id'] === (int) $attempt['plan_interval_id']
    ) {
        $clientStatus = 'active';
    } elseif ($attemptStatus === 'AUTHORIZATION_REFUSED_AFTER_PAYMENT') {
        $clientStatus = 'payment_received_authorization_refused';
    } elseif ($attemptStatus === 'AUTHORIZATION_REFUSED') {
        $clientStatus = 'authorization_refused';
    } elseif ($attemptStatus === 'PAYMENT_FAILED' || $attemptStatus === 'FAILED') {
        $clientStatus = 'payment_failed';
    } elseif ($attemptStatus === 'PAYMENT_RECEIVED_AUTH_PENDING') {
        $clientStatus = 'payment_received_auth_pending';
    } elseif ($attemptStatus === 'REQUEST_UNKNOWN' || $attemptStatus === 'CREATING') {
        $clientStatus = 'verification_pending';
    } else {
        $clientStatus = 'waiting_payment';
    }

    echo json_encode([
        'status' => $clientStatus,
        'payment_received' => $currentAttempt['initial_payment_status'] === 'RECEIVED',
        'authorization_status' => $currentAttempt['authorization_status']
    ]);
    exit;
}

$isSubscription = isset($_POST['subscription_id']);
$asaasId = trim((string) ($isSubscription ? $_POST['subscription_id'] : ($_POST['payment_id'] ?? '')));

if ($asaasId === '') {
    respondPaymentStatus(400, 'invalid_payment');
}

if ($isSubscription) {
    $ownershipStmt = $conn_pdo->prepare(
        'SELECT sub.id, sub.plan_id, sub.status, shop.onboarding_status, shop.onboarding_plan_interval_id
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
        'SELECT payment.id, payment.order_id, payment.status, payment.cycle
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

if ($isSubscription) {
    $onboardingAttemptStmt = $conn_pdo->prepare(
        'SELECT 1
         FROM tb_subscription_attempts attempt
         WHERE attempt.local_subscription_id = :subscription_id
           AND attempt.shop_id = :shop_id
         LIMIT 1'
    );
    $onboardingAttemptStmt->execute([
        ':subscription_id' => (int) $localPayment['id'],
        ':shop_id' => $shopId
    ]);
    if ($onboardingAttemptStmt->fetchColumn()) {
        respondPaymentStatus(409, 'onboarding_attempt_status_required');
    }
}

if (!$isSubscription) {
    try {
        $gatewayResponse = asaas_api_request(
            'GET',
            'payments/' . rawurlencode($asaasId),
            ['asaas_api_url' => $asaas_url, 'asaas_api_key' => $asaas_key]
        );
        $gatewayPayment = $gatewayResponse['body'];
        if (($gatewayPayment['object'] ?? '') !== 'payment' || ($gatewayPayment['id'] ?? '') !== $asaasId) {
            respondPaymentStatus(502, 'invalid_gateway_response');
        }

        $gatewayStatus = strtoupper((string) ($gatewayPayment['status'] ?? ''));
        if ($gatewayStatus === '') {
            respondPaymentStatus(502, 'invalid_gateway_response');
        }

        $conn_pdo->beginTransaction();
        $serviceConfirmedTransition = false;
        $updateStmt = $conn_pdo->prepare(
            'UPDATE tb_payments SET status = :status WHERE id = :id AND shop_id = :shop_id'
        );
        $updateStmt->execute([
            ':status' => $gatewayStatus,
            ':id' => (int) $localPayment['id'],
            ':shop_id' => $shopId
        ]);

        if ($localPayment['cycle'] === 'SERVICE') {
            $serviceConfirmedTransition = serviceCheckoutUpdateOrderStatus(
                $conn_pdo,
                (int) $localPayment['order_id'],
                $gatewayStatus
            );
        }
        $conn_pdo->commit();

        if ($serviceConfirmedTransition) {
            salesNotificationSendService(
                $conn_pdo,
                (int) $localPayment['order_id'],
                $userId
            );
        }

        if (
            $localPayment['cycle'] === 'SERVICE'
            && !serviceCheckoutApprovedStatus((string) $localPayment['status'])
            && serviceCheckoutApprovedStatus($gatewayStatus)
        ) {
            try {
                include_once __DIR__ . '/efetuou_compra.php';
                efetuouCompra($userId);
            } catch (Throwable $exception) {
                error_log('[SERVICE_CHECKOUT] Falha ao processar recompensa após confirmação.');
            }
        }

        if (serviceCheckoutApprovedStatus($gatewayStatus)) {
            echo json_encode(['status' => 'pago', 'payment_status' => $gatewayStatus]);
        } else {
            echo json_encode(['status' => 'pendente', 'payment_status' => $gatewayStatus]);
        }
        exit;
    } catch (Throwable $exception) {
        if ($conn_pdo->inTransaction()) {
            $conn_pdo->rollBack();
        }
        error_log('[SERVICE_CHECKOUT] Falha ao consultar status da cobrança.');
        respondPaymentStatus(502, 'verification_unavailable');
    }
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
         WHERE subscription_id = :asaas_id
           AND shop_id = :shop_id
           AND status <> 'RECEIVED'"
    );
    $updateStmt->execute([
        ':asaas_id' => $asaasId,
        ':shop_id' => $shopId
    ]);
    $subscriptionConfirmedTransition = $updateStmt->rowCount() === 1;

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

    if ($subscriptionConfirmedTransition) {
        salesNotificationSendSubscription($conn_pdo, (int) $localPayment['id'], $userId);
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
