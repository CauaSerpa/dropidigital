<?php

// =====================================================
// VALIDAR LOJA E ONBOARDING
// =====================================================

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

if (in_array(
    $onboardingShop['onboarding_status'],
    ['complete', 'active'],
    true
)) {
    header('Location: ' . INCLUDE_PATH_DASHBOARD);
    exit;
}


// =====================================================
// VERIFICAR PAGAMENTO PENDENTE
// =====================================================

if ($onboardingShop['onboarding_status'] === 'payment_pending') {

    require_once __DIR__ .
        '/../../back-end/asaas/subscription_onboarding.php';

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
            'Location: ' .
            INCLUDE_PATH_DASHBOARD .
            'pagamento?attempt=' .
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

    $subscriptionStmt->execute([
        ':shop_id' => (int) $shop_id
    ]);

    $pendingSubscription = $subscriptionStmt->fetch(PDO::FETCH_ASSOC);

    if (
        $pendingSubscription
        && !empty($pendingSubscription['subscription_id'])
    ) {

        header(
            'Location: ' .
            INCLUDE_PATH_DASHBOARD .
            'pagamento?s=' .
            rawurlencode(
                base64_encode(
                    $pendingSubscription['subscription_id']
                )
            )
        );

        exit;
    }

    $_SESSION['msgcad'] =
        'Não foi possível localizar a cobrança pendente. ' .
        'Entre em contato com o suporte.';

    header(
        'Location: ' .
        INCLUDE_PATH_DASHBOARD .
        'historico-de-faturas'
    );

    exit;
}


// =====================================================
// VERIFICAR PLANO JÁ SELECIONADO
// =====================================================

if (
    $onboardingShop['onboarding_status'] === 'plan_selected'
    && !empty($onboardingShop['onboarding_plan_interval_id'])
) {

    $selectedPlan = $conn_pdo->prepare(
        "SELECT 1
         FROM tb_plans_interval i
         INNER JOIN tb_plans p ON p.id = i.plan_id
         WHERE i.id = ?
           AND p.status = 1
           AND i.price > 0
           AND i.billing_interval IN ('monthly', 'yearly')"
    );

    $selectedPlan->execute([
        (int) $onboardingShop['onboarding_plan_interval_id']
    ]);

    if ($selectedPlan->fetchColumn()) {

        header(
            'Location: ' .
            INCLUDE_PATH_DASHBOARD .
            'assinar-plano-asaas?p=' .
            (int) $onboardingShop['onboarding_plan_interval_id']
        );

        exit;
    }

    $_SESSION['msg'] =
        'O plano selecionado não está mais disponível. ' .
        'Escolha outro plano.';
}


// =====================================================
// BUSCAR PLANOS DISPONÍVEIS
// =====================================================

$plansStmt = $conn_pdo->query(
    "SELECT
        i.id,
        i.plan_id,
        p.name,
        p.sub_name,
        p.resources,
        i.price,
        i.billing_interval
     FROM tb_plans_interval i
     INNER JOIN tb_plans p ON p.id = i.plan_id
     WHERE p.status = 1
       AND i.price > 0
       AND i.billing_interval IN ('monthly', 'yearly')
     ORDER BY p.id, i.billing_interval"
);

$plans = $plansStmt->fetchAll(PDO::FETCH_ASSOC);


// =====================================================
// ORGANIZAR PLANOS POR CICLO
// =====================================================

$plansByCycle = [
    'monthly' => [],
    'yearly' => []
];

// Armazena os preços mensais por ID do plano lógico.
// Utilizado para calcular o desconto anual.

$monthlyPrices = [];

foreach ($plans as $plan) {

    $cycle = $plan['billing_interval'];

    if (!isset($plansByCycle[$cycle])) {
        continue;
    }

    $plansByCycle[$cycle][] = $plan;

    if ($cycle === 'monthly') {

        $monthlyPrices[(int) $plan['plan_id']] =
            (float) $plan['price'];
    }
}


// =====================================================
// CICLOS DISPONÍVEIS
// =====================================================

$cycleLabels = [
    'monthly' => 'Mensal',
    'yearly' => 'Anual'
];

$availableCycles = [];

foreach ($cycleLabels as $cycle => $label) {

    if (!empty($plansByCycle[$cycle])) {

        $availableCycles[$cycle] = $label;
    }
}


// Define o mensal como padrão.
// Caso não exista, utiliza o anual.

$activeCycle = isset($availableCycles['monthly'])
    ? 'monthly'
    : array_key_first($availableCycles);


