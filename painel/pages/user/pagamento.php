<?php
if (isset($_GET['attempt'])) {
    require_once __DIR__ . '/../../back-end/asaas/subscription_onboarding.php';

    $attemptToken = (string) $_GET['attempt'];
    if (!preg_match('/^[a-f0-9]{64}$/', $attemptToken)) {
        http_response_code(404);
        exit('Pagamento não encontrado.');
    }

    $attempt = asaas_onboarding_find_attempt_for_user(
        $conn_pdo,
        $attemptToken,
        (int) $id,
        (int) $user_id
    );
    if (!$attempt) {
        http_response_code(404);
        exit('Pagamento não encontrado.');
    }

    if ($attempt['status'] === 'ACTIVE') {
        header('Location: ' . INCLUDE_PATH_DASHBOARD . 'pagamento-confirmado?attempt=' . rawurlencode($attemptToken));
        return;
    }

    $isCreditCardAttempt = $attempt['billing_type'] === 'CREDIT_CARD';
    $attemptHasQrCode = !$isCreditCardAttempt && !empty($attempt['pix_encoded_image']) && !empty($attempt['pix_payload']);
    $amount = number_format((float) $attempt['value'], 2, ',', '.');
    $cycleLabel = $attempt['cycle'] === 'YEARLY' ? 'Anual' : 'Mensal';
    $csrfToken = htmlspecialchars((string) $_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8');
    $escapedAttemptToken = htmlspecialchars($attemptToken, ENT_QUOTES, 'UTF-8');
    ?>
    <div class="main onboarding-payment">
        <div class="container">
            <nav class="onboarding-progress" aria-label="Progresso da contratação">
                <ol class="onboarding-progress__steps">
                    <?php foreach (['Criar conta', 'Criar loja', 'Escolher plano', 'Pagamento'] as $index => $stepLabel): ?>
                        <?php $stepNumber = $index + 1; ?>
                        <li class="onboarding-progress__step <?php echo $stepNumber < 4 ? 'is-complete' : 'is-current'; ?>" <?php echo $stepNumber === 4 ? 'aria-current="step"' : ''; ?>>
                            <span class="onboarding-progress__marker">
                                <?php echo $stepNumber < 4 ? '<i class="bx bx-check" aria-hidden="true"></i>' : $stepNumber; ?>
                            </span>
                            <span><?php echo htmlspecialchars($stepLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </nav>

            <div class="page__header center d-flex justify-content-center">
                <div class="header__title d-block text-center">
                    <h2 class="title">Finalize a contratação</h2>
                    <p>Assinatura <?php echo $cycleLabel; ?> · R$ <?php echo $amount; ?></p>
                </div>
            </div>

            <style>
                .onboarding-payment .loader {
                    width: 32px;
                    height: 32px;
                    border: 3px solid var(--green-color);
                    border-bottom-color: transparent;
                    border-radius: 50%;
                    animation: onboarding-payment-spin 1s linear infinite;
                }

                @keyframes onboarding-payment-spin {
                    to { transform: rotate(360deg); }
                }
            </style>

            <div class="card mx-auto" style="max-width: 560px;">
                <div class="card-body d-flex flex-column align-items-center text-center gap-3">
                    <?php if ($attempt['status'] === 'FAILED'): ?>
                        <h3 class="h5">Não foi possível iniciar o pagamento</h3>
                        <p>Volte à seleção de planos e tente novamente. Nenhuma nova cobrança será criada automaticamente.</p>
                        <a class="btn btn-success" href="<?php echo INCLUDE_PATH_DASHBOARD; ?>planos">Voltar aos planos</a>
                    <?php elseif ($attemptHasQrCode): ?>
                        <h3 class="h5">Pague com Pix Automático</h3>
                        <p>Escaneie o QR Code no aplicativo do seu banco para autorizar os pagamentos recorrentes.</p>
                        <img
                            src="data:image/png;base64,<?php echo htmlspecialchars((string) $attempt['pix_encoded_image'], ENT_QUOTES, 'UTF-8'); ?>"
                            alt="QR Code Pix Automático"
                            style="width: min(100%, 320px);"
                        >
                        <div class="input-group">
                            <input class="form-control" id="onboardingPixPayload" value="<?php echo htmlspecialchars((string) $attempt['pix_payload'], ENT_QUOTES, 'UTF-8'); ?>" readonly>
                            <button class="btn btn-outline-secondary" type="button" id="copyOnboardingPix">Copiar</button>
                        </div>
                        <?php if (!empty($attempt['pix_expiration_at'])): ?>
                            <small>QR Code válido até <?php echo htmlspecialchars(date('d/m/Y H:i', strtotime($attempt['pix_expiration_at'])), ENT_QUOTES, 'UTF-8'); ?>.</small>
                        <?php endif; ?>
                        <p id="onboardingPaymentStatus" role="status">Aguardando a autorização e a confirmação do pagamento.</p>
                        <a class="btn btn-success d-none" id="onboardingRetryLink" href="<?php echo INCLUDE_PATH_DASHBOARD; ?>planos">Voltar à seleção de planos</a>
                    <?php else: ?>
                        <span class="loader" aria-hidden="true"></span>
                        <h3 class="h5">Aguardando confirmação do pagamento</h3>
                        <p id="onboardingPaymentStatus" role="status">
                            <?php echo $isCreditCardAttempt
                                ? 'A operadora está processando a cobrança no cartão.'
                                : ($attempt['status'] === 'REQUEST_UNKNOWN'
                                    ? 'A solicitação está sendo verificada. Não envie outra contratação.'
                                    : 'Estamos preparando os dados do Pix Automático. Esta página será atualizada automaticamente.'); ?>
                        </p>
                        <a class="btn btn-success d-none" id="onboardingRetryLink" href="<?php echo INCLUDE_PATH_DASHBOARD; ?>planos">Voltar à seleção de planos</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <?php if ($attempt['status'] !== 'FAILED'): ?>
        <script>
            (function () {
                var statusElement = document.getElementById('onboardingPaymentStatus');
                var retryLink = document.getElementById('onboardingRetryLink');
                var attemptToken = '<?php echo $escapedAttemptToken; ?>';
                var csrfToken = '<?php echo $csrfToken; ?>';
                var statusUrl = '<?php echo INCLUDE_PATH_DASHBOARD; ?>back-end/asaas/status_pagamento.php';
                var confirmationUrl = '<?php echo INCLUDE_PATH_DASHBOARD; ?>pagamento-confirmado?attempt=' + encodeURIComponent(attemptToken);

                function pollStatus() {
                    var body = new URLSearchParams({
                        attempt_token: attemptToken,
                        csrf_token: csrfToken
                    });

                    fetch(statusUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: body.toString(),
                        credentials: 'same-origin'
                    })
                    .then(function (response) {
                        if (!response.ok) {
                            throw new Error('Payment status could not be checked.');
                        }
                        return response.json();
                    })
                    .then(function (data) {
                        if (data.status === 'active') {
                            window.location.href = confirmationUrl;
                            return;
                        }

                        if (data.status === 'payment_received_authorization_refused') {
                            statusElement.textContent = 'O pagamento foi recebido, mas a autorização recorrente foi recusada. Não faça outro pagamento; entre em contato com o suporte.';
                        } else if (data.status === 'authorization_refused') {
                            statusElement.textContent = 'A autorização Pix Automático foi recusada. Volte à seleção de planos para iniciar uma nova tentativa.';
                            retryLink.classList.remove('d-none');
                        } else if (data.status === 'payment_failed') {
                            statusElement.textContent = 'O pagamento não foi aprovado. Volte à seleção de planos para tentar novamente.';
                            retryLink.classList.remove('d-none');
                        } else if (data.status === 'payment_received_auth_pending') {
                            statusElement.textContent = 'Pagamento recebido. Aguardando a confirmação da autorização recorrente.';
                        } else if (data.status === 'verification_pending') {
                            statusElement.textContent = 'A confirmação ainda está sendo verificada. Não envie outra contratação.';
                        }
                    })
                    .catch(function () {
                        statusElement.textContent = 'Não foi possível atualizar o status agora. Continuaremos tentando automaticamente.';
                    });
                }

                var copyButton = document.getElementById('copyOnboardingPix');
                if (copyButton) {
                    copyButton.addEventListener('click', function () {
                        var payload = document.getElementById('onboardingPixPayload').value;
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(payload).catch(function () {
                                document.getElementById('onboardingPixPayload').select();
                                document.execCommand('copy');
                            });
                        } else {
                            document.getElementById('onboardingPixPayload').select();
                            document.execCommand('copy');
                        }
                    });
                }

                pollStatus();
                window.setInterval(pollStatus, 10000);
            }());
        </script>
    <?php endif; ?>
    <?php
    return;
}

    $shop_id = $id;

    if (isset($_GET['s'])) {
        $subscription_id = $_GET['s'];

        $s = base64_decode($subscription_id);
        
        // Consulta SQL
        $sql = "SELECT * FROM tb_subscriptions WHERE subscription_id = :s AND shop_id = :shop_id";
    } else {
        $payment_id = $_GET['p'];

        $p = base64_decode($payment_id);

        // Consulta SQL
        $sql = "SELECT * FROM tb_payments WHERE payment_id = :p AND shop_id = :shop_id";
    }

    // Preparação da declaração PDO
    $stmt = $conn_pdo->prepare($sql);

    // Bind do valor do ID
    if (isset($_GET['s'])) {
        $stmt->bindParam(':s', $s);
    } else {
        $stmt->bindParam(':p', $p);
    }

    $stmt->bindParam(':shop_id', $id);

    // Execução da consulta
    $stmt->execute();

    // Obtenção do resultado
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($result && isset($s)) {
        $attemptStmt = $conn_pdo->prepare(
            'SELECT attempt.resume_token
             FROM tb_subscription_attempts attempt
             WHERE attempt.local_subscription_id = :local_subscription_id
               AND attempt.shop_id = :shop_id
             LIMIT 1'
        );
        $attemptStmt->execute([
            ':local_subscription_id' => (int) $result['id'],
            ':shop_id' => (int) $shop_id
        ]);
        $onboardingAttemptToken = $attemptStmt->fetchColumn();

        if ($onboardingAttemptToken) {
            header(
                'Location: ' . INCLUDE_PATH_DASHBOARD . 'pagamento?attempt=' .
                rawurlencode($onboardingAttemptToken)
            );
            return;
        }
    }

    // Verificação se a consulta retornou algum resultado
    if ($result) {
        $id = $result['id'];
        $valor = $result['value'];
        $status = $result['status'];
        $pix_encodedImage = $result['pix_encodedImage'];
        $pix_payload = $result['pix_payload'];
        $pix_expirationDate = $result['pix_expirationDate'];
    } else {
        http_response_code(404);
        $_SESSION['msgcad'] = 'A cobrança não pertence a esta loja ou não foi encontrada.';
        header('Location: ' . INCLUDE_PATH_DASHBOARD . 'historico-de-faturas');
        exit;
    }

    $isCreditCard = isset($result['billing_type']) && $result['billing_type'] === 'CREDIT_CARD';

    if (
        ($result['cycle'] ?? '') === 'SERVICE'
        && in_array((string) $status, ['CONFIRMED', 'RECEIVED'], true)
    ) {
        header('Location: ' . INCLUDE_PATH_DASHBOARD . 'pagamento-confirmado?p=' . rawurlencode($payment_id));
        return;
    }

    if ($status == "RECEIVED" || $status == "OVERDUE" || $status == "INACTIVE")
    {
        $_SESSION['msgcad'] = "<p class='red'>A cobrança já foi fechada!</p>";
        // Redireciona para a página de login ou exibe uma mensagem de sucesso
        header("Location: " . INCLUDE_PATH_DASHBOARD . "historico-de-faturas");
        exit;
    }
