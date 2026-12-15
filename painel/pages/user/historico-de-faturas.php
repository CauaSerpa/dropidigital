<?php
    $activeHistoryTab = ($_GET['tab'] ?? 'subscriptions') === 'services'
        ? 'services'
        : 'subscriptions';

    $servicePurchases = [];
    $servicePage = max(1, filter_input(INPUT_GET, 'service_page', FILTER_VALIDATE_INT) ?: 1);
    $servicePerPage = 10;
    $serviceTotalPages = 1;

    if ($activeHistoryTab === 'services') {
        $serviceCountSql = "SELECT COUNT(*)
                            FROM tb_orders purchase_order
                            WHERE purchase_order.shop_id = :shop_id
                              AND EXISTS (
                                  SELECT 1
                                  FROM tb_shop_users shop_user
                                  WHERE shop_user.shop_id = purchase_order.shop_id
                                    AND shop_user.user_id = :user_id
                              )
                              AND EXISTS (
                                  SELECT 1
                                  FROM tb_order_requests order_request
                                  WHERE order_request.order_id = purchase_order.id
                              )
                              AND EXISTS (
                                  SELECT 1
                                  FROM tb_payments service_payment
                                  WHERE service_payment.order_id = purchase_order.id
                                    AND service_payment.shop_id = purchase_order.shop_id
                                    AND service_payment.cycle = 'SERVICE'
                              )";
        $serviceCountStmt = $conn_pdo->prepare($serviceCountSql);
        $serviceCountStmt->execute([
            ':shop_id' => (int) $id,
            ':user_id' => (int) $user_id
        ]);
        $serviceTotal = (int) $serviceCountStmt->fetchColumn();
        $serviceTotalPages = max(1, (int) ceil($serviceTotal / $servicePerPage));
        $servicePage = min($servicePage, $serviceTotalPages);
        $serviceOffset = ($servicePage - 1) * $servicePerPage;

        $serviceSql = "SELECT
                            purchase_order.id AS order_id,
                            purchase_order.status AS order_status,
                            COALESCE(service_payment.start_date, purchase_order.date_create) AS purchase_date,
                            service_payment.value AS total_value,
                            service_payment.billing_type,
                            service_payment.status AS payment_status,
                            MAX(
                                CASE WHEN order_request.id = first_request.primary_request_id
                                    THEN COALESCE(service.name, 'Serviço indisponível')
                                END
                            ) AS primary_service,
                            GROUP_CONCAT(
                                CASE WHEN order_request.id <> first_request.primary_request_id
                                    THEN COALESCE(service.name, 'Serviço indisponível')
                                END
                                ORDER BY order_request.id SEPARATOR ', '
                            ) AS additional_services
                        FROM tb_orders purchase_order
                        INNER JOIN (
                            SELECT
                                payment.id,
                                payment.shop_id,
                                payment.order_id,
                                payment.start_date,
                                payment.value,
                                payment.billing_type,
                                payment.status
                            FROM tb_payments payment
                            INNER JOIN (
                                SELECT shop_id, order_id, MAX(id) AS latest_payment_id
                                FROM tb_payments
                                WHERE cycle = 'SERVICE'
                                GROUP BY shop_id, order_id
                            ) latest_payment ON latest_payment.latest_payment_id = payment.id
                        ) service_payment
                            ON service_payment.order_id = purchase_order.id
                           AND service_payment.shop_id = purchase_order.shop_id
                        INNER JOIN (
                            SELECT order_id, MIN(id) AS primary_request_id
                            FROM tb_order_requests
                            GROUP BY order_id
                        ) first_request ON first_request.order_id = purchase_order.id
                        INNER JOIN tb_order_requests order_request
                            ON order_request.order_id = purchase_order.id
                        LEFT JOIN tb_services service
                            ON service.id = order_request.request_id
                        WHERE purchase_order.shop_id = :shop_id
                          AND EXISTS (
                              SELECT 1
                              FROM tb_shop_users shop_user
                              WHERE shop_user.shop_id = purchase_order.shop_id
                                AND shop_user.user_id = :user_id
                          )
                        GROUP BY
                            purchase_order.id,
                            purchase_order.status,
                            purchase_order.date_create,
                            service_payment.start_date,
                            service_payment.value,
                            service_payment.billing_type,
                            service_payment.status
                        ORDER BY purchase_order.id DESC
                        LIMIT :limit OFFSET :offset";
        $serviceStmt = $conn_pdo->prepare($serviceSql);
        $serviceStmt->bindValue(':shop_id', (int) $id, PDO::PARAM_INT);
        $serviceStmt->bindValue(':user_id', (int) $user_id, PDO::PARAM_INT);
        $serviceStmt->bindValue(':limit', $servicePerPage, PDO::PARAM_INT);
        $serviceStmt->bindValue(':offset', $serviceOffset, PDO::PARAM_INT);
        $serviceStmt->execute();
        $servicePurchases = $serviceStmt->fetchAll(PDO::FETCH_ASSOC);
    }
