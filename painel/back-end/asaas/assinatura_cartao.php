<?php

require_once __DIR__ . '/api_client.php';

function asaas_CriarAssinaturaCartaoApi($customerId, array $dataForm, array $config, ?string $externalReference = null): array
{
    $expiration = preg_replace('/\D/', '', (string) ($dataForm['credit_card_expiration'] ?? ''));
    $number = preg_replace('/\D/', '', (string) ($dataForm['credit_card_number'] ?? ''));
    $securityCode = preg_replace('/\D/', '', (string) ($dataForm['credit_card_ccv'] ?? ''));

    if (strlen($expiration) === 4) {
        $month = substr($expiration, 0, 2);
        $year = '20' . substr($expiration, 2, 2);
    } elseif (strlen($expiration) === 6) {
        $month = substr($expiration, 0, 2);
        $year = substr($expiration, 2, 4);
    } else {
        throw new InvalidArgumentException('Credit card expiration is invalid.');
    }

    $cycle = strtoupper((string) ($dataForm['period'] ?? ''));
    if (!in_array($cycle, ['MONTHLY', 'YEARLY'], true)) {
        throw new InvalidArgumentException('Subscription cycle is invalid.');
    }

    $fields = [
        'customer' => $customerId,
        'billingType' => 'CREDIT_CARD',
        'nextDueDate' => date('Y-m-d'),
        'value' => $dataForm['value'],
        'cycle' => $cycle,
        'description' => 'Plano de assinatura',
        'creditCard' => [
            'holderName' => trim((string) ($dataForm['credit_card_owner'] ?? '')),
            'number' => $number,
            'expiryMonth' => $month,
            'expiryYear' => $year,
            'ccv' => $securityCode
        ],
        'creditCardHolderInfo' => [
            'name' => $dataForm['name'],
            'email' => $dataForm['email'],
            'cpfCnpj' => $dataForm['docNumber'],
            'postalCode' => preg_replace('/\D/', '', (string) $dataForm['postalCode']),
            'addressNumber' => (string) $dataForm['addressNumber'],
            'addressComplement' => $dataForm['complement'] ?? null,
            'phone' => $dataForm['mobilePhone'] ?: ($dataForm['phone'] ?? '')
        ]
    ];

    if ($externalReference !== null) {
        $fields['externalReference'] = $externalReference;
    }

    $response = asaas_api_request('POST', 'subscriptions', $config, $fields);
    $subscription = $response['body'];
    if (($subscription['object'] ?? '') !== 'subscription' || empty($subscription['id'])) {
        throw new AsaasApiException('Asaas subscription response is incomplete.', $response['http_status'], true);
    }

    if (
        (!empty($subscription['customer']) && $subscription['customer'] !== $customerId)
        || ($externalReference !== null && !empty($subscription['externalReference']) && $subscription['externalReference'] !== $externalReference)
        || (!empty($subscription['billingType']) && $subscription['billingType'] !== 'CREDIT_CARD')
        || (isset($subscription['value']) && abs((float) $subscription['value'] - (float) $dataForm['value']) > 0.01)
        || (!empty($subscription['cycle']) && $subscription['cycle'] !== $cycle)
    ) {
        throw new AsaasApiException('Asaas subscription response did not match the request.', $response['http_status'], true);
    }

    return $subscription;
}

function asaas_CriarAssinaturaCartao($customer_id, $dataForm, $config)
{
    include_once __DIR__ . '/config.php';

    try {
        $retorno = asaas_CriarAssinaturaCartaoApi($customer_id, $dataForm, $config);
    } catch (Throwable $exception) {
        error_log('Asaas subscription creation failed for legacy flow.');
        http_response_code(502);
        echo json_encode(['errors' => [['description' => 'Não foi possível criar a assinatura.']]], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stmt = $conn->prepare(
        'INSERT INTO tb_subscriptions
         (shop_id, plan_id, customer_id, subscription_id, value, billing_type, status, start_date, due_date, cycle, credit_card_number, credit_card_flag)
         VALUES
         (:shop_id, :plan_id, :customer_id, :subscription_id, :value, :billing_type, :status, :start_date, :due_date, :cycle, :credit_card_number, :credit_card_flag)'
    );
    $stmt->execute([
        ':shop_id' => (int) $dataForm['shop_id'],
        ':plan_id' => (int) $dataForm['plan_id'],
        ':customer_id' => $customer_id,
        ':subscription_id' => $retorno['id'],
        ':value' => (string) $retorno['value'],
        ':billing_type' => $retorno['billingType'],
        ':status' => $retorno['status'],
        ':start_date' => $retorno['dateCreated'],
        ':due_date' => $retorno['nextDueDate'],
        ':cycle' => $retorno['cycle'],
        ':credit_card_number' => $retorno['creditCard']['creditCardNumber'] ?? null,
        ':credit_card_flag' => $retorno['creditCard']['creditCardBrand'] ?? null
    ]);

    return $retorno['id'];
}
