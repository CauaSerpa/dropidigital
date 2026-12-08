
<?php

class AsaasApiException extends RuntimeException
{
    private $httpStatus;
    private $ambiguous;
    private $providerErrors;

    public function __construct(
        string $message,
        int $httpStatus = 0,
        bool $ambiguous = false,
        array $providerErrors = []
    ) {
        parent::__construct($message, $httpStatus);

        $this->httpStatus = $httpStatus;
        $this->ambiguous = $ambiguous;
        $this->providerErrors = $providerErrors;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function isAmbiguous(): bool
    {
        return $this->ambiguous;
    }

    public function getProviderErrors(): array
    {
        return $this->providerErrors;
    }
}

/**
 * ==========================================================
 * LOGS DO CLIENTE HTTP ASAAS
 * ==========================================================
 */

function asaas_api_log(
    string $level,
    string $message,
    array $context = []
): void {

    $allowedFields = [
        'method',
        'endpoint',
        'host',
        'http_status',
        'curl_errno',
        'duration_ms',
        'ambiguous',
        'provider_errors'
    ];

    $safeContext = array_intersect_key(
        $context,
        array_flip($allowedFields)
    );

    error_log(
        '[ASAAS_API] ' . json_encode([
            'timestamp' => date('Y-m-d H:i:s'),
            'level' => strtoupper($level),
            'message' => $message,
            'context' => $safeContext
        ],
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_INVALID_UTF8_SUBSTITUTE
        )
    );
}

/**
 * ==========================================================
 * EXTRAÇÃO SEGURA DOS ERROS DO ASAAS
 * ==========================================================
 *
 * Não registrar o corpo bruto da resposta, pois pode conter
 * informações pessoais ou dados financeiros.
 *
 */

function asaas_api_extract_errors(string $response): array
{
    $body = json_decode($response, true);

    if (
        !is_array($body)
        || empty($body['errors'])
        || !is_array($body['errors'])
    ) {
        return [];
    }

    $errors = [];

    foreach (array_slice($body['errors'], 0, 10) as $error) {

        if (!is_array($error)) {
            continue;
        }

        $code = $error['code'] ?? 'unknown_error';

        if (
            !is_string($code)
            || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $code)
        ) {
            $code = 'unknown_error';
        }

        // Registra somente o código estruturado do erro.
        // A descrição original pode conter dados pessoais.

        $errors[] = [
            'code' => $code
        ];
    }

    return $errors;
}

/**
 * ==========================================================
 * CLIENTE HTTP ASAAS
 * ==========================================================
 */

