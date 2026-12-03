<?php

// ======================================================
// RENDERIZAR UMA CATEGORIA E SEUS PRODUTOS
// ======================================================

$productSql = "
    SELECT
        p.id,
        p.language,
        p.name,
        p.price,
        p.discount,
        p.link,
        p.without_price

    FROM tb_products p

    WHERE p.shop_id = :product_shop_id
      AND p.status = 1

      AND EXISTS (
          SELECT 1
          FROM tb_product_categories pc

          WHERE pc.shop_id = :category_shop_id
            AND pc.product_id = p.id
            AND pc.category_id = :category_id
      )
";

if ($language !== null) {
    $productSql .= " AND p.language = :language";
}

$productSql .= "
    ORDER BY p.id ASC
    LIMIT 12
";

$productStmt = $conn_pdo->prepare($productSql);

$params = [
    ':product_shop_id' => $shop_id,
    ':category_shop_id' => $shop_id,
    ':category_id' => $category['id']
];

if ($language !== null) {
    $params[':language'] = $language;
}

$productStmt->execute($params);

$products = $productStmt->fetchAll(PDO::FETCH_ASSOC);

// Não exibir categorias sem produtos
if (empty($products)) {
    return;
}


// Consulta das imagens
$imageStmt = $conn_pdo->prepare("
    SELECT usuario_id, nome_imagem, s3_path
    FROM imagens
    WHERE usuario_id = :product_id
    ORDER BY id ASC
    LIMIT 1
");

// Link da categoria
$categoryLink = INCLUDE_PATH_LOJA . 'c/' . $category['link'];

?>

<section class="category-products-section">

    <div class="category-products-header">

        <h4>
            <?= htmlspecialchars(
                $category['name'],
                ENT_QUOTES,
                'UTF-8'
            ) ?>
        </h4>

        <a
            href="<?= htmlspecialchars(
                $categoryLink,
                ENT_QUOTES,
                'UTF-8'
            ) ?>"
            class="btn-all-products"
        >
            <?= __('all_products') ?> →
        </a>

    </div>


    <div
        class="category-products-track"
        data-horizontal-scroll
    >

        <?php foreach ($products as $product): ?>

            <?php

            // Buscar imagem principal
            $imageStmt->execute([
                ':product_id' => $product['id']
            ]);

            $image = $imageStmt->fetch(PDO::FETCH_ASSOC);

            if ($image) {

                if (!empty($image['s3_path'])) {

                    $imageUrl = CDN_BASE_URL . $image['s3_path'];

                } else {

                    $imageUrl = CDN_BASE_URL
                        . 'products/'
                        . $image['usuario_id']
                        . '/'
                        . $image['nome_imagem'];
                }

            } else {

                $imageUrl = INCLUDE_PATH_DASHBOARD
                    . 'back-end/imagens/no-image.jpg';
            }


            // Preços
            $price = (float) $product['price'];
            $discount = (float) $product['discount'];

            $formattedPrice = formatHomePrice(
                $price,
                $product['language']
            );

            $hasDiscount = (
                $discount > 0 &&
                $discount < $price
            );

            $discountPercentage = $hasDiscount
                ? round((($price - $discount) / $price) * 100)
                : 0;

            $finalPrice = $hasDiscount
                ? formatHomePrice(
                    $discount,
                    $product['language']
                )
                : $formattedPrice;

            $productLink = INCLUDE_PATH_LOJA . $product['link'];

            ?>

            <div class="product-item">

                <a
                    href="<?= htmlspecialchars(
                        $productLink,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                    class="product-link"
                >

                    <div class="card">

                        <div class="product-image">

                            <?php if ($hasDiscount): ?>

                                <span class="card-discount small">
                                    <?= $discountPercentage ?>% OFF
                                </span>

                            <?php endif; ?>

                            <img
                                src="<?= htmlspecialchars(
                                    $imageUrl,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                                alt="<?= htmlspecialchars(
                                    $product['name'],
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                                loading="lazy"
                            >

                        </div>

                        <div class="card-body">

                            <p class="card-title mb-2">
                                <?= htmlspecialchars(
                                    $product['name'],
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>
                            </p>

                            <p class="card-btn">
                                <?= __('view_offer') ?>
                            </p>

                        </div>

                    </div>

                </a>

            </div>

        <?php endforeach; ?>

    </div>

    <p class="info-carousel">
        <?= __('info_carousel') ?> →
    </p>

</section>