?>
<style>
    .card.table
    {
        overflow: hidden;
    }
    .checkbox
    {
        width: 0 !important;
    }
    .form-check-input
    {
        position: relative;
        margin-left: 0;
    }
    .move-icon
    {
        font-size: var(--h3-font-size);
        color: var(--text-color-light);
        vertical-align: middle;
    }
    .sortable tbody tr .glyphicon:hover
    {
        cursor: -webkit-grab;
        cursor: grab;
    }
    .sortable tbody tr .glyphicon:active
    {
        cursor: -webkit-grabbing;
        cursor: grabbing;
    }
    .ui-sortable-handle.ui-sortable-helper
    {
        background-color: #000 !important;
    }
    .table>:not(caption)>*>*
    {
        max-width: 1246px !important;
        padding: 0;
    }
    .table>:not(caption)>*>* th,
    .table>:not(caption)>*>* td
    {
        padding: .75rem;
    }
    table tbody td
    {
        border-top: 1px solid var(--border-color);
    }
    .history-service-name
    {
        min-width: 220px;
    }
    .history-service-addons
    {
        display: block;
        margin-top: .25rem;
        color: var(--text-color-light);
    }
    .card.table.service-history-table
    {
        overflow-x: auto;
    }

    /* Link */
    a.link
    {
        text-decoration: none;
    }

    /* Bullet */
    .bullet
    {
        width: 8px;
        height: 8px;
        border-radius: 50%;
    }
    .bullet.success
    {
        background: rgb(1, 200, 155);
    }
    .bullet.warning
    {
        background: rgb(251, 188, 5);
    }
    .bullet.danger
    {
        background: rgb(229, 15, 56);
    }
</style>

<div class="page__header center">
    <div class="header__title">
        <h2 class="title">Dados de fatura</h2>
    </div>
    <div class="header__actions">
        <div class="container__button">
            <a href="http://localhost/dropidigital/app/painel/ajuda/criar-banner" class="link-secondary link-offset-2 link-underline-opacity-25 link-underline-opacity-100-hover text-decoration-none d-flex align-items-center">
                <i class="bx bx-help-circle me-1"></i>
                <b>Obtenha ajuda sobre</b>
            </a>
        </div>
    </div>
</div>

<ul class="nav nav-tabs mb-3" aria-label="Histórico financeiro">
    <li class="nav-item">
        <a
            class="nav-link <?php echo $activeHistoryTab === 'subscriptions' ? 'active' : ''; ?>"
            href="<?php echo INCLUDE_PATH_DASHBOARD; ?>historico-de-faturas?tab=subscriptions"
            <?php echo $activeHistoryTab === 'subscriptions' ? 'aria-current="page"' : ''; ?>
        >Assinaturas</a>
    </li>
    <li class="nav-item">
        <a
            class="nav-link <?php echo $activeHistoryTab === 'services' ? 'active' : ''; ?>"
            href="<?php echo INCLUDE_PATH_DASHBOARD; ?>historico-de-faturas?tab=services"
            <?php echo $activeHistoryTab === 'services' ? 'aria-current="page"' : ''; ?>
        >Compras de serviços</a>
    </li>
