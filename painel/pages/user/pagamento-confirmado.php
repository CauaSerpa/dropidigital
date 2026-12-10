<?php
    if (isset($_GET['attempt'])) {
        $attemptToken = (string) $_GET['attempt'];
        if (!preg_match('/^[a-f0-9]{64}$/', $attemptToken)) {
            http_response_code(404);
            exit('Assinatura não encontrada.');
        }

        $confirmationStmt = $conn_pdo->prepare(
            'SELECT attempt.status AS attempt_status, attempt.plan_interval_id,
                    sub.id, sub.value, sub.billing_type, sub.cycle, sub.due_date, sub.status AS subscription_status,
                    plan.name AS plan_name, shop.onboarding_status, shop.onboarding_plan_interval_id
             FROM tb_subscription_attempts attempt
             INNER JOIN tb_shop shop
                 ON shop.id = attempt.shop_id
             INNER JOIN tb_shop_users su
                 ON su.shop_id = attempt.shop_id
                AND su.user_id = attempt.user_id
             INNER JOIN tb_subscriptions sub
                 ON sub.id = attempt.local_subscription_id
                AND sub.shop_id = attempt.shop_id
             INNER JOIN tb_plans_interval plan_interval
                 ON plan_interval.id = attempt.plan_interval_id
             INNER JOIN tb_plans plan
                 ON plan.id = plan_interval.plan_id
             WHERE attempt.resume_token = :resume_token
               AND attempt.shop_id = :shop_id
               AND attempt.user_id = :user_id
             LIMIT 1'
        );
        $confirmationStmt->execute([
            ':resume_token' => $attemptToken,
            ':shop_id' => (int) $id,
            ':user_id' => (int) $user_id
        ]);
        $confirmation = $confirmationStmt->fetch(PDO::FETCH_ASSOC);

        if (!$confirmation) {
            http_response_code(404);
            exit('Assinatura não encontrada.');
        }

        if (
            $confirmation['attempt_status'] !== 'ACTIVE'
            || $confirmation['subscription_status'] !== 'RECEIVED'
            || $confirmation['onboarding_status'] !== 'active'
            || (int) $confirmation['plan_interval_id'] !== (int) $confirmation['onboarding_plan_interval_id']
        ) {
            header('Location: ' . INCLUDE_PATH_DASHBOARD . 'pagamento?attempt=' . rawurlencode($attemptToken));
            return;
        }

        $cycleLabel = $confirmation['cycle'] === 'YEARLY' ? 'Anual' : 'Mensal';
        $paymentMethodLabel = $confirmation['billing_type'] === 'CREDIT_CARD' ? 'Cartão de crédito' : 'Pix Automático';
        ?>
        <div class="container py-4">
            <div class="card mx-auto" style="max-width: 760px;">
                <div class="card-body p-4 p-md-5 text-center">
                    <div class="text-success mb-3" aria-hidden="true">
                        <i class="bx bx-check-circle" style="font-size: 4rem;"></i>
                    </div>
                    <h1 class="h3">Pagamento confirmado!</h1>
                    <p class="mb-4">
                        Sua assinatura do plano
                        <strong><?php echo htmlspecialchars($confirmation['plan_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                        está ativa. Você já pode acessar sua loja.
                    </p>
                    <div class="border rounded p-3 text-start">
                        <div class="d-flex justify-content-between gap-3">
                            <span>Valor</span>
                            <strong>R$ <?php echo number_format((float) $confirmation['value'], 2, ',', '.'); ?></strong>
                        </div>
                        <div class="d-flex justify-content-between gap-3 mt-2">
                            <span>Periodicidade</span>
                            <strong><?php echo $cycleLabel; ?></strong>
                        </div>
                        <div class="d-flex justify-content-between gap-3 mt-2">
                            <span>Forma de pagamento</span>
                            <strong><?php echo $paymentMethodLabel; ?></strong>
                        </div>
                        <?php if (!empty($confirmation['due_date'])): ?>
                            <div class="d-flex justify-content-between gap-3 mt-2">
                                <span>Próximo pagamento</span>
                                <strong><?php echo htmlspecialchars(date('d/m/Y', strtotime($confirmation['due_date'])), ENT_QUOTES, 'UTF-8'); ?></strong>
                            </div>
                        <?php endif; ?>
                    </div>
                    <a href="<?php echo INCLUDE_PATH_DASHBOARD; ?>" class="btn btn-success mt-4">Ir ao painel</a>
                </div>
            </div>
        </div>
        <?php
        return;
    }

    $shop_id = $id;

    if (isset($_GET['s'])) {
        $subscription_id = $_GET['s'];
        
        $s = base64_decode($subscription_id);

        // Consulta SQL
        $sql = "SELECT * FROM tb_subscriptions WHERE subscription_id = :s AND shop_id = :shop_id";
    } else {
        $subscription_id = $_GET['p'];
        
        $p = base64_decode($subscription_id);

        // Consulta SQL
        $sql = "SELECT * FROM tb_payments WHERE payment_id = :p AND shop_id = :shop_id";
    }

    // Preparação da declaração PDO
    $stmt = $conn_pdo->prepare($sql);

    // Bind do valor do ID
    if (isset($_GET['s'])) {
        $stmt->bindParam(':s', $s);
    } else {
        $stmt->bindParam(':p', $p);
    }

    $stmt->bindParam(':shop_id', $id);

    // Execução da consulta
    $stmt->execute();

    // Obtenção do resultado
    $sub = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$sub) {
        http_response_code(404);
        $_SESSION['msgcad'] = 'A cobrança não pertence a esta loja ou não foi encontrada.';
        header('Location: ' . INCLUDE_PATH_DASHBOARD . 'historico-de-faturas');
        exit;
    }

    if (!isset($_GET['s']) && ($sub['cycle'] ?? '') === 'SERVICE') {
        if (!in_array((string) $sub['status'], ['CONFIRMED', 'RECEIVED'], true)) {
            header('Location: ' . INCLUDE_PATH_DASHBOARD . 'pagamento?p=' . rawurlencode($_GET['p']));
            return;
        }

        $itemsStmt = $conn_pdo->prepare(
            'SELECT service.name
             FROM tb_order_requests request
             INNER JOIN tb_services service ON service.id = request.request_id
             WHERE request.order_id = :order_id
             ORDER BY request.id'
        );
        $itemsStmt->execute([':order_id' => (int) $sub['order_id']]);
        $serviceNames = $itemsStmt->fetchAll(PDO::FETCH_COLUMN);
        $paymentMethod = $sub['billing_type'] === 'CREDIT_CARD' ? 'Cartão de crédito' : 'PIX';
        ?>
        <div class="container py-4">
            <div class="card mx-auto" style="max-width: 760px;">
                <div class="card-body p-4 p-md-5 text-center">
                    <div class="text-success mb-3" aria-hidden="true">
                        <i class="bx bx-check-circle" style="font-size: 4rem;"></i>
                    </div>
                    <h1 class="h3">Pagamento confirmado!</h1>
                    <p class="mb-4">Seu pedido de serviços foi pago com sucesso.</p>
                    <div class="border rounded p-3 text-start">
                        <div class="d-flex justify-content-between gap-3">
                            <span>Pedido</span>
                            <strong>#<?php echo (int) $sub['order_id']; ?></strong>
                        </div>
                        <div class="d-flex justify-content-between gap-3 mt-2">
                            <span>Serviços</span>
                            <strong class="text-end"><?php echo htmlspecialchars(implode(', ', $serviceNames), ENT_QUOTES, 'UTF-8'); ?></strong>
                        </div>
                        <div class="d-flex justify-content-between gap-3 mt-2">
                            <span>Valor</span>
                            <strong>R$ <?php echo number_format((float) $sub['value'], 2, ',', '.'); ?></strong>
                        </div>
                        <div class="d-flex justify-content-between gap-3 mt-2">
                            <span>Forma de pagamento</span>
                            <strong><?php echo $paymentMethod; ?></strong>
                        </div>
                    </div>
                    <a href="<?php echo INCLUDE_PATH_DASHBOARD; ?>" class="btn btn-success mt-4">Ir ao painel</a>
                </div>
            </div>
        </div>
        <?php
        return;
    }

    if (
        $onboarding_status !== 'complete'
        && ($onboarding_status !== 'active' || $sub['status'] !== 'RECEIVED')
    ) {
        header('Location: ' . INCLUDE_PATH_DASHBOARD . 'pagamento?' . (isset($_GET['s']) ? 's=' . rawurlencode($_GET['s']) : 'p=' . rawurlencode($_GET['p'])));
        exit;
    }

    // Verificação se a consulta retornou algum resultado
    if ($sub) {
        if ($sub['status'] == "OVERDUE" || $sub['status'] == "INACTIVE")
        {
            $_SESSION['msgcad'] = "<p class='red'>A cobrança já foi fechada!</p>";
            // Redireciona para a página de login ou exibe uma mensagem de sucesso
            header("Location: " . INCLUDE_PATH_DASHBOARD . "historico-de-faturas");
            exit;
        }

        if ($sub['cycle'] == "MONTHLY")
        {
            $cycle = "Mensal";
        } else {
            $cycle = "Anual";
        }

        if ($sub['billing_type'] == "CREDIT_CARD")
        {
            $billing_type = "Cartão de crédito";
        } else {
            $billing_type = "Pix";
        }

        $date = new DateTime($sub['due_date']);
        $due_date = $date->format("d/m/Y");

        $sql = "SELECT * FROM tb_plans_interval WHERE id = :id";
        $stmt = $conn_pdo->prepare($sql);

        $stmt->bindParam(':id', $sub['plan_id']);

        $stmt->execute();

        $plan_interval = $stmt->fetch(PDO::FETCH_ASSOC);

        $sql = "SELECT * FROM tb_plans WHERE id = :id";
        $stmt = $conn_pdo->prepare($sql);

        $stmt->bindParam(':id', $plan_interval['plan_id']);

        $stmt->execute();

        $plan = $stmt->fetch(PDO::FETCH_ASSOC);
?>
<style>
    /* Formatando main */
    main.main:not(.onboarding-main)
    {
        width: calc(100% - 78px);
        left: 0 !important;
        position: absolute;
        padding: 0 !important;
    }
    main.main:not(.onboarding-main) .container:first-child
    {
        max-width: 100%;
        padding: 0;
    }

    .success-container
    {
        height: 250px;
        padding-bottom: 20px;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        background: var(--green-color);
    }

    .container.container-details
    {
        margin: 0 .75rem;
    }
    .container.container-details
    {
        margin: 0 auto;
        position: absolute !important;
        left: 50% !important;
        top: 230px;
        transform: translateX(-50%);
    }
    
    /* Botao */
    .btn.btn-success
    {
        background: var(--green-color);
        font-size: .875rem;
        border: none;
        padding: .75rem 1.5rem;
    }
    .btn.btn-success:hover
    {
        background: var(--dark-green-color);
    }
    .btn.current
    {
        color: var(--bs-heading-color);
        background: #e8e9eb !important;
    }
</style>

<div class="success-container w-100">
    <div class="check-circle mb-3">
        <svg width="100" height="100" viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="2.5" y="2.5" width="95" height="95" rx="47.5" stroke="white" stroke-width="5"/>
            <rect x="72.4976" y="31" width="5" height="50" transform="rotate(45 72.4976 31)" fill="white"/>
            <rect x="44.2131" y="66.3553" width="5" height="25" transform="rotate(135 44.2131 66.3553)" fill="white"/>
        </svg>
    </div>
    <h4 class="text-white fs-4 fw-medium">Pagamento confirmado!</h4>
</div>

<div class="container container-details">
    <div class="card p-0 mb-3">
        <div class="card-body row d-flex align-items-center px-4 py-3">
            <div class="col-md-6">
                <h5 class="fs-5 fw-semibold">Pagamento confirmado!</h5>
                <p>
                    Obrigado por assinar nosso plano <span class="fw-medium"><?php echo $plan['name']; ?></span>. Sua assinatura foi processada com sucesso, você já pode usar seus benefícios.
                </p>
            </div>
            <div class="col-md-6">
                <div class="card">
                    <h6 class="fs-6 fw-semibold mb-3">Detalhes da assinatura</h6>
                    <ul class="mb-0">
                        <li class="d-flex justify-content-between">
                            <small class="fw-semibold">ID:</small>
                            <small><?php echo $sub['id']; ?></small>
                        </li>
                        <li class="d-flex justify-content-between">
                            <small class="fw-semibold">Valor:</small>
                            <small>R$ <?php echo number_format($sub['value'], 2, ',', '.'); ?></small>
                        </li>
                        <li class="d-flex justify-content-between">
                            <small class="fw-semibold">Plano:</small>
                            <small><?php echo $plan['name']; ?></small>
                        </li>
                        <li class="d-flex justify-content-between">
                            <small class="fw-semibold">Ciclo:</small>
                            <small><?php echo $cycle; ?></small>
                        </li>
                        <li class="d-flex justify-content-between">
                            <small class="fw-semibold">Forma de Pagamento:</small>
                            <small><?php echo $billing_type; ?></small>
                        </li>
                        <li class="d-flex justify-content-between">
                            <small class="fw-semibold">Próximo Pagamento:</small>
                            <small><?php echo $due_date; ?></small>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
    <div class="d-flex align-items-center justify-content-between">
        <a href="<?php echo INCLUDE_PATH_DASHBOARD; ?>historico-de-faturas" class="link">Ver assinatura</a>
        <a href="<?php echo INCLUDE_PATH_DASHBOARD; ?>" class="btn btn-success rounded small fw-semibold d-inline-flex align-items-center mb-3" style="height: 38px;">
            Página inicial
        </a>
    </div>
</div>
<?php
    } else {
        $_SESSION['msg'] = "<p class='red'>Nenhum resultado encontrado.</p>";
        header("Location: " . INCLUDE_PATH_DASHBOARD . "historico-de-faturas");
        exit;
    }
?>
