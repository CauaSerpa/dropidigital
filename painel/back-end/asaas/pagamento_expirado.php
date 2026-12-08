<?php
    session_start();
    ob_start();
    include("../../../config.php");

    if ($_SERVER['REQUEST_METHOD'] !== 'GET' || empty($_SESSION['user_id']) || empty($_SESSION['shop_id'])) {
        http_response_code(403);
        exit('Acesso não autorizado.');
    }

    $shop_id = (int) $_SESSION['shop_id'];
    $user_id = (int) $_SESSION['user_id'];
    $s = base64_decode((string) ($_GET['subs'] ?? ''), true);

    if ($s === false || $s === '') {
        http_response_code(400);
        exit('Identificador de cobrança inválido.');
    }

    $ownershipStmt = $conn_pdo->prepare(
        'SELECT sub.id, sub.plan_id, shop.onboarding_status, shop.onboarding_plan_interval_id,
                attempt.id AS onboarding_attempt_id
         FROM tb_subscriptions sub
         INNER JOIN tb_shop shop ON shop.id = sub.shop_id
         INNER JOIN tb_shop_users su ON su.shop_id = shop.id
         LEFT JOIN tb_subscription_attempts attempt
             ON attempt.local_subscription_id = sub.id
            AND attempt.shop_id = sub.shop_id
         WHERE sub.subscription_id = :subscription_id
           AND sub.shop_id = :shop_id
           AND su.user_id = :user_id
         LIMIT 1'
    );
    $ownershipStmt->execute([
        ':subscription_id' => $s,
        ':shop_id' => $shop_id,
        ':user_id' => $user_id
    ]);
    $subscription = $ownershipStmt->fetch(PDO::FETCH_ASSOC);

    if (!$subscription) {
        http_response_code(404);
        exit('Cobrança não encontrada para esta loja.');
    }

    if (!empty($subscription['onboarding_attempt_id'])) {
        http_response_code(409);
        exit('Esta tentativa de contratação não pode ser encerrada pelo fluxo de pagamento legado.');
    }

    if (
        $subscription['onboarding_status'] === 'payment_pending'
        && (int) $subscription['plan_id'] === (int) $subscription['onboarding_plan_interval_id']
    ) {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $asaas_url . 'subscriptions/' . rawurlencode($s),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode(['status' => 'INACTIVE']),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'access_token: ' . $asaas_key
            ]
        ]);
        $response = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $gatewayResponse = json_decode((string) $response, true);

        if ($response === false || $httpStatus < 200 || $httpStatus >= 300 || ($gatewayResponse['object'] ?? '') !== 'subscription') {
            http_response_code(502);
            exit('Não foi possível cancelar a cobrança expirada no Asaas. Tente novamente.');
        }

        $conn_pdo->beginTransaction();
        try {
            $updateSubscription = $conn_pdo->prepare(
                "UPDATE tb_subscriptions
                 SET status = 'INACTIVE'
                 WHERE subscription_id = :subscription_id AND shop_id = :shop_id"
            );
            $updateSubscription->execute([
                ':subscription_id' => $s,
                ':shop_id' => $shop_id
            ]);

            $updateShop = $conn_pdo->prepare(
                "UPDATE tb_shop
                 SET onboarding_status = 'plan_selected'
                 WHERE id = :shop_id AND onboarding_status = 'payment_pending'"
            );
            $updateShop->execute([':shop_id' => $shop_id]);
            $conn_pdo->commit();
        } catch (Throwable $exception) {
            $conn_pdo->rollBack();
            throw $exception;
        }

        $_SESSION['msgcad'] = 'A cobrança expirou. Confirme os dados e tente novamente.';
        header('Location: ' . INCLUDE_PATH_DASHBOARD . 'assinar-plano-asaas?p=' . (int) $subscription['onboarding_plan_interval_id']);
        exit;
    }

    $plano_anterior = false;

    // Altera o status da assinatura para cancelada

    // Alterando o id do plano na tabela tb_subscriptions
    // Nome da tabela para a busca
    $tabela = 'tb_subscriptions';

    $sql = "UPDATE $tabela SET status = :status WHERE subscription_id = :subscription_id AND shop_id = :shop_id";

    // Preparar e executar a consulta
    $stmt = $conn_pdo->prepare($sql);
    $stmt->bindValue(':status', 'INACTIVE');
    $stmt->bindValue(':subscription_id', $s);
    $stmt->bindParam(':shop_id', $shop_id);
    $stmt->execute();

    // Procura uma possivel assinatura anterior
    // Nome da tabela para a busca
    $tabela = 'tb_subscriptions';

    $sql = "SELECT * FROM $tabela WHERE shop_id = :shop_id AND subscription_id != :current_subscription ORDER BY (status = :status) DESC LIMIT 1";

    // Preparar e executar a consulta
    $stmt = $conn_pdo->prepare($sql);
    $stmt->bindParam(':shop_id', $shop_id);
    $stmt->bindParam(':current_subscription', $s);
    $stmt->bindValue(':status', 'RECEIVED');
    $stmt->execute();

    // Recuperar os resultados
    $subs = $stmt->fetch(PDO::FETCH_ASSOC);

    // Se existir uma assinatura anterior entra
    if ($stmt->rowCount() > 0) {
        // Verifica se ja passou do vencimento
        $dueDate = new DateTime($subs['due_date']);  // Substitua '2023-01-31' pela sua data de vencimento
        $today = new DateTime();

        // Comparação da data de vencimento com a data atual
        if ($dueDate >= $today) {
            // Ainda não venceu. Volta para o plano anterior.

            // Alterando o id do plano na tabela tb_shop
            // Nome da tabela para a busca
            $tabela = 'tb_shop';

            $sql = "UPDATE $tabela SET plan_id = :plan_id WHERE id = :shop_id";

            // Preparar e executar a consulta
            $stmt = $conn_pdo->prepare($sql);
            $stmt->bindParam(':plan_id', $subs['plan_id']);
            $stmt->bindParam(':shop_id', $shop_id);
            $stmt->execute();

            $plano_anterior = true;

            // Alterando o status da assinatura na tabela tb_shop
            // Nome da tabela para a busca
            $tabela = 'tb_subscriptions';

            $sql = "UPDATE $tabela SET status = :status WHERE subscription_id = :subscription_id";

            // Preparar e executar a consulta
            $stmt = $conn_pdo->prepare($sql);
            $stmt->bindValue(':status', 'RECEIVED');
            $stmt->bindParam(':subscription_id', $subs["subscription_id"]);
            $stmt->execute();

            echo "Status atualizado com sucesso!";

            // Ativando a assinatura na Asaas
            // Alterar status na Asaas
            $curl = curl_init();

            $fields = [
                "status" => "ACTIVE"
            ];

            curl_setopt_array($curl, array(
                CURLOPT_URL => $asaas_url.'subscriptions/'.$subs["subscription_id"],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => json_encode($fields),
                CURLOPT_HTTPHEADER => array(
                    'Content-Type: application/json',
                    'access_token: '.$asaas_key
                )
            ));

            $response = curl_exec($curl);

            curl_close($curl);

            $retorno = json_decode($response, true);

            if($retorno['object'] == 'subscription') {
                // Status alterado com sucesso
                echo "Status alterado na Asaas com sucesso!";
            } else {
                echo "Erro ao alterar o status na Asaas com sucesso!";

                echo $response;
                exit();
            }
        
        } else {
            // Já venceu. Volta para o plano grátis

            // Alterando o id do plano na tabela tb_shop
            // Nome da tabela para a busca
            $tabela = 'tb_shop';

            $sql = "UPDATE $tabela SET plan_id = :plan_id WHERE id = :shop_id";

            // Preparar e executar a consulta
            $stmt = $conn_pdo->prepare($sql);
            $stmt->bindValue(':plan_id', 1);
            $stmt->bindParam(':shop_id', $shop_id);
            $stmt->execute();
        }
    } else {
        // O cliente não possui nenhuma outra assinatura. Volta para o plano grátis

        // Alterando o id do plano na tabela tb_shop
        // Nome da tabela para a busca
        $tabela = 'tb_shop';

        $sql = "UPDATE $tabela SET plan_id = :plan_id WHERE id = :shop_id";

        // Preparar e executar a consulta
        $stmt = $conn_pdo->prepare($sql);
        $stmt->bindValue(':plan_id', 1);
        $stmt->bindParam(':shop_id', $shop_id);
        $stmt->execute();
    }

    if ($plano_anterior == true) {
        $_SESSION['msgcad'] = "<p class='green'>Tempo expirado! Você voltou para seu plano anterior.</p>";
        // Redireciona para a página de historico de faturas e exibe uma mensagem de sucesso
        header("Location: " . INCLUDE_PATH_DASHBOARD . "historico-de-faturas");
        exit;
    } else {
        $_SESSION['msg'] = "<p class='red'>Tempo expirado! Por favor gere uma nova cobrança.</p>";
        // Redireciona para a página de historico de faturas e exibe uma mensagem de erro
        header("Location: " . INCLUDE_PATH_DASHBOARD . "historico-de-faturas");
        exit;
    }