</ul>

<style>
    /* Btn */
    .btn.btn-success
    {
        background: var(--green-color) !important;
        border: none !important;
    }
    .btn.btn-success:hover
    {
        background: var(--dark-green-color) !important;
        border: none !important;
    }

    /* Bullet */
    .bullet
    {
        display: inline-flex;
        width: 8px;
        height: 8px;
        border-radius: 50%;
    }
    .bullet.success
    {
        background: rgb(1, 200, 155);
    }
    .bullet.warning
    {
        background: rgb(251, 188, 5);
    }
    .bullet.danger
    {
        background: rgb(229, 15, 56);
    }
</style>

<?php
    if ($activeHistoryTab === 'subscriptions') {
    // Nome da tabela para a busca
    $tabela = 'tb_subscriptions';

    $sql = "SELECT * FROM $tabela WHERE shop_id = :shop_id AND plan_id = :plan_id ORDER BY id DESC LIMIT 1";

    // Preparar e executar a consulta
    $stmt = $conn_pdo->prepare($sql);
    $stmt->bindParam(':shop_id', $id);
    $stmt->bindParam(':plan_id', $plan_id);
    $stmt->execute();

    // Obter o resultado como um array associativo
    $sub = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($sub['status'] == "RECEIVED") {
        $bullet = "<span class='bullet success me-2'></span>";
        $status = "Paga";
    } else if ($sub['status'] == "ACTIVE" && $sub['billing_type'] == "CREDIT_CARD") {
        $bullet = "<span class='bullet success me-2'></span>";
        $status = "Paga";
    } else if ($sub['status'] == "ACTIVE") {
        $bullet = "<span class='bullet warning me-2'></span>";
        $status = "Aguardando pagamento";
    } else if ($sub['status'] == "OVERDUE") {
        $bullet = "<span class='bullet danger me-2'></span>";
        $status = "Atrasada";
    } else {
        $bullet = "<span class='bullet danger me-2'></span>";
        $status = "Cancelada";
    }

    // Verificação se a consulta retornou algum resultado
    if ($sub) {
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

        // Formatando datas
        $startDate = new DateTime($sub['start_date']);
        $start_date = $startDate->format("d/m/Y");

        $dueDate = new DateTime($sub['due_date']);
        $due_date = $dueDate->format("d/m/Y");
    }
?>

<div class="card mb-3 p-0">
    <div class="card-header fw-semibold px-4 py-3 bg-transparent">Plano Atual</div>
    <div class="card-body row px-4 py-3">
        <div class="card col-md-6 px-4 py-3">
            <ul class="mb-0">
                <li class="d-flex justify-content-between">
                    <small class="fw-semibold">ID:</small>
                    <small><?php echo $sub['id']; ?></small>
                </li>
                <li class="d-flex justify-content-between">
                    <small class="fw-semibold">Status:</small>
                    <small><?php echo $bullet . $status; ?></small>
                </li>
                <li class="d-flex justify-content-between">
                    <small class="fw-semibold">Valor:</small>
                    <small>R$ <?php echo number_format($sub['value'], 2, ',', '.'); ?></small>
                </li>
                <li class="d-flex justify-content-between">
                    <small class="fw-semibold">Forma de Pagamento:</small>
                    <small><?php echo $billing_type; ?></small>
                </li>
                <li class="d-flex justify-content-between">
                    <small class="fw-semibold">Ciclo:</small>
                    <small><?php echo $cycle; ?></small>
                </li>
                <li class="d-flex justify-content-between">
                    <small class="fw-semibold">E-mail para NFe:</small>
                    <small><?php echo $email; ?></small>
                </li>
                <li class="d-flex justify-content-between">
                    <small class="fw-semibold">Data da Emissão:</small>
                    <small><?php echo $start_date; ?></small>
                </li>
                <li class="d-flex justify-content-between">
                    <small class="fw-semibold">Próximo Pagamento:</small>
                    <small><?php echo $due_date; ?></small>
                </li>
            </ul>
        </div>
        <div class="col-md-6">
            <h5 class="fs-5 mb-3">Ações</h5>
            <div class="d-flex justify-content-between mb-3">
                <div>
                    <h6 class="fs-6 fw-semibold mb-0">Alterar Plano</h6>
                    <small>Clique em alterar plano para alterar o plano da loja</small>
                </div>
                <button class="d-flex align-items-center border-0" data-bs-toggle="modal" data-bs-target="#editShopPlan">
                    <a href="#" class="btn btn-success d-flex align-items-center fw-semibold px-4 py-2 small">
                        Alterar Plano
                    </a>
                </button>
            </div>
            <div class="d-flex justify-content-between mb-3">
                <div>
                    <h6 class="fs-6 fw-semibold mb-0">Listar NFS-e</h6>
                    <small>Clique em listar para alterar o plano da loja</small>
                </div>
                <div class="d-flex align-items-center">
                    <a href="<?php echo INCLUDE_PATH_DASHBOARD; ?>back-end/admin/access_shop.php?id=<?php echo $user['id']; ?>" class="btn btn-success fw-semibold px-4 py-2 small">Alterar Plano</a>
                </div>
            </div>
        </div>
    </div>
</div>

<form action="<?php echo INCLUDE_PATH_DASHBOARD; ?>back-end/delete_tables.php" method="post" class="table__actions">
    <div class="card__container grid one tabPanel" style="display: grid;">
        <div class="card__box grid">
            <div class="card table">

        <?php
            if ($stmt->rowCount() > 0) {
        ?>
                <table>
                    <thead>
                        <tr>
                            <th class="small">ID</th>
                            <th class="small">Vencimento</th>
                            <th class="small">Valor</th>
                            <th class="small">Status</th>
                            <th class="small">Eventos</th>
                        </tr>
                    </thead>
                    <?php
                    // Nome da tabela para a busca
                    $tabela = 'tb_subscriptions';

                    $sql = "SELECT * FROM $tabela WHERE shop_id = :shop_id ORDER BY id DESC";

                    // Preparar e executar a consulta
                    $stmt = $conn_pdo->prepare($sql);
                    $stmt->bindParam(':shop_id', $id);
                    $stmt->execute();

                    // Recuperar os resultados
                    $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // Loop através dos resultados e exibir todas as colunas
                    foreach ($resultados as $usuario) {
                        //Formatacao preco
                        // $price = str_replace(',', '.', str_replace('.', '', $usuario['price']));
                        $valor = $usuario['value'];

                        // Transforma o número no formato "R$ 149,90"
                        $value = "R$ " . number_format($valor, 2, ",", ".");

                        //Formatacao para data
                        $due_date = date("d/m/Y", strtotime($usuario['due_date']));

                        if ($usuario['status'] == "RECEIVED") {
                            $bullet = "<span class='bullet success me-2'></span>";
                            $status = "Paga";
                        } else if ($usuario['status'] == "ACTIVE" && $usuario['billing_type'] == "CREDIT_CARD") {
                            $bullet = "<span class='bullet success me-2'></span>";
                            $status = "Paga";
                        } else if ($usuario['status'] == "ACTIVE") {
                            $bullet = "<span class='bullet warning me-2'></span>";
                            $status = "Aguardando pagamento";
                        } else if ($usuario['status'] == "OVERDUE") {
                            $bullet = "<span class='bullet danger me-2'></span>";
                            $status = "Atrasada";
                        } else {
                            $bullet = "<span class='bullet danger me-2'></span>";
                            $status = "Cancelada";
                        }

                        echo '
                            <tbody>
                                <tr>
                                    <td>' . $usuario['id'] . '</td>
                                    <td>' . $due_date . '</td>
                                    <td>' . $value . '</td>
                                    <td><div class="d-flex align-items-center">' . $bullet . $status . '</div></td>
                                    <td>
                                        <a href="' . INCLUDE_PATH_DASHBOARD . 'fatura?id=' . $usuario['id'] . '" class="btn btn-secondary">
                                            <i class="bx bx-show"></i>
                                        </a>
                                    </td>
                                </tr>
                            </tbody>
                        ';
                    }
                ?>
                </table>
            </div>
            <?php
                } else {
                    echo '
                            <div class="p-5 text-center">
                                <i class="bx bx-receipt" style="font-size: 3.5rem;"></i>
                                <p class="fw-semibold mb-4">Você não possui nenhum plano ativo!</p>
                            </div>
                        ';
                }
            ?>
            </div>
        </div>
    </div>
</form>

<?php } else { ?>
<div class="card__container grid one tabPanel" style="display: grid;">
    <div class="card__box grid">
        <div class="card table service-history-table">
            <?php if ($servicePurchases) { ?>
                <?php
                    $serviceStatusMap = [
                        'CONFIRMED' => ['Pago', 'success'],
                        'RECEIVED' => ['Pago', 'success'],
                        'RECEIVED_IN_CASH' => ['Pago', 'success'],
                        'DUNNING_RECEIVED' => ['Pago', 'success'],
                        'PENDING' => ['Aguardando pagamento', 'warning'],
                        'AWAITING_RISK_ANALYSIS' => ['Em análise', 'warning'],
                        'OVERDUE' => ['Atrasado', 'danger'],
                        'REFUNDED' => ['Reembolsado', 'danger'],
                        'PARTIALLY_REFUNDED' => ['Parcialmente reembolsado', 'warning'],
                        'REFUND_REQUESTED' => ['Reembolso solicitado', 'warning'],
                        'REFUND_IN_PROGRESS' => ['Reembolso em andamento', 'warning'],
                        'CHARGEBACK_REQUESTED' => ['Contestação solicitada', 'danger'],
                        'CHARGEBACK_DISPUTE' => ['Em contestação', 'danger'],
                        'AWAITING_CHARGEBACK_REVERSAL' => ['Aguardando reversão', 'warning'],
                        'DUNNING_REQUESTED' => ['Em cobrança', 'warning'],
                        'DELETED' => ['Cancelado', 'danger']
                    ];
                ?>
                <table>
                    <thead>
                        <tr>
                            <th class="small">Pedido</th>
                            <th class="small">Data</th>
                            <th class="small">Serviço</th>
                            <th class="small">Total</th>
                            <th class="small">Pagamento</th>
                            <th class="small">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($servicePurchases as $purchase) {
                            $paymentStatus = strtoupper((string) $purchase['payment_status']);
                            $statusInfo = $serviceStatusMap[$paymentStatus]
                                ?? ((int) $purchase['order_status'] === 1
                                    ? ['Pago', 'success']
                                    : ['Em processamento', 'warning']);
                            $billingType = strtoupper((string) $purchase['billing_type']);
                            $billingLabel = $billingType === 'CREDIT_CARD'
                                ? 'Cartão de crédito'
                                : ($billingType === 'PIX' ? 'Pix' : 'Não informado');
                            $purchaseTimestamp = strtotime((string) $purchase['purchase_date']);
                            $purchaseDate = $purchaseTimestamp === false
                                ? '-'
                                : date('d/m/Y H:i', $purchaseTimestamp);
                        ?>
                            <tr>
                                <td>#<?php echo (int) $purchase['order_id']; ?></td>
                                <td><?php echo htmlspecialchars($purchaseDate, ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="history-service-name">
                                    <?php echo htmlspecialchars((string) $purchase['primary_service'], ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if (!empty($purchase['additional_services'])) { ?>
                                        <small class="history-service-addons">
                                            Adicionais: <?php echo htmlspecialchars((string) $purchase['additional_services'], ENT_QUOTES, 'UTF-8'); ?>
                                        </small>
                                    <?php } ?>
                                </td>
                                <td>R$ <?php echo number_format((float) $purchase['total_value'], 2, ',', '.'); ?></td>
                                <td><?php echo htmlspecialchars($billingLabel, ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <div class="d-flex align-items-center">
                                        <span class="bullet <?php echo $statusInfo[1]; ?> me-2"></span>
                                        <?php echo htmlspecialchars($statusInfo[0], ENT_QUOTES, 'UTF-8'); ?>
                                    </div>
                                </td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            <?php } else { ?>
                <div class="p-5 text-center">
                    <i class="bx bx-receipt" style="font-size: 3.5rem;"></i>
                    <p class="fw-semibold mb-0">Você ainda não possui compras de serviços.</p>
                </div>
            <?php } ?>
        </div>
    </div>
</div>

<?php if ($serviceTotalPages > 1) {
    $paginationStart = max(1, $servicePage - 2);
    $paginationEnd = min($serviceTotalPages, $servicePage + 2);
    $servicePageUrl = static function (int $page): string {
        return INCLUDE_PATH_DASHBOARD . 'historico-de-faturas?tab=services&service_page=' . $page;
    };
?>
    <nav aria-label="Paginação das compras de serviços" class="d-flex justify-content-end mb-5 mt-3">
        <ul class="pagination justify-content-end align-items-center mb-0">
            <li class="page-item <?php echo $servicePage <= 1 ? 'disabled' : ''; ?>">
                <a class="page-link" href="<?php echo $servicePageUrl(max(1, $servicePage - 1)); ?>" aria-label="Página anterior">Anterior</a>
            </li>
            <?php if ($paginationStart > 1) { ?>
                <li class="page-item"><a class="page-link" href="<?php echo $servicePageUrl(1); ?>">1</a></li>
                <?php if ($paginationStart > 2) { ?>
                    <li class="page-item disabled"><span class="page-link">...</span></li>
                <?php } ?>
            <?php } ?>
            <?php for ($page = $paginationStart; $page <= $paginationEnd; $page++) { ?>
                <li class="page-item <?php echo $page === $servicePage ? 'active' : ''; ?>">
                    <a
                        class="page-link"
                        href="<?php echo $servicePageUrl($page); ?>"
                        <?php echo $page === $servicePage ? 'aria-current="page"' : ''; ?>
                    ><?php echo $page; ?></a>
                </li>
            <?php } ?>
            <?php if ($paginationEnd < $serviceTotalPages) { ?>
                <?php if ($paginationEnd < $serviceTotalPages - 1) { ?>
                    <li class="page-item disabled"><span class="page-link">...</span></li>
                <?php } ?>
                <li class="page-item">
                    <a class="page-link" href="<?php echo $servicePageUrl($serviceTotalPages); ?>"><?php echo $serviceTotalPages; ?></a>
                </li>
            <?php } ?>
            <li class="page-item <?php echo $servicePage >= $serviceTotalPages ? 'disabled' : ''; ?>">
                <a class="page-link" href="<?php echo $servicePageUrl(min($serviceTotalPages, $servicePage + 1)); ?>" aria-label="Próxima página">Próxima</a>
            </li>
        </ul>
    </nav>
<?php } ?>
<?php } ?>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>

<script>
    $(document).ready(function() {
        $('#checkAll').on('click', function() {
            $('.itemCheckbox').prop('checked', $(this).prop('checked'));
        });

        $('.itemCheckbox').on('click', function() {
            $('#checkAll').prop('indeterminate', true);

            if ($('.itemCheckbox:checked').length === $('.itemCheckbox').length) {
                $('#checkAll').prop('indeterminate', false);
                $('#checkAll').prop('checked', true);
            } else if ($('.itemCheckbox:checked').length === 0) {
                $('#checkAll').prop('indeterminate', false);
                $('#checkAll').prop('checked', false);
            }
        });
    });
</script>
