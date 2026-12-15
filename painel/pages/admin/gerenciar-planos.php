<?php

require_once __DIR__ . '/../../back-end/admin/plan_catalog.php';

echo verificaPermissaoPagina($permissions);

$base = INCLUDE_PATH_DASHBOARD . 'gerenciar-planos';
$saveUrl = INCLUDE_PATH_DASHBOARD . 'back-end/admin/save_plan.php';

$escape = static fn ($value) => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);

$csrf = $escape($_SESSION['csrf_token']);

$cycleLabels = [
    'monthly' => 'Mensal',
    'yearly' => 'Anual'
];

$money = static fn ($value) => 'R$ ' . number_format(
    (float) $value,
    2,
    ',',
    '.'
);

$notice = $_SESSION['plan_catalog_notice'] ?? null;

unset($_SESSION['plan_catalog_notice']);

$editing = isset($_GET['editar']);
$creating = !$editing && ($_GET['novo'] ?? '') === '1';

$catalogPlan = null;
$cycles = [];
$existingCycles = [];


// =====================================================
// BUSCAR PLANO PARA EDIÇÃO
// =====================================================

if ($editing) {

    $find = $conn_pdo->prepare("
        SELECT
            id,
            name,
            sub_name,
            description,
            resources,
            status
        FROM tb_plans
        WHERE id = ?
    ");

    $find->execute([
        planCatalogId($_GET['editar'])
    ]);

    $catalogPlan = $find->fetch(PDO::FETCH_ASSOC);

    if ($catalogPlan) {

        $findCycles = $conn_pdo->prepare("
            SELECT
                id,
                billing_interval,
                price
            FROM tb_plans_interval
            WHERE plan_id = ?
            ORDER BY billing_interval, id
        ");

        $findCycles->execute([
            $catalogPlan['id']
        ]);

        $cycles = $findCycles->fetchAll(PDO::FETCH_ASSOC);

        // Organiza os ciclos pelo nome do intervalo.
        foreach ($cycles as $interval) {
            $existingCycles[$interval['billing_interval']] = $interval;
        }

    } else {

        http_response_code(404);

        $notice = [
            'danger',
            'Plano não encontrado.'
        ];
    }
}


// =====================================================
// LISTAGEM DE PLANOS
// =====================================================

if (!$creating && !$catalogPlan) {

    $count = (int) $conn_pdo->query("
        SELECT COUNT(*)
        FROM tb_plans
    ")->fetchColumn();

    $pages = max(1, (int) ceil($count / 10));

    $page = min(
        $pages,
        max(1, planCatalogId($_GET['pagina'] ?? null))
    );

    $list = $conn_pdo->prepare("
        SELECT
            id,
            name,
            sub_name,
            status
        FROM tb_plans
        ORDER BY id
        LIMIT 10 OFFSET :offset
    ");

    $list->bindValue(
        ':offset',
        ($page - 1) * 10,
        PDO::PARAM_INT
    );

    $list->execute();

    $catalogPlans = $list->fetchAll(PDO::FETCH_ASSOC);

    $cyclesByPlan = [];

    if ($catalogPlans) {

        $ids = array_column($catalogPlans, 'id');

        $params = implode(
            ', ',
            array_fill(0, count($ids), '?')
        );

        $findCycles = $conn_pdo->prepare("
            SELECT
                plan_id,
                billing_interval,
                price
            FROM tb_plans_interval
            WHERE plan_id IN ($params)
            ORDER BY billing_interval, id
        ");

        $findCycles->execute($ids);

        foreach ($findCycles->fetchAll(PDO::FETCH_ASSOC) as $interval) {

            $cyclesByPlan[$interval['plan_id']][] = $interval;
        }
    }
}

?>


<?php if ($creating || $catalogPlan): ?>

    <nav aria-label="Localização">

        <ol class="breadcrumb">

            <li class="breadcrumb-item">
                <a href="<?= $escape($base) ?>">
                    Planos
                </a>
            </li>

            <li class="breadcrumb-item active" aria-current="page">
                <?= $creating ? 'Novo plano' : 'Editar plano' ?>
            </li>

        </ol>

    </nav>

<?php endif; ?>


<div class="page__header center">

    <div class="header__title">

        <h2 class="title">

            <?= $creating
                ? 'Novo plano'
                : ($catalogPlan ? 'Editar plano' : 'Planos')
            ?>

        </h2>

        <?php if (!$creating && !$catalogPlan): ?>

            <p class="shop-counter">

                <?= $count ?>

                <?= $count === 1 ? 'plano' : 'planos' ?>

            </p>

        <?php endif; ?>

    </div>


    <?php if (!$creating && !$catalogPlan): ?>

        <div class="header__actions">

            <div class="container__button">

                <a
                    class="button button--flex new text-decoration-none"
                    href="<?= $escape($base) ?>?novo=1"
                >
                    + Novo plano
                </a>

            </div>

        </div>

    <?php endif; ?>

</div>


<?php if ($notice): ?>

    <div
        class="alert alert-<?= $notice[0] === 'success' ? 'success' : 'danger' ?>"
        role="status"
    >
        <?= $escape($notice[1]) ?>
    </div>

<?php endif; ?>


<?php if ($creating || $catalogPlan): ?>

    <?php

        $resources = json_decode(
            $catalogPlan['resources'] ?? '[]',
            true
        );

        $planIsActive = (int) ($catalogPlan['status'] ?? 1) === 1;

    ?>


    <form
        id="planCatalogForm"
        action="<?= $escape($saveUrl) ?>"
        method="post"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= $csrf ?>"
        >

        <input
            type="hidden"
            name="action"
            value="<?= $creating ? 'create_plan' : 'edit_plan' ?>"
        >

        <?php if ($catalogPlan): ?>

            <input
                type="hidden"
                name="plan_id"
                value="<?= (int) $catalogPlan['id'] ?>"
            >

        <?php endif; ?>


        <!-- DADOS DO PLANO -->

        <div class="card mb-3 p-0">

            <div class="card-header fw-semibold px-4 py-3 bg-transparent">

                Dados do plano

            </div>

            <div class="card-body px-4 py-3">

                <label class="form-label" for="catalog-name">
                    Nome
                </label>

                <input
                    class="form-control mb-3"
                    id="catalog-name"
                    name="name"
                    maxlength="255"
                    required
                    value="<?= $escape($catalogPlan['name'] ?? '') ?>"
                >


                <label class="form-label" for="catalog-subtitle">
                    Subtítulo
                </label>

                <input
                    class="form-control mb-3"
                    id="catalog-subtitle"
                    name="sub_name"
                    maxlength="255"
                    value="<?= $escape($catalogPlan['sub_name'] ?? '') ?>"
                >


                <label class="form-label" for="catalog-description">
                    Descrição
                </label>

                <textarea
                    class="form-control mb-3"
                    id="catalog-description"
                    name="description"
                    rows="3"
                ><?= $escape($catalogPlan['description'] ?? '') ?></textarea>


                <label class="form-label" for="catalog-resources">
                    Recursos e benefícios (um por linha)
                </label>

                <textarea
                    class="form-control mb-3"
                    id="catalog-resources"
                    name="resources"
                    rows="5"
                ><?= $escape(
                    is_array($resources)
                        ? implode("\n", array_filter($resources, 'is_string'))
                        : ($catalogPlan['resources'] ?? '')
                ) ?></textarea>


                <label class="form-label" for="catalog-status">
                    Status
                </label>

                <select
                    class="form-select"
                    id="catalog-status"
                    name="status"
                    required
                >

                    <option
                        value="1"
                        <?= $planIsActive ? 'selected' : '' ?>
                    >
                        Ativo
                    </option>

                    <option
                        value="0"
                        <?= !$planIsActive ? 'selected' : '' ?>
                    >
                        Inativo
                    </option>

                </select>

            </div>

        </div>


        <!-- CICLOS E PREÇOS -->

        <div class="card mb-3 p-0">

            <div class="card-header fw-semibold px-4 py-3 bg-transparent">

                Ciclos e preços

            </div>

            <div class="card-body px-4 py-3">

                <p class="small text-secondary mb-3">

                    Selecione os ciclos disponíveis para contratação
                    e informe seus respectivos valores.

                    Os preços serão utilizados em novas contratações.

                </p>


                <?php foreach ($cycleLabels as $cycle => $label): ?>

                    <?php

                        $interval = $existingCycles[$cycle] ?? null;

                        $cycleExists = $interval !== null;

                        // Na criação, o mensal fica selecionado por padrão.
                        $cycleEnabled = $cycleExists
                            || ($creating && $cycle === 'monthly');

                        $cyclePrice = $interval['price'] ?? '';

                    ?>


                    <div class="border rounded p-3 mb-3">

                        <div class="form-check">

                            <input
                                type="checkbox"
                                class="form-check-input plan-cycle-checkbox"
                                id="cycle-<?= $escape($cycle) ?>"
                                name="cycles[<?= $escape($cycle) ?>][enabled]"
                                value="1"
                                data-cycle="<?= $escape($cycle) ?>"
                                <?= $cycleEnabled ? 'checked' : '' ?>
                                <?= $cycleExists ? 'disabled' : '' ?>
                            >

                            <label
                                class="form-check-label fw-semibold"
                                for="cycle-<?= $escape($cycle) ?>"
                            >
                                Assinatura <?= mb_strtolower($label, 'UTF-8') ?>
                            </label>

                        </div>


                        <?php if ($cycleExists): ?>

                            <!-- Checkboxes desabilitados não são enviados
                                 pelo formulário. -->

                            <input
                                type="hidden"
                                name="cycles[<?= $escape($cycle) ?>][enabled]"
                                value="1"
                            >

                            <p class="small text-secondary mb-0 mt-1">

                                Ciclo já cadastrado. Seu valor pode ser
                                alterado sem modificar o ID do intervalo.

                            </p>

                        <?php endif; ?>


                        <div
                            id="cycle-fields-<?= $escape($cycle) ?>"
                            class="mt-3 <?= $cycleEnabled ? '' : 'd-none' ?>"
                        >

                            <label
                                class="form-label"
                                for="price-<?= $escape($cycle) ?>"
                            >

                                <?= $cycle === 'monthly'
                                    ? 'Preço mensal'
                                    : 'Preço anual'
                                ?>

                            </label>


                            <div class="input-group">

                                <span class="input-group-text">
                                    R$
                                </span>

                                <input
                                    type="text"
                                    class="form-control plan-cycle-price"
                                    id="price-<?= $escape($cycle) ?>"
                                    name="cycles[<?= $escape($cycle) ?>][price]"
                                    inputmode="decimal"
                                    maxlength="23"
                                    placeholder="<?= $cycle === 'monthly'
                                        ? '99,90'
                                        : '959,00'
                                    ?>"
                                    value="<?= $escape($cyclePrice) ?>"
                                    <?= $cycleEnabled ? 'required' : 'disabled' ?>
                                >

                                <span class="input-group-text">

                                    <?= $cycle === 'monthly'
                                        ? '/ mês'
                                        : '/ ano'
                                    ?>

                                </span>

                            </div>


                            <?php if ($cycle === 'yearly'): ?>

                                <p
                                    id="yearly-equivalent"
                                    class="small text-secondary mt-2 mb-0 d-none"
                                ></p>

                                <p
                                    id="yearly-discount"
                                    class="small text-success fw-semibold mt-1 mb-0 d-none"
                                ></p>

                            <?php endif; ?>

                        </div>

                    </div>

                <?php endforeach; ?>


                <div
                    id="cycle-selection-error"
                    class="alert alert-danger d-none mb-0"
                    role="alert"
                >

                    Selecione pelo menos um ciclo de assinatura.

                </div>

            </div>

        </div>


        <!-- AÇÕES DO FORMULÁRIO -->

        <div class="d-flex justify-content-end gap-2 mb-3">

            <a
                class="btn btn-secondary"
                href="<?= $escape($base) ?>"
            >
                Cancelar
            </a>

            <button
                class="btn btn-success"
                type="submit"
            >
                Salvar plano
            </button>

        </div>

    </form>


    <script>

        document.addEventListener('DOMContentLoaded', function () {

            const form = document.getElementById('planCatalogForm');

            if (!form) {
                return;
            }

            const checkboxes = form.querySelectorAll(
                '.plan-cycle-checkbox'
            );

            const priceInputs = form.querySelectorAll(
                '.plan-cycle-price'
            );

            const selectionError = document.getElementById(
                'cycle-selection-error'
            );

            const monthlyCheckbox = document.getElementById(
                'cycle-monthly'
            );

            const yearlyCheckbox = document.getElementById(
                'cycle-yearly'
            );

            const monthlyInput = document.getElementById(
                'price-monthly'
            );

            const yearlyInput = document.getElementById(
                'price-yearly'
            );

            const equivalentElement = document.getElementById(
                'yearly-equivalent'
            );

            const discountElement = document.getElementById(
                'yearly-discount'
            );


            // =============================================
            // CONVERTER VALOR MONETÁRIO
            // Utilizado somente para visualização.
            // =============================================

            function parseMoney(value) {

                value = String(value || '')
                    .replace(/R\$/g, '')
                    .trim();

                if (!value) {
                    return NaN;
                }

                // Formato brasileiro.
                if (value.includes(',')) {

                    value = value
                        .replace(/\./g, '')
                        .replace(',', '.');
                }

                if (!/^\d+(\.\d{1,2})?$/.test(value)) {
                    return NaN;
                }

                return Number(value);
            }


            function formatMoney(value) {

                return new Intl.NumberFormat('pt-BR', {
                    style: 'currency',
                    currency: 'BRL'
                }).format(value);
            }


            // =============================================
            // ATUALIZAR INFORMAÇÕES DO PLANO ANUAL
            // =============================================

            function updateYearlySummary() {

                equivalentElement.classList.add('d-none');
                discountElement.classList.add('d-none');

                if (!yearlyCheckbox.checked) {
                    return;
                }

                const yearlyPrice = parseMoney(yearlyInput.value);

                if (!Number.isFinite(yearlyPrice) || yearlyPrice <= 0) {
                    return;
                }

                const monthlyEquivalent = yearlyPrice / 12;

                equivalentElement.textContent =
                    'Equivalente a ' +
                    formatMoney(monthlyEquivalent) +
                    ' por mês.';

                equivalentElement.classList.remove('d-none');

                if (!monthlyCheckbox.checked) {
                    return;
                }

                const monthlyPrice = parseMoney(monthlyInput.value);

                if (!Number.isFinite(monthlyPrice) || monthlyPrice <= 0) {
                    return;
                }

                const fullYearPrice = monthlyPrice * 12;

                const savings = fullYearPrice - yearlyPrice;

                const discount = (
                    savings / fullYearPrice
                ) * 100;

                if (discount > 0) {

                    const formattedDiscount = discount.toLocaleString(
                        'pt-BR',
                        {
                            minimumFractionDigits: 1,
                            maximumFractionDigits: 1
                        }
                    );

                    discountElement.textContent =
                        'Economia de ' +
                        formattedDiscount +
                        '% (' +
                        formatMoney(savings) +
                        ' por ano).';

                    discountElement.classList.remove('d-none');
                }
            }


            // =============================================
            // MOSTRAR OU OCULTAR CAMPO DE PREÇO
            // =============================================

            function updateCycle(checkbox) {

                const cycle = checkbox.dataset.cycle;

                const container = document.getElementById(
                    'cycle-fields-' + cycle
                );

                const priceInput = document.getElementById(
                    'price-' + cycle
                );

                const enabled = checkbox.checked;

                container.classList.toggle(
                    'd-none',
                    !enabled
                );

                priceInput.required = enabled;

                priceInput.disabled = !enabled;

                if (enabled) {

                    selectionError.classList.add('d-none');
                }

                updateYearlySummary();
            }


            // =============================================
            // EVENTOS
            // =============================================

            checkboxes.forEach(function (checkbox) {

                checkbox.addEventListener('change', function () {

                    updateCycle(checkbox);
                });

                updateCycle(checkbox);
            });


            priceInputs.forEach(function (input) {

                input.addEventListener(
                    'input',
                    updateYearlySummary
                );
            });


            // =============================================
            // VALIDAR ENVIO
            // =============================================

            form.addEventListener('submit', function (event) {

                const hasSelectedCycle = Array.from(
                    checkboxes
                ).some(function (checkbox) {

                    return checkbox.checked;
                });

                if (!hasSelectedCycle) {

                    event.preventDefault();

                    selectionError.classList.remove('d-none');

                    selectionError.scrollIntoView({
                        behavior: 'smooth',
                        block: 'center'
                    });
                }
            });

        });

    </script>


<?php else: ?>


    <!-- LISTAGEM DE PLANOS -->

    <div class="card__container grid one tabPanel d-grid">

        <div class="card__box grid">

            <div class="card table">

                <?php if ($catalogPlans): ?>

                    <table>

                        <thead>

                            <tr>

                                <th scope="col" class="small">
                                    Plano
                                </th>

                                <th scope="col" class="small">
                                    Ciclos e preços
                                </th>

                                <th scope="col" class="small">
                                    Status
                                </th>

                                <th scope="col" class="small">
                                    Ações
                                </th>

                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach ($catalogPlans as $item): ?>

                                <?php

                                    $isActive = (int) $item['status'] === 1;

                                ?>

                                <tr>

                                    <td>

                                        <?= $escape($item['name']) ?>

                                        <div class="small">

                                            <?= $escape($item['sub_name']) ?>

                                        </div>

                                    </td>


                                    <td>

                                        <?php foreach ($cyclesByPlan[$item['id']] ?? [] as $interval): ?>

                                            <div>

                                                <?= $escape(
                                                    $cycleLabels[$interval['billing_interval']]
                                                    ?? $interval['billing_interval']
                                                ) ?>

                                                ·

                                                <?= $money($interval['price']) ?>

                                            </div>

                                        <?php endforeach; ?>


                                        <?php if (empty($cyclesByPlan[$item['id']])): ?>

                                            Sem ciclos

                                        <?php endif; ?>

                                    </td>


                                    <td>

                                        <span class="badge <?= $isActive
                                            ? 'bg-success-subtle text-success'
                                            : 'bg-secondary-subtle text-secondary'
                                        ?>">

                                            <?= $isActive
                                                ? 'Ativo'
                                                : 'Inativo'
                                            ?>

                                        </span>

                                    </td>


                                    <td class="text-nowrap">

                                        <a
                                            class="btn btn-primary"
                                            href="<?= $escape($base) ?>?editar=<?= (int) $item['id'] ?>"
                                            aria-label="Editar <?= $escape($item['name']) ?>"
                                            title="Editar"
                                        >

                                            <i
                                                class="bx bxs-edit"
                                                aria-hidden="true"
                                            ></i>

                                        </a>


                                        <form
                                            class="d-inline"
                                            action="<?= $escape($saveUrl) ?>"
                                            method="post"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= $csrf ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="set_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="plan_id"
                                                value="<?= (int) $item['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="pagina"
                                                value="<?= $page ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="status"
                                                value="<?= $isActive ? '0' : '1' ?>"
                                            >

                                            <button
                                                class="btn <?= $isActive
                                                    ? 'btn-secondary'
                                                    : 'btn-success'
                                                ?>"
                                                type="submit"
                                            >

                                                <?= $isActive
                                                    ? 'Inativar'
                                                    : 'Ativar'
                                                ?>

                                            </button>

                                        </form>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                <?php else: ?>

                    <div class="p-5 text-center">

                        <p class="fw-semibold mb-0">

                            Nenhum plano cadastrado.
                            Use “Novo plano” para começar.

                        </p>

                    </div>

                <?php endif; ?>

            </div>

        </div>

    </div>


    <!-- PAGINAÇÃO -->

    <?php if ($pages > 1): ?>

        <nav class="mt-3" aria-label="Paginação de planos">

            <ul class="pagination justify-content-end align-items-center">

                <?php if ($page > 1): ?>

                    <li class="page-item">

                        <a
                            class="page-link"
                            href="<?= $escape($base) ?>?pagina=<?= $page - 1 ?>"
                        >
                            Anterior
                        </a>

                    </li>

                <?php endif; ?>


                <li class="page-item active">

                    <span class="page-link" aria-current="page">

                        <?= $page ?> / <?= $pages ?>

                    </span>

                </li>


                <?php if ($page < $pages): ?>

                    <li class="page-item">

                        <a
                            class="page-link"
                            href="<?= $escape($base) ?>?pagina=<?= $page + 1 ?>"
                        >
                            Próxima
                        </a>

                    </li>

                <?php endif; ?>

            </ul>

        </nav>

    <?php endif; ?>

<?php endif; ?>