?>

<style>
    /* Botao */
    .btn.btn-success
    {
        background: var(--green-color);
        font-size: .875rem;
        border: none;
        padding: .75rem 1.5rem;
    }
    .btn.btn-success:hover
    {
        background: var(--dark-green-color);
    }
</style>

<div class="d-flex justify-content-center">
    <div class="border rounded p-4 d-flex flex-column align-items-center" style="width: 425px;">
        <?php if ($isCreditCard): ?>
            <p class="fw-semibold">Aguardando a confirmação do pagamento no cartão.</p>
            <p class="fs-5 fw-semibold">Total: <span class="fs-4 text-success fw-semibold">R$ <?php echo number_format($valor, 2, ',', '.'); ?></span></p>
            <div class="loader" aria-label="Verificando pagamento"></div>
        <?php else: ?>
            <p class="fw-semibold">Validade do pagamento:</p>
            <div id="temporizador" class="fs-1 fw-semibold"></div>
            <p class="fs-5 fw-semibold">Total a pagar: <span class="fs-4 text-success fw-semibold">R$ <?php echo number_format($valor, 2, ',', '.'); ?></span></p>

            <img src="data:image/png;base64,<?php echo htmlspecialchars((string) $pix_encodedImage, ENT_QUOTES, 'UTF-8'); ?>" alt="QR Code Pix" style="width: 350px;">

            <div class="d-flex" style="width: 375px;">
                <div class="w-100 me-2">
                    <input type="text" class="form-control" id="meuInput" value="<?php echo htmlspecialchars((string) $pix_payload, ENT_QUOTES, 'UTF-8'); ?>" readonly>
                </div>
                <button type="submit" id="botaoCopiar" class="btn btn-success rounded small fw-semibold d-inline-flex align-items-center ms-2" style="height: 38px;">Copiar</button>
            </div>
        <?php endif; ?>
    </div>