// =====================================================
// HELPERS DE VISUALIZAÇÃO
// =====================================================

$escape = static fn ($value) => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);

$money = static fn ($value) => 'R$ ' . number_format(
    (float) $value,
    2,
    ',',
    '.'
);

?>


<style>

    /* ================================================
       SELETOR DOS CICLOS
       ================================================ */

    .plan-cycle-tabs {

        display: inline-flex;
        align-items: center;
        gap: 4px;

        padding: 4px;

        border: 1px solid var(--bs-border-color);
        border-radius: 8px;

        background-color: var(--bs-tertiary-bg);
    }

    .plan-cycle-tabs .plan-cycle-tab {

        border: none;
        border-radius: 6px;

        background-color: transparent;

        color: var(--bs-secondary-color);

        padding: 10px 28px;

        font-weight: 600;

        cursor: pointer;

        transition:
            background-color 0.2s ease,
            color 0.2s ease;
    }

    .plan-cycle-tabs .plan-cycle-tab:hover {

        color: var(--green-color);
    }

    .plan-cycle-tabs .plan-cycle-tab.active {

        background-color: var(--green-color);

        color: #fff;
    }

    .plan-cycle-tabs .plan-cycle-tab:focus-visible {

        outline: 2px solid var(--green-color);
        outline-offset: 2px;
    }

    .plan-cycle-content[hidden] {

        display: none !important;
    }


    /* ================================================
       PREÇOS DOS PLANOS
       ================================================ */

    .plan-pricing {

        margin-bottom: 20px;
    }

    .plan-pricing__value {

        margin-bottom: 4px;
    }

    .plan-pricing__equivalent {

        font-size: 0.875rem;

        color: var(--bs-secondary-color);
    }

    .plan-pricing__discount {

        display: inline-flex;
        align-items: center;

        padding: 4px 8px;

        margin-top: 8px;

        background-color: var(--bs-success-bg-subtle);

        color: var(--bs-success-text-emphasis);

        border-radius: 4px;

        font-size: 0.75rem;

        font-weight: 600;
    }


    /* ================================================
       RESPONSIVIDADE
       ================================================ */

    @media (max-width: 576px) {

        .plan-cycle-tabs {

            width: 100%;

            max-width: 320px;
        }

        .plan-cycle-tabs .plan-cycle-tab {

            flex: 1;

            padding: 10px 16px;
        }
    }

</style>


