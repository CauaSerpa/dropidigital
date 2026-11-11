<?php

declare(strict_types=1);

include_once('../../config.php');

header('Content-Type: application/json; charset=utf-8');

try {

    /**
     * =====================================================
     * 1. VALIDA IDIOMA
     * =====================================================
     */

    $language = trim(
        (string) ($_GET['language'] ?? '')
    );

    $allowedLanguages = [
        'pt_BR',
        'en_US',
        'es_ES',
        'de_DE',
        'fr_FR'
    ];

    if (!in_array($language, $allowedLanguages, true)) {
        throw new InvalidArgumentException(
            'Idioma Awin inválido ou não informado.'
        );
    }

    /**
     * =====================================================
     * 2. VALIDA CONEXÃO PDO
     * =====================================================
     */

    if (
        !isset($conn_pdo)
        || !$conn_pdo instanceof PDO
    ) {
        throw new RuntimeException(
            'Conexão PDO não encontrada.'
        );
    }

    /**
     * =====================================================
     * 3. IDENTIFICA LOJA
     * =====================================================
     */

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    $shopId = filter_var(
        $_SESSION['shop_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$shopId || $shopId <= 0) {
        http_response_code(401);

        throw new RuntimeException(
            'Sessão inválida. Faça login novamente.'
        );
    }

    /**
     * =====================================================
     * 4. BUSCA MARCAS E TOTAL DE PRODUTOS
     * =====================================================
     */

    $stmt = $conn_pdo->prepare("
        SELECT
            brand_id,
            brand_name,
            product_count
        FROM tb_awin_brands
        WHERE language = :language
          AND active = 1
        ORDER BY
            product_count DESC,
            brand_name ASC
    ");

    $stmt->execute([
        ':language' => $language
    ]);

    $brands = [];

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

        $brands[] = [
            'brand_id' => (string) $row['brand_id'],
            'name' => (string) $row['brand_name'],
            'products' => (int) $row['product_count'],
            'registered_products' => 0,
            'remaining_products' => 0,
            'progress_percentage' => 0
        ];
    }

    /**
     * =====================================================
     * 5. BUSCA PRODUTOS CADASTRADOS POR MARCA
     * =====================================================
     *
     * Uma única consulta para todas as marcas.
     *
     * Considera somente produtos existentes
     * na loja atual.
     */

    $registeredByBrand = [];

    if (!empty($brands)) {

        $stmt = $conn_pdo->prepare("
            SELECT
                asp.awin_brand_id,
                COUNT(DISTINCT asp.local_product_id)
                    AS registered_products

            FROM tb_awin_shop_products asp

            INNER JOIN tb_products p
                ON p.id = asp.local_product_id
                AND p.shop_id = asp.shop_id
                AND p.related = 'awin'

            INNER JOIN tb_awin_brands b
                ON b.brand_id = asp.awin_brand_id
                AND b.language = :language
                AND b.active = 1

            WHERE asp.shop_id = :shop_id

            GROUP BY asp.awin_brand_id
        ");

        $stmt->execute([
            ':language' => $language,
            ':shop_id' => $shopId
        ]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

            $registeredByBrand[
                (string) $row['awin_brand_id']
            ] = (int) $row['registered_products'];
        }
    }

    /**
     * =====================================================
     * 6. BUSCA ESTADO DE CONCLUSÃO DAS MARCAS
     * =====================================================
     */

    $completionByBrand = [];

    if (!empty($brands)) {

        $stmt = $conn_pdo->prepare("
            SELECT
                awin_brand_id,
                completion_reason,
                products_found
            FROM tb_product_import_jobs
            WHERE shop_id = :shop_id
            AND provider = 'awin'
            AND awin_language = :language
            AND status = 'completed'
            AND completion_reason IN (
                'limit_reached',
                'feeds_exhausted'
            )
            ORDER BY id DESC
        ");

        $stmt->execute([
            ':shop_id' => $shopId,
            ':language' => $language
        ]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

            $brandId = (string) $row['awin_brand_id'];

            if (isset($completionByBrand[$brandId])) {
                continue;
            }

            $completionByBrand[$brandId] = [
                'completion_reason' =>
                    (string) $row['completion_reason'],

                'products_found' =>
                    (int) $row['products_found']
            ];
        }
    }

    /**
     * =====================================================
     * 7. CALCULA PROGRESSO DAS MARCAS
     * =====================================================
     */

    foreach ($brands as &$brand) {

        $brandId = $brand['brand_id'];

        $total = (int) $brand['products'];

        $registered = (int) (
            $registeredByBrand[$brandId] ?? 0
        );

        $remaining = max(
            0,
            $total - $registered
        );

        $progress = $total > 0
            ? round(
                min(100, ($registered / $total) * 100),
                2
            )
            : 0;

        $completion = $completionByBrand[$brandId] ?? null;

        $completionReason = $completion
            ? (string) $completion['completion_reason']
            : null;

        $productsFound = $completion
            ? (int) $completion['products_found']
            : null;

        $feedCompleted =
            $completionReason === 'feeds_exhausted';

        $allProductsRegistered =
            $total > 0
            && $registered >= $total;

        $brand['registered_products'] = $registered;
        $brand['remaining_products'] = $remaining;
        $brand['progress_percentage'] = $progress;

        $brand['completion_reason'] = $completionReason;
        $brand['products_found'] = $productsFound;
        $brand['feed_completed'] = $feedCompleted;
        $brand['all_products_registered'] =
            $allProductsRegistered;
    }

    unset($brand);

    /**
     * =====================================================
     * 8. RETORNA RESULTADO JSON
     * =====================================================
     */

    echo json_encode([
        'success' => true,
        'brands' => $brands
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {

    if (http_response_code() === 200) {
        http_response_code(400);
    }

    echo
        'Erro awin-brands.php: ' . $e->getMessage()
    ;

    echo json_encode([
        'success' => false,
        'message' => 'Não foi possível carregar as marcas da Awin.'
    ], JSON_UNESCAPED_UNICODE);
}