function asaas_api_request(
    string $method,
    string $path,
    array $config,
    ?array $payload = null
): array {

    $startedAt = microtime(true);

    /**
     * ------------------------------------------------------
     * VALIDAÇÃO DO CURL
     * ------------------------------------------------------
     */

    if (!function_exists('curl_init')) {

        asaas_api_log(
            'ERROR',
            'Extensão cURL indisponível'
        );

        throw new AsaasApiException(
            'Asaas HTTP client is unavailable.',
            0,
            false
        );
    }

    /**
     * ------------------------------------------------------
     * VALIDAÇÃO DA CONFIGURAÇÃO
     * ------------------------------------------------------
     */

    $baseUrl = trim(
        (string) ($config['asaas_api_url'] ?? '')
    );

    $apiKey = trim(
        (string) ($config['asaas_api_key'] ?? '')
    );

    $parts = parse_url($baseUrl);

    $allowedHosts = [
        'api.asaas.com',
        'api-sandbox.asaas.com'
    ];

    if (
        !$parts
        || ($parts['scheme'] ?? '') !== 'https'
        || !in_array(
            strtolower((string) ($parts['host'] ?? '')),
            $allowedHosts,
            true
        )
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
        || !in_array(
            rtrim((string) ($parts['path'] ?? ''), '/'),
            ['', '/v3'],
            true
        )
        || $apiKey === ''
        || $path === ''
        || strpos($path, '..') !== false
    ) {

        asaas_api_log(
            'ERROR',
            'Configuração da API Asaas inválida'
        );

        throw new AsaasApiException(
            'Asaas configuration is invalid.',
            0,
            false
        );
    }

    /**
     * ------------------------------------------------------
     * PREPARAÇÃO DA REQUISIÇÃO
     * ------------------------------------------------------
     */

    $host = strtolower((string) $parts['host']);

    $method = strtoupper($method);

    $url = 'https://' . $host
        . '/v3/'
        . ltrim($path, '/');

    // Registra apenas a categoria do recurso,
    // sem IDs ou parâmetros presentes na URL.

    $endpoint = explode(
        '/',
        ltrim(explode('?', $path, 2)[0], '/')
    )[0];

    if (!preg_match('/^[a-zA-Z0-9_-]{1,50}$/D', $endpoint)) {
        $endpoint = 'unknown';
    }

    $logContext = [
        'method' => $method,
        'endpoint' => $endpoint,
        'host' => $host
    ];

    asaas_api_log(
        'INFO',
        'Iniciando requisição ao Asaas',
        $logContext
    );

    $curl = curl_init();

    if ($curl === false) {

        throw new AsaasApiException(
            'Asaas HTTP client could not be initialized.',
            0,
            false
        );
    }

    $options = [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,

        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,

        CURLOPT_CUSTOMREQUEST => $method,

        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: DropiDigital/1.0',
            'access_token: ' . $apiKey
        ]
    ];

    /**
     * ------------------------------------------------------
     * PREPARAÇÃO DO PAYLOAD
     * ------------------------------------------------------
     */

    if ($payload !== null) {

        // Diagnóstico exclusivo para criação de clientes.
        if (
            $host === 'api-sandbox.asaas.com'
            && $endpoint === 'customers'
            && $method === 'POST'
        ) {
            $payloadStructure = [];

            foreach ($payload as $key => $value) {

                $payloadStructure[$key] = [
                    'type' => gettype($value),
                    'empty' => $value === null || $value === '',
                    'length' => is_string($value)
                        ? mb_strlen($value)
                        : null
                ];
            }

            error_log(
                '[ASAAS_PAYLOAD_STRUCTURE] ' . json_encode(
                    [
                        'is_list' => array_is_list($payload),
                        'fields' => $payloadStructure
                    ],
                    JSON_UNESCAPED_UNICODE |
                    JSON_INVALID_UTF8_SUBSTITUTE
                )
            );
        }

        try {

            $options[CURLOPT_POSTFIELDS] = json_encode(
                $payload,
                JSON_THROW_ON_ERROR
            );

        } catch (JsonException $exception) {

            curl_close($curl);

            asaas_api_log(
                'ERROR',
                'Falha ao codificar requisição',
                $logContext
            );

            throw new AsaasApiException(
                'Asaas request could not be encoded.',
                0,
                false
            );
        }
    }

    /**
     * ------------------------------------------------------
     * EXECUÇÃO DA REQUISIÇÃO
     * ------------------------------------------------------
     */

    if (!curl_setopt_array($curl, $options)) {

        curl_close($curl);

        asaas_api_log(
            'ERROR',
            'Falha ao configurar cliente HTTP',
            $logContext
        );

        throw new AsaasApiException(
            'Asaas HTTP client configuration failed.',
            0,
            false
        );
    }

    $response = curl_exec($curl);

    $httpStatus = (int) curl_getinfo(
        $curl,
        CURLINFO_HTTP_CODE
    );

    $curlErrno = curl_errno($curl);

    $duration = round(
        (microtime(true) - $startedAt) * 1000,
        2
    );

    curl_close($curl);

    $logContext['http_status'] = $httpStatus;
    $logContext['duration_ms'] = $duration;

    /**
     * ------------------------------------------------------
     * FALHA DE COMUNICAÇÃO
     * ------------------------------------------------------
     */

    if ($response === false) {

        $logContext['curl_errno'] = $curlErrno;
        $logContext['ambiguous'] = true;

        asaas_api_log(
            'ERROR',
            'Falha de comunicação HTTP com Asaas',
            $logContext
        );

        throw new AsaasApiException(
            'Asaas request outcome is unknown.',
            0,
            true
        );
    }

    /**
     * ------------------------------------------------------
     * ERRO RETORNADO PELA API
     * ------------------------------------------------------
     */

    if ($httpStatus < 200 || $httpStatus >= 300) {

        $ambiguous =
            $httpStatus === 408
            || $httpStatus >= 500;

        $providerErrors = asaas_api_extract_errors(
            $response
        );

        /**
         * DEBUG TEMPORÁRIO - EXCLUSIVO PARA SANDBOX
         *
         * Remover após solucionar o erro invalid_object.
         */

        if (
            $host === 'api-sandbox.asaas.com'
            && $endpoint === 'customers'
            && $method === 'POST'
            && $httpStatus === 400
        ) {
            $debugBody = json_decode($response, true);

            if (is_array($debugBody['errors'] ?? null)) {

                foreach ($debugBody['errors'] as $error) {

                    $description = (string) ($error['description'] ?? '');

                    // Ocultar valores enviados no payload.
                    foreach ($payload ?? [] as $value) {

                        if (is_string($value) && strlen($value) >= 3) {
                            $description = str_ireplace(
                                $value,
                                '[REDACTED]',
                                $description
                            );
                        }
                    }

                    // Ocultar possíveis documentos e telefones.
                    $description = preg_replace(
                        '/\b\d[\d.\-\/()\s]{7,}\d\b/',
                        '[REDACTED]',
                        $description
                    );

                    // Ocultar possíveis endereços de e-mail.
                    $description = preg_replace(
                        '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/',
                        '[REDACTED]',
                        $description
                    );

                    error_log(
                        '[ASAAS_DEBUG_ERROR] ' . json_encode([
                            'code' => $error['code'] ?? 'unknown',
                            'description' => substr($description, 0, 500)
                        ], JSON_UNESCAPED_UNICODE |
                        JSON_INVALID_UTF8_SUBSTITUTE)
                    );
                }
            }
        }

        $logContext['ambiguous'] = $ambiguous;
        $logContext['provider_errors'] = $providerErrors;

        asaas_api_log(
            'ERROR',
            'Requisição rejeitada pelo Asaas',
            $logContext
        );

        throw new AsaasApiException(
            'Asaas request failed.',
            $httpStatus,
            $ambiguous,
            $providerErrors
        );
    }

    /**
     * ------------------------------------------------------
     * DECODIFICAÇÃO DA RESPOSTA
     * ------------------------------------------------------
     */

    try {

        $body = json_decode(
            $response,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

    } catch (JsonException $exception) {

        asaas_api_log(
            'ERROR',
            'Resposta JSON inválida recebida do Asaas',
            $logContext
        );

        throw new AsaasApiException(
            'Asaas response could not be decoded.',
            $httpStatus,
            true
        );
    }

    if (!is_array($body)) {

        asaas_api_log(
            'ERROR',
            'Estrutura de resposta inesperada',
            $logContext
        );

        throw new AsaasApiException(
            'Asaas response has an invalid shape.',
            $httpStatus,
            true
        );
    }

    /**
     * ------------------------------------------------------
     * REQUISIÇÃO CONCLUÍDA
     * ------------------------------------------------------
     */

    asaas_api_log(
        'INFO',
        'Requisição ao Asaas concluída com sucesso',
        $logContext
    );

    return [
        'http_status' => $httpStatus,
        'body' => $body
    ];
}
