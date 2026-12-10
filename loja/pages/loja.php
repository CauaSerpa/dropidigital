<?php
// ======================================================
// NOVA HOME: PRODUTOS ORGANIZADOS POR CATEGORIA
// Scroll horizontal nativo + Ctrl + roda do mouse
// ======================================================

// Idioma atual
$language = match ($languageSegment) {
    'en/' => 'en',
    'de/' => 'de',
    'pt/' => 'pt',
    default => null
};

// Categorias principais que possuem produtos no idioma atual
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

$params = [
    ':shop_id' => $shop_id
];

// Filtra as categorias conforme o idioma dos produtos associados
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

    $params[':language'] = $language;
}

$sql .= "
    ORDER BY c.id ASC
    LIMIT 10
";

$stmt = $conn_pdo->prepare($sql);
$stmt->execute($params);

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

    return $symbol . number_format((float) $price, 2, ',', '.');
}
?>

<style>
    /* ==================================================
       SEÇÕES DE CATEGORIA
    ================================================== */

    .icon-link {
        text-decoration: none !important;
    }

    .category-products-section {
        margin-bottom: 38px;
    }

    .category-products-section .info-carousel {
        font-size: .875rem;
        margin-bottom: 0;
    }

    .category-products-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 15px;
        margin-bottom: 18px;
    }

    .category-products-header h4 {
        margin: 0;
        font-size: 1.35rem;
        font-weight: 600;
    }

    .category-products-header .btn-all-products {
        font-size: 0.875rem;
        font-weight: 600;
        text-decoration: none;
        white-space: nowrap;
    }


    /* ==================================================
       SCROLL HORIZONTAL
    ================================================== */

    .category-products-track {
        display: grid;
        grid-auto-flow: column;

        /* 5,2 produtos no computador */
        grid-auto-columns: calc((100% - 75px) / 5.2);

        gap: 15px;
        width: 100%;
        padding: 5px 0 15px;

        overflow-x: auto;
        overflow-y: hidden;

        scroll-snap-type: x proximity;
        scroll-behavior: smooth;

        -webkit-overflow-scrolling: touch;
        overscroll-behavior-x: contain;

        scrollbar-width: thin;
        scrollbar-color: #bdbdbd transparent;
    }

    /* Barra de rolagem para navegadores WebKit */
    .category-products-track::-webkit-scrollbar {
        height: 6px;
    }

    .category-products-track::-webkit-scrollbar-track {
        background: transparent;
    }

    .category-products-track::-webkit-scrollbar-thumb {
        background: #bdbdbd;
        border-radius: 10px;
    }

    .category-products-track::-webkit-scrollbar-thumb:hover {
        background: #888;
    }

    /* Cada produto */
    .category-products-track .product-item {
        min-width: 0;
        height: 100%;
        scroll-snap-align: start;
        text-align: left;
        margin-bottom: 0;
    }

    .category-products-track .product-link {
        display: block;
        height: 100%;
        color: inherit;
        text-decoration: none;
    }


    /* ==================================================
       CARD DO PRODUTO
    ================================================== */

    .category-products-track .card {
        height: 100%;
        overflow: hidden;
        border: none;
    }

    .category-products-track .product-image {
        position: relative;
        overflow: hidden;
        aspect-ratio: 1 / 1;
    }

    .category-products-track .product-image img {
        width: 100%;
        height: 100%;
        object-fit: contain;
        border-radius: .6rem;
    }

    .category-products-track .card-body {
        padding: 12px;
    }

    .category-products-track .card-title {
        font-size: 0.95rem;
        line-height: 1.4;
        /* min-height: 2.8em; */

        overflow: hidden;
        text-align: left;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
    }

    .category-products-track .card-price {
        font-size: 1.1rem;
        font-weight: 700;
        margin: 0;
    }

    .category-products-track .card-btn {
        font-size: .875rem;
        font-weight: 600;
        margin: 0;
        line-height: 1.4;
    }

    .category-products-track .old-price {
        font-size: 0.8rem;
        text-decoration: line-through;
        color: #888;
    }

    .category-products-track .card-discount {
        position: absolute;
        top: 4px;
        right: 0;
        left: auto;
        width: max-content;
        z-index: 1;

        font-size: .75rem;
        line-height: 2.2;

        background: #000;
        color: #fff;

        padding: 0 4px;
        border-radius: .3rem 0 0 .3rem;
    }

    /* ==================================================
       TABLETS
    ================================================== */

    @media (max-width: 991px) {
        .category-products-track {
            grid-auto-columns: calc((100% - 45px) / 3.2);
        }
    }


    /* ==================================================
       CELULARES
    ================================================== */

    @media (max-width: 575px) {

        .category-products-section:not(:last-of-type) {
            padding-bottom: 14px;
            margin-bottom: 14px;
            border-bottom: 1px solid #ddd;
        }

        .category-products-section:last-of-type {
            margin-bottom: 28px;
        }

        .category-products-header {
            margin-bottom: 12px;
        }

        .category-products-header h4 {
            font-size: 1.1rem;
        }

        .category-products-header .btn-all-products {
            font-size: 0.8rem;
        }

        .category-products-track {
            /* 3,2 produtos no celular */
            grid-auto-columns: calc((100% - 30px) / 3.4);

            gap: 15px;

            scrollbar-width: none;
            padding-bottom: 10px;
        }

        .category-products-track::-webkit-scrollbar {
            display: none;
        }

        .category-products-track .card-body {
            padding: 9px;
        }

        .category-products-track .card-title {
            font-size: 0.85rem;
        }

        .category-products-track .card-price {
            font-size: 0.95rem;
        }
    }
