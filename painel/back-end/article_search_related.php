<?php

session_start();

require_once('../../config.php');

header('Content-Type: application/json; charset=utf-8');

$search = trim((string) ($_POST['search'] ?? ''));
$type = $_POST['type'] ?? '';
$shop_id = filter_var(
    $_SESSION['shop_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (
    !$shop_id ||
    !in_array($type, ['product', 'category'], true) ||
    mb_strlen($search) < 3
) {
    echo json_encode([]);
    exit;
}

try {

    if ($type === 'product') {

        $sql = "
            SELECT
                id,
                name
            FROM tb_products
            WHERE shop_id = ?
            AND name LIKE ?
            ORDER BY name ASC
            LIMIT 20
        ";

    } else {

        $sql = "
            SELECT
                id,
                name
            FROM tb_categories
            WHERE shop_id = ?
            AND name LIKE ?
            ORDER BY name ASC
            LIMIT 20
        ";
    }

    $stmt = $conn_pdo->prepare($sql);

    $stmt->execute([
        $shop_id,
        '%' . $search . '%'
    ]);

    $results = [];

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

        $results[] = [
            'id' => (int) $row['id'],
            'text' => $row['name']
        ];
    }

    echo json_encode(
        $results,
        JSON_UNESCAPED_UNICODE
    );

} catch (Throwable $e) {

    error_log(
        'Erro ao pesquisar relacionamento do artigo: ' .
        $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([]);
}
