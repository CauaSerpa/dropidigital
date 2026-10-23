<?php
    use Aws\S3\S3Client;
    use Aws\Exception\AwsException;

    require_once __DIR__ . '/../../back-end/indexnow/App/IndexNowService.php';
    require_once dirname(dirname(dirname(__DIR__))) . '/vendor/autoload.php';

    // A sessão e o config.php são carregados pelo fluxo atual do painel.
    $shopId = filter_var(
        $_SESSION['shop_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$shopId || $shopId <= 0) {
        http_response_code(403);
        exit('Sessão de loja inválida.');
    }

    $s3 = new S3Client([
        'version' => 'latest',
        'region'  => $_ENV['AWS_REGION'],
        'credentials' => [
            'key'    => $_ENV['AWS_ACCESS_KEY_ID'],
            'secret' => $_ENV['AWS_SECRET_ACCESS_KEY'],
        ],
    ]);

    $bucket = $_ENV['AWS_BUCKET'];

    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

    if (!$id || $id <= 0) {
        $_SESSION['msg'] = "<p class='red'>Produto inválido.</p>";
        header("Location: " . INCLUDE_PATH_DASHBOARD . "produtos");
        exit;
    }

    $imagens = [];
    $productLink = '';
    $produtoRemovido = false;

    try {
        $conn_pdo->beginTransaction();

        // 1. Localiza e bloqueia o produto da loja autenticada.
        $stmt = $conn_pdo->prepare("
            SELECT id, shop_id, link, status
            FROM tb_products
            WHERE id = :id
            AND shop_id = :shop_id
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->execute([
            ':id' => $id,
            ':shop_id' => $shopId,
        ]);

        $produto = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$produto) {
            throw new RuntimeException('Produto não encontrado nesta loja.');
        }

        $productLink = (string) $produto['link'];

        // 2. Guarda as imagens vinculadas ao produto.
        $stmt = $conn_pdo->prepare("
            SELECT id, s3_path
            FROM imagens
            WHERE usuario_id = :product_id
        ");

        $stmt->execute([':product_id' => $id]);

        $imagens = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 3. Remove as referências das imagens no banco.
        $stmt = $conn_pdo->prepare("
            DELETE FROM imagens
            WHERE usuario_id = :product_id
        ");

        $stmt->execute([':product_id' => $id]);

        // 4. Remove o produto somente da loja autenticada.
        $stmt = $conn_pdo->prepare("
            DELETE FROM tb_products
            WHERE id = :id
            AND shop_id = :shop_id
        ");

        $stmt->execute([
            ':id' => $id,
            ':shop_id' => $shopId,
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Não foi possível confirmar a exclusão do produto.'
            );
        }

        // 5. Confirma a exclusão no banco.
        $conn_pdo->commit();

        $produtoRemovido = true;

    } catch (Throwable $e) {
        if ($conn_pdo->inTransaction()) {
            $conn_pdo->rollBack();
        }

        error_log(
            'Erro ao excluir produto. shop_id=' . (int) $shopId .
            '; product_id=' . (int) $id .
            '; erro=' . $e->getMessage()
        );

        $_SESSION['msg'] = "<p class='red'>Erro ao remover produto.</p>";

        header("Location: " . INCLUDE_PATH_DASHBOARD . "produtos");
        exit;
    }

    // A partir daqui, a exclusão no banco já foi confirmada.

    // 6. Remove os objetos do S3 depois do COMMIT.
    // Falhas no S3 são registradas sem desfazer a exclusão no banco.
    foreach ($imagens as $img) {
        if (empty($img['s3_path'])) {
            continue;
        }

        try {
            $s3->deleteObject([
                'Bucket' => $bucket,
                'Key'    => $img['s3_path'],
            ]);
        } catch (AwsException $e) {
            error_log(
                'Erro ao remover imagem do S3. product_id=' . (int) $id .
                '; s3_path=' . $img['s3_path'] .
                '; erro=' . $e->getMessage()
            );
        }
    }

    // 7. Enfileira a notificação IndexNow depois do COMMIT.
    // Uma falha na integração não desfaz nem invalida a exclusão.
    if ($produtoRemovido && $productLink !== '') {
        try {
            IndexNowService::enqueueUrl(
                $conn_pdo,
                (int) $shopId,
                $productLink,
                'deleted'
            );
        } catch (Throwable $e) {
            error_log(
                'IndexNow: falha ao enfileirar produto excluído. ' .
                'shop_id=' . (int) $shopId .
                '; product_id=' . (int) $id .
                '; erro=' . $e->getMessage()
            );
        }
    }

    $_SESSION['msg'] = "<p class='green'>Produto e imagens removidos com sucesso!</p>";

    header("Location: " . INCLUDE_PATH_DASHBOARD . "produtos");
    exit;