</style>

<?php
    $sql = "
        SELECT
            facebook,
            x,
            pinterest,
            instagram,
            youtube,
            tiktok,
            whatsapp
        FROM tb_shop
        WHERE id = :id
    ";

    $stmt = $conn_pdo->prepare($sql);
    $stmt->bindValue(':id', (int) $shop_id, PDO::PARAM_INT);
    $stmt->execute();

    $social_medias = $stmt->fetch(PDO::FETCH_ASSOC);
?>

<?php
    // Redes sociais disponíveis
    $socialMedias = [
        'instagram' => [
            'name' => 'Instagram',
            'icon' => 'fa-brands fa-instagram'
        ],
        'youtube' => [
            'name' => 'YouTube',
            'icon' => 'fa-brands fa-youtube'
        ],
        'whatsapp' => [
            'name' => 'WhatsApp',
            'icon' => 'fa-brands fa-whatsapp'
        ],
        'facebook' => [
            'name' => 'Facebook',
            'icon' => 'fa-brands fa-facebook-f'
        ],
        'x' => [
            'name' => 'X',
            'icon' => 'fa-brands fa-x-twitter'
        ],
        'pinterest' => [
            'name' => 'Pinterest',
            'icon' => 'fa-brands fa-pinterest'
        ],
        'tiktok' => [
            'name' => 'TikTok',
            'icon' => 'fa-brands fa-tiktok'
        ]
    ];

    // Redes sociais cadastradas
    $activeSocialMedias = [];

    foreach ($socialMedias as $field => $social) {

        $url = trim($social_medias[$field] ?? '');

        if ($url === '') {
            continue;
        }

        // Tratamento do número do WhatsApp
        if ($field === 'whatsapp') {

            $number = preg_replace('/\D/', '', $url);

            if (empty($number)) {
                continue;
            }

            $url = 'https://wa.me/' . $number;
        }

        // Validar URL
        if (
            !filter_var($url, FILTER_VALIDATE_URL) ||
            !in_array(
                strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''),
                ['http', 'https'],
                true
            )
        ) {
            continue;
        }

        $activeSocialMedias[] = [
            'name' => $social['name'],
            'icon' => $social['icon'],
            'url' => $url
        ];
    }
