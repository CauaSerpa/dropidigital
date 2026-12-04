<?php
    session_start();
    ob_start();
    include_once('../../config.php');

    header('Content-Type: application/json; charset=utf-8');

    // Verifique se a solicitação é do tipo POST
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_SESSION['user_id']) && !empty($_SESSION['shop_id'])) {
        
        // Recebe os dados do formulário
        $shop_id = (int) $_SESSION['shop_id'];
        $requestedShopId = filter_input(INPUT_POST, 'shop_id', FILTER_VALIDATE_INT);

        if ($requestedShopId !== false && $requestedShopId !== null && $requestedShopId !== $shop_id) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Loja não autorizada.']);
            exit();
        }

        $ownershipStmt = $conn_pdo->prepare(
            'SELECT 1 FROM tb_shop_users WHERE shop_id = :shop_id AND user_id = :user_id LIMIT 1'
        );
        $ownershipStmt->execute([
            ':shop_id' => $shop_id,
            ':user_id' => (int) $_SESSION['user_id']
        ]);

        if (!$ownershipStmt->fetchColumn()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Loja não autorizada.']);
            exit();
        }

        $name = $_POST['name'];
        $email = $_POST['email'];
        $phone = $_POST['mobilePhone'];

        $docType = "cpf";
        $docNumber = $_POST['cpf'];

        $cep = $_POST['postalCode'];
        $endereco = $_POST['endereco'];
        $numero = $_POST['numero'];
        $complemento = $_POST['complemento'];
        $bairro = $_POST['bairro'];
        $cidade = $_POST['cidade'];
        $estado = $_POST['estado'];

        // Tabela que será solicitada
        $tabela = 'tb_invoice_info';

        // Insere a categoria no banco de dados da loja
        $sql = "UPDATE $tabela SET name = :name, email = :email, phone = :phone, docType = :docType, docNumber = :docNumber, cep = :cep, endereco = :endereco, numero = :numero, complemento = :complemento, bairro = :bairro, cidade = :cidade, estado = :estado WHERE shop_id = :shop_id";
        $stmt = $conn_pdo->prepare($sql);
        $stmt->bindValue(':name', $name);
        $stmt->bindValue(':email', $email);
        $stmt->bindValue(':phone', $phone);
        $stmt->bindValue(':docType', $docType);
        $stmt->bindValue(':docNumber', $docNumber);
        $stmt->bindValue(':cep', $cep);
        $stmt->bindValue(':endereco', $endereco);
        $stmt->bindValue(':numero', $numero);
        $stmt->bindValue(':complemento', $complemento);
        $stmt->bindValue(':bairro', $bairro);
        $stmt->bindValue(':cidade', $cidade);
        $stmt->bindValue(':estado', $estado);

        $stmt->bindValue(':shop_id', $shop_id, PDO::PARAM_INT);
        $stmt->execute();

        // Construa a resposta JSON
        $response = array(
            'success' => true,
            'data' => array(
                'name' => $name,
                'email' => $email,
                'cpf' => $docNumber,
                'phone' => $phone,
                'endereco' => $endereco,
                'numero' => $numero,
                'complemento' => $complemento,
                'bairro' => $bairro,
                'cidade' => $cidade,
                'estado' => $estado,
                'cep' => $cep
            )
        );

        // Saída da resposta JSON
        echo json_encode($response);
        exit();
    } else {
        // Se a solicitação não for do tipo POST, retorne uma resposta de erro
        http_response_code(403);
        $response = array('success' => false, 'message' => 'Método de solicitação inválido.');
        echo json_encode($response);
    }
?>