</div>


<style>
    .loader {
        width: 32px;
        height: 32px;
        border: 2.5px solid var(--green-color);
        border-bottom-color: transparent;
        border-radius: 50%;
        display: inline-block;
        box-sizing: border-box;
        animation: rotation 1s linear infinite;
    }

    @keyframes rotation {
        0% {
            transform: rotate(0deg);
        }
        100% {
            transform: rotate(360deg);
        }
    }

</style>
<!-- Modal -->
<div class="modal fade" id="warningModal" tabindex="-1" role="dialog" aria-labelledby="warningModalLabel" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header px-4 pb-3 pt-4 border-0">
                <h6 class="modal-title fs-6" id="exampleModalLabel">Aviso!</h6>
            </div>
            <div class="modal-body d-flex flex-column align-items-center justify-content-center px-4 pb-3 pt-0">
                <div class="loader"></div>
                <p class="fs-5 fw-semibold mt-2">Seu tema está sendo instalado!</p>
                <p>Por favor não saia desta página ou feche o navegador.</p>
            </div>
        </div>
    </div>
</div>



<script src="https://code.jquery.com/jquery-3.6.4.min.js"></script>
<script>
    $(document).ready(function() {
        // Associar um manipulador de eventos ao botão
        $("#botaoCopiar").on("click", function() {
            // Selecionar o valor do input
            var valorDoInput = $("#meuInput").val();
            
            // Criar um elemento temporário (input) para armazenar o valor
            var tempInput = $("<input>");
            $("body").append(tempInput);
            
            // Definir o valor do input temporário
            tempInput.val(valorDoInput).select();
            
            // Copiar o valor para a área de transferência
            document.execCommand("copy");
            
            // Remover o input temporário
            tempInput.remove();

            // Alerta opcional para indicar que o valor foi copiado
            alert("Valor copiado: " + valorDoInput);
        });
    });
