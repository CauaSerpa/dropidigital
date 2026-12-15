<?php

function salesNotificationAdminMasterUserId(): int
{
    $adminMasterUserId = 1;

    return $adminMasterUserId;
}

function salesNotificationPaymentLabel(?string $billingType): ?string
{
    $billingType = strtoupper(trim((string) $billingType));

    if ($billingType === 'CREDIT_CARD') {
        return 'Cartão de crédito';
    }

    if ($billingType === 'PIX') {
        return 'Pix';
    }

    return null;
}

function salesNotificationCycleLabel(?string $cycle): ?string
{
    $cycle = strtoupper(trim((string) $cycle));

    if ($cycle === 'MONTHLY') {
        return 'Mensal';
    }

    if (in_array($cycle, ['YEARLY', 'ANNUAL'], true)) {
        return 'Anual';
    }

    return null;
}

function salesNotificationSend(PDO $pdo, string $subject, string $intro, array $details): bool
{
    $adminMasterUserId = salesNotificationAdminMasterUserId();
    $adminStmt = $pdo->prepare('SELECT name, email FROM tb_users WHERE id = :id LIMIT 1');
    $adminStmt->execute([':id' => $adminMasterUserId]);
    $admin = $adminStmt->fetch(PDO::FETCH_ASSOC);

    if (!$admin || !filter_var((string) $admin['email'], FILTER_VALIDATE_EMAIL)) {
        error_log('[SALES_NOTIFICATION] Admin master inexistente ou sem e-mail válido. admin_user_id=' . $adminMasterUserId);
        return false;
    }

    $smtpHost = (string) ($_ENV['SMTP_HOST'] ?? '');
    $smtpUsername = (string) ($_ENV['SMTP_USERNAME'] ?? '');
    $smtpPassword = (string) ($_ENV['SMTP_PASSWORD'] ?? '');
    $smtpSecure = (string) ($_ENV['SMTP_SECURE'] ?? '');
    $smtpPort = (int) ($_ENV['SMTP_PORT'] ?? 0);

    if ($smtpHost === '' || $smtpUsername === '' || $smtpPassword === '' || $smtpPort < 1) {
        error_log('[SALES_NOTIFICATION] Configuração SMTP incompleta.');
        return false;
    }

    $htmlRows = '';
    $textRows = [];
    foreach ($details as $label => $value) {
        if ($value === null || $value === '') {
            continue;
        }

        $safeLabel = htmlspecialchars((string) $label, ENT_QUOTES, 'UTF-8');
        $safeValue = htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $htmlRows .= '<tr><td style="padding:6px 12px 6px 0;font-weight:600;vertical-align:top;">'
            . $safeLabel
            . ':</td><td style="padding:6px 0;">'
            . $safeValue
            . '</td></tr>';
        $textRows[] = $label . ': ' . $value;
    }

    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->CharSet = 'UTF-8';
        $mail->isSMTP();
        $mail->Host = $smtpHost;
        $mail->SMTPAuth = true;
        $mail->Username = $smtpUsername;
        $mail->Password = $smtpPassword;
        $mail->SMTPSecure = $smtpSecure;
        $mail->Port = $smtpPort;
        $mail->Timeout = 20;
        $mail->setFrom('no-reply@dropidigital.com.br', 'Não Responda');
        $mail->addAddress((string) $admin['email'], (string) $admin['name']);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = '<p>Olá ' . htmlspecialchars((string) $admin['name'], ENT_QUOTES, 'UTF-8') . ',</p>'
            . '<p>' . htmlspecialchars($intro, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<table role="presentation" cellspacing="0" cellpadding="0" style="border-collapse:collapse;">'
            . $htmlRows
            . '</table>';
        $mail->AltBody = 'Olá ' . $admin['name'] . ",\n\n" . $intro . "\n\n" . implode("\n", $textRows);
        $mail->send();

        return true;
    } catch (Throwable $exception) {
        error_log('[SALES_NOTIFICATION] Falha no envio. exception=' . get_class($exception));
        return false;
    }
}

