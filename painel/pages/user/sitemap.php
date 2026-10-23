<?php

$shopId = filter_var(
    $_SESSION['shop_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$shopId || $shopId <= 0) {
    echo '<div class="alert alert-danger">'
        . 'Sessão inválida. Faça login novamente para continuar.'
        . '</div>';

    return;
}

/**
 * Deve corresponder à chave utilizada pelo projeto e ao conteúdo
 * do arquivo público /{chave}.txt em cada domínio.
 */
$indexNowSharedKey = '40cd769ebab4d16adaffc7992491894a';

/**
 * Token CSRF.
 */
if (empty($_SESSION['indexnow_csrf_token'])) {
    $_SESSION['indexnow_csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['indexnow_csrf_token'];

$successMessage = null;
$errorMessage = null;

/**
 * Processa a ativação/desativação do IndexNow.
 */
if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && ($_POST['indexnow_action'] ?? '') === 'toggle'
) {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');

    if (
        $postedToken === ''
        || !hash_equals($csrfToken, $postedToken)
    ) {
        $errorMessage = 'A sessão do formulário expirou. '
            . 'Atualize a página e tente novamente.';
    } else {
        $domainId = filter_var(
            $_POST['domain_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $enabledValue = (string) ($_POST['enabled'] ?? '');

        if (
            !$domainId
            || $domainId <= 0
            || !in_array($enabledValue, ['0', '1'], true)
        ) {
            $errorMessage = 'Os dados enviados são inválidos.';
        } else {
            $enabled = (int) $enabledValue;

            try {
                $conn_pdo->beginTransaction();

                /*
                 * Confirma que o domínio pertence à loja autenticada
                 * e continua ativo.
                 */
                $domainStmt = $conn_pdo->prepare("
                    SELECT id
                    FROM tb_domains
                    WHERE id = :domain_id
                      AND shop_id = :shop_id
                      AND status = 1
                    LIMIT 1
                    FOR UPDATE
                ");

                $domainStmt->execute([
                    ':domain_id' => $domainId,
                    ':shop_id' => $shopId,
                ]);

                $validDomainId = $domainStmt->fetchColumn();

                if (!$validDomainId) {
                    throw new RuntimeException(
                        'O domínio não existe, não pertence à sua loja '
                        . 'ou não está ativo.'
                    );
                }

                /*
                 * Verifica se já existe configuração para o domínio.
                 * A chave existente não é sobrescrita.
                 */
                $configStmt = $conn_pdo->prepare("
                    SELECT id
                    FROM tb_shop_indexnow
                    WHERE domain_id = :domain_id
                      AND shop_id = :shop_id
                    LIMIT 1
                    FOR UPDATE
                ");

                $configStmt->execute([
                    ':domain_id' => $domainId,
                    ':shop_id' => $shopId,
                ]);

                $configId = $configStmt->fetchColumn();

                if ($configId) {
                    $updateStmt = $conn_pdo->prepare("
                        UPDATE tb_shop_indexnow
                        SET enabled = :enabled
                        WHERE id = :config_id
                          AND domain_id = :domain_id
                          AND shop_id = :shop_id
                    ");

                    $updateStmt->execute([
                        ':enabled' => $enabled,
                        ':config_id' => $configId,
                        ':domain_id' => $domainId,
                        ':shop_id' => $shopId,
                    ]);
                } else {
                    $insertStmt = $conn_pdo->prepare("
                        INSERT INTO tb_shop_indexnow (
                            shop_id,
                            domain_id,
                            enabled,
                            api_key
                        ) VALUES (
                            :shop_id,
                            :domain_id,
                            :enabled,
                            :api_key
                        )
                    ");

                    $insertStmt->execute([
                        ':shop_id' => $shopId,
                        ':domain_id' => $domainId,
                        ':enabled' => $enabled,
                        ':api_key' => $indexNowSharedKey,
                    ]);
                }

                $conn_pdo->commit();

                $successMessage = $enabled
                    ? 'IndexNow ativado para o domínio selecionado.'
                    : 'IndexNow desativado para o domínio selecionado.';
            } catch (Throwable $e) {
                if ($conn_pdo->inTransaction()) {
                    $conn_pdo->rollBack();
                }

                error_log(
                    'IndexNow: falha ao atualizar configuração da loja '
                    . $shopId
                    . ', domínio '
                    . $domainId
                    . ': '
                    . $e->getMessage()
                );

                $errorMessage = $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Não foi possível salvar a configuração. '
                        . 'Tente novamente.';
            }
        }
    }
}

/**
 * Carrega somente os domínios ativos da loja atual.
 */
try {
    $domainsStmt = $conn_pdo->prepare("
        SELECT
            d.id AS domain_id,
            d.subdomain,
            d.domain,
            i.id AS config_id,
            i.enabled,
            i.api_key
        FROM tb_domains d
        LEFT JOIN tb_shop_indexnow i
            ON i.domain_id = d.id
           AND i.shop_id = d.shop_id
        WHERE d.shop_id = :shop_id
          AND d.status = 1
        ORDER BY d.id DESC
    ");

    $domainsStmt->execute([
        ':shop_id' => $shopId,
    ]);

    $domains = $domainsStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log(
        'SEO: falha ao listar domínios da loja '
        . $shopId
        . ': '
        . $e->getMessage()
    );

    echo '<div class="alert alert-danger">'
        . 'Não foi possível carregar os domínios. Tente novamente.'
        . '</div>';

    return;
}

/**
 * Escapa valores antes de imprimir no HTML.
 */
$escape = static function ($value): string {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
};

/**
 * Monta o host público conforme o domínio cadastrado.
 *
 * O sitemap é sempre publicado na raiz do domínio:
 * https://host/sitemap_index.xml
 *
 * Não adiciona www automaticamente.
 */
$buildHost = static function (array $domain): string {
    $subdomain = trim((string) ($domain['subdomain'] ?? ''));
    $rootDomain = trim((string) ($domain['domain'] ?? ''));

    return $subdomain !== ''
        ? $subdomain . '.' . $rootDomain
        : $rootDomain;
};

/**
 * Inicializa as métricas da página.
 */
$configuredCount = 0;
$enabledCount = 0;
$keyWarningCount = 0;

foreach ($domains as $domain) {
    if ($domain['config_id'] !== null) {
        $configuredCount++;

        if ((int) $domain['enabled'] === 1) {
            $enabledCount++;
        }

        if (
            !hash_equals(
                $indexNowSharedKey,
                (string) $domain['api_key']
            )
        ) {
            $keyWarningCount++;
        }
    }
}

/**
 * Estatísticas da fila IndexNow.
 *
 * Os registros são limitados à loja autenticada e a seus domínios
 * ativos. A consulta não mistura filas de outras lojas.
 */
$queueStatsByDomain = [];

$queueTotals = [
    'pending' => 0,
    'processing' => 0,
    'sent' => 0,
    'failed' => 0,
];

$queueStatsAvailable = true;

try {
    $queueStmt = $conn_pdo->prepare("
        SELECT
            q.domain_id,
            q.status,
            COUNT(*) AS total
        FROM tb_indexnow_queue q
        INNER JOIN tb_domains d
            ON d.id = q.domain_id
           AND d.shop_id = q.shop_id
           AND d.status = 1
        WHERE q.shop_id = :shop_id
        GROUP BY q.domain_id, q.status
    ");

    $queueStmt->execute([
        ':shop_id' => $shopId,
    ]);

    while ($row = $queueStmt->fetch(PDO::FETCH_ASSOC)) {
        $domainId = (int) $row['domain_id'];
        $status = (string) $row['status'];
        $total = (int) $row['total'];

        if (!isset($queueStatsByDomain[$domainId])) {
            $queueStatsByDomain[$domainId] = [
                'pending' => 0,
                'processing' => 0,
                'sent' => 0,
                'failed' => 0,
            ];
        }

        if (array_key_exists($status, $queueTotals)) {
            $queueStatsByDomain[$domainId][$status] += $total;
            $queueTotals[$status] += $total;
        }
    }
} catch (Throwable $e) {
    $queueStatsAvailable = false;

    error_log(
        'IndexNow: falha ao consultar a fila da loja '
        . $shopId
        . ': '
        . $e->getMessage()
    );
}

/**
 * Retorna as métricas de um domínio, incluindo valores zerados.
 */
$getDomainQueueStats = static function (
    int $domainId
) use (&$queueStatsByDomain): array {
    return $queueStatsByDomain[$domainId] ?? [
        'pending' => 0,
        'processing' => 0,
        'sent' => 0,
        'failed' => 0,
    ];
};
?>

<div class="container-fluid px-0">

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h4 class="mb-1">SEO técnico</h4>
            <p class="text-muted mb-0">
                Gerencie os sitemaps XML e o envio de URLs pelo IndexNow
                dos domínios da sua loja.
            </p>
        </div>
    </div>

    <?php if ($successMessage !== null): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= $escape($successMessage) ?>
            <button type="button"
                    class="btn-close"
                    data-bs-dismiss="alert"
                    aria-label="Fechar"></button>
        </div>
    <?php endif; ?>

    <?php if ($errorMessage !== null): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= $escape($errorMessage) ?>
            <button type="button"
                    class="btn-close"
                    data-bs-dismiss="alert"
                    aria-label="Fechar"></button>
        </div>
    <?php endif; ?>

    <?php if (!$queueStatsAvailable): ?>
        <div class="alert alert-warning" role="alert">
            Não foi possível consultar as estatísticas da fila IndexNow.
            A configuração dos domínios continua disponível.
            Verifique o log da aplicação para mais detalhes.
        </div>
    <?php endif; ?>

    <!-- Indicadores gerais -->
    <div class="row g-3 mb-4">

        <div class="col-12 col-sm-6 col-xl-2">
            <div class="card p-0 h-100">
                <div class="card-body">
                    <div class="text-muted small mb-2">Domínios ativos</div>
                    <h3 class="mb-0">
                        <?= number_format(count($domains), 0, ',', '.') ?>
                    </h3>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-2">
            <div class="card p-0 h-100">
                <div class="card-body">
                    <div class="text-muted small mb-2">IndexNow ativado</div>
                    <h3 class="mb-0">
                        <?= number_format($enabledCount, 0, ',', '.') ?>
                    </h3>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-2">
            <div class="card p-0 h-100">
                <div class="card-body">
                    <div class="text-muted small mb-2">URLs pendentes</div>
                    <h3 class="mb-0">
                        <?= number_format($queueTotals['pending'], 0, ',', '.') ?>
                    </h3>
                    <small class="text-muted">
                        Aguardando processamento
                    </small>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-2">
            <div class="card p-0 h-100">
                <div class="card-body">
                    <div class="text-muted small mb-2">Em processamento</div>
                    <h3 class="mb-0">
                        <?= number_format($queueTotals['processing'], 0, ',', '.') ?>
                    </h3>
                    <small class="text-muted">
                        Em execução pelo worker
                    </small>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-2">
            <div class="card p-0 h-100">
                <div class="card-body">
                    <div class="text-muted small mb-2">URLs enviadas</div>
                    <h3 class="mb-0">
                        <?= number_format($queueTotals['sent'], 0, ',', '.') ?>
                    </h3>
                    <small class="text-muted">
                        Envio aceito pelo serviço
                    </small>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-2">
            <div class="card p-0 h-100">
                <div class="card-body">
                    <div class="text-muted small mb-2">URLs com falha</div>
                    <h3 class="mb-0">
                        <?= number_format($queueTotals['failed'], 0, ',', '.') ?>
                    </h3>
                    <small class="text-muted">
                        Verifique o worker e as tentativas
                    </small>
                </div>
            </div>
        </div>

    </div>

    <!-- Informações gerais -->
    <div class="card p-0 mb-4">
        <div class="card-body">
            <div class="d-flex align-items-start gap-3">
                <div class="text-primary pt-1">
                    <i class="bi bi-info-circle fs-4"></i>
                </div>

                <div>
                    <h6 class="mb-2">Sitemaps e IndexNow</h6>

                    <p class="text-muted mb-2">
                        O sitemap XML reúne referências às páginas que os
                        mecanismos de busca podem descobrir. O endereço
                        público utilizado pelas lojas é
                        <code>/sitemap_index.xml</code>, na raiz de cada domínio.
                    </p>

                    <p class="text-muted mb-2">
                        O IndexNow permite notificar mecanismos de busca
                        compatíveis sobre URLs de produtos criados,
                        atualizados ou excluídos. O envio é processado pelo
                        worker da fila.
                    </p>

                    <p class="text-muted mb-0">
                        O envio pelo IndexNow não garante indexação e não
                        substitui os sitemaps nem o Google Search Console.
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- Google Search Console -->
    <div class="card p-0 mb-4">
        <div class="card-body">
            <div class="d-flex align-items-start gap-3">
                <div class="d-flex align-items-center justify-content-center flex-shrink-0"
                    style="width: 48px; height: 48px;">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40"><title>Google Search Console</title><g clip-path="url(#a)"><path fill="#fbbc04" d="m11.081 30.527-4.72 4.721a.933.933 0 0 1-1.317 0l-.292-.292a.933.933 0 0 1 0-1.316l4.72-4.721a.933.933 0 0 1 1.318 0l.291.291a.93.93 0 0 1 0 1.317"/><path fill="#4285f4" d="M23.75 32.5h6.042a6.04 6.04 0 0 0 6.041-6.042v-16.25a6.04 6.04 0 0 0-6.041-6.041 6.04 6.04 0 0 0-6.042 6.041z"/><path fill="#fbbc04" d="M13.75 32.5a6.04 6.04 0 0 0 6.042-6.042 6.04 6.04 0 0 0-6.042-6.041 6.04 6.04 0 0 0-6.042 6.041A6.04 6.04 0 0 0 13.75 32.5"/><path fill="#34a853" d="M27.97 32.5h-5.887a6.04 6.04 0 0 1-6.041-6.042v-7.916a6.04 6.04 0 0 1 6.041-6.042 6.04 6.04 0 0 1 6.042 6.042v13.804a.154.154 0 0 1-.154.154z"/><path fill="#1967d2" d="M28.125 32.346V18.542a6.04 6.04 0 0 0-4.375-5.807V32.5h4.22a.154.154 0 0 0 .155-.154"/><path fill="#ea4335" d="M19.792 26.575a6.04 6.04 0 0 0-3.75-5.59v5.59c0 1.72.72 3.273 1.875 4.373a6.02 6.02 0 0 0 1.875-4.373"/></g><defs><clipPath id="a"><path fill="#fff" d="M0 0h40v40H0z"/></clipPath></defs></svg>
                </div>

                <div class="flex-grow-1">
                    <h5 class="mb-1">Google Search Console</h5>

                    <p class="text-muted mb-3">
                        Ajude o Google a encontrar os produtos da sua loja
                        e acompanhe quais páginas foram indexadas nos resultados
                        de pesquisa.
                    </p>

                    <h6 class="mb-2">Como configurar</h6>

                    <ol class="text-muted ps-3 mb-3">
                        <li class="mb-1">
                            Acesse o Google Search Console e adicione o domínio
                            da sua loja como propriedade.
                        </li>
                        <li class="mb-1">
                            Siga as instruções do Google para confirmar que
                            você é o proprietário do domínio.
                        </li>
                        <li class="mb-1">
                            No menu lateral, entre em <strong>Sitemaps</strong>.
                        </li>
                        <li>
                            No campo de envio, informe
                            <code id="googleSearchConsoleSitemapExample">sitemap_index.xml</code> e clique em
                            <strong>Enviar</strong>.
                        </li>
                    </ol>

                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <a href="https://search.google.com/search-console/"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="btn btn-primary">
                            Abrir Google Search Console
                        </a>

                        <button type="button"
                                class="btn btn-outline-secondary"
                                id="copyGoogleSearchConsoleSitemap">
                            <i class="bx bx-copy me-1"></i>
                            Copiar URL de exemplo
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        (function () {
            const button = document.getElementById(
                'copyGoogleSearchConsoleSitemap'
            );

            const sitemapElement = document.getElementById(
                'googleSearchConsoleSitemapExample'
            );

            if (!button || !sitemapElement || button.dataset.initialized) {
                return;
            }

            button.dataset.initialized = '1';

            button.addEventListener('click', async function () {
                const url = sitemapElement.textContent.trim();
                const originalHtml = button.innerHTML;

                try {
                    if (
                        navigator.clipboard
                        && typeof navigator.clipboard.writeText === 'function'
                    ) {
                        await navigator.clipboard.writeText(url);
                    } else {
                        const input = document.createElement('textarea');

                        input.value = url;
                        input.setAttribute('readonly', '');
                        input.style.position = 'fixed';
                        input.style.opacity = '0';

                        document.body.appendChild(input);
                        input.select();

                        const copied = document.execCommand('copy');
                        input.remove();

                        if (!copied) {
                            throw new Error('Falha ao copiar.');
                        }
                    }

                    button.innerHTML =
                        '<i class="bi bi-check2 me-1"></i>URL copiada';

                    button.classList.remove('btn-outline-secondary');
                    button.classList.add('btn-outline-success');

                    window.setTimeout(function () {
                        button.innerHTML = originalHtml;
                        button.classList.remove('btn-outline-success');
                        button.classList.add('btn-outline-secondary');
                    }, 2000);
                } catch (error) {
                    window.prompt('Copie a URL do sitemap:', url);
                }
            });
        })();
    </script>

    <?php if ($keyWarningCount > 0): ?>
        <div class="alert alert-warning" role="alert">
            <strong>Atenção:</strong>
            <?= number_format($keyWarningCount, 0, ',', '.') ?>
            configuração(ões) utiliza(m) uma chave diferente da chave
            compartilhada prevista pelo sistema. Verifique a chave
            cadastrada e o arquivo público de verificação antes de realizar
            envios.
        </div>
    <?php endif; ?>

    <!-- Domínios, sitemaps e IndexNow -->
    <div class="card p-0">

        <div class="card-header bg-white py-3">
            <h5 class="mb-1">Domínios da loja</h5>
            <p class="text-muted small mb-0">
                Consulte o sitemap e configure o IndexNow individualmente
                para cada domínio ativo.
            </p>
        </div>

        <?php if (empty($domains)): ?>

            <div class="card-body">
                <div class="text-center py-5">
                    <i class="bi bi-globe2 fs-1 text-muted"></i>
                    <h6 class="mt-3">Nenhum domínio ativo encontrado</h6>
                    <p class="text-muted mb-0">
                        Cadastre ou ative um domínio para gerenciar
                        os recursos de SEO.
                    </p>
                </div>
            </div>

        <?php else: ?>

            <div class="table-responsive">
                <table class="table align-middle mb-0">

                    <thead class="table-light">
                        <tr>
                            <th class="px-3">Domínio</th>
                            <th>Sitemap XML</th>
                            <th>IndexNow</th>
                            <th>Fila de URLs</th>
                            <th>Chave</th>
                            <th class="text-end px-3">Ação</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($domains as $domain): ?>

                            <?php
                            $domainId = (int) $domain['domain_id'];

                            $host = $buildHost($domain);

                            $storeUrl = 'https://' . $host . '/';
                            $sitemapUrl = 'https://' . $host
                                . '/sitemap_index.xml';

                            $hasConfig = $domain['config_id'] !== null;

                            $isEnabled = $hasConfig
                                && (int) $domain['enabled'] === 1;

                            $hasMatchingKey = $hasConfig
                                && hash_equals(
                                    $indexNowSharedKey,
                                    (string) $domain['api_key']
                                );

                            $canEnable = !$isEnabled && (
                                !$hasConfig || $hasMatchingKey
                            );

                            $domainQueue = $getDomainQueueStats($domainId);
                            ?>

                            <tr>
                                <!-- Domínio -->
                                <td class="px-3">
                                    <div class="fw-semibold">
                                        <?= $escape($host) ?>
                                    </div>

                                    <a href="<?= $escape($storeUrl) ?>"
                                       target="_blank"
                                       rel="noopener noreferrer"
                                       class="small text-muted text-decoration-none">
                                        Abrir loja
                                        <i class="bi bi-box-arrow-up-right ms-1"></i>
                                    </a>
                                </td>

                                <!-- Sitemap -->
                                <td>
                                    <a href="<?= $escape($sitemapUrl) ?>"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-filetype-xml me-1"></i>
                                        Abrir sitemap
                                        <i class="bi bi-box-arrow-up-right ms-1"></i>
                                    </a>
                                </td>

                                <!-- Status IndexNow -->
                                <td>
                                    <?php if ($isEnabled && $hasMatchingKey): ?>

                                        <span class="badge bg-success-subtle text-success">
                                            Ativado
                                        </span>

                                    <?php elseif ($isEnabled): ?>

                                        <span class="badge bg-warning-subtle text-warning-emphasis">
                                            Verificar chave
                                        </span>

                                    <?php elseif ($hasConfig && !$hasMatchingKey): ?>

                                        <span class="badge bg-warning-subtle text-warning-emphasis">
                                            Chave divergente
                                        </span>

                                    <?php else: ?>

                                        <span class="badge bg-secondary-subtle text-secondary">
                                            Desativado
                                        </span>

                                    <?php endif; ?>
                                </td>

                                <!-- Métricas da fila -->
                                <td>
                                    <?php if (!$queueStatsAvailable): ?>

                                        <span class="text-muted small">
                                            Indisponível
                                        </span>

                                    <?php else: ?>

                                        <div class="small text-nowrap mb-1">
                                            <span class="text-warning-emphasis">
                                                <i class="bi bi-hourglass-split me-1"></i>
                                                <?= number_format($domainQueue['pending'], 0, ',', '.') ?>
                                                pendentes
                                            </span>
                                        </div>

                                        <div class="small text-nowrap mb-1">
                                            <span class="text-success">
                                                <i class="bi bi-check-circle me-1"></i>
                                                <?= number_format($domainQueue['sent'], 0, ',', '.') ?>
                                                enviadas
                                            </span>
                                        </div>

                                        <div class="small text-nowrap">
                                            <span class="<?= $domainQueue['failed'] > 0
                                                ? 'text-danger'
                                                : 'text-muted' ?>">
                                                <i class="bi bi-exclamation-circle me-1"></i>
                                                <?= number_format($domainQueue['failed'], 0, ',', '.') ?>
                                                com falha
                                            </span>
                                        </div>

                                        <?php if ($domainQueue['processing'] > 0): ?>
                                            <div class="small text-primary text-nowrap mt-1">
                                                <i class="bi bi-arrow-repeat me-1"></i>
                                                <?= number_format($domainQueue['processing'], 0, ',', '.') ?>
                                                em processamento
                                            </div>
                                        <?php endif; ?>

                                    <?php endif; ?>
                                </td>

                                <!-- Chave -->
                                <td>
                                    <?php if (!$hasConfig): ?>

                                        <span class="text-muted small">
                                            Ainda não configurada
                                        </span>

                                    <?php elseif ($hasMatchingKey): ?>

                                        <span class="text-success small">
                                            <i class="bi bi-check-circle me-1"></i>
                                            Chave compartilhada
                                        </span>

                                    <?php else: ?>

                                        <span class="text-warning small">
                                            <i class="bi bi-exclamation-triangle me-1"></i>
                                            Conferir configuração
                                        </span>

                                    <?php endif; ?>
                                </td>

                                <!-- Ação IndexNow -->
                                <td class="text-end px-3">
                                    <form method="post"
                                          action=""
                                          class="d-inline">

                                        <input type="hidden"
                                               name="indexnow_action"
                                               value="toggle">

                                        <input type="hidden"
                                               name="csrf_token"
                                               value="<?= $escape($csrfToken) ?>">

                                        <input type="hidden"
                                               name="domain_id"
                                               value="<?= $domainId ?>">

                                        <input type="hidden"
                                               name="enabled"
                                               value="<?= $isEnabled ? '0' : '1' ?>">

                                        <?php if ($isEnabled): ?>

                                            <button type="submit"
                                                    class="btn btn-sm btn-outline-danger"
                                                    onclick="return confirm('Deseja desativar o IndexNow para este domínio?');">
                                                <i class="bi bi-toggle-on me-1"></i>
                                                Desativar
                                            </button>

                                        <?php else: ?>

                                            <button type="submit"
                                                    class="btn btn-sm btn-primary"
                                                    <?= !$canEnable ? 'disabled' : '' ?>
                                                    title="<?= !$canEnable
                                                        ? 'Corrija a chave cadastrada antes de ativar.'
                                                        : 'Ativar IndexNow neste domínio' ?>">
                                                <i class="bi bi-toggle-off me-1"></i>
                                                Ativar
                                            </button>

                                        <?php endif; ?>

                                    </form>
                                </td>
                            </tr>

                        <?php endforeach; ?>
                    </tbody>

                </table>
            </div>

        <?php endif; ?>

        <div class="card-footer bg-white text-muted small py-3">
            Os domínios exibidos são exclusivamente os que estão ativos
            e pertencem à loja autenticada. As estatísticas da fila são
            limitadas a esses domínios.
        </div>

    </div>

</div>

<script>
(function () {
    if (window.dropiSitemapCopyHandlerInitialized) {
        return;
    }

    window.dropiSitemapCopyHandlerInitialized = true;

    document.addEventListener('click', async function (event) {
        const button = event.target.closest('[data-copy-url]');

        if (!button) {
            return;
        }

        const url = button.getAttribute('data-copy-url');

        if (!url) {
            return;
        }

        const originalContent = button.innerHTML;

        try {
            if (
                navigator.clipboard
                && typeof navigator.clipboard.writeText === 'function'
            ) {
                await navigator.clipboard.writeText(url);
            } else {
                const temporaryInput = document.createElement('textarea');

                temporaryInput.value = url;
                temporaryInput.setAttribute('readonly', '');
                temporaryInput.style.position = 'fixed';
                temporaryInput.style.opacity = '0';

                document.body.appendChild(temporaryInput);
                temporaryInput.select();

                const copied = document.execCommand('copy');

                temporaryInput.remove();

                if (!copied) {
                    throw new Error('Não foi possível copiar a URL.');
                }
            }

            button.innerHTML =
                '<i class="bi bi-check2 me-1"></i>Copiado!';

            button.classList.remove('btn-outline-secondary');
            button.classList.add('btn-outline-success');

            window.setTimeout(function () {
                button.innerHTML = originalContent;

                button.classList.remove('btn-outline-success');
                button.classList.add('btn-outline-secondary');
            }, 1800);
        } catch (error) {
            window.prompt('Copie a URL do sitemap:', url);
        }
    });
})();
</script>