</script>

<script>
    // Função para iniciar o temporizador de 15 minutos
    function iniciarTemporizador(produtoId) {
        // Verificar se há um valor armazenado no localStorage
        var tempoRestante = localStorage.getItem("tempoRestante_" + produtoId);

        // Se não houver valor armazenado ou o valor for menor que 0, começar de novo
        if (!tempoRestante || tempoRestante < 0) {
            tempoRestante = 900; // 15 minutos em segundos
        }

        exibirTemporizador(tempoRestante);

        // Iniciar o temporizador
        var temporizador = setInterval(function() {
            tempoRestante--;

            exibirTemporizador(tempoRestante);

            // Salvar o tempo restante no localStorage
            localStorage.setItem("tempoRestante_" + produtoId, tempoRestante);

            // Quando o temporizador chegar a zero, você pode executar alguma ação aqui
            if (tempoRestante <= 0) {
                clearInterval(temporizador);
                alert("Tempo expirado para o Cobrança ID: " + produtoId);

                // Remover o item do localStorage
                localStorage.removeItem("tempoRestante_" + produtoId);

                <?php if (isset($s)): ?>
                    window.location.href = "<?php echo INCLUDE_PATH_DASHBOARD ?>back-end/asaas/pagamento_expirado.php?subs=<?php echo rawurlencode($subscription_id); ?>";
                <?php else: ?>
                    window.location.href = "<?php echo INCLUDE_PATH_DASHBOARD ?>historico-de-faturas";
                <?php endif; ?>
            }
        }, 1000); // Atualizar a cada segundo
    }

    // Função para exibir o temporizador no formato "HH:MM:SS"
    function exibirTemporizador(segundos) {
        var minutos = Math.floor((segundos % 3600) / 60);
        var segundosRestantes = segundos % 60;

        // Formatar as horas, minutos e segundos para o formato "MM:SS"
        var formatoMinutos = minutos < 10 ? "0" + minutos : minutos;
        var formatoSegundos = segundosRestantes < 10 ? "0" + segundosRestantes : segundosRestantes;

        document.getElementById("temporizador").innerText = formatoMinutos + ":" + formatoSegundos;
    }

    // Iniciar o temporizador quando a página carregar
    window.onload = function() {
        <?php if (!$isCreditCard): ?>
            iniciarTemporizador(<?php echo (int) $id; ?>);
        <?php endif; ?>
    };
