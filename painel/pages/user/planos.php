<?php
$shopStmt = $conn_pdo->prepare(
    'SELECT s.onboarding_status, s.onboarding_plan_interval_id
     FROM tb_shop s
     INNER JOIN tb_shop_users su ON su.shop_id = s.id
     WHERE s.id = :shop_id AND su.user_id = :user_id
     LIMIT 1'
);
$shopStmt->execute([
    ':shop_id' => (int) $shop_id,
    ':user_id' => (int) $user_id
]);
$onboardingShop = $shopStmt->fetch(PDO::FETCH_ASSOC);

if (!$onboardingShop) {
    http_response_code(403);
    exit('Não foi possível validar esta loja.');
}

if (in_array($onboardingShop['onboarding_status'], ['complete', 'active'], true)) {
    header('Location: ' . INCLUDE_PATH_DASHBOARD);
    exit;
}

if ($onboardingShop['onboarding_status'] === 'payment_pending') {
    require_once __DIR__ . '/../../back-end/asaas/subscription_onboarding.php';
    $openStatuses = asaas_onboarding_open_attempt_statuses();
    $placeholders = [];
    $attemptParameters = [
        ':shop_id' => (int) $shop_id,
        ':user_id' => (int) $user_id
    ];
    foreach ($openStatuses as $index => $status) {
        $placeholder = ':status_' . $index;
        $placeholders[] = $placeholder;
        $attemptParameters[$placeholder] = $status;
    }

    $attemptStmt = $conn_pdo->prepare(
        'SELECT resume_token
         FROM tb_subscription_attempts
         WHERE shop_id = :shop_id
           AND user_id = :user_id
           AND status IN (' . implode(', ', $placeholders) . ')
         ORDER BY id DESC
         LIMIT 1'
    );
    $attemptStmt->execute($attemptParameters);
    $pendingAttempt = $attemptStmt->fetch(PDO::FETCH_ASSOC);

    if ($pendingAttempt) {
        header(
            'Location: ' . INCLUDE_PATH_DASHBOARD . 'pagamento?attempt=' .
            rawurlencode($pendingAttempt['resume_token'])
        );
        exit;
    }

    $subscriptionStmt = $conn_pdo->prepare(
        'SELECT subscription_id
         FROM tb_subscriptions
         WHERE shop_id = :shop_id
         ORDER BY id DESC
         LIMIT 1'
    );
    $subscriptionStmt->execute([':shop_id' => (int) $shop_id]);
    $pendingSubscription = $subscriptionStmt->fetch(PDO::FETCH_ASSOC);

    if ($pendingSubscription && !empty($pendingSubscription['subscription_id'])) {
        header(
            'Location: ' . INCLUDE_PATH_DASHBOARD . 'pagamento?s=' .
            rawurlencode(base64_encode($pendingSubscription['subscription_id']))
        );
        exit;
    }

    $_SESSION['msgcad'] = 'Não foi possível localizar a cobrança pendente. Entre em contato com o suporte.';
    header('Location: ' . INCLUDE_PATH_DASHBOARD . 'historico-de-faturas');
    exit;
}

if ($onboardingShop['onboarding_status'] === 'plan_selected' && !empty($onboardingShop['onboarding_plan_interval_id'])) {
    header(
        'Location: ' . INCLUDE_PATH_DASHBOARD . 'assinar-plano-asaas?p=' .
        (int) $onboardingShop['onboarding_plan_interval_id']
    );
    exit;
}

$plansStmt = $conn_pdo->query(
    "SELECT i.id, p.name, p.sub_name, p.resources, i.price, i.billing_interval
     FROM tb_plans_interval i
     INNER JOIN tb_plans p ON p.id = i.plan_id
     WHERE i.price > 0
       AND i.billing_interval IN ('monthly', 'yearly')
     ORDER BY p.id, i.billing_interval"
);
$plans = $plansStmt->fetchAll(PDO::FETCH_ASSOC);
?>

<div class="main">
    <div class="container grid">

    <?php
        $onboardingSteps = ['Criar conta', 'Criar loja', 'Escolher plano', 'Pagamento'];
    ?>
    <nav class="onboarding-progress" aria-label="Progresso da contratação">
        <ol class="onboarding-progress__steps">
            <?php foreach ($onboardingSteps as $index => $stepLabel): ?>
                <?php
                $stepNumber = $index + 1;
                $stepIsComplete = $isOnboardingConfirmation || $stepNumber < $onboardingCurrentStep;
                $stepIsCurrent = !$isOnboardingConfirmation && $stepNumber === $onboardingCurrentStep;
                $stepClass = $stepIsComplete ? 'is-complete' : ($stepIsCurrent ? 'is-current' : '');
                ?>
                <li class="onboarding-progress__step <?php echo $stepClass; ?>" <?php echo $stepIsCurrent ? 'aria-current="step"' : ''; ?>>
                    <span class="onboarding-progress__marker">
                        <?php if ($stepIsComplete): ?>
                            <i class="bx bx-check" aria-hidden="true"></i>
                        <?php else: ?>
                            <?php echo $stepNumber; ?>
                        <?php endif; ?>
                    </span>
                    <span><?php echo htmlspecialchars($stepLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                </li>
            <?php endforeach; ?>
        </ol>
    </nav>

    <div class="page__header center d-flex justify-content-center">
        <div class="header__title d-block text-center">
            <h2 class="title">Escolha o plano da sua loja</h2>
            <p>Selecione um plano para continuar com a configuração da sua loja.</p>
        </div>
    </div>

    <?php if (!empty($_SESSION['msg'])): ?>
        <div class="alert alert-warning" role="alert">
            <?php echo htmlspecialchars((string) $_SESSION['msg'], ENT_QUOTES, 'UTF-8'); ?>
        </div>
        <?php unset($_SESSION['msg']); ?>
    <?php endif; ?>

    <?php if (!$plans): ?>
        <div class="alert alert-info" role="alert">
            Não há planos disponíveis para contratação no momento. Entre em contato com o suporte.
        </div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach ($plans as $plan): ?>
                <?php
                $resources = json_decode((string) $plan['resources'], true);
                $intervalLabel = $plan['billing_interval'] === 'monthly' ? 'mês' : 'ano';
                ?>
                <div class="col-12 col-md-6 col-lg-4 col-xxl-3">
                    <div class="card h-100">
                        <div class="card-body d-flex flex-column">
                            <h3 class="h5"><?php echo htmlspecialchars($plan['name'], ENT_QUOTES, 'UTF-8'); ?></h3>
                            <p><?php echo htmlspecialchars($plan['sub_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
                            <p class="fs-4 fw-semibold">
                                R$ <?php echo number_format((float) $plan['price'], 2, ',', '.'); ?>
                                <small class="fs-6 fw-normal">/ <?php echo $intervalLabel; ?></small>
                            </p>
                            <?php if (is_array($resources) && $resources): ?>
                                <ul class="list-unstyled mb-4">
                                    <?php foreach ($resources as $resource): ?>
                                        <li class="mb-2">
                                            <i class="bx bx-check text-success" aria-hidden="true"></i>
                                            <?php echo htmlspecialchars((string) $resource, ENT_QUOTES, 'UTF-8'); ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <form class="mt-auto" method="POST" action="<?php echo INCLUDE_PATH_DASHBOARD; ?>back-end/select-onboarding-plan.php">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="plan_interval_id" value="<?php echo (int) $plan['id']; ?>">
                                <button type="submit" class="btn btn-success w-100">Selecionar plano</button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    </div>
</div>
