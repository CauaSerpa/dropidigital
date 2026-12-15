
<?php

session_start();

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/asaas/subscription_onboarding.php';
require_once __DIR__ . '/asaas/criar_cliente.php';
require_once __DIR__ . '/asaas/assinatura_cartao.php';
require_once __DIR__ . '/asaas/pix_automatic.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/**
 * ==========================================================
 * IDENTIFICADOR DE CORRELAÇÃO E CONTROLE DE TEMPO
 * ==========================================================
 */

$correlationId = bin2hex(random_bytes(8));
$requestStartedAt = microtime(true);

/**
 * ==========================================================
 * RESPOSTAS HTTP
 * ==========================================================
 */

function respondWithError(
    string $message,
    int $statusCode,
    ?string $correlationId = null
): void {

    http_response_code($statusCode);

    $response = [
        'status' => $statusCode,
        'errors' => [
            [
                'description' => $message
            ]
        ]
    ];

    if ($correlationId !== null) {
        $response['correlation_id'] = $correlationId;
    }

    echo json_encode(
        $response,
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function respondWithPendingAttempt(array $attempt): void
{
    $redirectUrl = INCLUDE_PATH_DASHBOARD
        . 'pagamento?attempt='
        . rawurlencode($attempt['resume_token']);

    http_response_code(202);

    echo json_encode([
        'status' => 202,
        'attempt_token' => $attempt['resume_token'],
        'redirect' => $redirectUrl
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

/**
 * ==========================================================
 * LOGS DA INTEGRAÇÃO ASAAS
 * ==========================================================
 *
 * Nunca incluir nos logs:
 *
 * - Número do cartão;
 * - CVV;
 * - Validade do cartão;
 * - Dados pessoais;
 * - Token CSRF;
 * - Chave de API;
 * - Token do webhook;
 * - Payload bruto da requisição;
 * - Parâmetros codificados em Base64.
 *
 */

function logAsaasOnboarding(
    string $level,
    string $message,
    array $context = []
): void {

    $allowedContext = [
        'correlation_id',
        'step',
        'shop_id',
        'user_id',
        'plan_id',
        'plan_interval_id',
        'attempt_id',
        'subscription_id',
        'method',
        'cycle',
        'value',
        'exception',
        'error_code',
        'file',
        'line',
        'ambiguous',
        'subscription_request_started',
        'duration_ms',
        'attempt_created',
        'attempt_status',
        'provider_subscription_present',
        'provider_authorization_present',
        'failure_persistence_failed'
    ];

    $safeContext = array_intersect_key(
        $context,
        array_flip($allowedContext)
    );

    $log = [
        'timestamp' => date('Y-m-d H:i:s'),
        'integration' => 'ASAAS',
        'level' => strtoupper($level),
        'message' => $message,
        'context' => $safeContext
    ];

    error_log(
        '[ASAAS_ONBOARDING] ' . json_encode(
            $log,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_INVALID_UTF8_SUBSTITUTE
        )
    );
}

/**
 * ==========================================================
 * VALIDAÇÃO DA REQUISIÇÃO E AUTENTICAÇÃO
 * ==========================================================
 */

if (
    $_SERVER['REQUEST_METHOD'] !== 'POST'
    || empty($_SESSION['user_id'])
    || empty($_SESSION['shop_id'])
) {
    respondWithError(
        'Faça login novamente para continuar.',
        403
    );
}

/**
 * ==========================================================
 * VALIDAÇÃO DO MÉTODO DE PAGAMENTO
 * ==========================================================
 */

$method = $_POST['method'] ?? '';

if (!in_array($method, ['creditCard', 'pix'], true)) {
    respondWithError(
        'Método de pagamento inválido.',
        400
    );
}

/**
 * ==========================================================
 * DECODIFICAÇÃO DOS PARÂMETROS
 * ==========================================================
 */

$encodedParams = (string) ($_POST['params'] ?? '');

if (
    $encodedParams === ''
    || strlen($encodedParams) > 20000
) {
    respondWithError(
        'Não foi possível validar os dados do pagamento.',
        400
    );
}

$decodedParams = base64_decode($encodedParams, true);

if ($decodedParams === false) {
    respondWithError(
        'Não foi possível validar os dados do pagamento.',
        400
    );
}

$dataForm = [];

parse_str($decodedParams, $dataForm);

// Remove as cópias intermediárias dos parâmetros.
unset($encodedParams, $decodedParams);

/**
 * ==========================================================
 * VALIDAÇÃO CSRF
 * ==========================================================
 */

$submittedToken = (string) ($dataForm['csrf_token'] ?? '');
$sessionToken = (string) ($_SESSION['csrf_token'] ?? '');

if (
    $sessionToken === ''
    || !hash_equals($sessionToken, $submittedToken)
) {
    respondWithError(
        'Sua sessão expirou. Atualize a página e tente novamente.',
        419
    );
}

/**
 * ==========================================================
 * IDENTIFICAÇÃO DO USUÁRIO E DA LOJA
 * ==========================================================
 */

$userId = (int) $_SESSION['user_id'];
$shopId = (int) $_SESSION['shop_id'];

$requestedIntervalId = filter_var(
    $dataForm['plan_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$requestedIntervalId || $requestedIntervalId < 1) {
    respondWithError(
        'Selecione um intervalo de plano válido.',
        400
    );
}

$logContext = [
    'correlation_id' => $correlationId,
    'shop_id' => $shopId,
    'user_id' => $userId,
    'plan_interval_id' => (int) $requestedIntervalId,
    'method' => $method
];

logAsaasOnboarding(
    'INFO',
    'Iniciando processo de contratação',
    $logContext
);

/**
 * ==========================================================
 * VALIDAÇÃO MULTI-TENANT E ONBOARDING
 * ==========================================================
 */

$currentStep = 'validate_shop';

try {

    $shopStmt = $conn_pdo->prepare(
        'SELECT
            shop.id,
            shop.onboarding_status,
            shop.onboarding_plan_interval_id
         FROM tb_shop shop
         INNER JOIN tb_shop_users su
            ON su.shop_id = shop.id
         WHERE shop.id = :shop_id
           AND su.user_id = :user_id
         LIMIT 1'
    );

    $shopStmt->execute([
        ':shop_id' => $shopId,
        ':user_id' => $userId
    ]);

    $shop = $shopStmt->fetch(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    logAsaasOnboarding(
        'ERROR',
        'Falha ao consultar loja',
        array_merge($logContext, [
            'step' => $currentStep,
            'exception' => get_class($exception),
            'error_code' => $exception->getCode(),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine()
        ])
    );

    respondWithError(
        'Não foi possível validar sua loja. Tente novamente.',
        500,
        $correlationId
    );
}

if (
    !$shop
    || !in_array(
        $shop['onboarding_status'],
        ['plan_selected', 'payment_pending'],
        true
    )
    || (int) $shop['onboarding_plan_interval_id']
        !== (int) $requestedIntervalId
) {

    logAsaasOnboarding(
        'WARNING',
        'Loja não autorizada para iniciar a assinatura',
        array_merge($logContext, [
            'step' => $currentStep
        ])
    );

    respondWithError(
        'Esta loja não está pronta para iniciar esta assinatura.',
        403
    );
}

logAsaasOnboarding(
    'INFO',
    'Loja e onboarding validados',
    array_merge($logContext, [
        'step' => $currentStep
    ])
);

/**
 * ==========================================================
 * VALIDAÇÃO DO PLANO
 * ==========================================================
 */

$currentStep = 'validate_plan';

try {

    $planStmt = $conn_pdo->prepare(
        "SELECT
            i.id,
            i.plan_id,
            i.price,
            i.billing_interval
         FROM tb_plans_interval i
         INNER JOIN tb_plans p
            ON p.id = i.plan_id
         WHERE i.id = :interval_id
           AND i.price > 0
           AND i.billing_interval IN ('monthly', 'yearly')
         LIMIT 1"
    );

    $planStmt->execute([
        ':interval_id' => (int) $shop['onboarding_plan_interval_id']
    ]);

    $plan = $planStmt->fetch(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    logAsaasOnboarding(
        'ERROR',
        'Falha ao consultar plano',
        array_merge($logContext, [
            'step' => $currentStep,
            'exception' => get_class($exception),
            'error_code' => $exception->getCode(),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine()
        ])
    );

    respondWithError(
        'Não foi possível consultar o plano selecionado.',
        500,
        $correlationId
    );
}

if (!$plan) {

    logAsaasOnboarding(
        'WARNING',
        'Plano selecionado indisponível',
        array_merge($logContext, [
            'step' => $currentStep
        ])
    );

    respondWithError(
        'O plano selecionado não está mais disponível.',
        400
    );
}

$logContext['plan_id'] = (int) $plan['plan_id'];

logAsaasOnboarding(
    'INFO',
    'Plano selecionado validado',
    array_merge($logContext, [
        'step' => $currentStep
    ])
);

/**
 * ==========================================================
 * VALIDAÇÃO DOS DADOS DO CARTÃO
 * ==========================================================
 */

if ($method === 'creditCard') {

    $currentStep = 'validate_credit_card';

    $cardNumber = preg_replace(
        '/\D/',
        '',
        (string) ($dataForm['credit_card_number'] ?? '')
    );

    $cardOwner = trim(
        (string) ($dataForm['credit_card_owner'] ?? '')
    );

    $expiration = preg_replace(
        '/\D/',
        '',
        (string) ($dataForm['credit_card_expiration'] ?? '')
    );

    $securityCode = preg_replace(
        '/\D/',
        '',
        (string) ($dataForm['credit_card_ccv'] ?? '')
    );

    if (
        strlen($cardNumber) < 12
        || strlen($cardNumber) > 19
        || $cardOwner === ''
        || strlen($cardOwner) > 100
        || !in_array(strlen($expiration), [4, 6], true)
        || !in_array(strlen($securityCode), [3, 4], true)
    ) {

        logAsaasOnboarding(
            'WARNING',
            'Dados obrigatórios do cartão inválidos',
            array_merge($logContext, [
                'step' => $currentStep
            ])
        );

        respondWithError(
            'Preencha corretamente os dados obrigatórios do cartão.',
            400
        );
    }

    $dataForm['credit_card_number'] = $cardNumber;
    $dataForm['credit_card_owner'] = $cardOwner;
    $dataForm['credit_card_expiration'] = $expiration;
    $dataForm['credit_card_ccv'] = $securityCode;

    unset(
        $cardNumber,
        $cardOwner,
        $expiration,
        $securityCode
    );

    logAsaasOnboarding(
        'INFO',
        'Validação inicial do cartão concluída',
        array_merge($logContext, [
            'step' => $currentStep
        ])
    );
}

/**
 * ==========================================================
 * CONSULTA DOS DADOS DE FATURAMENTO
 * ==========================================================
 */

$currentStep = 'load_invoice_info';

try {

    $invoiceStmt = $conn_pdo->prepare(
        'SELECT
            customer_id,
            name,
            email,
            phone,
            docType,
            docNumber,
            cep,
            endereco,
            numero,
            complemento,
            bairro,
            cidade,
            estado
         FROM tb_invoice_info
         WHERE shop_id = :shop_id
         LIMIT 1'
    );

    $invoiceStmt->execute([
        ':shop_id' => $shopId
    ]);

    $invoiceInfo = $invoiceStmt->fetch(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    logAsaasOnboarding(
        'ERROR',
        'Falha ao consultar dados de faturamento',
        array_merge($logContext, [
            'step' => $currentStep,
            'exception' => get_class($exception),
            'error_code' => $exception->getCode(),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine()
        ])
    );

    respondWithError(
        'Não foi possível consultar os dados de faturamento.',
        500,
        $correlationId
    );
}

if (!$invoiceInfo) {

    logAsaasOnboarding(
        'WARNING',
        'Dados de faturamento não encontrados',
        array_merge($logContext, [
            'step' => $currentStep
        ])
    );

    respondWithError(
        'Preencha os dados de faturamento da loja antes de continuar.',
        400
    );
}

logAsaasOnboarding(
    'INFO',
    'Dados de faturamento carregados',
    array_merge($logContext, [
        'step' => $currentStep
    ])
);

/**
 * ==========================================================
 * CÁLCULO DO VALOR E DESCONTOS
 * ==========================================================
 *
 * O valor é sempre obtido no backend.
 * Valores enviados pelo frontend não são utilizados.
 *
 */

$currentStep = 'calculate_subscription_value';

try {

    $rewardStmt = $conn_pdo->prepare(
        'SELECT COUNT(*)
         FROM tb_rewards
         WHERE indicator_id = :user_id
           AND due_date >= :today'
    );

    $rewardStmt->execute([
        ':user_id' => $userId,
        ':today' => date('Y-m-d')
    ]);

    $discountPercent = min(
        (int) $rewardStmt->fetchColumn() * 10,
        100
    );

    $value = max(
        round(
            (float) $plan['price']
            * (1 - ($discountPercent / 100)),
            2
        ),
        0.01
    );

    $cycle = $plan['billing_interval'] === 'monthly'
        ? 'MONTHLY'
        : 'YEARLY';

} catch (Throwable $exception) {

    logAsaasOnboarding(
        'ERROR',
        'Falha ao calcular valor da assinatura',
        array_merge($logContext, [
            'step' => $currentStep,
            'exception' => get_class($exception),
            'error_code' => $exception->getCode(),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine()
        ])
    );

    respondWithError(
        'Não foi possível calcular o valor da assinatura.',
        500,
        $correlationId
    );
}

$logContext['value'] = number_format($value, 2, '.', '');
$logContext['cycle'] = $cycle;

logAsaasOnboarding(
    'INFO',
    'Valor da assinatura calculado',
    array_merge($logContext, [
        'step' => $currentStep
    ])
);

/**
 * ==========================================================
 * RESERVA DA TENTATIVA DE CONTRATAÇÃO
 * ==========================================================
 *
 * A tentativa é persistida antes de realizar operações
 * financeiras no Asaas.
 *
 */

$currentStep = 'reserve_attempt';
$stepStartedAt = microtime(true);

try {

    logAsaasOnboarding(
        'INFO',
        'Reservando tentativa de contratação',
        array_merge($logContext, [
            'step' => $currentStep
        ])
    );

    $reservation = asaas_onboarding_reserve_attempt(
        $conn_pdo,
        $shopId,
        $userId,
        (int) $plan['id'],
        (int) $plan['plan_id'],
        $method,
        number_format($value, 2, '.', ''),
        $cycle
    );

} catch (DomainException $exception) {
    respondWithError($exception->getMessage(), 409, $correlationId);
} catch (Throwable $exception) {

    logAsaasOnboarding(
        'ERROR',
        'Falha ao reservar tentativa de contratação',
        array_merge($logContext, [
            'step' => $currentStep,
            'exception' => get_class($exception),
            'error_code' => $exception->getCode(),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine(),
            'duration_ms' => round(
                (microtime(true) - $stepStartedAt) * 1000,
                2
            )
        ])
    );

    respondWithError(
        'Não foi possível iniciar a contratação. Atualize a página e tente novamente.',
        409,
        $correlationId
    );
}

$attempt = $reservation['attempt'];

$logContext['attempt_id'] = (int) $attempt['id'];
$logContext['subscription_id'] = (int) $attempt['local_subscription_id'];

logAsaasOnboarding(
    'INFO',
    'Tentativa de contratação reservada',
    array_merge($logContext, [
        'step' => $currentStep,
        'attempt_created' => (bool) $reservation['created'],
        'attempt_status' => $attempt['status'] ?? null,
        'duration_ms' => round(
            (microtime(true) - $stepStartedAt) * 1000,
            2
        )
    ])
);

$redirectUrl = INCLUDE_PATH_DASHBOARD
    . 'pagamento?attempt='
    . rawurlencode($attempt['resume_token']);

/**
 * ==========================================================
 * REUTILIZAÇÃO DE TENTATIVAS EXISTENTES
 * ==========================================================
 */

if (!$reservation['created']) {

    logAsaasOnboarding(
        'INFO',
        'Reutilizando tentativa de contratação existente',
        array_merge($logContext, [
            'step' => 'reuse_existing_attempt',
            'attempt_status' => $attempt['status'] ?? null,
            'duration_ms' => round(
                (microtime(true) - $requestStartedAt) * 1000,
                2
            )
        ])
    );

    echo json_encode([
        'status' => 200,
        'attempt_token' => $attempt['resume_token'],
        'redirect' => $redirectUrl
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

/**
 * ==========================================================
 * PREPARAÇÃO DOS DADOS PARA O ASAAS
 * ==========================================================
 */

$dataForm['shop_id'] = $shopId;
$dataForm['value'] = number_format($value, 2, '.', '');
$dataForm['period'] = $cycle;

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

/**
 * ==========================================================
 * CONFIGURAÇÃO DA API
 * ==========================================================
 */

$config['asaas_api_url'] = $asaas_url;
$config['asaas_api_key'] = $asaas_key;

$subscriptionRequestStarted = false;

$currentStep = 'create_customer';
$stepStartedAt = microtime(true);

/**
 * ==========================================================
 * CRIAÇÃO DA ASSINATURA NO ASAAS
 * ==========================================================
 */

try {

    /**
     * ------------------------------------------------------
     * CRIAÇÃO OU RECUPERAÇÃO DO CLIENTE
     * ------------------------------------------------------
     */

    $currentStep = 'create_customer';
    $stepStartedAt = microtime(true);

    logAsaasOnboarding(
        'INFO',
        'Iniciando criação ou recuperação do cliente no Asaas',
        array_merge($logContext, [
            'step' => $currentStep
        ])
    );

    $customerId = asaas_CriarCliente(
        $dataForm,
        $config,
        [
            'throw_on_error' => true,
            'external_reference' => $attempt['external_reference']
        ]
    );

    if (!is_string($customerId) || $customerId === '') {

        throw new AsaasApiException(
            'Asaas customer response is incomplete.',
            0,
            true
        );
    }

    logAsaasOnboarding(
        'INFO',
        'Cliente Asaas obtido com sucesso',
        array_merge($logContext, [
            'step' => $currentStep,
            'duration_ms' => round(
                (microtime(true) - $stepStartedAt) * 1000,
                2
            )
        ])
    );

    /**
     * ------------------------------------------------------
     * ATUALIZAÇÃO DO CLIENTE NA TENTATIVA
     * ------------------------------------------------------
     */

    $currentStep = 'update_attempt_customer';
    $stepStartedAt = microtime(true);

    $customerUpdate = $conn_pdo->prepare(
        'UPDATE tb_subscription_attempts
         SET customer_id = :customer_id
         WHERE id = :id
           AND (
                customer_id IS NULL
                OR customer_id = :expected_customer_id
           )'
    );

    $customerUpdate->execute([
        ':customer_id' => $customerId,
        ':id' => (int) $attempt['id'],
        ':expected_customer_id' => $customerId
    ]);

    /**
     * O PDO pode retornar rowCount() = 0 quando o valor
     * já armazenado é igual ao valor que estamos atualizando.
     *
     * Nesse caso, verificamos o registro antes de considerar
     * que existe uma inconsistência.
     */

    if ($customerUpdate->rowCount() !== 1) {

        $customerCheckStmt = $conn_pdo->prepare(
            'SELECT customer_id
             FROM tb_subscription_attempts
             WHERE id = :id
               AND shop_id = :shop_id
             LIMIT 1'
        );

        $customerCheckStmt->execute([
            ':id' => (int) $attempt['id'],
            ':shop_id' => $shopId
        ]);

        $storedCustomerId = $customerCheckStmt->fetchColumn();

        if (
            $storedCustomerId === false
            || (string) $storedCustomerId !== $customerId
        ) {

            throw new RuntimeException(
                'Asaas customer did not match the reserved attempt.'
            );
        }
    }

    logAsaasOnboarding(
        'INFO',
        'Cliente associado à tentativa de contratação',
        array_merge($logContext, [
            'step' => $currentStep,
            'duration_ms' => round(
                (microtime(true) - $stepStartedAt) * 1000,
                2
            )
        ])
    );

    /**
     * ------------------------------------------------------
     * ATUALIZAÇÃO DA ASSINATURA LOCAL
     * ------------------------------------------------------
     */

    $currentStep = 'update_local_customer';
    $stepStartedAt = microtime(true);

    $localCustomerUpdate = $conn_pdo->prepare(
        'UPDATE tb_subscriptions
         SET customer_id = :customer_id
         WHERE id = :id
           AND shop_id = :shop_id'
    );

    $localCustomerUpdate->execute([
        ':customer_id' => $customerId,
        ':id' => (int) $attempt['local_subscription_id'],
        ':shop_id' => $shopId
    ]);

    logAsaasOnboarding(
        'INFO',
        'Cliente associado à assinatura local',
        array_merge($logContext, [
            'step' => $currentStep,
            'duration_ms' => round(
                (microtime(true) - $stepStartedAt) * 1000,
                2
            )
        ])
    );

    /**
     * ------------------------------------------------------
     * CARTÃO DE CRÉDITO RECORRENTE
     * ------------------------------------------------------
     */

    if ($method === 'creditCard') {

        $currentStep = 'create_credit_card_subscription';
        $stepStartedAt = microtime(true);

        logAsaasOnboarding(
            'INFO',
            'Iniciando criação da assinatura por cartão de crédito',
            array_merge($logContext, [
                'step' => $currentStep
            ])
        );

        $subscriptionRequestStarted = true;

        $providerResult = asaas_CriarAssinaturaCartaoApi(
            $customerId,
            $dataForm,
            $config,
            $attempt['external_reference']
        );

        // Remove os dados do cartão após a utilização.
        unset(
            $dataForm['credit_card_number'],
            $dataForm['credit_card_owner'],
            $dataForm['credit_card_expiration'],
            $dataForm['credit_card_ccv']
        );

        logAsaasOnboarding(
            'INFO',
            'Resposta da criação da assinatura recebida',
            array_merge($logContext, [
                'step' => $currentStep,
                'duration_ms' => round(
                    (microtime(true) - $stepStartedAt) * 1000,
                    2
                )
            ])
        );

    /**
     * ------------------------------------------------------
     * PIX AUTOMÁTICO
     * ------------------------------------------------------
     */

    } else {

        $currentStep = 'create_pix_authorization';
        $stepStartedAt = microtime(true);

        logAsaasOnboarding(
            'INFO',
            'Iniciando criação da autorização do PIX Automático',
            array_merge($logContext, [
                'step' => $currentStep
            ])
        );

        $subscriptionRequestStarted = true;

        $providerResult = asaas_CriarAutorizacaoPixAutomatico(
            $customerId,
            (string) $attempt['value'],
            $cycle,
            $attempt['external_reference'],
            $config
        );

        logAsaasOnboarding(
            'INFO',
            'Resposta da autorização PIX Automático recebida',
            array_merge($logContext, [
                'step' => $currentStep,
                'duration_ms' => round(
                    (microtime(true) - $stepStartedAt) * 1000,
                    2
                )
            ])
        );
    }

    /**
     * ------------------------------------------------------
     * PERSISTÊNCIA DA RESPOSTA DO ASAAS
     * ------------------------------------------------------
     */

    $currentStep = 'save_provider_result';
    $stepStartedAt = microtime(true);

    logAsaasOnboarding(
        'INFO',
        'Persistindo resultado da operação Asaas',
        array_merge($logContext, [
            'step' => $currentStep
        ])
    );

    $activatedUserId = asaas_onboarding_save_provider_result(
        $conn_pdo,
        (int) $attempt['id'],
        $method,
        $providerResult
    );

    logAsaasOnboarding(
        'INFO',
        'Resultado da operação persistido',
        array_merge($logContext, [
            'step' => $currentStep,
            'duration_ms' => round(
                (microtime(true) - $stepStartedAt) * 1000,
                2
            )
        ])
    );

    /**
     * ------------------------------------------------------
     * RECOMPENSA POR INDICAÇÃO
     * ------------------------------------------------------
     */

    if ($activatedUserId !== null) {

        $currentStep = 'award_referral';

        try {

            asaas_onboarding_award_referral(
                $activatedUserId
            );

        } catch (Throwable $exception) {

            logAsaasOnboarding(
                'ERROR',
                'Falha ao processar recompensa por indicação',
                array_merge($logContext, [
                    'step' => $currentStep,
                    'exception' => get_class($exception),
                    'error_code' => $exception->getCode(),
                    'file' => basename($exception->getFile()),
                    'line' => $exception->getLine()
                ])
            );
        }
    }

    /**
     * ------------------------------------------------------
     * PROCESSAMENTO DE EVENTOS PENDENTES DO WEBHOOK
     * ------------------------------------------------------
     */

    $currentStep = 'process_pending_events';
    $stepStartedAt = microtime(true);

    logAsaasOnboarding(
        'INFO',
        'Processando eventos pendentes do webhook',
        array_merge($logContext, [
            'step' => $currentStep
        ])
    );

    $activatedUserId = asaas_onboarding_process_pending_events(
        $conn_pdo,
        (int) $attempt['id']
    );

    logAsaasOnboarding(
        'INFO',
        'Processamento de eventos pendentes concluído',
        array_merge($logContext, [
            'step' => $currentStep,
            'duration_ms' => round(
                (microtime(true) - $stepStartedAt) * 1000,
                2
            )
        ])
    );

    /**
     * ------------------------------------------------------
     * RECOMPENSA APÓS ATIVAÇÃO PELO WEBHOOK
     * ------------------------------------------------------
     */

    if ($activatedUserId !== null) {

        $currentStep = 'award_referral_after_webhook';

        try {

            asaas_onboarding_award_referral(
                $activatedUserId
            );

        } catch (Throwable $exception) {

            logAsaasOnboarding(
                'ERROR',
                'Falha ao processar recompensa após ativação',
                array_merge($logContext, [
                    'step' => $currentStep,
                    'exception' => get_class($exception),
                    'error_code' => $exception->getCode(),
                    'file' => basename($exception->getFile()),
                    'line' => $exception->getLine()
                ])
            );
        }
    }

/**
 * ==========================================================
 * TRATAMENTO DE EXCEÇÕES DO ASAAS
 * ==========================================================
 */

} catch (AsaasApiException $exception) {

    $isAmbiguous = $subscriptionRequestStarted
        && $exception->isAmbiguous();

    logAsaasOnboarding(
        'ERROR',
        'Falha na comunicação com a API do Asaas',
        array_merge($logContext, [
            'step' => $currentStep,
            'exception' => get_class($exception),
            'error_code' => $exception->getCode(),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine(),
            'ambiguous' => $isAmbiguous,
            'subscription_request_started' => $subscriptionRequestStarted,
            'duration_ms' => round(
                (microtime(true) - $stepStartedAt) * 1000,
                2
            )
        ])
    );

    unset(
        $dataForm['credit_card_number'],
        $dataForm['credit_card_owner'],
        $dataForm['credit_card_expiration'],
        $dataForm['credit_card_ccv']
    );

    try {

        asaas_onboarding_mark_creation_failure(
            $conn_pdo,
            (int) $attempt['id'],
            $isAmbiguous,
            'ASAAS_REQUEST_FAILED'
        );

    } catch (Throwable $persistenceException) {

        logAsaasOnboarding(
            'ERROR',
            'Falha ao persistir o estado de erro da tentativa',
            array_merge($logContext, [
                'step' => 'persist_creation_failure',
                'exception' => get_class($persistenceException),
                'error_code' => $persistenceException->getCode(),
                'file' => basename($persistenceException->getFile()),
                'line' => $persistenceException->getLine(),
                'failure_persistence_failed' => true
            ])
        );

        // Não incentivar uma nova contratação quando não
        // foi possível persistir o resultado da tentativa.
        respondWithPendingAttempt($attempt);
    }

    if ($isAmbiguous) {

        logAsaasOnboarding(
            'WARNING',
            'Resultado financeiro ambíguo. Aguardando conciliação',
            array_merge($logContext, [
                'step' => $currentStep,
                'ambiguous' => true
            ])
        );

        respondWithPendingAttempt($attempt);
    }

    respondWithError(
        'Não foi possível concluir a contratação. Verifique os dados e tente novamente.',
        502,
        $correlationId
    );

/**
 * ==========================================================
 * TRATAMENTO DE EXCEÇÕES INTERNAS
 * ==========================================================
 */

} catch (Throwable $exception) {

    logAsaasOnboarding(
        'ERROR',
        'Falha interna no processamento da assinatura',
        array_merge($logContext, [
            'step' => $currentStep,
            'exception' => get_class($exception),
            'error_code' => $exception->getCode(),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine(),
            'subscription_request_started' => $subscriptionRequestStarted,
            'duration_ms' => round(
                (microtime(true) - $stepStartedAt) * 1000,
                2
            )
        ])
    );

    unset(
        $dataForm['credit_card_number'],
        $dataForm['credit_card_owner'],
        $dataForm['credit_card_expiration'],
        $dataForm['credit_card_ccv']
    );

    try {

        asaas_onboarding_mark_creation_failure(
            $conn_pdo,
            (int) $attempt['id'],
            $subscriptionRequestStarted,
            'ONBOARDING_PROCESSING_FAILED'
        );

    } catch (Throwable $persistenceException) {

        logAsaasOnboarding(
            'ERROR',
            'Falha ao persistir erro interno da tentativa',
            array_merge($logContext, [
                'step' => 'persist_processing_failure',
                'exception' => get_class($persistenceException),
                'error_code' => $persistenceException->getCode(),
                'file' => basename($persistenceException->getFile()),
                'line' => $persistenceException->getLine(),
                'failure_persistence_failed' => true
            ])
        );

        respondWithPendingAttempt($attempt);
    }

    if ($subscriptionRequestStarted) {

        logAsaasOnboarding(
            'WARNING',
            'Operação financeira iniciada. Aguardando conciliação',
            array_merge($logContext, [
                'step' => $currentStep,
                'ambiguous' => true
            ])
        );

        respondWithPendingAttempt($attempt);
    }

    respondWithError(
        'Não foi possível concluir a contratação. Tente novamente.',
        502,
        $correlationId
    );
}

/**
 * ==========================================================
 * FINALIZAÇÃO DA REQUISIÇÃO
 * ==========================================================
 */

logAsaasOnboarding(
    'INFO',
    'Processo de contratação encaminhado com sucesso',
    array_merge($logContext, [
        'step' => 'finished',
        'duration_ms' => round(
            (microtime(true) - $requestStartedAt) * 1000,
            2
        )
    ])
);

echo json_encode([
    'status' => 200,
    'attempt_token' => $attempt['resume_token'],
    'redirect' => $redirectUrl
], JSON_UNESCAPED_UNICODE);
