<?php

function serviceCheckoutJson(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function serviceCheckoutAuthenticatedContext(PDO $conn): array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $shopId = (int) ($_SESSION['shop_id'] ?? 0);
    if ($userId < 1 || $shopId < 1) {
        serviceCheckoutJson(403, ['status' => 403, 'message' => 'Sessão inválida.']);
    }

    $stmt = $conn->prepare(
        'SELECT 1 FROM tb_shop_users WHERE user_id = :user_id AND shop_id = :shop_id LIMIT 1'
    );
    $stmt->execute([':user_id' => $userId, ':shop_id' => $shopId]);
    if (!$stmt->fetchColumn()) {
        serviceCheckoutJson(403, ['status' => 403, 'message' => 'Loja não autorizada.']);
    }

    return ['user_id' => $userId, 'shop_id' => $shopId];
}

function serviceCheckoutValidateCsrf(array $data): void
{
    $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
    $submittedToken = (string) ($data['csrf_token'] ?? '');
    if ($sessionToken === '' || $submittedToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        serviceCheckoutJson(419, ['status' => 419, 'message' => 'Sessão expirada. Atualize a página.']);
    }
}

function serviceCheckoutDecodeParams(): array
{
    $encoded = (string) ($_POST['params'] ?? '');
    $decoded = base64_decode($encoded, true);
    if ($decoded === false) {
        serviceCheckoutJson(400, ['status' => 400, 'message' => 'Dados do checkout inválidos.']);
    }

    $data = [];
    parse_str($decoded, $data);
    return $data;
}

function serviceCheckoutIsServicePurchase(array $data): bool
{
    $items = json_decode((string) ($data['selectedServices'] ?? ''), true);
    return is_array($items)
        && isset($items[0]['type'])
        && $items[0]['type'] === 'service';
}

function serviceCheckoutPrice(array $service): float
{
    $discount = round((float) $service['discount'], 2);
    return $discount > 0 ? $discount : round((float) $service['price'], 2);
}

function serviceCheckoutBuildCart(PDO $conn, array $data): array
{
    $items = json_decode((string) ($data['selectedServices'] ?? ''), true);
    if (!is_array($items) || !$items || ($items[0]['type'] ?? '') !== 'service') {
        serviceCheckoutJson(422, ['status' => 422, 'message' => 'Serviço inválido.']);
    }

    $primaryId = filter_var($items[0]['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$primaryId || $primaryId < 1) {
        serviceCheckoutJson(422, ['status' => 422, 'message' => 'Serviço inválido.']);
    }

    $primaryStmt = $conn->prepare(
        'SELECT id, name, price, discount FROM tb_services WHERE id = :id AND status = 1 LIMIT 1'
    );
    $primaryStmt->execute([':id' => $primaryId]);
    $primary = $primaryStmt->fetch(PDO::FETCH_ASSOC);
    if (!$primary) {
        serviceCheckoutJson(422, ['status' => 422, 'message' => 'Serviço indisponível.']);
    }

    $allowedStmt = $conn->prepare(
        'SELECT s.id, s.name, s.price, s.discount
         FROM tb_service_services relation
         INNER JOIN tb_services s ON s.id = relation.associated_service_id AND s.status = 1
         WHERE relation.service_id = :service_id'
    );
    $allowedStmt->execute([':service_id' => $primaryId]);
    $allowed = [];
    foreach ($allowedStmt->fetchAll(PDO::FETCH_ASSOC) as $service) {
        $allowed[(int) $service['id']] = $service;
    }

    $cart = [$primary];
    $seen = [(int) $primaryId => true];
    foreach (array_slice($items, 1) as $item) {
        if (($item['type'] ?? '') !== 'service') {
            continue;
        }
        $itemId = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$itemId || isset($seen[(int) $itemId]) || !isset($allowed[(int) $itemId])) {
            if ($itemId && !isset($seen[(int) $itemId])) {
                serviceCheckoutJson(422, ['status' => 422, 'message' => 'Serviço adicional inválido.']);
            }
            continue;
        }
        $seen[(int) $itemId] = true;
        $cart[] = $allowed[(int) $itemId];
    }

    $total = 0.0;
    foreach ($cart as &$item) {
        $item['calculated_price'] = serviceCheckoutPrice($item);
        $total += $item['calculated_price'];
    }
    unset($item);

    $total = round($total, 2);
    if ($total <= 0) {
        serviceCheckoutJson(422, ['status' => 422, 'message' => 'O serviço não possui um valor válido para cobrança.']);
    }

    return ['items' => $cart, 'total' => $total, 'primary_id' => (int) $primaryId];
}

function serviceCheckoutApprovedStatus(string $status): bool
{
    return in_array(strtoupper($status), ['CONFIRMED', 'RECEIVED'], true);
}

function serviceCheckoutUpdateOrderStatus(PDO $conn, int $orderId, string $paymentStatus): bool
{
    $orderStatus = serviceCheckoutApprovedStatus($paymentStatus) ? 1 : 0;
    $stmt = $conn->prepare(
        'UPDATE tb_orders
         SET status = :new_status
         WHERE id = :id AND status <> :current_status'
    );
    $stmt->execute([
        ':new_status' => $orderStatus,
        ':id' => $orderId,
        ':current_status' => $orderStatus
    ]);

    return $orderStatus === 1 && $stmt->rowCount() === 1;
}