function salesNotificationSendService(PDO $pdo, int $orderId, int $customerUserId): bool
{
    try {
        $stmt = $pdo->prepare(
            "SELECT purchase_order.id AS order_id,
                    shop.name AS shop_name,
                    customer.name AS customer_name,
                    customer.email AS customer_email,
                    payment.value,
                    payment.billing_type,
                    MAX(CASE WHEN order_request.id = first_request.primary_request_id
                        THEN COALESCE(service.name, 'Serviço indisponível') END) AS primary_service,
                    GROUP_CONCAT(CASE WHEN order_request.id <> first_request.primary_request_id
                        THEN COALESCE(service.name, 'Serviço indisponível') END
                        ORDER BY order_request.id SEPARATOR ', ') AS additional_services
             FROM tb_orders purchase_order
             INNER JOIN tb_shop shop ON shop.id = purchase_order.shop_id
             INNER JOIN tb_users customer ON customer.id = :customer_user_id
             INNER JOIN tb_payments payment ON payment.id = (
                 SELECT MAX(latest_payment.id)
                 FROM tb_payments latest_payment
                 WHERE latest_payment.order_id = purchase_order.id
                   AND latest_payment.shop_id = purchase_order.shop_id
                   AND latest_payment.cycle = 'SERVICE'
             )
             INNER JOIN (
                 SELECT order_id, MIN(id) AS primary_request_id
                 FROM tb_order_requests
                 GROUP BY order_id
             ) first_request ON first_request.order_id = purchase_order.id
             INNER JOIN tb_order_requests order_request ON order_request.order_id = purchase_order.id
             LEFT JOIN tb_services service ON service.id = order_request.request_id
             WHERE purchase_order.id = :order_id
               AND UPPER(payment.status) IN ('CONFIRMED', 'RECEIVED')
               AND EXISTS (
                   SELECT 1 FROM tb_shop_users shop_user
                   WHERE shop_user.shop_id = purchase_order.shop_id
                     AND shop_user.user_id = :membership_user_id
               )
             GROUP BY purchase_order.id, shop.name, customer.name, customer.email,
                      payment.value, payment.billing_type
             LIMIT 1"
        );
        $stmt->execute([
            ':customer_user_id' => $customerUserId,
            ':order_id' => $orderId,
            ':membership_user_id' => $customerUserId
        ]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$sale) {
            error_log('[SALES_NOTIFICATION] Dados da compra de serviço não encontrados. order_id=' . $orderId);
            return false;
        }

        return salesNotificationSend($pdo, 'Nova compra de serviço confirmada',
            'Uma nova compra de serviço foi confirmada na Dropi Digital.', [
                'Loja' => $sale['shop_name'],
                'Cliente' => $sale['customer_name'],
                'E-mail do cliente' => $sale['customer_email'],
                'Pedido' => '#' . $sale['order_id'],
                'Serviço' => $sale['primary_service'],
                'Adicionais' => $sale['additional_services'],
                'Pagamento' => salesNotificationPaymentLabel($sale['billing_type']),
                'Valor' => 'R$ ' . number_format((float) $sale['value'], 2, ',', '.'),
                'Data' => date('d/m/Y H:i:s')
            ]);
    } catch (Throwable $exception) {
        error_log('[SALES_NOTIFICATION] Falha ao preparar alerta de serviço. order_id=' . $orderId
            . ' exception=' . get_class($exception));
        return false;
    }
}

function salesNotificationSendSubscription(PDO $pdo, int $subscriptionId, int $customerUserId): bool
{
    try {
        $stmt = $pdo->prepare(
            "SELECT subscription.value, subscription.billing_type, subscription.cycle,
                    shop.name AS shop_name, customer.name AS customer_name,
                    customer.email AS customer_email, plan.name AS plan_name
             FROM tb_subscriptions subscription
             INNER JOIN tb_shop shop ON shop.id = subscription.shop_id
             INNER JOIN tb_users customer ON customer.id = :customer_user_id
             LEFT JOIN tb_plans_interval plan_interval ON plan_interval.id = subscription.plan_id
             LEFT JOIN tb_plans plan ON plan.id = plan_interval.plan_id
             WHERE subscription.id = :subscription_id
               AND subscription.status = 'RECEIVED'
               AND EXISTS (
                   SELECT 1 FROM tb_shop_users shop_user
                   WHERE shop_user.shop_id = subscription.shop_id
                     AND shop_user.user_id = :membership_user_id
               )
             LIMIT 1"
        );
        $stmt->execute([
            ':customer_user_id' => $customerUserId,
            ':subscription_id' => $subscriptionId,
            ':membership_user_id' => $customerUserId
        ]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$sale) {
            error_log('[SALES_NOTIFICATION] Dados da assinatura não encontrados. subscription_id=' . $subscriptionId);
            return false;
        }

        return salesNotificationSend($pdo, 'Nova assinatura confirmada',
            'Uma nova assinatura foi confirmada na Dropi Digital.', [
                'Loja' => $sale['shop_name'],
                'Cliente' => $sale['customer_name'],
                'E-mail do cliente' => $sale['customer_email'],
                'Plano' => $sale['plan_name'],
                'Periodicidade' => salesNotificationCycleLabel($sale['cycle']),
                'Pagamento' => salesNotificationPaymentLabel($sale['billing_type']),
                'Valor' => 'R$ ' . number_format((float) $sale['value'], 2, ',', '.'),
                'Data' => date('d/m/Y H:i:s')
            ]);
    } catch (Throwable $exception) {
        error_log('[SALES_NOTIFICATION] Falha ao preparar alerta de assinatura. subscription_id=' . $subscriptionId
            . ' exception=' . get_class($exception));
        return false;
    }
}