<div class="main">

    <div class="container grid">


        <!-- ==========================================
             PROGRESSO DO ONBOARDING
             ========================================== -->

        <?php

            $onboardingSteps = [
                'Criar conta',
                'Criar loja',
                'Escolher plano',
                'Pagamento'
            ];

        ?>

        <nav
            class="onboarding-progress"
            aria-label="Progresso da contratação"
        >

            <ol class="onboarding-progress__steps">

                <?php foreach ($onboardingSteps as $index => $stepLabel): ?>

                    <?php

                        $stepNumber = $index + 1;

                        $stepIsComplete =
                            $isOnboardingConfirmation
                            || $stepNumber < $onboardingCurrentStep;

                        $stepIsCurrent =
                            !$isOnboardingConfirmation
                            && $stepNumber === $onboardingCurrentStep;

                        $stepClass = $stepIsComplete
                            ? 'is-complete'
                            : ($stepIsCurrent ? 'is-current' : '');

                    ?>

                    <li
                        class="onboarding-progress__step <?= $stepClass ?>"
                        <?= $stepIsCurrent ? 'aria-current="step"' : '' ?>
                    >

                        <span class="onboarding-progress__marker">

                            <?php if ($stepIsComplete): ?>

                                <i
                                    class="bx bx-check"
                                    aria-hidden="true"
                                ></i>

                            <?php else: ?>

                                <?= $stepNumber ?>

                            <?php endif; ?>

                        </span>

                        <span>
                            <?= $escape($stepLabel) ?>
                        </span>

                    </li>

                <?php endforeach; ?>

            </ol>

        </nav>


        <!-- ==========================================
             CABEÇALHO
             ========================================== -->

        <div class="page__header center d-flex justify-content-center">

            <div class="header__title d-block text-center">

                <h2 class="title">
                    Escolha o plano da sua loja
                </h2>

                <p>
                    Selecione um plano para continuar
                    com a configuração da sua loja.
                </p>

            </div>

        </div>


        <!-- ==========================================
             MENSAGENS
             ========================================== -->

        <?php if (!empty($_SESSION['msg'])): ?>

            <div class="alert alert-warning" role="alert">

                <?= $escape($_SESSION['msg']) ?>

            </div>

            <?php unset($_SESSION['msg']); ?>

        <?php endif; ?>


        <?php if (!$plans): ?>


            <!-- NENHUM PLANO DISPONÍVEL -->

            <div class="alert alert-info" role="alert">

                Não há planos disponíveis para contratação
                no momento. Entre em contato com o suporte.

            </div>


        <?php else: ?>


            <!-- ======================================
                 TABS DOS CICLOS
                 ====================================== -->

            <?php if (count($availableCycles) > 1): ?>

                <div class="d-flex justify-content-center mb-4">

                    <div
                        class="plan-cycle-tabs"
                        role="tablist"
                        aria-label="Periodicidade da assinatura"
                    >

                        <?php foreach ($availableCycles as $cycle => $label): ?>

                            <?php

                                $isActive = $cycle === $activeCycle;

                            ?>

                            <button
                                type="button"
                                id="tab-<?= $escape($cycle) ?>"
                                class="plan-cycle-tab <?= $isActive ? 'active' : '' ?>"
                                data-cycle="<?= $escape($cycle) ?>"
                                role="tab"
                                aria-selected="<?= $isActive ? 'true' : 'false' ?>"
                                aria-controls="plans-<?= $escape($cycle) ?>"
                                tabindex="<?= $isActive ? '0' : '-1' ?>"
                            >

                                <?= $escape($label) ?>

                            </button>

                        <?php endforeach; ?>

                    </div>

                </div>

            <?php endif; ?>


            <!-- ======================================
                 LISTAGEM POR CICLO
                 ====================================== -->

            <?php foreach ($availableCycles as $cycle => $cycleLabel): ?>

                <?php

                    $isActiveCycle = $cycle === $activeCycle;

                    $cyclePlans = $plansByCycle[$cycle];

                ?>

                <div
                    id="plans-<?= $escape($cycle) ?>"
                    class="plan-cycle-content"
                    data-cycle-content="<?= $escape($cycle) ?>"
                    <?= count($availableCycles) > 1
                        ? 'role="tabpanel" aria-labelledby="tab-' .
                            $escape($cycle) . '"'
                        : ''
                    ?>
                    <?= !$isActiveCycle ? 'hidden' : '' ?>
                >

                    <div class="row g-3 justify-content-center">

                        <?php foreach ($cyclePlans as $plan): ?>

                            <?php

                                // Dados básicos do plano.

                                $planId = (int) $plan['plan_id'];

                                $planPrice = (float) $plan['price'];

                                $isYearly =
                                    $plan['billing_interval'] === 'yearly';

                                $intervalLabel = $isYearly
                                    ? 'ano'
                                    : 'mês';

                                $resources = json_decode(
                                    (string) $plan['resources'],
                                    true
                                );


                                // =============================
                                // CALCULAR EQUIVALENTE MENSAL
                                // =============================

                                $monthlyEquivalent = $isYearly
                                    ? $planPrice / 12
                                    : null;


                                // =============================
                                // CALCULAR DESCONTO ANUAL
                                // =============================

                                $discountPercentage = 0;

                                $annualSavings = 0;

                                if (
                                    $isYearly
                                    && isset($monthlyPrices[$planId])
                                    && $monthlyPrices[$planId] > 0
                                ) {

                                    $fullAnnualPrice =
                                        $monthlyPrices[$planId] * 12;

                                    $annualSavings = max(
                                        0,
                                        $fullAnnualPrice - $planPrice
                                    );

                                    $discountPercentage =
                                        ($annualSavings / $fullAnnualPrice)
                                        * 100;
                                }

                            ?>


                            <div class="col-12 col-md-6 col-lg-4 col-xxl-3">

                                <div class="card h-100">

                                    <div class="card-body d-flex flex-column">


                                        <!-- NOME -->

                                        <h3 class="h5">

                                            <?= $escape($plan['name']) ?>

                                        </h3>


                                        <!-- SUBTÍTULO -->

                                        <p>

                                            <?= $escape($plan['sub_name'] ?? '') ?>

                                        </p>


                                        <!-- PREÇO -->

                                        <div class="plan-pricing">

                                            <p class="plan-pricing__value fs-4 fw-semibold">

                                                <?= $money($planPrice) ?>

                                                <small class="fs-6 fw-normal">

                                                    / <?= $intervalLabel ?>

                                                </small>

                                            </p>


                                            <?php if ($isYearly): ?>


                                                <!-- EQUIVALENTE MENSAL -->

                                                <p class="plan-pricing__equivalent mb-0">

                                                    Equivalente a

                                                    <?= $money($monthlyEquivalent) ?>

                                                    / mês

                                                </p>


                                                <!-- DESCONTO ANUAL -->

                                                <?php if ($discountPercentage > 0): ?>

                                                    <span class="plan-pricing__discount">

                                                        Economize

                                                        <?= number_format(
                                                            $discountPercentage,
                                                            1,
                                                            ',',
                                                            '.'
                                                        ) ?>%

                                                    </span>

                                                    <p class="small text-success mt-1 mb-0">

                                                        <?= $money($annualSavings) ?>

                                                        de economia por ano

                                                    </p>

                                                <?php endif; ?>

                                            <?php endif; ?>

                                        </div>


                                        <!-- RECURSOS DO PLANO -->

                                        <?php if (is_array($resources) && $resources): ?>

                                            <ul class="list-unstyled mb-4">

                                                <?php foreach ($resources as $resource): ?>

                                                    <?php

                                                        if (
                                                            !is_string($resource)
                                                            || trim($resource) === ''
                                                        ) {
                                                            continue;
                                                        }

                                                    ?>

                                                    <li class="mb-2">

                                                        <i
                                                            class="bx bx-check text-success"
                                                            aria-hidden="true"
                                                        ></i>

                                                        <?= $escape($resource) ?>

                                                    </li>

                                                <?php endforeach; ?>

                                            </ul>

                                        <?php endif; ?>


                                        <!-- SELECIONAR PLANO -->

                                        <form
                                            class="mt-auto"
                                            method="POST"
                                            action="<?= INCLUDE_PATH_DASHBOARD ?>back-end/select-onboarding-plan.php"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= $escape($_SESSION['csrf_token']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="plan_interval_id"
                                                value="<?= (int) $plan['id'] ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-success w-100"
                                            >

                                                Selecionar plano

                                            </button>

                                        </form>

                                    </div>

                                </div>

                            </div>

                        <?php endforeach; ?>

                    </div>

                </div>

            <?php endforeach; ?>

        <?php endif; ?>

    </div>

</div>


<script>

    document.addEventListener('DOMContentLoaded', function () {

        const tabs = Array.from(
            document.querySelectorAll('.plan-cycle-tab')
        );

        const panels = document.querySelectorAll(
            '.plan-cycle-content'
        );

        if (!tabs.length) {
            return;
        }


        // =============================================
        // ALTERAR CICLO ATIVO
        // =============================================

        function selectCycle(cycle) {

            const targetTab = tabs.find(function (tab) {

                return tab.dataset.cycle === cycle;
            });

            if (!targetTab) {
                return;
            }


            // Atualiza as tabs.

            tabs.forEach(function (tab) {

                const isActive = tab.dataset.cycle === cycle;

                tab.classList.toggle(
                    'active',
                    isActive
                );

                tab.setAttribute(
                    'aria-selected',
                    isActive ? 'true' : 'false'
                );

                tab.tabIndex = isActive ? 0 : -1;
            });


            // Exibe somente os planos do ciclo selecionado.

            panels.forEach(function (panel) {

                panel.hidden =
                    panel.dataset.cycleContent !== cycle;
            });
        }


        // =============================================
        // EVENTOS DAS TABS
        // =============================================

        tabs.forEach(function (tab, index) {

            tab.addEventListener('click', function () {

                selectCycle(tab.dataset.cycle);
            });


            // Permite navegação por teclado.

            tab.addEventListener('keydown', function (event) {

                let nextIndex;

                if (event.key === 'ArrowRight') {

                    nextIndex = (index + 1) % tabs.length;

                } else if (event.key === 'ArrowLeft') {

                    nextIndex =
                        (index - 1 + tabs.length) % tabs.length;

                } else if (event.key === 'Home') {

                    nextIndex = 0;

                } else if (event.key === 'End') {

                    nextIndex = tabs.length - 1;

                } else {

                    return;
                }

                event.preventDefault();

                const nextTab = tabs[nextIndex];

                selectCycle(nextTab.dataset.cycle);

                nextTab.focus();
            });

        });


        // =============================================
        // INICIALIZAR CICLO PADRÃO
        // =============================================

        const activeTab = tabs.find(function (tab) {

            return tab.classList.contains('active');
        });

        if (activeTab) {

            selectCycle(activeTab.dataset.cycle);
        }

    });

</script>