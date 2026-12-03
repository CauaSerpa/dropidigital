<style>
    .listProducts .row
    {
        --bs-gutter-x: 1rem !important;
        --bs-gutter-y: 1rem !important;
    }
    
    .accordion-button:not(.collapsed) {
        color: inherit !important;
        background-color: transparent !important;
    }

    @media (max-width: 575px) {
        .card-title {
            font-size: 0.85rem;
            line-height: 1.4;
            /* min-height: 2.8em; */
            overflow: hidden;
            text-align: left;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
        }

        .card-prices {
            flex-direction: column;
        }
    }
</style>

<div class="listProducts container">
    <div class="row p-4">
        <nav class="mb-2" aria-label="breadcrumb">
            <ol class="breadcrumb">
                <?php
                    // Nome da tabela para a busca
                    $tabela = 'tb_categories';

                    $sql = "SELECT name, link FROM $tabela WHERE id = :id";

                    // Preparar e executar a consulta
                    $stmt = $conn_pdo->prepare($sql);
                    $stmt->bindParam(':id', $category['parent_category']);
                    $stmt->execute();

                    // Recuperar o nome
                    $parent_category = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($category['parent_category'] == 1)
                    {
                        echo '<li class="breadcrumb-item small"><a href="' . INCLUDE_PATH_LOJA . '" class="text-decoration-none">' . __('home_page') . '</a></li>';
                    } else {
                        echo '<li class="breadcrumb-item small"><a href="' . INCLUDE_PATH_LOJA . '" class="text-decoration-none">' . __('home_page') . '</a></li>';
                        echo '<li class="breadcrumb-item small ms-2"><a href="' . INCLUDE_PATH_LOJA . 'c/' . $parent_category['link'] . '" class="text-decoration-none">' . $parent_category['name'] . '</a></li>';
                    }
                ?>
                <li class="breadcrumb-item small fw-semibold text-body-secondary text-decoration-none ms-2 active" aria-current="page"><?php echo $category['name']; ?></li>
            </ol>
        </nav>
        <div class="col-sm-3">
            <!-- <div class="card p-3 mb-3">
                <h4><?= __('filter') ?></h4>
            </div> -->

            <?php
                $sqlSubcategories = "
                    SELECT c.id, c.name, c.link
                    FROM tb_categories c
                    WHERE c.parent_category = :parent_category
                    AND c.parent_category != 1
                    AND c.status = 1
                    ORDER BY c.name ASC
                ";

                $stmtSubcategories = $conn_pdo->prepare($sqlSubcategories);
                $stmtSubcategories->bindParam(':parent_category', $category['id'], PDO::PARAM_INT);
                $stmtSubcategories->execute();

                $subcategories = $stmtSubcategories->fetchAll(PDO::FETCH_ASSOC);
            ?>

            <?php if (!empty($subcategories)): ?>
                <div class="mb-3">
                    <h5><?= __('subcategories') ?></h5>

                    <?php foreach ($subcategories as $subcategory): ?>
                        <li>
                            <a href="<?= INCLUDE_PATH_LOJA . 'c/' . $subcategory['link']; ?>"
                            class="list-group-item list-group-item-action border-0 px-0">
                                <?= htmlspecialchars($subcategory['name']); ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Descrição da categoria (opcional) -->
            <?php
                // Descrição completa da categoria
                $categoryDescription = trim($category['description'] ?? '');

                // Gerar resumo sem tags HTML
                $descriptionText = trim(
                    preg_replace('/\s+/u', ' ', strip_tags($categoryDescription))
                );

                // Limite de palavras do resumo lateral
                $descriptionWordLimit = 35;

                $descriptionWords = preg_split('/\s+/u', $descriptionText, -1, PREG_SPLIT_NO_EMPTY);

                $descriptionTruncated = count($descriptionWords) > $descriptionWordLimit;

                $descriptionSummary = implode(
                    ' ',
                    array_slice($descriptionWords, 0, $descriptionWordLimit)
                );

                if ($descriptionTruncated) {
                    $descriptionSummary .= '...';
                }
            ?>

            <!-- Resumo da categoria -->
            <?php if (!empty($categoryDescription)): ?>
                <div class="category-description-summary mb-4">
                    <h5><?= __('description') ?></h5>

                    <p class="small text-body-secondary mb-2">
                        <?= htmlspecialchars($descriptionSummary, ENT_QUOTES, 'UTF-8'); ?>
                    </p>

                    <?php if ($descriptionTruncated): ?>
                        <a href="#category-full-description" class="small fw-semibold text-decoration-none">
                            <?= __('read_more') ?>
                            <i class="bi bi-arrow-down ms-1"></i>
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

        </div>
        <div class="col-sm-9">
            <div class="row g-3">
                <?php
                    // Paginação
                    $limite = 48; // quantidade de produtos por página
                    $paginaAtual = isset($_GET['page']) && $_GET['page'] > 0 ? (int)$_GET['page'] : 1;
                    $offset = ($paginaAtual - 1) * $limite;


                    
                    $categoryIds = [$category['id']]; // categoria atual

                    foreach ($subcategories as $subcategory) {
                        $categoryIds[] = $subcategory['id'];
                    }

                    $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));


                
                    $sqlTotal = "
                        SELECT COUNT(*)
                        FROM tb_products p
                        WHERE p.status = 1
                        AND EXISTS (
                            SELECT 1
                            FROM tb_product_categories pc
                            WHERE pc.shop_id = ?
                            AND pc.product_id = p.id
                            AND pc.category_id IN ($placeholders)
                        )
                    ";

                    $paramsTotal = array_merge([$shop_id], $categoryIds);

                    $stmtTotal = $conn_pdo->prepare($sqlTotal);
                    $stmtTotal->execute($paramsTotal);

                    $totalRegistros = (int)$stmtTotal->fetchColumn();
                    $totalPaginas = ceil($totalRegistros / $limite);
                
                    $sql = "
                        SELECT
                            p.id,
                            p.language,
                            p.name,
                            p.price,
                            p.discount,
                            p.link, 
                            p.without_price
                        FROM tb_products p
                        INNER JOIN (
                            SELECT DISTINCT p2.id
                            FROM tb_product_categories pc
                            INNER JOIN tb_products p2
                                ON p2.id = pc.product_id
                            WHERE pc.shop_id = ?
                            AND pc.category_id IN ($placeholders)
                            AND p2.status = 1
                            ORDER BY p2.id ASC
                            LIMIT ? OFFSET ?
                        ) ids ON ids.id = p.id
                        ORDER BY p.id ASC
                    ";

                    $params = array_merge(
                        [$shop_id],
                        $categoryIds,
                        [$limite, $offset]
                    );

                    $stmt = $conn_pdo->prepare($sql);

                    foreach ($params as $i => $value) {
                        $type = PDO::PARAM_INT;
                        $stmt->bindValue($i + 1, $value, $type);
                    }

                    $stmt->execute();

                    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // Loop através dos resultados e exibir todas as colunas
                    foreach ($products as $product) {
                        // Consulta SQL para selecionar todas as colunas com base no ID
                        $sql = "SELECT * FROM imagens WHERE usuario_id = :usuario_id ORDER BY id ASC LIMIT 1";

                        // Preparar e executar a consulta
                        $stmt = $conn_pdo->prepare($sql);
                        $stmt->bindParam(':usuario_id', $product['id']);
                        $stmt->execute();

                        // Recuperar os resultados
                        $imagens = $stmt->fetchAll(PDO::FETCH_ASSOC);

                        // Formatacao da moeda
                        $currencySymbol = match ($product['language']) {
                            'pt', 'pt_br' => 'R$ ',
                            'es', 'es_mx' => '$ ',
                            'de', 'fr', 'it', 'nl', 'pt_pt' => '€ ',
                            'en', 'en_us' => '$ ',
                            default => 'R$ ',
                        };

                        // Formatação preço
                        $preco = $product['price'];

                        // Transforma o número no formato "R$ 149,90"
                        $price = $currencySymbol . number_format($preco, 2, ",", ".");

                        // Formatação preço com desconto
                        $desconto = $product['discount'];

                        // Transforma o número no formato "R$ 149,90"
                        $discount = $currencySymbol . number_format($desconto, 2, ",", ".");

                        // Calcula a porcentagem de desconto
                        if ($product['price'] != 0) {
                            $porcentagemDesconto = (($product['price'] - $product['discount']) / $product['price']) * 100;
                        } else {
                            // Lógica para lidar com o caso em que $product['price'] é zero
                            $porcentagemDesconto = 0; // Ou outro valor padrão
                        }

                        // Arredonda o resultado para duas casas decimais
                        $porcentagemDesconto = round($porcentagemDesconto, 0);

                        if ($product['discount'] == "0.00") {
                            $activeDiscount = "d-none";

                            $priceAfterDiscount = $price;
                        } else {
                            $activeDiscount = "";

                            $priceAfterDiscount = $discount;
                            $discount = $price;
                        }

                        // Link do produto
                        $link = INCLUDE_PATH_LOJA . $product['link'];

                        if ($product['without_price']) {
                            $priceAfterDiscount = "<a href='" . $link . "' class='btn btn-dark small px-3 py-1'>Saiba Mais</a>";
                        }

                        echo '<div class="col-sm-3 numBanner d-grid">';
                        echo '<a href="' . $link . '" class="product-link d-grid">';
                        echo '<div class="card">';

                        if ($imagens) {
                            foreach ($imagens as $imagem) {
                                if (!empty($imagem['s3_path'])) {
                                    $product['imagem_url'] = CDN_BASE_URL . $imagem['s3_path'];
                                } else {
                                    $product['imagem_url'] = CDN_BASE_URL . 'products/' . $imagem['usuario_id'] . '/' . $imagem['nome_imagem'];
                                }

                                echo '<div class="product-image">';
                                echo '<span class="card-discount small ' . $activeDiscount . '">' . $porcentagemDesconto . '% OFF</span>';
                                echo '<img src="' . $product['imagem_url'] . '" class="card-img-top" alt="' . $product['name'] . '">';
                                echo '</div>';
                            }
                        } else {
                            echo '<div class="product-image">';
                            echo '<span class="card-discount small ' . $activeDiscount . '">' . $porcentagemDesconto . '% OFF</span>';
                            echo '<img src="' . INCLUDE_PATH_DASHBOARD . 'back-end/imagens/no-image.jpg" class="card-img-top" alt="' . $product['name'] . '">';
                            echo '</div>';
                        }

                        echo '<div class="card-body">';
                        echo '<p class="card-title mb-0">' . $product['name'] . '</p>';
                        echo '<div class="card-prices d-flex mb-3">';
                        echo '<small class="fw-semibold text-body-secondary text-decoration-line-through me-2 ' . $activeDiscount . '">' . $discount . '</small>';
                        echo '<h4 class="card-text">' . $priceAfterDiscount . '</h4>';
                        echo '</div>';
                        echo '</div>';
                        echo '</div>';
                        echo '</a>';
                        echo '</div>';
                    }
                ?>
            </div>
        </div>

        <?php if ($totalPaginas > 1): ?>
        <style>
            .line {
                height: 80%;
                width: 1px;
                background-color: #dedede;
            }
            
            .pagination.categories li {
                margin: 0 !important;
            }
            
            .pagination.categories li.active .page-link {
                --bs-btn-color: #fff;
                --bs-btn-border-width: 1px;
                --bs-btn-border-color: #212529;
                --bs-btn-border-radius: .375rem;
                --bs-btn-bg: #212529;
                color: var(--bs-btn-color) !important;
                border: var(--bs-btn-border-width) solid var(--bs-btn-border-color);
                background-color: var(--bs-btn-bg);
            }
            
            .pagination.categories li.active:hover .page-link {
                --bs-btn-hover-color: #fff;
                --bs-btn-hover-bg: #424649;
                --bs-btn-hover-border-color: #373b3e;
                color: var(--bs-btn-hover-color) !important;
                background-color: var(--bs-btn-hover-bg);
                border-color: var(--bs-btn-hover-border-color);
            }
            
            .pagination.categories li .page-link {
                color: #838694 !important;
                line-height: 1.5 !important;
                text-decoration: none !important;
            }
        </style>
        
        <!-- Paginação -->
        <nav aria-label="Page navigation example" class="d-flex align-items-center justify-content-end">
            <form method="get" class="form-inline d-flex align-items-center justify-content-end w-25">
                <label for="goto_page" class="text-end me-3 mb-0">Ir para página:</label>
                <div class="input-group" style="align-items: center; width: max-content;">
                    <input
                        type="number"
                        id="goto_page"
                        name="page"
                        class="form-control"
                        style="padding: .375rem .75rem; width: 70px; max-width: 70px;"
                        min="1"
                        max="<?= $totalPaginas; ?>"
                        value="<?= $paginaAtual; ?>"
                    >
                    <button type="submit" class="btn btn-dark ml-2">Ir</button>
                </div>
            </form>
            
            <div class="line ms-3 me-3"></div>
            
            <ul class="pagination categories justify-content-end align-items-center mb-0">
                <!-- Números das páginas -->
                <?php
                    $intervalo = 2; // Número de páginas antes e depois da página atual
                    $inicio = max(1, $paginaAtual - $intervalo);
                    $fim = min($totalPaginas, $paginaAtual + $intervalo);
        
                    // Primeira página
                    if ($inicio > 1) {
                        echo '<li class="page-item"><a class="page-link" href="?page=1&search=' . urlencode($search) . '">1</a></li>';
                        if ($inicio > 2) {
                            echo '<li class="page-item disabled"><span class="page-link">...</span></li>';
                        }
                    }
        
                    // Páginas antes e depois da atual
                    for ($i = $inicio; $i <= $fim; $i++) {
                        if ($i == $paginaAtual) {
                            echo '<li class="page-item active"><a class="page-link" href="?page=' . $i . '&search=' . urlencode($search) . '">' . $i . '</a></li>';
                        } else {
                            echo '<li class="page-item"><a class="page-link" href="?page=' . $i . '&search=' . urlencode($search) . '">' . $i . '</a></li>';
                        }
                    }
        
                    // Última página
                    if ($fim < $totalPaginas) {
                        if ($fim < $totalPaginas - 1) {
                            echo '<li class="page-item disabled"><span class="page-link">...</span></li>';
                        }
                        echo '<li class="page-item"><a class="page-link" href="?page=' . $totalPaginas . '&search=' . urlencode($search) . '">' . $totalPaginas . '</a></li>';
                    }
                ?>
            </ul>
        </nav>
        <?php endif; ?>

        <!--Listar FAQ-->
        <?php
            $sqlFaq = "SELECT id, question, answer 
                        FROM tb_category_faqs 
                        WHERE category_id = :category_id 
                        ORDER BY position ASC";

            $stmtFaq = $conn_pdo->prepare($sqlFaq);
            $stmtFaq->bindParam(':category_id', $category['id'], PDO::PARAM_INT);
            $stmtFaq->execute();
            $faqs = $stmtFaq->fetchAll(PDO::FETCH_ASSOC);
        ?>

        <!-- Conteúdo SEO completo da categoria -->
        <?php if (!empty($categoryDescription) || !empty($faqs)): ?>

            <hr class="my-4">

            <section class="col-12 category-seo-content">

                <?php if (!empty($categoryDescription)): ?>
                    <div id="category-full-description" class="category-full-description mb-5">
                        <?= $categoryDescription; ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($faqs)): ?>
                    <div class="category-faq mb-4">
                        <h2 class="h4 fw-semibold mb-4">
                            <?= __('category_faq') ?>
                        </h2>

                        <div class="accordion" id="accordionFaq">
                            <?php foreach ($faqs as $faq): ?>
                                <div class="accordion-item">
                                    <h3 class="accordion-header" id="heading<?= (int)$faq['id']; ?>">
                                        <button
                                            class="accordion-button collapsed"
                                            type="button"
                                            data-bs-toggle="collapse"
                                            data-bs-target="#collapse<?= (int)$faq['id']; ?>"
                                            aria-expanded="false"
                                            aria-controls="collapse<?= (int)$faq['id']; ?>"
                                        >
                                            <?= htmlspecialchars($faq['question'], ENT_QUOTES, 'UTF-8'); ?>
                                        </button>
                                    </h3>

                                    <div
                                        id="collapse<?= (int)$faq['id']; ?>"
                                        class="accordion-collapse collapse"
                                        aria-labelledby="heading<?= (int)$faq['id']; ?>"
                                        data-bs-parent="#accordionFaq"
                                    >
                                        <div class="accordion-body">
                                            <?= nl2br(htmlspecialchars($faq['answer'], ENT_QUOTES, 'UTF-8')); ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

            </section>
        <?php endif; ?>

    </div>
</div>