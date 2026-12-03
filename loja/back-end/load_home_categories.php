<?php

use GeoIp2\Database\Reader;

header('Content-Type: application/json; charset=utf-8');

try {

    // ======================================================
    // INICIALIZAÇÃO DA LOJA
    // ======================================================

    require_once __DIR__ . '/../../config.php';

    function getCountryCode() {
        static $country = null;
        if ($country !== null) return $country;

        try {
            $reader = new Reader(__DIR__ . '/../geoip/GeoLite2-Country.mmdb');
            $ip = $_SERVER['REMOTE_ADDR'];
            $record = $reader->country($ip);
            $country = $record->country->isoCode;
        } catch (Exception $e) {
            $country = 'US';
        }

        return $country;
    }

    function detectLanguage($country) {
        global $urlLang;
        if (!empty($urlLang)) return $urlLang;

        $spanish = ['AR','CL','CO','MX','PE','VE','UY','PY','BO','EC','GT','HN','SV','NI','CR','PA','DO','CU'];
        $english = ['US','GB','CA','AU','NZ','IE'];

        if ($country === 'BR') return 'pt';
        if ($country === 'DE') return 'de';
        if (in_array($country, $spanish)) return 'es';
        if (in_array($country, $english)) return 'en';

        return 'pt'; // fallback SEO-safe
    }

    $country = getCountryCode();
    $currentLang = detectLanguage($country);
    $suggestedLang = detectLanguage($country);

    require __DIR__ . '/../includes/lang.php';



    // ======================================================
    // VALIDAR REQUISIÇÃO
    // ======================================================

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'message' => 'Método não permitido.'
        ]);

        exit;
    }


    // ======================================================
    // ID DA LOJA
    // ======================================================

    $shop_id = $_POST['shop_id'];


    // ======================================================
    // URL DA LOJA
    // ======================================================

    define('INCLUDE_PATH_LOJA', $_POST['shop_url']);


    // ======================================================
    // IDIOMA
    // ======================================================

    $language = match ($languageSegment) {
        'en/' => 'en',
        'de/' => 'de',
        'pt/' => 'pt',
        default => null
    };


    // ======================================================
    // PAGINAÇÃO
    // ======================================================

    $offset = isset($_POST['offset'])
        ? max(0, (int) $_POST['offset'])
        : 0;

    $limit = 20;


    // ======================================================
    // BUSCAR CATEGORIAS
    // ======================================================

    $sql = "
        SELECT
            c.id,
            c.name,
            c.link
        FROM tb_categories c
        WHERE c.shop_id = :shop_id
        AND c.status = 1
        AND (c.parent_category = 1 OR c.parent_category IS NULL)
    ";

    if ($language !== null) {
        $sql .= "
            AND EXISTS (
                SELECT 1
                FROM tb_product_categories pc
                INNER JOIN tb_products p
                    ON p.id = pc.product_id
                    AND p.shop_id = pc.shop_id
                WHERE pc.shop_id = c.shop_id
                AND pc.category_id = c.id
                AND p.status = 1
                AND p.language = :language
                LIMIT 1
            )
        ";
    }

    $sql .= "
        ORDER BY c.position ASC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $conn_pdo->prepare($sql);

    $stmt->bindValue(':shop_id', (int) $shop_id, PDO::PARAM_INT);
    $stmt->bindValue(':limit', (int) $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', (int) $offset, PDO::PARAM_INT);

    if ($language !== null) {
        $stmt->bindValue(':language', $language, PDO::PARAM_STR);
    }

    $stmt->execute();

    $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);


    // ======================================================
    // FORMATAÇÃO DE PREÇOS
    // ======================================================

    function formatHomePrice($price, $language)
    {
        $symbol = match ($language) {
            'pt', 'pt_br' => 'R$ ',
            'es', 'es_mx', 'en', 'en_us' => '$ ',
            'de', 'fr', 'it', 'nl', 'pt_pt' => '€ ',
            default => 'R$ '
        };

        return $symbol . number_format(
            (float) $price,
            2,
            ',',
            '.'
        );
    }


    // ======================================================
    // RENDERIZAR CATEGORIAS
    // ======================================================

    ob_start();

    foreach ($categories as $category) {

        include __DIR__ . '/../back-end/home_category_section.php';

    }

    $html = ob_get_clean();


    // ======================================================
    // VERIFICAR SE EXISTEM MAIS CATEGORIAS
    // ======================================================

    $hasMore = count($categories) === $limit;


    echo json_encode([
        'success' => true,
        'html' => $html,
        'has_more' => $hasMore,
        'next_offset' => $offset + count($categories)
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Não foi possível carregar mais categorias.',
        'error' => $e->getMessage()
    ]);

    error_log(
        'Erro ao carregar categorias da home: ' . $e->getMessage()
    );
}