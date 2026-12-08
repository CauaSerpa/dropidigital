
<?php

require_once __DIR__ . '/api_client.php';

/**
 * ==========================================================
 * TRATAMENTO DE ERROS NA CRIAÇÃO DO CLIENTE
 * ==========================================================
 */

function asaas_customer_handle_error(
    Throwable $exception,
    array $options = []
) {
    if (!empty($options['throw_on_error'])) {
        throw $exception;
    }

    error_log(
        '[ASAAS_CUSTOMER] Falha no processamento do cliente.'
    );

    http_response_code(502);

    echo json_encode([
        'errors' => [
            [
                'description' =>
                    'Não foi possível criar o cliente de cobrança.'
            ]
        ]
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

/**
 * ==========================================================
 * CRIAÇÃO OU RECUPERAÇÃO DO CLIENTE ASAAS
 * ==========================================================
 */

function asaas_CriarCliente(
    $dataForm,
    $config,
    array $options = []
) {
    global $conn_pdo;

    try {

        /**
         * --------------------------------------------------
         * CONEXÃO COM O BANCO
         * --------------------------------------------------
         */

        if (
            isset($conn_pdo)
            && $conn_pdo instanceof PDO
        ) {
            $conn = $conn_pdo;
        } else {
            require __DIR__ . '/config.php';
        }

        if (
            !isset($conn)
            || !($conn instanceof PDO)
        ) {
            throw new RuntimeException(
                'Customer database connection is unavailable.'
            );
        }

        /**
         * --------------------------------------------------
         * IDENTIFICAÇÃO DA LOJA
         * --------------------------------------------------
         */

        $shopId = filter_var(
            $dataForm['shop_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $email = trim(
            (string) ($dataForm['email'] ?? '')
        );

        if (
            !$shopId
            || $shopId <= 0
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            throw new AsaasApiException(
                'Invalid customer identification.',
                0,
                false
            );
        }

        /**
         * --------------------------------------------------
         * CONSULTA DOS DADOS DE FATURAMENTO
         * --------------------------------------------------
         */

        $sql = "
            SELECT
                id,
                customer_id
            FROM tb_invoice_info
            WHERE email = :email
              AND shop_id = :shop_id
            LIMIT 1
        ";

        $stmt = $conn->prepare($sql);

        $stmt->bindValue(
            ':email',
            $email,
            PDO::PARAM_STR
        );

        $stmt->bindValue(
            ':shop_id',
            $shopId,
            PDO::PARAM_INT
        );

        $stmt->execute();

        $invoiceInfo = $stmt->fetch(
            PDO::FETCH_ASSOC
        );

        if (!$invoiceInfo) {

            throw new AsaasApiException(
                'Customer invoice information was not found.',
                0,
                false
            );
        }

        /**
         * --------------------------------------------------
         * REUTILIZAR CLIENTE EXISTENTE
         * --------------------------------------------------
         */

        $existingCustomerId = trim(
            (string) ($invoiceInfo['customer_id'] ?? '')
        );

        if ($existingCustomerId !== '') {

            error_log(
                '[ASAAS_CUSTOMER] Cliente existente reutilizado.'
            );

            return $existingCustomerId;
        }

        /**
         * --------------------------------------------------
         * NORMALIZAÇÃO DOS DADOS
         * --------------------------------------------------
         */

        $name = trim(
            (string) ($dataForm['name'] ?? '')
        );

        $cpfCnpj = preg_replace(
            '/[^0-9]/',
            '',
            (string) ($dataForm['docNumber'] ?? '')
        );

        $mobilePhone = preg_replace(
            '/[^0-9]/',
            '',
            (string) ($dataForm['mobilePhone'] ?? '')
        );

        $postalCode = preg_replace(
            '/[^0-9]/',
            '',
            (string) ($dataForm['postalCode'] ?? '')
        );

        $address = trim(
            (string) ($dataForm['address'] ?? '')
        );

        $addressNumber = trim(
            (string) ($dataForm['addressNumber'] ?? '')
        );

        $complement = trim(
            (string) ($dataForm['complement'] ?? '')
        );

        $province = trim(
            (string) ($dataForm['province'] ?? '')
        );

        /**
         * --------------------------------------------------
         * VALIDAÇÃO DOS CAMPOS
         * --------------------------------------------------
         */

        if ($name === '') {

            throw new AsaasApiException(
                'Customer name is required.',
                0,
                false
            );
        }

        if (!in_array(strlen($cpfCnpj), [11, 14], true)) {

            throw new AsaasApiException(
                'Customer CPF or CNPJ has an invalid length.',
                0,
                false
            );
        }

        if (
            $mobilePhone !== ''
            && !in_array(strlen($mobilePhone), [10, 11], true)
        ) {
            throw new AsaasApiException(
                'Customer phone has an invalid length.',
                0,
                false
            );
        }

        if (
            $postalCode !== ''
            && strlen($postalCode) !== 8
        ) {
            throw new AsaasApiException(
                'Customer postal code has an invalid length.',
                0,
                false
            );
        }

        /**
         * --------------------------------------------------
         * MONTAGEM DO PAYLOAD
         * --------------------------------------------------
         *
         * Enviar exclusivamente campos aceitos pelo Asaas.
         *
         * Não copiar o dataForm completo, pois ele também
         * contém dados relacionados ao pagamento.
         *
         */

        $payload = [
            'name' => $name,
            'cpfCnpj' => $cpfCnpj,
            'email' => $email
        ];

        if ($mobilePhone !== '') {
            $payload['mobilePhone'] = $mobilePhone;
        }

        if ($postalCode !== '') {
            $payload['postalCode'] = $postalCode;
        }

        if ($address !== '') {
            $payload['address'] = $address;
        }

        if ($addressNumber !== '') {
            $payload['addressNumber'] = $addressNumber;
        }

        if ($complement !== '') {
            $payload['complement'] = $complement;
        }

        if ($province !== '') {
            $payload['province'] = $province;
        }

        if (!empty($options['external_reference'])) {

            $payload['externalReference'] = trim(
                (string) $options['external_reference']
            );
        }

        /**
         * --------------------------------------------------
         * CRIAR CLIENTE NO ASAAS
         * --------------------------------------------------
         */

        $response = asaas_api_request(
            'POST',
            'customers',
            $config,
            $payload
        );

        $retorno = $response['body'];

        /**
         * --------------------------------------------------
         * VALIDAR RESPOSTA DO ASAAS
         * --------------------------------------------------
         */

        $customerId = trim(
            (string) ($retorno['id'] ?? '')
        );

        if (
            ($retorno['object'] ?? '') !== 'customer'
            || $customerId === ''
        ) {
            throw new AsaasApiException(
                'Asaas customer response is incomplete.',
                (int) ($response['http_status'] ?? 0),
                true
            );
        }

        /**
         * --------------------------------------------------
         * PERSISTIR CLIENTE NO BANCO
         * --------------------------------------------------
         */

        $sql = "
            UPDATE tb_invoice_info
            SET customer_id = :customer_id
            WHERE id = :id
              AND shop_id = :shop_id
              AND (
                  customer_id IS NULL
                  OR TRIM(customer_id) = ''
                  OR customer_id = :expected_customer_id
              )
        ";

        $stmt = $conn->prepare($sql);

        $stmt->bindValue(
            ':customer_id',
            $customerId,
            PDO::PARAM_STR
        );

        $stmt->bindValue(
            ':expected_customer_id',
            $customerId,
            PDO::PARAM_STR
        );

        $stmt->bindValue(
            ':id',
            (int) $invoiceInfo['id'],
            PDO::PARAM_INT
        );

        $stmt->bindValue(
            ':shop_id',
            $shopId,
            PDO::PARAM_INT
        );

        $stmt->execute();

        /**
         * --------------------------------------------------
         * CONFIRMAR PERSISTÊNCIA
         * --------------------------------------------------
         */

        if ($stmt->rowCount() !== 1) {

            $checkStmt = $conn->prepare("
                SELECT customer_id
                FROM tb_invoice_info
                WHERE id = :id
                  AND shop_id = :shop_id
                LIMIT 1
            ");

            $checkStmt->execute([
                ':id' => (int) $invoiceInfo['id'],
                ':shop_id' => $shopId
            ]);

            $persistedCustomerId = trim(
                (string) $checkStmt->fetchColumn()
            );

            if ($persistedCustomerId !== $customerId) {

                throw new AsaasApiException(
                    'Asaas customer was created but could not be persisted.',
                    (int) ($response['http_status'] ?? 0),
                    true
                );
            }
        }

        error_log(
            '[ASAAS_CUSTOMER] Cliente criado e persistido com sucesso.'
        );

        return $customerId;

    } catch (Throwable $exception) {

        return asaas_customer_handle_error(
            $exception,
            $options
        );
    }
}
