<?php

require_once __DIR__ . '/../sales_notification.php';

function asaas_onboarding_open_attempt_statuses(): array
{
    return [
        'CREATING',
        'REQUEST_UNKNOWN',
        'AWAITING_PAYMENT',
        'PAYMENT_RECEIVED_AUTH_PENDING',
        'AUTHORIZATION_REFUSED_AFTER_PAYMENT',
    ];
}

function asaas_onboarding_find_attempt_for_user(PDO $pdo, string $resumeToken, int $shopId, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT attempt.*
         FROM tb_subscription_attempts attempt
         INNER JOIN tb_shop_users su
             ON su.shop_id = attempt.shop_id
            AND su.user_id = :user_id
         WHERE attempt.resume_token = :resume_token
           AND attempt.shop_id = :shop_id
         LIMIT 1'
    );
    $stmt->execute([
        ':resume_token' => $resumeToken,
        ':shop_id' => $shopId,
        ':user_id' => $userId
    ]);

    $attempt = $stmt->fetch(PDO::FETCH_ASSOC);

    return $attempt ?: null;
}

function asaas_onboarding_reserve_attempt(
    PDO $pdo,
    int $shopId,
    int $userId,
    int $planIntervalId,
    int $planId,
    string $method,
    string $value,
    string $cycle
): array {
    if (!in_array($method, ['creditCard', 'pix'], true)) {
        throw new InvalidArgumentException('Unsupported onboarding payment method.');
    }

    $billingType = $method === 'creditCard' ? 'CREDIT_CARD' : 'PIX';
    $pdo->beginTransaction();

    try {
        $shopStmt = $pdo->prepare(
            'SELECT shop.id, shop.onboarding_status, shop.onboarding_plan_interval_id
             FROM tb_shop shop
             INNER JOIN tb_shop_users su ON su.shop_id = shop.id
             WHERE shop.id = :shop_id AND su.user_id = :user_id
             LIMIT 1
             FOR UPDATE'
        );
        $shopStmt->execute([
            ':shop_id' => $shopId,
            ':user_id' => $userId
        ]);
        $shop = $shopStmt->fetch(PDO::FETCH_ASSOC);

        if (!$shop || (int) $shop['onboarding_plan_interval_id'] !== $planIntervalId) {
            throw new RuntimeException('The selected plan does not belong to this shop.');
        }

        if ($shop['onboarding_status'] === 'payment_pending') {
            $openStatuses = asaas_onboarding_open_attempt_statuses();
            $placeholders = [];
            $parameters = [
                ':shop_id' => $shopId,
                ':user_id' => $userId,
                ':plan_interval_id' => $planIntervalId
            ];
            foreach ($openStatuses as $index => $status) {
                $placeholder = ':status_' . $index;
                $placeholders[] = $placeholder;
                $parameters[$placeholder] = $status;
            }

            $existingStmt = $pdo->prepare(
                'SELECT *
                 FROM tb_subscription_attempts
                 WHERE shop_id = :shop_id
                   AND user_id = :user_id
                   AND plan_interval_id = :plan_interval_id
                   AND status IN (' . implode(', ', $placeholders) . ')
                 ORDER BY id DESC
                 LIMIT 1
                 FOR UPDATE'
            );
            $existingStmt->execute($parameters);
            $existingAttempt = $existingStmt->fetch(PDO::FETCH_ASSOC);

            if ($existingAttempt) {
                $pdo->commit();
                return ['created' => false, 'attempt' => $existingAttempt];
            }
        }

        if ($shop['onboarding_status'] !== 'plan_selected') {
            throw new RuntimeException('This shop is not ready to start a subscription.');
        }

        // Keep the catalog row locked until the new reservation is committed.
        $planStmt = $pdo->prepare('SELECT status FROM tb_plans WHERE id = ? FOR UPDATE');
        $planStmt->execute([$planId]);
        if ((int) $planStmt->fetchColumn() !== 1) {
            throw new DomainException('O plano selecionado não está mais disponível. Escolha outro plano.');
        }

        $resumeToken = bin2hex(random_bytes(32));
        $externalReference = bin2hex(random_bytes(16));

        $subscriptionStmt = $pdo->prepare(
            'INSERT INTO tb_subscriptions
             (shop_id, plan_id, customer_id, subscription_id, value, billing_type, status, start_date, due_date, cycle)
             VALUES
             (:shop_id, :plan_id, NULL, NULL, :value, :billing_type, \'CREATING\', NOW(), NULL, :cycle)'
        );
        $subscriptionStmt->execute([
            ':shop_id' => $shopId,
            ':plan_id' => $planIntervalId,
            ':value' => $value,
            ':billing_type' => $billingType,
            ':cycle' => $cycle
        ]);
        $localSubscriptionId = (int) $pdo->lastInsertId();

        $attemptStmt = $pdo->prepare(
            'INSERT INTO tb_subscription_attempts
             (resume_token, external_reference, shop_id, user_id, plan_interval_id, plan_id,
              local_subscription_id, billing_type, value, cycle, status, initial_payment_status)
             VALUES
             (:resume_token, :external_reference, :shop_id, :user_id, :plan_interval_id, :plan_id,
              :local_subscription_id, :billing_type, :value, :cycle, \'CREATING\', \'PENDING\')'
        );
        $attemptStmt->execute([
            ':resume_token' => $resumeToken,
            ':external_reference' => $externalReference,
            ':shop_id' => $shopId,
            ':user_id' => $userId,
            ':plan_interval_id' => $planIntervalId,
            ':plan_id' => $planId,
            ':local_subscription_id' => $localSubscriptionId,
            ':billing_type' => $billingType,
            ':value' => $value,
            ':cycle' => $cycle
        ]);
        $attemptId = (int) $pdo->lastInsertId();

        $shopUpdate = $pdo->prepare(
            "UPDATE tb_shop
             SET onboarding_status = 'payment_pending'
             WHERE id = :shop_id AND onboarding_status = 'plan_selected'"
        );
        $shopUpdate->execute([':shop_id' => $shopId]);
        if ($shopUpdate->rowCount() !== 1) {
            throw new RuntimeException('The shop onboarding state changed while starting a subscription.');
        }

        $pdo->commit();

        return [
            'created' => true,
            'attempt' => [
                'id' => $attemptId,
                'resume_token' => $resumeToken,
                'external_reference' => $externalReference,
                'local_subscription_id' => $localSubscriptionId,
                'customer_id' => null,
                'billing_type' => $billingType,
                'value' => $value,
                'cycle' => $cycle,
                'status' => 'CREATING'
            ]
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }
}

function asaas_onboarding_save_provider_result(PDO $pdo, int $attemptId, string $method, array $providerResult): ?int
{
    $pdo->beginTransaction();
    $activatedUserId = null;

    try {
        $attemptStmt = $pdo->prepare(
            'SELECT * FROM tb_subscription_attempts WHERE id = :id FOR UPDATE'
        );
        $attemptStmt->execute([':id' => $attemptId]);
        $attempt = $attemptStmt->fetch(PDO::FETCH_ASSOC);

        if (!$attempt || $attempt['status'] === 'FAILED') {
            throw new RuntimeException('Subscription attempt cannot accept an Asaas response.');
        }

        $localSubscriptionId = (int) $attempt['local_subscription_id'];
        $customerId = (string) ($providerResult['customer'] ?? $providerResult['customerId'] ?? $attempt['customer_id']);

        if ($customerId === '' || $customerId !== (string) $attempt['customer_id']) {
            throw new RuntimeException('Asaas customer did not match the subscription attempt.');
        }

        if (
            (isset($providerResult['value']) && abs((float) $providerResult['value'] - (float) $attempt['value']) > 0.01)
            || (!empty($providerResult['cycle']) && $providerResult['cycle'] !== $attempt['cycle'])
            || (!empty($providerResult['billingType']) && $providerResult['billingType'] !== $attempt['billing_type'])
        ) {
            throw new RuntimeException('Asaas subscription terms did not match the reserved attempt.');
        }

        if ($method === 'creditCard') {
            $subscriptionId = (string) ($providerResult['id'] ?? '');
            if ($subscriptionId === '') {
                throw new RuntimeException('Asaas subscription identifier is missing.');
            }

            if (!empty($attempt['asaas_subscription_id']) && $attempt['asaas_subscription_id'] !== $subscriptionId) {
                throw new RuntimeException('Asaas subscription identifier did not match the recorded event.');
            }

            if (isset($providerResult['externalReference']) && $providerResult['externalReference'] !== $attempt['external_reference']) {
                throw new RuntimeException('Asaas subscription reference did not match.');
            }

            $attemptStatus = asaas_onboarding_recompute_status($attempt);
            $updateAttempt = $pdo->prepare(
                "UPDATE tb_subscription_attempts
                 SET asaas_subscription_id = :subscription_id,
                     status = :status,
                     failure_code = NULL
                 WHERE id = :id"
            );
            $updateAttempt->execute([
                ':subscription_id' => $subscriptionId,
                ':status' => $attemptStatus,
                ':id' => $attemptId
            ]);

            $updateSubscription = $pdo->prepare(
                "UPDATE tb_subscriptions
                 SET customer_id = :customer_id,
                     subscription_id = COALESCE(subscription_id, :subscription_id),
                     value = :value,
                     billing_type = 'CREDIT_CARD',
                     status = :status,
                     start_date = :start_date,
                     due_date = :due_date,
                     cycle = :cycle,
                     credit_card_number = :card_number,
                     credit_card_flag = :card_brand
                 WHERE id = :local_id AND shop_id = :shop_id"
            );
            $updateSubscription->execute([
                ':customer_id' => $customerId,
                ':subscription_id' => $subscriptionId,
                ':value' => (string) $attempt['value'],
                ':status' => asaas_onboarding_is_payment_confirmed($attempt) ? 'RECEIVED' : 'PENDING',
                ':start_date' => $providerResult['dateCreated'] ?? date('Y-m-d H:i:s'),
                ':due_date' => $providerResult['nextDueDate'] ?? null,
                ':cycle' => $attempt['cycle'],
                ':card_number' => $providerResult['creditCard']['creditCardNumber'] ?? null,
                ':card_brand' => $providerResult['creditCard']['creditCardBrand'] ?? null,
                ':local_id' => $localSubscriptionId,
                ':shop_id' => (int) $attempt['shop_id']
            ]);
        } elseif ($method === 'pix') {
            $authorizationId = (string) ($providerResult['id'] ?? '');
            $subscriptionId = (string) ($providerResult['subscriptionId'] ?? '');
            $authorizationStatus = (string) ($providerResult['status'] ?? 'CREATED');
            $pixExpiration = $providerResult['immediateQrCode']['expirationDate'] ?? null;

            if ($authorizationId === '' || !in_array($authorizationStatus, ['CREATED', 'ACTIVE', 'CANCELLED', 'REFUSED', 'EXPIRED'], true)) {
                throw new RuntimeException('Asaas authorization response is invalid.');
            }

            if (!empty($attempt['asaas_authorization_id']) && $attempt['asaas_authorization_id'] !== $authorizationId) {
                throw new RuntimeException('Asaas authorization identifier did not match the recorded event.');
            }

            if (!empty($attempt['asaas_subscription_id']) && $subscriptionId !== '' && $attempt['asaas_subscription_id'] !== $subscriptionId) {
                throw new RuntimeException('Asaas subscription identifier did not match the recorded event.');
            }

            if (in_array($attempt['status'], ['ACTIVE', 'AUTHORIZATION_REFUSED', 'AUTHORIZATION_REFUSED_AFTER_PAYMENT', 'PAYMENT_FAILED'], true)) {
                $authorizationStatus = $attempt['authorization_status'] ?: $authorizationStatus;
            }
            $attemptForStatus = $attempt;
            $attemptForStatus['authorization_status'] = $authorizationStatus;
            if ($authorizationStatus === 'ACTIVE') {
                $attemptForStatus['initial_payment_status'] = 'RECEIVED';
                $attemptForStatus['payment_event_at'] = $attempt['payment_event_at'] ?: date('Y-m-d H:i:s');
            }
            $attemptStatus = asaas_onboarding_recompute_status($attemptForStatus);

            $updateAttempt = $pdo->prepare(
                "UPDATE tb_subscription_attempts
                 SET asaas_subscription_id = COALESCE(asaas_subscription_id, :subscription_id),
                     asaas_authorization_id = :authorization_id,
                     authorization_status = :authorization_status,
                     initial_payment_status = :payment_status,
                     payment_event_at = :payment_event_at,
                     status = :status,
                     pix_payload = COALESCE(pix_payload, :pix_payload),
                     pix_encoded_image = COALESCE(pix_encoded_image, :pix_encoded_image),
                     pix_expiration_at = COALESCE(pix_expiration_at, :pix_expiration),
                     failure_code = NULL
                 WHERE id = :id"
            );
            $updateAttempt->execute([
                ':subscription_id' => $subscriptionId !== '' ? $subscriptionId : null,
                ':authorization_id' => $authorizationId,
                ':authorization_status' => $authorizationStatus,
                ':payment_status' => $attemptForStatus['initial_payment_status'],
                ':payment_event_at' => $attemptForStatus['payment_event_at'],
                ':status' => $attemptStatus,
                ':pix_payload' => $providerResult['payload'] ?? null,
                ':pix_encoded_image' => $providerResult['encodedImage'] ?? null,
                ':pix_expiration' => $pixExpiration,
                ':id' => $attemptId
            ]);

            $updateSubscription = $pdo->prepare(
                "UPDATE tb_subscriptions
                 SET customer_id = :customer_id,
                     subscription_id = COALESCE(subscription_id, :subscription_id),
                     value = :value,
                     billing_type = 'PIX',
                     status = :status,
                     start_date = :start_date,
                     due_date = :due_date,
                     cycle = :cycle,
                     pix_expirationDate = :pix_expiration,
                     pix_encodedImage = :pix_encoded_image,
                     pix_payload = :pix_payload
                 WHERE id = :local_id AND shop_id = :shop_id"
            );
            $updateSubscription->execute([
                ':customer_id' => $customerId,
                ':subscription_id' => $subscriptionId !== '' ? $subscriptionId : null,
                ':value' => (string) $attempt['value'],
                ':status' => $attemptForStatus['initial_payment_status'] === 'RECEIVED' ? 'RECEIVED' : 'PENDING',
                ':start_date' => date('Y-m-d H:i:s'),
                ':due_date' => $providerResult['startDate'] ?? null,
                ':cycle' => $attempt['cycle'],
                ':pix_expiration' => $pixExpiration,
                ':pix_encoded_image' => $providerResult['encodedImage'],
                ':pix_payload' => $providerResult['payload'],
                ':local_id' => $localSubscriptionId,
                ':shop_id' => (int) $attempt['shop_id']
            ]);
        } else {
            throw new InvalidArgumentException('Unsupported onboarding payment method.');
        }

        if ($updateSubscription->rowCount() !== 1) {
            $subscriptionExists = $pdo->prepare(
                'SELECT 1
                 FROM tb_subscriptions
                 WHERE id = :local_id AND shop_id = :shop_id
                 LIMIT 1'
            );
            $subscriptionExists->execute([
                ':local_id' => $localSubscriptionId,
                ':shop_id' => (int) $attempt['shop_id']
            ]);
            if (!$subscriptionExists->fetchColumn()) {
                throw new RuntimeException('Local subscription record was not updated.');
            }
        }

        if (in_array($attemptStatus, ['AUTHORIZATION_REFUSED', 'PAYMENT_FAILED'], true)) {
            $pdo->prepare(
                "UPDATE tb_shop
                 SET onboarding_status = 'plan_selected'
                 WHERE id = :shop_id
                   AND onboarding_status = 'payment_pending'
                   AND onboarding_plan_interval_id = :plan_interval_id"
            )->execute([
                ':shop_id' => (int) $attempt['shop_id'],
                ':plan_interval_id' => (int) $attempt['plan_interval_id']
            ]);
        }

        if ($attemptStatus === 'ACTIVE') {
            $activateShop = $pdo->prepare(
                "UPDATE tb_shop
                 SET onboarding_status = 'active'
                 WHERE id = :shop_id
                   AND onboarding_status IN ('plan_selected', 'payment_pending')
                   AND onboarding_plan_interval_id = :plan_interval_id"
            );
            $activateShop->execute([
                ':shop_id' => (int) $attempt['shop_id'],
                ':plan_interval_id' => (int) $attempt['plan_interval_id']
            ]);
            if ($activateShop->rowCount() === 1) {
                $activatedUserId = (int) $attempt['user_id'];
            }
        }

        $pdo->commit();
        if ($activatedUserId !== null) {
            salesNotificationSendSubscription($pdo, $localSubscriptionId, $activatedUserId);
        }
        return $activatedUserId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }
}

function asaas_onboarding_mark_creation_failure(PDO $pdo, int $attemptId, bool $ambiguous, string $failureCode): void
{
    $status = $ambiguous ? 'REQUEST_UNKNOWN' : 'FAILED';
    $subscriptionStatus = $ambiguous ? 'REQUEST_UNKNOWN' : 'FAILED';

    $pdo->beginTransaction();

    try {
        $attemptStmt = $pdo->prepare(
            'SELECT shop_id, local_subscription_id, plan_interval_id
             FROM tb_subscription_attempts
             WHERE id = :id
             FOR UPDATE'
        );
        $attemptStmt->execute([':id' => $attemptId]);
        $attempt = $attemptStmt->fetch(PDO::FETCH_ASSOC);

        if (!$attempt) {
            throw new RuntimeException('Subscription attempt was not found.');
        }

        $updateAttempt = $pdo->prepare(
            'UPDATE tb_subscription_attempts
             SET status = :status, failure_code = :failure_code
             WHERE id = :id AND status = \'CREATING\''
        );
        $updateAttempt->execute([
            ':status' => $status,
            ':failure_code' => $failureCode,
            ':id' => $attemptId
        ]);

        if ($updateAttempt->rowCount() === 1) {
            $updateSubscription = $pdo->prepare(
                'UPDATE tb_subscriptions
                 SET status = :status
                 WHERE id = :local_id AND shop_id = :shop_id'
            );
            $updateSubscription->execute([
                ':status' => $subscriptionStatus,
                ':local_id' => (int) $attempt['local_subscription_id'],
                ':shop_id' => (int) $attempt['shop_id']
            ]);
        }

        if (!$ambiguous && $updateAttempt->rowCount() === 1) {
            $updateShop = $pdo->prepare(
                "UPDATE tb_shop
                 SET onboarding_status = 'plan_selected'
                 WHERE id = :shop_id
                   AND onboarding_status = 'payment_pending'
                   AND onboarding_plan_interval_id = :plan_interval_id"
            );
            $updateShop->execute([
                ':shop_id' => (int) $attempt['shop_id'],
                ':plan_interval_id' => (int) $attempt['plan_interval_id']
            ]);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }
}

function asaas_onboarding_event_context(array $event): array
{
    $resourceId = null;
    $externalReference = null;

    if (isset($event['payment']) && is_array($event['payment'])) {
        $resourceId = $event['payment']['subscription'] ?? $event['payment']['id'] ?? null;
        $externalReference = $event['payment']['externalReference'] ?? null;
    } elseif (isset($event['authorization']) && is_array($event['authorization'])) {
        $resourceId = $event['authorization']['id'] ?? null;
        $externalReference = $event['authorization']['contractId'] ?? null;
    }

    return [
        'resource_id' => is_string($resourceId) && $resourceId !== '' ? $resourceId : null,
        'external_reference' => is_string($externalReference) && $externalReference !== '' ? $externalReference : null
    ];
}

function asaas_onboarding_find_attempt_for_event(PDO $pdo, array $event): ?array
{
    $eventType = (string) ($event['event'] ?? '');
    $isAuthorizationEvent = strpos($eventType, 'PIX_AUTOMATIC_RECURRING_AUTHORIZATION_') === 0;
    $context = asaas_onboarding_event_context($event);
    $resourceId = $context['resource_id'];
    $externalReference = $context['external_reference'];
    $customerId = '';

    if ($isAuthorizationEvent) {
        $customerId = (string) ($event['authorization']['customerId'] ?? '');
        if ($customerId === '') {
            return null;
        }

        if (!$resourceId && !$externalReference) {
            return null;
        }

        $conditions = [];
        $parameters = [];
        if ($resourceId) {
            $conditions[] = 'asaas_authorization_id = :authorization_id';
            $parameters[':authorization_id'] = $resourceId;
        }
        if ($externalReference) {
            $conditions[] = 'external_reference = :external_reference';
            $parameters[':external_reference'] = $externalReference;
        }
        $sql = 'SELECT * FROM tb_subscription_attempts WHERE (' . implode(' OR ', $conditions) . ')';
        if ($customerId !== '') {
            $sql .= ' AND customer_id = :customer_id';
            $parameters[':customer_id'] = $customerId;
        }
        $sql .= ' LIMIT 2 FOR UPDATE';
    } else {
        $payment = $event['payment'] ?? null;
        if (!is_array($payment)) {
            return null;
        }

        $customerId = (string) ($payment['customer'] ?? '');
        if ($customerId === '') {
            return null;
        }

        $subscriptionId = (string) ($payment['subscription'] ?? '');
        $paymentReference = (string) ($payment['externalReference'] ?? '');
        if ($subscriptionId === '' && $paymentReference === '') {
            return null;
        }

        $conditions = [];
        $parameters = [];
        if ($subscriptionId !== '') {
            $conditions[] = 'asaas_subscription_id = :subscription_id';
            $parameters[':subscription_id'] = $subscriptionId;
        }
        if ($paymentReference !== '') {
            $conditions[] = 'external_reference = :external_reference';
            $parameters[':external_reference'] = $paymentReference;
        }
        $sql = 'SELECT * FROM tb_subscription_attempts WHERE (' . implode(' OR ', $conditions) . ')';
        if ($customerId !== '') {
            $sql .= ' AND customer_id = :customer_id';
            $parameters[':customer_id'] = $customerId;
        }
        $sql .= ' LIMIT 2 FOR UPDATE';
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($parameters);
    $attempts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($attempts) !== 1) {
        return null;
    }

    $attempt = $attempts[0];
    if ($customerId !== '' && $attempt['customer_id'] !== $customerId) {
        return null;
    }

    if ($isAuthorizationEvent) {
        $authorizationId = (string) ($event['authorization']['id'] ?? '');
        $subscriptionId = (string) ($event['authorization']['subscriptionId'] ?? '');
        $contractId = (string) ($event['authorization']['contractId'] ?? '');

        if (
            ($authorizationId !== '' && !empty($attempt['asaas_authorization_id']) && $attempt['asaas_authorization_id'] !== $authorizationId)
            || ($subscriptionId !== '' && !empty($attempt['asaas_subscription_id']) && $attempt['asaas_subscription_id'] !== $subscriptionId)
            || ($contractId !== '' && $attempt['external_reference'] !== $contractId)
        ) {
            return null;
        }
    } else {
        $payment = $event['payment'];
        $paymentBillingType = strtoupper((string) ($payment['billingType'] ?? ''));
        if ($paymentBillingType !== '' && $paymentBillingType !== $attempt['billing_type']) {
            return null;
        }

        $paymentValue = $payment['value'] ?? null;
        if (!is_numeric($paymentValue) || abs((float) $paymentValue - (float) $attempt['value']) > 0.01) {
            return null;
        }

        $paymentId = (string) ($payment['id'] ?? '');
        if (
            $paymentId !== ''
            && !empty($attempt['initial_payment_id'])
            && $attempt['initial_payment_id'] !== $paymentId
        ) {
            return null;
        }
    }

    return $attempt;
}

function asaas_onboarding_event_time(array $event): string
{
    $dateCreated = (string) ($event['dateCreated'] ?? '');
    $timestamp = strtotime($dateCreated);

    return $timestamp === false ? date('Y-m-d H:i:s') : date('Y-m-d H:i:s', $timestamp);
}

function asaas_onboarding_is_payment_confirmed(array $attempt): bool
{
    $billingType = $attempt['billing_type'] ?? '';
    $paymentStatus = $attempt['initial_payment_status'] ?? '';

    if ($billingType === 'CREDIT_CARD') {
        return in_array(
            $paymentStatus,
            ['CONFIRMED', 'RECEIVED'],
            true
        );
    }

    if ($billingType === 'PIX') {
        return $paymentStatus === 'RECEIVED';
    }

    return false;
}

function asaas_onboarding_recompute_status(array $attempt): string
{
    if ($attempt['status'] === 'ACTIVE') {
        return 'ACTIVE';
    }

    $paymentConfirmed = asaas_onboarding_is_payment_confirmed(
        $attempt
    );

    $billingType = $attempt['billing_type'];
    $authorizationStatus = $attempt['authorization_status'] ?? null;

    /**
     * CARTÃO DE CRÉDITO
     *
     * CONFIRMED: pagamento confirmado.
     * RECEIVED: pagamento recebido.
     *
     * Ambos permitem ativar a assinatura.
     */

    if (
        $billingType === 'CREDIT_CARD'
        && $paymentConfirmed
    ) {
        return 'ACTIVE';
    }

    /**
     * PIX AUTOMÁTICO
     *
     * Exige pagamento recebido e autorização ativa.
     */

    if (
        $billingType === 'PIX'
        && $authorizationStatus === 'ACTIVE'
        && $paymentConfirmed
    ) {
        return 'ACTIVE';
    }

    /**
     * AUTORIZAÇÃO RECUSADA APÓS PAGAMENTO
     */

    if (
        $billingType === 'PIX'
        && in_array(
            $authorizationStatus,
            ['REFUSED', 'CANCELLED', 'EXPIRED'],
            true
        )
        && $paymentConfirmed
    ) {
        return 'AUTHORIZATION_REFUSED_AFTER_PAYMENT';
    }

    /**
     * AUTORIZAÇÃO RECUSADA SEM PAGAMENTO
     */

    if (
        $billingType === 'PIX'
        && in_array(
            $authorizationStatus,
            ['REFUSED', 'EXPIRED', 'CANCELLED'],
            true
        )
    ) {
        return 'AUTHORIZATION_REFUSED';
    }

    /**
     * PAGAMENTO RECEBIDO, AGUARDANDO AUTORIZAÇÃO
     */

    if ($paymentConfirmed) {
        return 'PAYMENT_RECEIVED_AUTH_PENDING';
    }

    /**
     * PAGAMENTO NÃO CONCLUÍDO
     */

    if (
        in_array(
            $attempt['initial_payment_status'],
            ['OVERDUE', 'REFUSED', 'DELETED'],
            true
        )
    ) {
        return 'PAYMENT_FAILED';
    }

    return 'AWAITING_PAYMENT';
}

function asaas_onboarding_process_event_row(PDO $pdo, int $eventRowId): ?int
{
    $eventStmt = $pdo->prepare(
        'SELECT event_type, payload, processing_status
         FROM tb_asaas_webhook_events
         WHERE id = :id
         FOR UPDATE'
    );
    $eventStmt->execute([':id' => $eventRowId]);
    $eventRow = $eventStmt->fetch(PDO::FETCH_ASSOC);

    if (!$eventRow || $eventRow['processing_status'] !== 'PENDING') {
        return null;
    }

    try {
        $event = json_decode($eventRow['payload'], true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        $pdo->prepare(
            "UPDATE tb_asaas_webhook_events SET processing_status = 'FAILED' WHERE id = :id"
        )->execute([':id' => $eventRowId]);
        return null;
    }

    $eventType = (string) $eventRow['event_type'];
    $authorizationStatuses = [
        'PIX_AUTOMATIC_RECURRING_AUTHORIZATION_CREATED' => 'CREATED',
        'PIX_AUTOMATIC_RECURRING_AUTHORIZATION_ACTIVATED' => 'ACTIVE',
        'PIX_AUTOMATIC_RECURRING_AUTHORIZATION_REFUSED' => 'REFUSED',
        'PIX_AUTOMATIC_RECURRING_AUTHORIZATION_CANCELLED' => 'CANCELLED',
        'PIX_AUTOMATIC_RECURRING_AUTHORIZATION_EXPIRED' => 'EXPIRED'
    ];
    $paymentStatuses = [
        'PAYMENT_CREATED' => 'PENDING',
        'PAYMENT_CONFIRMED' => 'CONFIRMED',
        'PAYMENT_RECEIVED' => 'RECEIVED',
        'PAYMENT_OVERDUE' => 'OVERDUE',
        'PAYMENT_CREDIT_CARD_CAPTURE_REFUSED' => 'REFUSED',
        'PAYMENT_DELETED' => 'DELETED'
    ];

    if (!isset($authorizationStatuses[$eventType]) && !isset($paymentStatuses[$eventType])) {
        $pdo->prepare(
            "UPDATE tb_asaas_webhook_events
             SET processing_status = 'IGNORED', processed_at = NOW()
             WHERE id = :id"
        )->execute([':id' => $eventRowId]);
        return null;
    }

    $attempt = asaas_onboarding_find_attempt_for_event($pdo, $event);
    if (!$attempt) {
        return null;
    }

    if ($attempt['status'] === 'FAILED') {
        $pdo->prepare(
            "UPDATE tb_asaas_webhook_events
             SET processing_status = 'IGNORED', processed_at = NOW()
             WHERE id = :id"
        )->execute([':id' => $eventRowId]);
        return null;
    }

    $eventTime = asaas_onboarding_event_time($event);
    $localSubscriptionId = (int) $attempt['local_subscription_id'];

    if (isset($authorizationStatuses[$eventType])) {
        $authorization = $event['authorization'] ?? [];
        $authorizationId = (string) ($authorization['id'] ?? '');
        $subscriptionId = (string) ($authorization['subscriptionId'] ?? '');
        $authorizationStatus = (string) ($authorization['status'] ?? $authorizationStatuses[$eventType]);
        $authorizationValue = $authorization['value'] ?? null;

        if (
            !in_array($authorizationStatus, ['CREATED', 'ACTIVE', 'CANCELLED', 'REFUSED', 'EXPIRED'], true)
            || !is_numeric($authorizationValue)
            || abs((float) $authorizationValue - (float) $attempt['value']) > 0.01
        ) {
            $pdo->prepare(
                "UPDATE tb_asaas_webhook_events
                 SET processing_status = 'IGNORED', processed_at = NOW()
                 WHERE id = :id"
            )->execute([':id' => $eventRowId]);
            return null;
        }

        if (
            $authorizationId !== ''
            && !empty($attempt['asaas_authorization_id'])
            && $attempt['asaas_authorization_id'] !== $authorizationId
        ) {
            return null;
        }

        $newerAuthorizationEvent = empty($attempt['authorization_event_at'])
            || $eventTime >= $attempt['authorization_event_at'];
        $authorizationId = $authorizationId !== '' ? $authorizationId : $attempt['asaas_authorization_id'];
        $subscriptionId = $subscriptionId !== '' ? $subscriptionId : $attempt['asaas_subscription_id'];

        if ($newerAuthorizationEvent) {
            $attempt['authorization_status'] = $authorizationStatus;
            $attempt['authorization_event_at'] = $eventTime;
        }

        if ($authorizationStatus === 'ACTIVE') {
            $attempt['initial_payment_status'] = 'RECEIVED';
            if (empty($attempt['payment_event_at']) || $eventTime > $attempt['payment_event_at']) {
                $attempt['payment_event_at'] = $eventTime;
            }
        }

        $attempt['asaas_authorization_id'] = $authorizationId;
        $attempt['asaas_subscription_id'] = $subscriptionId;
        $attempt['status'] = asaas_onboarding_recompute_status($attempt);

        $updateAttempt = $pdo->prepare(
            'UPDATE tb_subscription_attempts
             SET asaas_authorization_id = :authorization_id,
                 asaas_subscription_id = :subscription_id,
                 authorization_status = :authorization_status,
                 authorization_event_at = :authorization_event_at,
                 initial_payment_status = :payment_status,
                 payment_event_at = :payment_event_at,
                 status = :status
             WHERE id = :id'
        );
        $updateAttempt->execute([
            ':authorization_id' => $authorizationId,
            ':subscription_id' => $subscriptionId,
            ':authorization_status' => $attempt['authorization_status'],
            ':authorization_event_at' => $attempt['authorization_event_at'],
            ':payment_status' => $attempt['initial_payment_status'],
            ':payment_event_at' => $attempt['payment_event_at'],
            ':status' => $attempt['status'],
            ':id' => (int) $attempt['id']
        ]);

        if ($subscriptionId !== '') {
            $pdo->prepare(
                'UPDATE tb_subscriptions
                 SET subscription_id = COALESCE(subscription_id, :subscription_id)
                 WHERE id = :local_id AND shop_id = :shop_id'
            )->execute([
                ':subscription_id' => $subscriptionId,
                ':local_id' => $localSubscriptionId,
                ':shop_id' => (int) $attempt['shop_id']
            ]);
        }
    } else {
        $payment = $event['payment'] ?? [];
        $paymentId = (string) ($payment['id'] ?? '');
        if ($paymentId === '') {
            return null;
        }

        $paymentStatus = $paymentStatuses[$eventType];
        $currentPaymentId = (string) ($attempt['initial_payment_id'] ?? '');
        $subscriptionId = (string) ($payment['subscription'] ?? '');
        if ($currentPaymentId !== '' && $currentPaymentId !== $paymentId) {
            $pdo->prepare(
                "UPDATE tb_asaas_webhook_events
                 SET processing_status = 'IGNORED', processed_at = NOW()
                 WHERE id = :id"
            )->execute([':id' => $eventRowId]);
            return null;
        }

        if (
            $subscriptionId !== ''
            && !empty($attempt['asaas_subscription_id'])
            && $attempt['asaas_subscription_id'] !== $subscriptionId
        ) {
            $pdo->prepare(
                "UPDATE tb_asaas_webhook_events
                 SET processing_status = 'IGNORED', processed_at = NOW()
                 WHERE id = :id"
            )->execute([':id' => $eventRowId]);
            return null;
        }

        $newerPaymentEvent = empty($attempt['payment_event_at'])
            || $eventTime >= $attempt['payment_event_at'];
        $attempt['initial_payment_id'] = $paymentId;
        if ($subscriptionId !== '') {
            $attempt['asaas_subscription_id'] = $subscriptionId;
        }

        if ($newerPaymentEvent) {
            $currentStatus = $attempt['initial_payment_status'];

            $alreadyConfirmed = asaas_onboarding_is_payment_confirmed(
                $attempt
            );

            $isStatusUpgrade = (
                $currentStatus === 'CONFIRMED'
                && $paymentStatus === 'RECEIVED'
            );

            if (
                !$alreadyConfirmed
                || $isStatusUpgrade
                || $currentStatus === $paymentStatus
            ) {
                $attempt['initial_payment_status'] = $paymentStatus;
                $attempt['payment_event_at'] = $eventTime;
            }
        }

        $attempt['status'] = asaas_onboarding_recompute_status($attempt);

        $updateAttempt = $pdo->prepare(
            'UPDATE tb_subscription_attempts
             SET asaas_subscription_id = COALESCE(asaas_subscription_id, :subscription_id),
                 initial_payment_id = :payment_id,
                 initial_payment_status = :payment_status,
                 payment_event_at = :payment_event_at,
                 status = :status
             WHERE id = :id'
        );
        $updateAttempt->execute([
            ':subscription_id' => $subscriptionId !== '' ? $subscriptionId : null,
            ':payment_id' => $paymentId,
            ':payment_status' => $attempt['initial_payment_status'],
            ':payment_event_at' => $attempt['payment_event_at'],
            ':status' => $attempt['status'],
            ':id' => (int) $attempt['id']
        ]);

        if ($subscriptionId !== '') {
            $pdo->prepare(
                'UPDATE tb_subscriptions
                 SET subscription_id = COALESCE(subscription_id, :subscription_id)
                 WHERE id = :local_id AND shop_id = :shop_id'
            )->execute([
                ':subscription_id' => $subscriptionId,
                ':local_id' => $localSubscriptionId,
                ':shop_id' => (int) $attempt['shop_id']
            ]);
        }
    }

    if (asaas_onboarding_is_payment_confirmed($attempt)) {
        $pdo->prepare(
            "UPDATE tb_subscriptions
            SET status = 'RECEIVED'
            WHERE id = :id
            AND shop_id = :shop_id"
        )->execute([
            ':id' => $localSubscriptionId,
            ':shop_id' => (int) $attempt['shop_id']
        ]);
    }

    $activatedUserId = null;
    if ($attempt['status'] === 'ACTIVE') {
        $activateShop = $pdo->prepare(
            "UPDATE tb_shop
             SET onboarding_status = 'active'
             WHERE id = :shop_id
               AND onboarding_status IN ('plan_selected', 'payment_pending')
               AND onboarding_plan_interval_id = :plan_interval_id"
        );
        $activateShop->execute([
            ':shop_id' => (int) $attempt['shop_id'],
            ':plan_interval_id' => (int) $attempt['plan_interval_id']
        ]);

        if ($activateShop->rowCount() === 1) {
            $activatedUserId = (int) $attempt['user_id'];
        }
    } elseif ($attempt['status'] === 'AUTHORIZATION_REFUSED_AFTER_PAYMENT') {
        $pdo->prepare(
            "UPDATE tb_shop
             SET onboarding_status = 'payment_pending'
             WHERE id = :shop_id
               AND onboarding_status IN ('plan_selected', 'payment_pending')
               AND onboarding_plan_interval_id = :plan_interval_id"
        )->execute([
            ':shop_id' => (int) $attempt['shop_id'],
            ':plan_interval_id' => (int) $attempt['plan_interval_id']
        ]);
    } elseif (in_array($attempt['status'], ['AUTHORIZATION_REFUSED', 'PAYMENT_FAILED'], true)) {
        $pdo->prepare(
            "UPDATE tb_shop
             SET onboarding_status = 'plan_selected'
             WHERE id = :shop_id
               AND onboarding_status = 'payment_pending'
               AND onboarding_plan_interval_id = :plan_interval_id"
        )->execute([
            ':shop_id' => (int) $attempt['shop_id'],
            ':plan_interval_id' => (int) $attempt['plan_interval_id']
        ]);
    }

    $pdo->prepare(
        "UPDATE tb_asaas_webhook_events
         SET processing_status = 'PROCESSED', processed_at = NOW()
         WHERE id = :id"
    )->execute([':id' => $eventRowId]);

    return $activatedUserId;
}

function asaas_onboarding_handle_webhook(PDO $pdo, string $eventId, string $eventType, string $rawPayload, array $event): ?int
{
    $context = asaas_onboarding_event_context($event);
    $pdo->beginTransaction();

    try {
        try {
            $insert = $pdo->prepare(
                'INSERT INTO tb_asaas_webhook_events
                 (event_id, event_type, resource_id, external_reference, payload, processing_status)
                 VALUES (:event_id, :event_type, :resource_id, :external_reference, :payload, \'PENDING\')'
            );
            $insert->execute([
                ':event_id' => $eventId,
                ':event_type' => $eventType,
                ':resource_id' => $context['resource_id'],
                ':external_reference' => $context['external_reference'],
                ':payload' => $rawPayload
            ]);
            $eventRowId = (int) $pdo->lastInsertId();
        } catch (PDOException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? '');
            if ($sqlState !== '23000') {
                throw $exception;
            }

            $existing = $pdo->prepare(
                'SELECT id FROM tb_asaas_webhook_events WHERE event_id = :event_id LIMIT 1'
            );
            $existing->execute([':event_id' => $eventId]);
            $eventRowId = (int) $existing->fetchColumn();
            if ($eventRowId < 1) {
                throw $exception;
            }
        }

        $activatedUserId = asaas_onboarding_process_event_row($pdo, $eventRowId);
        $pdo->commit();

        if ($activatedUserId !== null) {
            $activatedAttempt = asaas_onboarding_find_attempt_for_event($pdo, $event);
            if ($activatedAttempt) {
                salesNotificationSendSubscription(
                    $pdo,
                    (int) $activatedAttempt['local_subscription_id'],
                    $activatedUserId
                );
            }
        }

        return $activatedUserId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }
}

function asaas_onboarding_process_pending_events(PDO $pdo, int $attemptId): ?int
{
    $attemptStmt = $pdo->prepare(
        'SELECT local_subscription_id, asaas_subscription_id, asaas_authorization_id, external_reference
         FROM tb_subscription_attempts
         WHERE id = :id
         LIMIT 1'
    );
    $attemptStmt->execute([':id' => $attemptId]);
    $attempt = $attemptStmt->fetch(PDO::FETCH_ASSOC);

    if (!$attempt) {
        return null;
    }

    $conditions = ['external_reference = :external_reference'];
    $parameters = [':external_reference' => $attempt['external_reference']];
    if (!empty($attempt['asaas_subscription_id'])) {
        $conditions[] = 'resource_id = :subscription_id';
        $parameters[':subscription_id'] = $attempt['asaas_subscription_id'];
    }
    if (!empty($attempt['asaas_authorization_id'])) {
        $conditions[] = 'resource_id = :authorization_id';
        $parameters[':authorization_id'] = $attempt['asaas_authorization_id'];
    }

    $eventsStmt = $pdo->prepare(
        'SELECT id
         FROM tb_asaas_webhook_events
         WHERE processing_status = \'PENDING\'
           AND (' . implode(' OR ', $conditions) . ')
         ORDER BY id ASC
         LIMIT 100'
    );
    $eventsStmt->execute($parameters);
    $eventIds = $eventsStmt->fetchAll(PDO::FETCH_COLUMN);
    $activatedUserId = null;

    foreach ($eventIds as $eventId) {
        $pdo->beginTransaction();
        try {
            $eventUserId = asaas_onboarding_process_event_row($pdo, (int) $eventId);
            $pdo->commit();
            if ($eventUserId !== null) {
                salesNotificationSendSubscription(
                    $pdo,
                    (int) $attempt['local_subscription_id'],
                    $eventUserId
                );
                $activatedUserId = $eventUserId;
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    return $activatedUserId;
}

function asaas_onboarding_award_referral(int $userId): void
{
    require_once __DIR__ . '/efetuou_compra.php';
    efetuouCompra($userId);
}
