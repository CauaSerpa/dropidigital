<?php
include_once('../../config.php');
require_once __DIR__ . '/service_checkout.php';
require_once __DIR__ . '/sales_notification.php';
require_once __DIR__ . '/asaas/criar_cliente.php';

// Acessa as variáveis de ambiente
$config['asaas_api_url'] = $asaas_url;
$config['asaas_api_key'] = $asaas_key;

function serviceCheckoutResolveClientIp(): ?string
{
    $candidates = [];

    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $candidates[] = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
    }

    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        foreach (explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']) as $forwardedIp) {
            $candidates[] = trim($forwardedIp);
        }
    }

    if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
        $candidates[] = trim((string) $_SERVER['HTTP_X_REAL_IP']);
    }

    $candidates[] = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

    foreach ($candidates as $candidate) {
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP)) {
            return $candidate;
        }
    }

    return null;
}

//Decodificando base64 e passando para $dataForm
$dataForm = [];
parse_str(base64_decode($_POST['params']), $dataForm);

$dataForm['order_id'] = $_POST["order_id"];

if (serviceCheckoutIsServicePurchase($dataForm)) {
    $context = serviceCheckoutAuthenticatedContext($conn_pdo);
    serviceCheckoutValidateCsrf($dataForm);
    $cart = serviceCheckoutBuildCart($conn_pdo, $dataForm);

    $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
    $checkoutToken = (string) ($dataForm['checkout_token'] ?? '');
    $sessionOrder = $_SESSION['service_checkout_orders'][$checkoutToken] ?? null;
    if (
        !$orderId
        || !is_array($sessionOrder)
        || (int) ($sessionOrder['order_id'] ?? 0) !== (int) $orderId
        || (int) ($sessionOrder['shop_id'] ?? 0) !== $context['shop_id']
        || (int) ($sessionOrder['primary_id'] ?? 0) !== $cart['primary_id']
    ) {
        serviceCheckoutJson(422, ['status' => 422, 'message' => 'Pedido inválido ou expirado.']);
    }

    $orderStmt = $conn_pdo->prepare(
        'SELECT id FROM tb_orders WHERE id = :id AND shop_id = :shop_id LIMIT 1'
    );
    $orderStmt->execute([':id' => $orderId, ':shop_id' => $context['shop_id']]);
    if (!$orderStmt->fetchColumn()) {
        serviceCheckoutJson(404, ['status' => 404, 'message' => 'Pedido não encontrado.']);
    }

    $requestStmt = $conn_pdo->prepare(
        'SELECT request_id FROM tb_order_requests WHERE order_id = :order_id ORDER BY request_id'
    );
    $requestStmt->execute([':order_id' => $orderId]);
    $storedIds = array_map('intval', $requestStmt->fetchAll(PDO::FETCH_COLUMN));
    $cartIds = array_map(static function ($item) {
        return (int) $item['id'];
    }, $cart['items']);
    sort($cartIds);
    if ($storedIds !== $cartIds) {
        serviceCheckoutJson(409, ['status' => 409, 'message' => 'Os itens do pedido foram alterados.']);
    }

    $method = (string) ($_POST['method'] ?? '');
    if (!in_array($method, ['creditCard', 'pix'], true)) {
        serviceCheckoutJson(422, ['status' => 422, 'message' => 'Método de pagamento inválido.']);
    }

    $existingStmt = $conn_pdo->prepare(
        "SELECT payment_id, status FROM tb_payments
         WHERE order_id = :order_id AND shop_id = :shop_id
         ORDER BY id DESC LIMIT 1"
    );
    $existingStmt->execute([':order_id' => $orderId, ':shop_id' => $context['shop_id']]);
    $existingPayment = $existingStmt->fetch(PDO::FETCH_ASSOC);
    if ($existingPayment) {
        serviceCheckoutJson(200, [
            'status' => 200,
            'code' => $existingPayment['payment_id'],
            'payment_status' => $existingPayment['status'],
            'approved' => serviceCheckoutApprovedStatus((string) $existingPayment['status'])
        ]);
    }

    $invoiceStmt = $conn_pdo->prepare(
        'SELECT customer_id, name, email, phone, docType, docNumber, cep, endereco, numero, complemento, bairro, cidade, estado
         FROM tb_invoice_info WHERE shop_id = :shop_id LIMIT 1'
    );
    $invoiceStmt->execute([':shop_id' => $context['shop_id']]);
    $invoice = $invoiceStmt->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) {
        serviceCheckoutJson(422, ['status' => 422, 'message' => 'Preencha os dados de faturamento antes de continuar.']);
    }

    $dataForm = array_merge($dataForm, [
        'shop_id' => $context['shop_id'],
        'order_id' => (int) $orderId,
        'value' => $cart['total'],
        'name' => $invoice['name'],
        'email' => $invoice['email'],
        'mobilePhone' => $invoice['phone'],
        'docType' => $invoice['docType'],
        'docNumber' => $invoice['docNumber'],
        'postalCode' => $invoice['cep'],
        'address' => $invoice['endereco'],
        'addressNumber' => $invoice['numero'],
        'complement' => $invoice['complemento'],
        'province' => $invoice['bairro'],
        'city' => $invoice['cidade'],
        'state' => $invoice['estado']
    ]);

    $installmentCount = 1;
    $cardNumber = null;
    $cardCcv = null;
    $expiryMonth = null;
    $expiryYear = null;
    $cardHolderName = null;
    $holderCpfCnpj = null;
    $holderPostalCode = null;
    $holderPhone = null;
    $remoteIp = null;

    if ($method === 'creditCard') {
        $installmentParts = explode('|', (string) ($dataForm['installment'] ?? '1'));
        $installmentCount = (int) ($installmentParts[0] ?? 1);
        if ($installmentCount < 1 || $installmentCount > 12) {
            serviceCheckoutJson(422, ['status' => 422, 'message' => 'Parcelamento inválido.']);
        }

        $cardNumber = preg_replace('/\D+/', '', (string) ($dataForm['credit_card_number'] ?? ''));
        $expirationDigits = preg_replace('/\D+/', '', (string) ($dataForm['credit_card_expiration'] ?? ''));
        $cardCcv = preg_replace('/\D+/', '', (string) ($dataForm['credit_card_ccv'] ?? ''));
        $cardHolderName = trim((string) ($dataForm['credit_card_owner'] ?? ''));

        if (strlen($expirationDigits) === 4) {
            $expiryMonth = substr($expirationDigits, 0, 2);
            $expiryYear = '20' . substr($expirationDigits, 2, 2);
        } elseif (strlen($expirationDigits) === 6) {
            $expiryMonth = substr($expirationDigits, 0, 2);
            $expiryYear = substr($expirationDigits, 2, 4);
        }

        if (
            strlen($cardNumber) < 12
            || strlen($cardNumber) > 19
            || $expiryMonth === null
            || (int) $expiryMonth < 1
            || (int) $expiryMonth > 12
            || !in_array(strlen($cardCcv), [3, 4], true)
            || $cardHolderName === ''
        ) {
            serviceCheckoutJson(422, ['status' => 422, 'message' => 'Dados do cartão inválidos.']);
        }

        $holderCpfCnpj = preg_replace('/\D+/', '', (string) $invoice['docNumber']);
        $holderPostalCode = preg_replace('/\D+/', '', (string) $invoice['cep']);
        $holderPhone = preg_replace('/\D+/', '', (string) $invoice['phone']);
        $remoteIp = serviceCheckoutResolveClientIp();

        if ($remoteIp === null) {
            serviceCheckoutJson(422, ['status' => 422, 'message' => 'Não foi possível identificar o IP do dispositivo.']);
        }

        $dataForm['credit_card_number'] = $cardNumber;
        $dataForm['credit_card_expiration'] = $expiryMonth . '/' . $expiryYear;
        $dataForm['credit_card_ccv'] = $cardCcv;
        $dataForm['docNumber'] = $holderCpfCnpj;
        $dataForm['postalCode'] = $holderPostalCode;
        $dataForm['mobilePhone'] = $holderPhone;
    }

    $paymentStep = 'validate_customer';

    try {
        if ($method === 'creditCard' && !empty($invoice['customer_id'])) {
            try {
                $customerCheck = asaas_api_request(
                    'GET',
                    'customers/' . rawurlencode((string) $invoice['customer_id']),
                    $config
                );
                $checkedCustomer = $customerCheck['body'];
                if (
                    ($checkedCustomer['object'] ?? '') !== 'customer'
                    || ($checkedCustomer['id'] ?? '') !== (string) $invoice['customer_id']
                ) {
                    throw new AsaasApiException(
                        'Stored Asaas customer response is incomplete.',
                        (int) ($customerCheck['http_status'] ?? 0),
                        true
                    );
                }
            } catch (AsaasApiException $exception) {
                $providerCodes = array_column($exception->getProviderErrors(), 'code');
                $customerDoesNotExist = $exception->getHttpStatus() === 404
                    || in_array('invalid_customer', $providerCodes, true);

                if (!$customerDoesNotExist) {
                    throw $exception;
                }

                $clearCustomer = $conn_pdo->prepare(
                    'UPDATE tb_invoice_info
                     SET customer_id = NULL
                     WHERE shop_id = :shop_id AND customer_id = :customer_id'
                );
                $clearCustomer->execute([
                    ':shop_id' => $context['shop_id'],
                    ':customer_id' => $invoice['customer_id']
                ]);
                $invoice['customer_id'] = null;

                error_log('[SERVICE_CHECKOUT_ASAAS] Customer salvo não existe na conta configurada; será recriado.');
            }
        }

        $paymentStep = 'create_or_reuse_customer';
        $customerId = asaas_CriarCliente($dataForm, $config, ['throw_on_error' => true]);
        $externalReference = 'service-order-' . $orderId;
        $paymentStep = 'lookup_payment';
        $lookup = asaas_api_request(
            'GET',
            'payments?externalReference=' . rawurlencode($externalReference),
            $config
        );
        $gatewayPayment = $lookup['body']['data'][0] ?? null;

        if (!is_array($gatewayPayment)) {
            $payload = [
                'customer' => $customerId,
                'billingType' => $method === 'pix' ? 'PIX' : 'CREDIT_CARD',
                'dueDate' => date('Y-m-d'),
                'value' => $cart['total'],
                'description' => 'Serviços Drop Digital - pedido ' . $orderId,
                'externalReference' => $externalReference
            ];

            if ($method === 'creditCard') {
                if ($installmentCount > 1) {
                    unset($payload['value']);
                    $payload['installmentCount'] = $installmentCount;
                    $payload['totalValue'] = $cart['total'];
                }
                $payload['creditCard'] = [
                    'holderName' => $cardHolderName,
                    'number' => $cardNumber,
                    'expiryMonth' => $expiryMonth,
                    'expiryYear' => $expiryYear,
                    'ccv' => $cardCcv
                ];
                $payload['creditCardHolderInfo'] = [
                    'name' => $invoice['name'],
                    'email' => $invoice['email'],
                    'cpfCnpj' => $holderCpfCnpj,
                    'postalCode' => $holderPostalCode,
                    'addressNumber' => (string) $invoice['numero'],
                    'phone' => $holderPhone
                ];
                $payload['remoteIp'] = $remoteIp;
            }

            $paymentStep = 'create_payment';
            $createResponse = asaas_api_request('POST', 'payments', $config, $payload);
            $gatewayPayment = $createResponse['body'];
        }

        if (($gatewayPayment['object'] ?? '') !== 'payment' || empty($gatewayPayment['id'])) {
            throw new AsaasApiException('Asaas payment response is incomplete.', 0, true);
        }

        $paymentId = (string) $gatewayPayment['id'];
        $paymentStatus = strtoupper((string) ($gatewayPayment['status'] ?? 'PENDING'));
        $pixData = null;
        if ($method === 'pix') {
            $qrResponse = asaas_api_request('GET', 'payments/' . rawurlencode($paymentId) . '/pixQrCode', $config);
            $pixData = $qrResponse['body'];
            if (empty($pixData['encodedImage']) || empty($pixData['payload'])) {
                throw new AsaasApiException('Asaas Pix response is incomplete.', 0, true);
            }
        }

        $startDateTimestamp = strtotime((string) ($gatewayPayment['dateCreated'] ?? ''));
        $startDate = $startDateTimestamp === false
            ? date('Y-m-d H:i:s')
            : date('Y-m-d H:i:s', $startDateTimestamp);

        $paymentStep = 'persist_payment';
        $insertStmt = $conn_pdo->prepare(
            'INSERT INTO tb_payments
             (shop_id, order_id, customer_id, payment_id, value, installmentCount, installmentValue,
              billing_type, status, start_date, due_date, cycle, pix_expirationDate, pix_encodedImage,
              pix_payload, credit_card_number, credit_card_flag)
             VALUES
             (:shop_id, :order_id, :customer_id, :payment_id, :value, :installment_count, :installment_value,
              :billing_type, :status, :start_date, :due_date, :cycle, :pix_expiration_date, :pix_encoded_image,
              :pix_payload, :credit_card_number, :credit_card_flag)'
        );
        $insertStmt->execute([
            ':shop_id' => $context['shop_id'],
            ':order_id' => $orderId,
            ':customer_id' => $customerId,
            ':payment_id' => $paymentId,
            ':value' => number_format($cart['total'], 2, '.', ''),
            ':installment_count' => $installmentCount,
            ':installment_value' => number_format($cart['total'] / $installmentCount, 2, '.', ''),
            ':billing_type' => $method === 'pix' ? 'PIX' : 'CREDIT_CARD',
            ':status' => $paymentStatus,
            ':start_date' => $startDate,
            ':due_date' => $gatewayPayment['dueDate'] ?? date('Y-m-d'),
            ':cycle' => 'SERVICE',
            ':pix_expiration_date' => $pixData['expirationDate'] ?? null,
            ':pix_encoded_image' => $pixData['encodedImage'] ?? null,
            ':pix_payload' => $pixData['payload'] ?? null,
            ':credit_card_number' => $gatewayPayment['creditCard']['creditCardNumber'] ?? null,
            ':credit_card_flag' => $gatewayPayment['creditCard']['creditCardBrand'] ?? null
        ]);

        $serviceConfirmedTransition = serviceCheckoutUpdateOrderStatus(
            $conn_pdo,
            (int) $orderId,
            $paymentStatus
        );
        if (serviceCheckoutApprovedStatus($paymentStatus)) {
            try {
                include_once __DIR__ . '/asaas/efetuou_compra.php';
                efetuouCompra($context['user_id']);
            } catch (Throwable $exception) {
                error_log('[SERVICE_CHECKOUT] Falha ao processar recompensa após pagamento aprovado.');
            }
        }
        if ($serviceConfirmedTransition) {
            salesNotificationSendService($conn_pdo, (int) $orderId, (int) $context['user_id']);
        }

        serviceCheckoutJson(200, [
            'status' => 200,
            'code' => $paymentId,
            'payment_status' => $paymentStatus,
            'approved' => serviceCheckoutApprovedStatus($paymentStatus)
        ]);
    } catch (Throwable $exception) {
        $diagnostic = [
            'step' => $paymentStep,
            'exception' => get_class($exception),
            'message' => $exception->getMessage(),
            'asaas_http_status' => null,
            'asaas_ambiguous' => null,
            'provider_error_codes' => [],
            'url_base' => parse_url((string) $config['asaas_api_url'], PHP_URL_HOST),
            'billing_type' => $method === 'creditCard' ? 'CREDIT_CARD' : 'PIX',
            'customer_fingerprint' => isset($customerId)
                ? substr(hash('sha256', (string) $customerId), 0, 12)
                : null,
            'value' => $cart['total'],
            'installment_count' => $installmentCount,
            'total_value' => $installmentCount > 1 ? $cart['total'] : null,
            'remote_ip_present' => $remoteIp !== null
        ];

        if ($exception instanceof AsaasApiException) {
            $diagnostic['asaas_http_status'] = $exception->getHttpStatus();
            $diagnostic['asaas_ambiguous'] = $exception->isAmbiguous();
            $diagnostic['provider_error_codes'] = array_column(
                $exception->getProviderErrors(),
                'code'
            );
        }

        error_log(
            '[SERVICE_CHECKOUT_ASAAS] ' . json_encode(
                $diagnostic,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            )
        );
        serviceCheckoutJson(502, [
            'status' => 502,
            'message' => 'Não foi possível processar o pagamento. Tente novamente.',
            'diagnostic' => $diagnostic
        ]);
    }
}

