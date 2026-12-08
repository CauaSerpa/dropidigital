<?php

require_once __DIR__ . '/api_client.php';

function asaas_proximaDataCiclo(string $cycle): string
{
    $today = new DateTimeImmutable('today');

    if ($cycle === 'MONTHLY') {
        $nextMonth = $today->modify('first day of next month');
        $day = min((int) $today->format('d'), (int) $nextMonth->format('t'));

        return $nextMonth->setDate(
            (int) $nextMonth->format('Y'),
            (int) $nextMonth->format('m'),
            $day
        )->format('Y-m-d');
    }

    if ($cycle === 'YEARLY') {
        $nextYear = $today->setDate(
            (int) $today->format('Y') + 1,
            (int) $today->format('m'),
            1
        );
        $day = min((int) $today->format('d'), (int) $nextYear->format('t'));

        return $nextYear->setDate(
            (int) $nextYear->format('Y'),
            (int) $nextYear->format('m'),
            $day
        )->format('Y-m-d');
    }

    throw new InvalidArgumentException('Unsupported Pix Automatic frequency.');
}

function asaas_CriarAutorizacaoPixAutomatico(
    string $customerId,
    string $value,
    string $cycle,
    string $contractId,
    array $config
): array {
    $frequency = [
        'MONTHLY' => 'MONTHLY',
        'YEARLY' => 'ANNUALLY'
    ][$cycle] ?? null;

    if ($customerId === '' || $frequency === null || strlen($contractId) > 35 || (float) $value <= 0) {
        throw new InvalidArgumentException('Pix Automatic authorization data is invalid.');
    }

    $fields = [
        'frequency' => $frequency,
        'contractId' => $contractId,
        'startDate' => asaas_proximaDataCiclo($cycle),
        'customerId' => $customerId,
        'value' => $value,
        'description' => 'Assinatura Dropi Digital',
        'immediateQrCode' => [
            'expirationSeconds' => 3600,
            'originalValue' => $value,
            'description' => 'Primeiro pagamento Dropi Digital'
        ],
        'paymentCreationMode' => 'SUBSCRIPTION',
        'retryPolicy' => 'NOT_ALLOWED'
    ];

    $response = asaas_api_request('POST', 'pix/automatic/authorizations', $config, $fields);
    $authorization = $response['body'];
    $qrCode = $authorization['immediateQrCode'] ?? $authorization;

    if (empty($authorization['id']) || empty($qrCode['payload']) || empty($qrCode['encodedImage'])) {
        throw new AsaasApiException('Asaas Pix Automatic response is incomplete.', $response['http_status'], true);
    }

    if (!empty($authorization['customerId']) && $authorization['customerId'] !== $customerId) {
        throw new AsaasApiException('Asaas Pix Automatic customer did not match.', $response['http_status'], true);
    }

    if (!empty($authorization['contractId']) && $authorization['contractId'] !== $contractId) {
        throw new AsaasApiException('Asaas Pix Automatic contract did not match.', $response['http_status'], true);
    }

    if (!empty($authorization['paymentCreationMode']) && $authorization['paymentCreationMode'] !== 'SUBSCRIPTION') {
        throw new AsaasApiException('Asaas Pix Automatic mode did not match.', $response['http_status'], true);
    }

    if (
        (isset($authorization['value']) && abs((float) $authorization['value'] - (float) $value) > 0.01)
        || (!empty($authorization['frequency']) && $authorization['frequency'] !== $frequency)
    ) {
        throw new AsaasApiException('Asaas Pix Automatic response did not match the request.', $response['http_status'], true);
    }

    $authorization['payload'] = $qrCode['payload'];
    $authorization['encodedImage'] = $qrCode['encodedImage'];
    $authorization['_http_status'] = $response['http_status'];

    return $authorization;
}

function asaas_ConsultarAutorizacaoPixAutomatico(string $authorizationId, array $config): array
{
    $response = asaas_api_request(
        'GET',
        'pix/automatic/authorizations/' . rawurlencode($authorizationId),
        $config
    );

    return $response['body'];
}

function asaas_ListarAutorizacoesPixAutomatico(string $customerId, array $config): array
{
    $response = asaas_api_request(
        'GET',
        'pix/automatic/authorizations?customerId=' . rawurlencode($customerId) . '&limit=100&offset=0',
        $config
    );

    return $response['body'];
}