?>

<?php if (!empty($activeSocialMedias)): ?>

    <div class="d-flex flex-wrap gap-3 justify-content-center mb-3">

        <?php foreach ($activeSocialMedias as $social): ?>

            <a
                href="<?php echo htmlspecialchars($social['url'], ENT_QUOTES, 'UTF-8'); ?>"
                class="icon-link"
                target="_blank"
                rel="noopener noreferrer"
                title="<?php echo $social['name']; ?>"
                aria-label="<?php echo $social['name']; ?>"
            >
                <i class="<?php echo $social['icon']; ?> fs-3"></i>
            </a>

        <?php endforeach; ?>

    </div>

<?php endif; ?>

<div class="container category-products-container">

    <?php foreach ($categories as $category): ?>

        <?php
            include './back-end/home_category_section.php';
        ?>

    <?php endforeach; ?>

</div>

<?php if (count($categories) === 10): ?>

    <div class="load-more-categories-container text-center">

        <button
            type="button"
            id="load-more-categories"
            class="btn btn-dark px-4 py-2"
            data-offset="10"
        >
            <?= __('load_more_categories') ?>
        </button>

    </div>

<?php endif; ?>


<!-- ======================================================
     SCROLL COM CTRL + RODA DO MOUSE
====================================================== -->

<script>
document.addEventListener('DOMContentLoaded', function () {

    const scrollAreas = document.querySelectorAll(
        '[data-horizontal-scroll]'
    );

    scrollAreas.forEach(function (area) {

        area.addEventListener('wheel', function (event) {

            // Só intercepta quando Ctrl estiver pressionado
            if (!event.ctrlKey) {
                return;
            }

            // Evita o zoom padrão do navegador
            event.preventDefault();

            // Move horizontalmente conforme a roda do mouse
            const movement = event.deltaY !== 0
                ? event.deltaY
                : event.deltaX;

            area.scrollBy({
                left: movement,
                behavior: 'auto'
            });

        }, {
            passive: false
        });

    });

});
</script>

<!-- ======================================================
     LISTAGEM DE CATEGORIAS
====================================================== -->

<script>
jQuery(function ($) {

    const button = $('#load-more-categories');

    if (!button.length) {
        return;
    }

    button.on('click', function () {

        const currentButton = $(this);

        if (currentButton.data('loading')) {
            return;
        }

        const offset = parseInt(
            currentButton.attr('data-offset'),
            10
        );

        currentButton.data('loading', true);

        const originalText = currentButton.text();

        currentButton.prop('disabled', true);
        currentButton.text('Carregando...');


        $.ajax({
            url: './back-end/load_home_categories.php',
            type: 'POST',
            dataType: 'json',

            data: {
                offset: offset,
                shop_id: <?= $shop_id; ?>,
                shop_url: "<?= INCLUDE_PATH_LOJA ?>"
            },

            success: function (response) {

                if (!response.success) {
                    alert(
                        response.message || 'Erro ao carregar categorias.'
                    );
                    return;
                }

                // Adicionar novas categorias
                if (response.html) {

                    $('.category-products-container').append(
                        response.html
                    );

                }

                // Atualizar offset
                currentButton.attr(
                    'data-offset',
                    response.next_offset
                );

                // Remover botão quando não houver mais categorias
                if (!response.has_more) {

                    currentButton.closest(
                        '.load-more-categories-container'
                    ).remove();

                }

            },

            error: function (xhr) {

                console.error(
                    'Erro AJAX:',
                    xhr.responseText
                );

                alert(
                    'Não foi possível carregar mais categorias. Tente novamente.'
                );

            },

            complete: function () {

                if (!currentButton.closest('body').length) {
                    return;
                }

                currentButton.data('loading', false);

                currentButton.prop('disabled', false);
                currentButton.text(originalText);

            }

        });

    });

});
</script>