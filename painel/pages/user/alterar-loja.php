<?php
    $shop_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    $user_id = (int) $_SESSION['user_id'];

    if ($shop_id && $shop_id > 0) {
        $ownershipStmt = $conn_pdo->prepare(
            'SELECT 1 FROM tb_shop_users WHERE user_id = :user_id AND shop_id = :shop_id LIMIT 1'
        );
        $ownershipStmt->execute([
            ':user_id' => $user_id,
            ':shop_id' => $shop_id
        ]);

        if (!$ownershipStmt->fetchColumn()) {
            http_response_code(403);
            header('Location: ' . INCLUDE_PATH_DASHBOARD);
            exit();
        }

        // Altera a tabela tb_users com o shop_id selecionado
        // Tabela que será solicitada
        $tabela = 'tb_users';

        // Insere a categoria no banco de dados da loja
        $sql = "UPDATE $tabela SET last_shop_login = :last_shop_login WHERE id = :id";
        $stmt = $conn_pdo->prepare($sql);
        $stmt->bindValue(':last_shop_login', $shop_id);

        $stmt->bindValue(':id', $user_id);
        $stmt->execute();

        // Passa o shop_id no session
        $_SESSION['shop_id'] = $shop_id;

        header("Location: " . INCLUDE_PATH_DASHBOARD);
        exit();
    } else {
        header("Location: " . INCLUDE_PATH_DASHBOARD);
        exit();
    }