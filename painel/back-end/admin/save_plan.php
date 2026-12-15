<?php

require_once __DIR__ . '/../../../config.php';
require_once __DIR__ . '/plan_catalog.php';

session_start();


// =====================================================
// VALIDAR PERMISSÃO ADMINISTRATIVA
// =====================================================

$admin = $conn_pdo->prepare("
    SELECT permissions
    FROM tb_users
    WHERE id = ?
");

$admin->execute([
    (int) ($_SESSION['user_id'] ?? 0)
]);

if (
    isset($_SESSION['ready_site'])
    || !isPlanCatalogAdmin($admin->fetchColumn())
) {

    http_response_code(403);

    exit;
}


// =====================================================
// VALIDAR MÉTODO HTTP
// =====================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    header('Allow: POST');

    http_response_code(405);

    exit;
}


// =====================================================
// VALIDAR CSRF
// =====================================================

$token = $_POST['csrf_token'] ?? null;

if (
    !is_string($token)
    || empty($_SESSION['csrf_token'])
    || !hash_equals($_SESSION['csrf_token'], $token)
) {

    http_response_code(403);

    exit;
}


// =====================================================
// DEFINIR REDIRECIONAMENTO
// =====================================================

$action = $_POST['action'] ?? '';

$target = $action === 'create_plan'
    ? '?novo=1'
    : '';

$planId = planCatalogId(
    $_POST['plan_id'] ?? null
);

$isStatusChange = $action === 'set_status';

if ($isStatusChange) {

    $target = '?pagina=' . max(
        1,
        planCatalogId($_POST['pagina'] ?? null)
    );

} elseif ($planId) {

    $target = '?editar=' . $planId;
}


// =====================================================
// SALVAR PLANO E CICLOS
// =====================================================

try {

    $savedPlanId = savePlanCatalog(
        $conn_pdo,
        $_POST
    );

    if (!$isStatusChange) {

        $target = '?editar=' . $savedPlanId;
    }

    if ($action === 'create_plan') {

        $message = 'Plano cadastrado com sucesso.';

    } elseif ($action === 'edit_plan') {

        $message = 'Plano e ciclos atualizados com sucesso.';

    } elseif ($isStatusChange) {

        $message = ($_POST['status'] ?? '') === '1'
            ? 'Plano ativado com sucesso.'
            : 'Plano inativado com sucesso.';

    } else {

        $message = 'Alterações salvas com sucesso.';
    }

    $_SESSION['plan_catalog_notice'] = [
        'success',
        $message
    ];

} catch (InvalidArgumentException $exception) {

    $_SESSION['plan_catalog_notice'] = [
        'danger',
        $exception->getMessage()
    ];

} catch (Throwable $exception) {

    error_log(
        '[PLAN_CATALOG] Falha ao salvar o catálogo.'
    );

    $_SESSION['plan_catalog_notice'] = [
        'danger',
        'Não foi possível salvar as alterações.'
    ];
}


// =====================================================
// REDIRECIONAR
// =====================================================

header(
    'Location: '
    . INCLUDE_PATH_DASHBOARD
    . 'gerenciar-planos'
    . $target,
    true,
    303
);

exit;