</script>

<script src="https://code.jquery.com/jquery-3.6.4.min.js"></script>
<script>
    // Função para realizar a consulta AJAX
    function realizarConsulta() {
        <?php
            if (!empty($_GET['site'])) {
                if (isset($p)) {
                    $payment = "payment_id: '$p'";
                } else {
                    $payment = "subscription_id: '$s'";
                }
        ?>
            var params = {
                shop_id: <?php echo $shop_id; ?>,
                ready_site_id: <?php echo $_GET['site']; ?>
            };
        <?php
                $ajaxData = "{ params: params, $payment }";
            } else {
                if (isset($p)) {
                    $ajaxData = "payment_id: '$p'";
                } else {
                    $ajaxData = "subscription_id: '$s'";
                }
            }
        ?>

        // Enviar uma solicitação AJAX para verificar o pagamento
        $.ajax({
            type: 'POST',
            url: '<?php echo INCLUDE_PATH_DASHBOARD ?>back-end/asaas/status_pagamento.php', // Crie um arquivo PHP para lidar com a verificação
            data: <?php echo $ajaxData; ?>,
            dataType: 'JSON',
            success: function(response) {
                if (response.status == 'pago') {
                    clearInterval(intervalId);  // Parar o intervalo
                    
                    $('#warningModal').modal('show');
                    
                    var redirect = <?= (isset($_GET['r']) == 1) ? 1 : 0; ?>;

                    <?php
                        if (!isset($_GET['s']) && !empty($_GET['site'])) {
                    ?>


                    var params = {
                        shop_id: <?php echo $shop_id; ?>,
                        ready_site_id: <?php echo $_GET['site']; ?>
                    };

                    // Enviar uma solicitação AJAX para verificar o pagamento
                    $.ajax({
                        type: 'POST',
                        url: '<?php echo INCLUDE_PATH_DASHBOARD ?>back-end/copy_site_shop.php', // Crie um arquivo PHP para lidar com a verificação
                        data: params,
                        dataType: 'JSON',
                        success: function(response) {
                            if (response.status == 'sucesso') {
                                if (redirect == 1) {
                                    // Se o pagamento foi aprovado, redirecione para a página desejada
                                    window.location.href = '<?php echo INCLUDE_PATH_DASHBOARD; ?>assinar-plano-asaas?p=<?php echo $plan_id; ?>&r=1';
                                } else {
                                    // Se o pagamento foi aprovado, redirecione para a página desejada
                                    window.location.href = '<?php echo INCLUDE_PATH_DASHBOARD; ?>pagamento-confirmado?<?php echo (isset($payment_id)) ? "p=$payment_id" : "s=$subscription_id"; ?>';
                                }
                            } else {
                                // Se o pagamento não foi aprovado, você pode tomar alguma ação aqui
                                console.log('O pagamento ainda não foi aprovado.');
                            }
                        },
                        error: function(error) {
                            console.error('Erro ao verificar o pagamento:', error);
                        }
                    });




                    <?php
                        } else {
                    ?>



                    if (redirect == 1) {
                        // Se o pagamento foi aprovado, redirecione para a página desejada
                        window.location.href = '<?php echo INCLUDE_PATH_DASHBOARD; ?>assinar-plano-asaas?p=<?php echo $plan_id; ?>&r=1';
                    } else {
                        // Se o pagamento foi aprovado, redirecione para a página desejada
                        window.location.href = '<?php echo INCLUDE_PATH_DASHBOARD; ?>pagamento-confirmado?<?php echo (isset($payment_id)) ? "p=$payment_id" : "s=$subscription_id"; ?>';
                    }




                    <?php
                        }
                    ?>
                } else {
                    // Se o pagamento não foi aprovado, você pode tomar alguma ação aqui
                    console.log('O pagamento ainda não foi aprovado.');
                }
            },
            error: function(error) {
                console.error('Erro ao verificar o pagamento:', error);
            }
        });
    }

    // Guardar o ID do intervalo para poder pará-lo posteriormente
    var intervalId = setInterval(realizarConsulta, 10000);
</script>
