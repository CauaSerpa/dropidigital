<?php

session_start();
ob_start();

include_once('../../config.php');

$dados = filter_input_array(INPUT_POST, FILTER_DEFAULT);

$status = (isset($_POST['status']) && $_POST['status'] == '1') ? 1 : 0;
$emphasis = (isset($_POST['emphasis']) && $_POST['emphasis'] == '1') ? 1 : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $tabela = 'tb_articles';

    $shop_id = filter_var(
        $_SESSION['shop_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $related_type = $_POST['related_type'] ?? 'product';

    if (
        !$shop_id ||
        !in_array($related_type, ['product', 'category'], true)
    ) {
        throw new RuntimeException(
            'Loja ou tipo de relacionamento inválido.'
        );
    }

    $category_id = null;
    $product_ids = [];

    if ($related_type === 'category') {

        $category_id = filter_var(
            $_POST['category_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($category_id) {

            $stmtCategory = $conn_pdo->prepare("
                SELECT id
                FROM tb_categories
                WHERE id = ?
                AND shop_id = ?
                LIMIT 1
            ");

            $stmtCategory->execute([
                $category_id,
                $shop_id
            ]);

            if (!$stmtCategory->fetchColumn()) {
                throw new RuntimeException(
                    'Categoria inválida para esta loja.'
                );
            }
        }

    } else {

        $submitted_ids = $_POST['product_id'] ?? [];

        if (!is_array($submitted_ids)) {
            $submitted_ids = [$submitted_ids];
        }

        foreach ($submitted_ids as $product_id) {

            $product_id = filter_var(
                $product_id,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            if ($product_id) {
                $product_ids[] = (int) $product_id;
            }
        }

        $product_ids = array_values(array_unique($product_ids));

        if (!empty($product_ids)) {

            $placeholders = implode(
                ',',
                array_fill(0, count($product_ids), '?')
            );

            $stmtProducts = $conn_pdo->prepare("
                SELECT id
                FROM tb_products
                WHERE shop_id = ?
                AND id IN ($placeholders)
            ");

            $stmtProducts->execute(
                array_merge([$shop_id], $product_ids)
            );

            $valid_ids = array_map(
                'intval',
                $stmtProducts->fetchAll(PDO::FETCH_COLUMN)
            );

            if (count($valid_ids) !== count($product_ids)) {
                throw new RuntimeException(
                    'Um ou mais produtos não pertencem à loja.'
                );
            }
        }
    }

    try {

        $conn_pdo->beginTransaction();

        /*
         * Cria o artigo
         */

        $sql = "
            INSERT INTO $tabela (
                shop_id,
                category_id,
                source_type,
                status,
                emphasis,
                name,
                content,
                seo_name,
                link,
                seo_description
            ) VALUES (
                :shop_id,
                :category_id,
                'manual',
                :status,
                :emphasis,
                :name,
                :content,
                :seo_name,
                :link,
                :seo_description
            )
        ";

        $stmt = $conn_pdo->prepare($sql);

        $stmt->bindValue(':shop_id', $shop_id, PDO::PARAM_INT);

        $stmt->bindValue(
            ':category_id',
            $category_id ?: null,
            $category_id ? PDO::PARAM_INT : PDO::PARAM_NULL
        );

        $stmt->bindValue(':status', $status, PDO::PARAM_INT);
        $stmt->bindValue(':emphasis', $emphasis, PDO::PARAM_INT);
        $stmt->bindValue(':name', $dados['name'] ?? '');
        $stmt->bindValue(':content', $dados['content'] ?? '');
        $stmt->bindValue(':seo_name', $dados['seo_name'] ?? '');
        $stmt->bindValue(':link', $dados['seo_link'] ?? '');
        $stmt->bindValue(':seo_description', $dados['seo_description'] ?? '');

        $stmt->execute();

        /*
         * ID do artigo criado
         */
        $ultimo_id = $conn_pdo->lastInsertId();

        /*
         * Produtos associados ao artigo
         */
        $product_ids = $_POST['product_id'] ?? [];

        if (!is_array($product_ids)) {
            $product_ids = [$product_ids];
        }

        /*
         * Remove valores vazios e duplicados
         */
        $product_ids = array_filter(
            array_unique($product_ids),
            fn($id) => filter_var($id, FILTER_VALIDATE_INT) !== false
        );

        /*
         * Cria os vínculos artigo x produto
         */
        if ($related_type === 'product' && !empty($product_ids)) {

            $sqlProduct = "
                INSERT INTO tb_article_products (
                    article_id,
                    product_id
                ) VALUES (
                    :article_id,
                    :product_id
                )
            ";

            $stmtProduct = $conn_pdo->prepare($sqlProduct);

            foreach ($product_ids as $product_id) {

                $stmtProduct->execute([
                    ':article_id' => $ultimo_id,
                    ':product_id' => $product_id
                ]);
            }
        }

        /*
         * Diretório das imagens
         */
        $diretorioImage = "./articles/$ultimo_id/";

        if (!is_dir($diretorioImage)) {
            mkdir($diretorioImage, 0755, true);
        }

        /*
         * Upload da imagem principal
         */
        if (
            isset($_FILES['image']) &&
            $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE
        ) {

            $fileName = $_FILES['image']['name'];
            $tmp_name = $_FILES['image']['tmp_name'];

            $uploadFile = $diretorioImage . basename($fileName);

            if (move_uploaded_file($tmp_name, $uploadFile)) {

                $sql = "
                    UPDATE $tabela
                    SET image = :image
                    WHERE id = :id
                ";

                $stmt = $conn_pdo->prepare($sql);

                $stmt->execute([
                    ':image' => $fileName,
                    ':id' => $ultimo_id
                ]);
            }
        }

        /*
         * Confirma todas as alterações
         */
        $conn_pdo->commit();

        $_SESSION['msgcad'] = "<p class='green'>Artigo criado com sucesso!</p>";

        header(
            "Location: " . INCLUDE_PATH_DASHBOARD . "artigos"
        );

        exit;

    } catch (Throwable $e) {

        /*
         * Desfaz tudo caso alguma etapa falhe
         */
        if ($conn_pdo->inTransaction()) {
            $conn_pdo->rollBack();
        }

        $_SESSION['msg'] = "<p class='red'>Erro ao criar o artigo!</p>";

        /*
         * Idealmente registrar o erro no log
         */
        error_log($e->getMessage());

        header(
            "Location: " . INCLUDE_PATH_DASHBOARD . "artigos"
        );

        exit;
    }
}