makeDonation($dataForm, $config);

$response = array(
    'status' => 200,
    'message' => 'Requisição processada com sucesso.'
);

return json_encode($response);

function makeDonation($dataForm, $config){

    if(isset($_POST)) {

        // Iniciando variavel "$subscription_id"
        $payment_id = null;

        $subscription = false;

        // Pegar o valor da assinatura
        $selectedServices = $dataForm['selectedServices'];

        // Decodificar os dados JSON para um array PHP
        $servicesArray = json_decode($selectedServices, true);

        // Verificar se $_POST['selectedServices'] está definido e é um array
        if (isset($dataForm['selectedServices']) && is_array($servicesArray)) {
            // Iterar sobre os itens e obter os IDs dos itens selecionados
            foreach ($servicesArray as $service) {
                if ($service['type'] === 'subscrition') {
                    $subscriptionPrice = $service['value'];
                }
            }
        }

        if (@$subscriptionPrice !== null) {
            $dataForm['value'] = $dataForm['value'] - $subscriptionPrice;
        }

        include_once('./asaas/criar_cliente.php');
        include_once('./asaas/cobranca_cartao.php');
        include_once('./asaas/cobranca_cartao_ready_site.php');
        include_once('./asaas/assinatura_cartao.php');
        include_once('./asaas/assinatura_cartao_ready_site.php');
        include_once('./asaas/cobranca_pix.php');
        include_once('./asaas/qr_code.php');
        include_once('./asaas/cancelar_antigas_cobrancas.php');
        include_once('./asaas/efetuou_compra.php');

        switch($_POST["method"]) {
            case 'creditCard':
                $customer_id = asaas_CriarCliente($dataForm, $config);
                if (!empty($dataForm['cycle'])) {
                    if ($dataForm['cycle'] == "recurrent") {
                        $payment_id = asaas_CriarCobrancaCartaoReadySite($customer_id, $dataForm, $config);
                        $dataForm['value'] = $dataForm['ready_site_original_price'];
                        $dataForm["period"] = "MONTHLY";
                        $dataForm['nextDueDate'] = true;
                        asaas_CriarAssinaturaCartaoReadySite($customer_id, $dataForm, $config);
                    } else {
                        $payment_id = asaas_CriarCobrancaCartao($customer_id, $dataForm, $config);
                    }
                } else {
                    $payment_id = asaas_CriarCobrancaCartao($customer_id, $dataForm, $config);
                }
                if (isset($subscriptionPrice)) {
                    if ($subscriptionPrice !== null) {
                        $dataForm['value'] = $subscriptionPrice;
    
                        if ($dataForm['plan_period'] == "monthly") {
                            $dataForm["period"] = "MONTHLY";
                        } else {
                            $dataForm["period"] = "YEARLY";
                        }
    
                        $subs_payment_id = asaas_CriarAssinaturaCartao($customer_id, $dataForm, $config);
                        asaas_CancelarAntigasAssinaturas($dataForm, $subs_payment_id, $config);
                    }
                }
                efetuouCompra();
                echo json_encode(["status"=>200, "code"=>$payment_id, "id"=>$customer_id]);
                break;
            case 'pix':
                $customer_id = asaas_CriarCliente($dataForm, $config);
                $payment_id = asaas_CriarCobrancaPix($customer_id, $dataForm, $config);
                asaas_ObterQRCodePix($subscription, $payment_id, $config);
                efetuouCompra();
                echo json_encode(["status"=>200, "code"=>$payment_id, "id"=>$customer_id]);
                break;
            default:
                echo json_encode(['status' => 404, 'message' => 'Método de pagamento inválido!']);
                break;
        }
    
    }
}
