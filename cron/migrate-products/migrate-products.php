<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';

require_once dirname(__DIR__, 2) . '/painel/back-end/indexnow/App/IndexNowService.php';

loadEnv(__DIR__ . '/.env');

$pdo = connectDB();

const SOURCE_SHOP_ID = 25;
const DESTINATION_SHOP_ID = 142;

const MIN_WEEKLY_TARGET = 8000;
const MAX_WEEKLY_TARGET = 10000;

const BATCH_SIZE = 500;
const LOCK_NAME = 'dropi_product_migration_v2';

if (!$pdo instanceof PDO) {
    throw new RuntimeException('Conexão PDO inválida.');
}

if (
    SOURCE_SHOP_ID <= 0 ||
    DESTINATION_SHOP_ID <= 0 ||
    SOURCE_SHOP_ID === DESTINATION_SHOP_ID
) {
    throw new RuntimeException('IDs de lojas inválidos.');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("SET time_zone = '-03:00'");

/*
|--------------------------------------------------------------------------
| Tabelas de controle
|--------------------------------------------------------------------------
*/

$pdo->exec("
    CREATE TABLE IF NOT EXISTS tb_product_migrations (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        run_id BIGINT UNSIGNED DEFAULT NULL,
        source_shop_id INT NOT NULL,
        source_product_id INT NOT NULL,
        destination_shop_id INT NOT NULL,
        destination_product_id INT DEFAULT NULL,

        status ENUM('migrated', 'duplicate', 'error')
            NOT NULL DEFAULT 'error',

        reason VARCHAR(255) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ON UPDATE CURRENT_TIMESTAMP,

        PRIMARY KEY (id),

        UNIQUE KEY uq_source_destination (
            source_shop_id,
            source_product_id,
            destination_shop_id
        ),

        KEY idx_run_status (run_id, status),

        KEY idx_destination_product (
            destination_shop_id,
            destination_product_id
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS tb_product_migration_runs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        source_shop_id INT NOT NULL,
        destination_shop_id INT NOT NULL,
        week_start DATE NOT NULL,
        target_products INT UNSIGNED NOT NULL,

        status ENUM(
            'pending',
            'running',
            'completed',
            'no_candidates',
            'error'
        ) NOT NULL DEFAULT 'pending',

        migrated_count INT UNSIGNED NOT NULL DEFAULT 0,
        started_at DATETIME DEFAULT NULL,
        finished_at DATETIME DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ON UPDATE CURRENT_TIMESTAMP,

        PRIMARY KEY (id),

        UNIQUE KEY uq_weekly_run (
            source_shop_id,
            destination_shop_id,
            week_start
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

/*
|--------------------------------------------------------------------------
| Índice auxiliar de deduplicação
|--------------------------------------------------------------------------
|
| Não carrega o catálogo inteiro na memória.
| Armazena hashes de product_id, nome normalizado e link normalizado.
|
*/

$pdo->exec("
    CREATE TABLE IF NOT EXISTS tb_product_migration_keys (
        shop_id INT NOT NULL,
        key_type VARCHAR(20) NOT NULL,
        key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        product_id INT NOT NULL,

        PRIMARY KEY (
            shop_id,
            key_type,
            key_hash,
            product_id
        ),

        KEY idx_migration_key_product (
            shop_id,
            product_id
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

/*
|--------------------------------------------------------------------------
| Funções auxiliares
|--------------------------------------------------------------------------
*/

function normalizeName(string $name): string
{
    $name = trim($name);
    $name = preg_replace('/\s+/u', ' ', $name) ?? $name;

    return mb_strtolower($name, 'UTF-8');
}

function normalizeLink(?string $link): string
{
    $link = trim((string) $link);

    if ($link === '') {
        return '';
    }

    $parts = parse_url($link);

    if ($parts === false) {
        return mb_strtolower(rtrim($link, '/'), 'UTF-8');
    }

    $host = mb_strtolower($parts['host'] ?? '', 'UTF-8');
    $path = $parts['path'] ?? '';

    $path = preg_replace('~/+~', '/', $path) ?? $path;
    $path = rtrim($path, '/');

    $segments = explode('/', $path);
    $last = array_pop($segments);

    if ($last !== null && $last !== '') {
        $last = preg_replace('/-\d+$/', '', $last) ?? $last;
        $segments[] = $last;
    }

    $path = implode('/', $segments);
    $path = mb_strtolower($path, 'UTF-8');

    // HTTP e HTTPS são tratados como equivalentes.
    // Query strings e fragmentos não entram na comparação.
    if ($host !== '') {
        return $host . $path;
    }

    return $path;
}

// ===========================
// GERAR LINKS
// ===========================
function getLinkStopWords(string $lang = 'pt'): array
{
    $stopWords = [
        'pt' => [
            'de', 'da', 'do', 'das', 'dos',
            'para', 'com', 'sem',
            'em', 'no', 'na', 'nos', 'nas',
            'e', 'ou',
            'a', 'o', 'as', 'os',
            'por', 'como', 'mais', 'menos', 'sobre'
        ],

        'en' => [
            'the', 'and', 'or', 'for',
            'with', 'without',
            'in', 'on', 'at', 'to', 'of'
        ],

        'de' => [
            'der', 'die', 'das', 'und',
            'mit', 'ohne', 'fur', 'von', 'zu'
        ],
    ];

    return $stopWords[$lang] ?? $stopWords['pt'];
}

function removerStopWords(
    string $texto,
    string $lang = 'pt'
): string {
    $stopWords = getLinkStopWords($lang);

    $palavras = explode(' ', $texto);

    $palavrasFiltradas = array_filter(
        $palavras,
        static function (string $palavra) use ($stopWords): bool {
            return !in_array(
                $palavra,
                $stopWords,
                true
            ) && (
                strlen($palavra) > 2 ||
                ctype_digit($palavra)
            );
        }
    );

    return implode(' ', $palavrasFiltradas);
}

function gerarSlug(
    string $nome,
    string $lang = 'pt',
    int $limiteCaracteres = 65,
    int $maxPalavras = 6
): string {
    $nome = strip_tags($nome);

    $nome = html_entity_decode(
        $nome,
        ENT_QUOTES,
        'UTF-8'
    );

    $transliterado = iconv(
        'UTF-8',
        'ASCII//TRANSLIT//IGNORE',
        $nome
    );

    if ($transliterado !== false) {
        $nome = $transliterado;
    }

    $nome = strtolower($nome);

    $nome = preg_replace(
        '/[^a-z0-9\s-]/',
        '',
        $nome
    ) ?? $nome;

    /*
    * Trata hífens como separadores de palavras.
    *
    * Evita resultados como:
    * produto--online
    * produto---curso
    */
    $nome = preg_replace(
        '/-+/',
        ' ',
        $nome
    ) ?? $nome;

    $nome = preg_replace(
        '/\s+/',
        ' ',
        $nome
    ) ?? $nome;

    $nome = trim($nome);

    $nome = preg_replace(
        '/\s+/',
        ' ',
        $nome
    ) ?? $nome;

    $nome = removerStopWords(
        $nome,
        $lang
    );

    $palavras = explode(
        ' ',
        trim($nome)
    );

    /*
     * Remove palavras duplicadas mantendo a ordem.
     */
    $palavras = array_values(
        array_unique($palavras)
    );

    $slug = '';
    $contadorPalavras = 0;

    foreach ($palavras as $palavra) {
        if ($contadorPalavras >= $maxPalavras) {
            break;
        }

        $teste = $slug !== ''
            ? $slug . '-' . $palavra
            : $palavra;

        if (strlen($teste) > $limiteCaracteres) {
            break;
        }

        $slug = $teste;
        $contadorPalavras++;
    }

    /*
     * Fallback extremamente raro.
     */
    if ($slug === '') {
        $slug = substr(
            hash('sha256', $nome),
            0,
            8
        );
    }

    return trim($slug, '-');
}

function gerarLinkUnico(
    PDO $pdo,
    string $nomeProduto,
    int $shopId,
    string $lang = 'pt'
): string {
    $linkBase = gerarSlug(
        $nomeProduto,
        $lang
    );

    $novoLink = $linkBase;
    $contador = 1;

    $check = $pdo->prepare("
        SELECT 1
        FROM tb_products
        WHERE shop_id = ?
          AND link = ?
        LIMIT 1
    ");

    while (true) {
        $check->execute([
            $shopId,
            $novoLink
        ]);

        if (!$check->fetchColumn()) {
            break;
        }

        $sufixo = '-' . $contador;

        $novoLink =
            substr(
                $linkBase,
                0,
                65 - strlen($sufixo)
            )
            . $sufixo;

        $contador++;
    }

    return $novoLink;
}

/**
 * Produz as chaves de deduplicação de um produto.
 */
function productKeys(array $product): array
{
    $keys = [];

    $productId = trim((string) ($product['product_id'] ?? ''));

    if ($productId !== '') {
        $keys[] = [
            'product_id',
            hash('sha256', $productId)
        ];
    }

    $name = normalizeName((string) ($product['name'] ?? ''));

    if ($name !== '') {
        $keys[] = [
            'name',
            hash('sha256', $name)
        ];
    }

    $link = normalizeLink($product['link'] ?? '');

    if ($link !== '') {
        $keys[] = [
            'link',
            hash('sha256', $link)
        ];
    }

    return $keys;
}

/**
 * Insere várias chaves de uma só vez.
 * Pode ser chamada dentro de uma transação existente.
 */
function insertKeyRows(PDO $pdo, array $rows): void
{
    if (!$rows) {
        return;
    }

    // Limita os parâmetros de cada INSERT.
    foreach (array_chunk($rows, 1000) as $chunk) {
        $values = [];
        $params = [];

        foreach ($chunk as $row) {
            $values[] = '(?, ?, ?, ?)';
            array_push(
                $params,
                $row[0],
                $row[1],
                $row[2],
                $row[3]
            );
        }

        $sql = "
            INSERT IGNORE INTO tb_product_migration_keys (
                shop_id,
                key_type,
                key_hash,
                product_id
            ) VALUES " . implode(', ', $values);

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    }
}

/**
 * Adiciona as chaves de um produto ao índice auxiliar.
 */
function addProductKeys(
    PDO $pdo,
    int $shopId,
    int $destinationProductId,
    array $product
): void {
    $rows = [];

    foreach (productKeys($product) as [$type, $hash]) {
        $rows[] = [
            $shopId,
            $type,
            $hash,
            $destinationProductId
        ];
    }

    insertKeyRows($pdo, $rows);
}

/**
 * Reconstrói o índice do destino em lotes.
 *
 * O cursor evita carregar todos os produtos na memória.
 */
function rebuildDestinationKeys(PDO $pdo, int $shopId): void
{
    echo "[ÍNDICE] Reconstruindo chaves do destino...\n";

    $pdo->beginTransaction();

    try {
        $delete = $pdo->prepare("
            DELETE FROM tb_product_migration_keys
            WHERE shop_id = ?
        ");

        $delete->execute([$shopId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }

    $cursor = 0;
    $processed = 0;

    $select = $pdo->prepare("
        SELECT id, product_id, name, link
        FROM tb_products
        WHERE shop_id = ?
          AND id > ?
        ORDER BY id ASC
        LIMIT " . BATCH_SIZE
    );

    while (true) {
        $select->execute([$shopId, $cursor]);

        $products = $select->fetchAll(PDO::FETCH_ASSOC);

        if (!$products) {
            break;
        }

        $keyRows = [];

        foreach ($products as $product) {
            $id = (int) $product['id'];
            $cursor = $id;

            foreach (productKeys($product) as [$type, $hash]) {
                $keyRows[] = [
                    $shopId,
                    $type,
                    $hash,
                    $id
                ];
            }
        }

        insertKeyRows($pdo, $keyRows);

        $processed += count($products);

        if ($processed % 10000 < BATCH_SIZE) {
            echo "[ÍNDICE] Produtos verificados: {$processed}\n";
        }
    }

    echo "[ÍNDICE] Reconstrução concluída: {$processed} produtos.\n";
}

/**
 * Procura um produto equivalente no destino.
 *
 * A ordem de prioridade é product_id, nome e link.
 */
function findDestinationDuplicate(
    PDOStatement $lookup,
    int $destinationShopId,
    array $product
): array {
    foreach (productKeys($product) as [$type, $hash]) {
        $lookup->execute([
            $destinationShopId,
            $type,
            $hash
        ]);

        $id = $lookup->fetchColumn();

        if ($id !== false) {
            return [
                'id' => (int) $id,
                'reason' => match ($type) {
                    'product_id' => 'product_id duplicado',
                    'name' => 'Nome duplicado',
                    'link' => 'Link normalizado duplicado',
                    default => 'Produto duplicado'
                }
            ];
        }
    }

    return [
        'id' => null,
        'reason' => null
    ];
}

function saveMigration(
    PDO $pdo,
    int $runId,
    int $sourceShop,
    int $sourceId,
    int $destinationShop,
    ?int $destinationId,
    string $status,
    ?string $reason
): void {
    $stmt = $pdo->prepare("
        INSERT INTO tb_product_migrations (
            run_id,
            source_shop_id,
            source_product_id,
            destination_shop_id,
            destination_product_id,
            status,
            reason
        ) VALUES (?, ?, ?, ?, ?, ?, ?)

        ON DUPLICATE KEY UPDATE
            run_id = VALUES(run_id),
            destination_product_id = VALUES(destination_product_id),
            status = VALUES(status),
            reason = VALUES(reason),
            updated_at = CURRENT_TIMESTAMP
    ");

    $stmt->execute([
        $runId,
        $sourceShop,
        $sourceId,
        $destinationShop,
        $destinationId,
        $status,
        $reason
    ]);
}

/**
 * Retorna/cria a categoria correspondente na loja de destino.
 *
 * Categorias com o mesmo nome normalizado são consolidadas.
 */
function getOrCreateDestinationCategory(
    PDO $pdo,
    int $sourceCategoryId,
    int $sourceShopId,
    int $destinationShopId,
    array &$categoryCache
): ?int {
    /*
    |--------------------------------------------------------------------------
    | Busca categoria da origem
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT *
        FROM tb_categories
        WHERE id = ?
          AND shop_id = ?
        LIMIT 1
    ");

    $stmt->execute([
        $sourceCategoryId,
        $sourceShopId
    ]);

    $sourceCategory = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$sourceCategory) {
        return null;
    }

    $normalizedName = normalizeName(
        (string) $sourceCategory['name']
    );

    if ($normalizedName === '') {
        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Verifica quantas categorias possuem esse nome na origem
    |--------------------------------------------------------------------------
    |
    | Se houver mais de uma:
    |
    | - todas serão consolidadas em uma única categoria no destino;
    | - related será NULL;
    | - category_id será NULL.
    |
    | Isso evita manter identificadores externos de Shopee, AliExpress,
    | Awin etc. em uma categoria que passou a representar múltiplas
    | categorias externas.
    |
    */

    $duplicateCheck = $pdo->prepare("
        SELECT COUNT(*)
        FROM tb_categories
        WHERE shop_id = ?
          AND LOWER(TRIM(name)) = ?
    ");

    $duplicateCheck->execute([
        $sourceShopId,
        $normalizedName
    ]);

    $sourceDuplicateCount =
        (int) $duplicateCheck->fetchColumn();

    $isConsolidated = $sourceDuplicateCount > 1;

    /*
    |--------------------------------------------------------------------------
    | Dados externos
    |--------------------------------------------------------------------------
    */

    $destinationRelated = $isConsolidated
        ? null
        : $sourceCategory['related'];

    $destinationExternalCategoryId = $isConsolidated
        ? null
        : $sourceCategory['category_id'];

    /*
    |--------------------------------------------------------------------------
    | Cache da execução
    |--------------------------------------------------------------------------
    |
    | Se já processamos esse nome, todas as categorias duplicadas seguintes
    | simplesmente reutilizam o mesmo ID do destino.
    |
    */

    if (isset($categoryCache[$normalizedName])) {
        return $categoryCache[$normalizedName];
    }

    /*
    |--------------------------------------------------------------------------
    | Procura categoria equivalente no destino
    |--------------------------------------------------------------------------
    */

    $find = $pdo->prepare("
        SELECT
            id,
            related,
            category_id
        FROM tb_categories
        WHERE shop_id = ?
          AND LOWER(TRIM(name)) = ?
        ORDER BY id ASC
        LIMIT 1
    ");

    $find->execute([
        $destinationShopId,
        $normalizedName
    ]);

    $destinationCategory =
        $find->fetch(PDO::FETCH_ASSOC);

    if ($destinationCategory) {
        $destinationCategoryId =
            (int) $destinationCategory['id'];

        /*
        |--------------------------------------------------------------------------
        | Categoria consolidada já existente
        |--------------------------------------------------------------------------
        |
        | Caso o nome seja duplicado na origem, garantimos que uma categoria
        | existente no destino também deixe de carregar identificadores
        | específicos de um marketplace/provider.
        |
        */

        if ($isConsolidated) {
            $clearExternalIdentifiers = $pdo->prepare("
                UPDATE tb_categories
                SET
                    related = NULL,
                    category_id = NULL
                WHERE id = ?
                  AND shop_id = ?
                  AND (
                      related IS NOT NULL
                      OR category_id IS NOT NULL
                  )
                LIMIT 1
            ");

            $clearExternalIdentifiers->execute([
                $destinationCategoryId,
                $destinationShopId
            ]);

            if ($clearExternalIdentifiers->rowCount() > 0) {
                echo sprintf(
                    "[CATEGORIA] '%s' destino=%d teve related/category_id removidos [consolidada]\n",
                    $sourceCategory['name'],
                    $destinationCategoryId
                );
            }
        }

        $categoryCache[$normalizedName] =
            $destinationCategoryId;

        return $destinationCategoryId;
    }

    /*
    |--------------------------------------------------------------------------
    | Parent category
    |--------------------------------------------------------------------------
    */

    $destinationParentId = null;

    $sourceParentId = (int) (
        $sourceCategory['parent_category'] ?? 0
    );

    if (
        $sourceParentId > 0 &&
        $sourceParentId !== $sourceCategoryId
    ) {
        $destinationParentId =
            getOrCreateDestinationCategory(
                $pdo,
                $sourceParentId,
                $sourceShopId,
                $destinationShopId,
                $categoryCache
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Insere categoria no destino
    |--------------------------------------------------------------------------
    */

    $insert = $pdo->prepare("
        INSERT INTO tb_categories (
            position,
            shop_id,
            name,
            icon,
            image,
            description,
            link,
            parent_category,
            status,
            emphasis,
            seo_name,
            seo_link,
            seo_description,
            related,
            category_id,
            last_modification,
            date_create
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
        )
    ");

    $insert->execute([
        $sourceCategory['position'],
        $destinationShopId,
        $sourceCategory['name'],
        $sourceCategory['icon'],
        $sourceCategory['image'],
        $sourceCategory['description'],
        $sourceCategory['link'],
        $destinationParentId,
        $sourceCategory['status'],
        $sourceCategory['emphasis'],
        $sourceCategory['seo_name'],
        $sourceCategory['seo_link'],
        $sourceCategory['seo_description'],

        // Remove identificadores externos se estiver consolidando.
        $destinationRelated,
        $destinationExternalCategoryId,

        $sourceCategory['last_modification'],
        $sourceCategory['date_create']
    ]);

    $destinationCategoryId =
        (int) $pdo->lastInsertId();

    /*
    |--------------------------------------------------------------------------
    | Registra no cache
    |--------------------------------------------------------------------------
    */

    $categoryCache[$normalizedName] =
        $destinationCategoryId;

    echo sprintf(
        "[CATEGORIA] '%s' origem=%d -> destino=%d%s\n",
        $sourceCategory['name'],
        $sourceCategoryId,
        $destinationCategoryId,
        $isConsolidated
            ? " [consolidada: {$sourceDuplicateCount} categorias]"
            : ''
    );

    return $destinationCategoryId;
}

/*
|--------------------------------------------------------------------------
| Lock global
|--------------------------------------------------------------------------
*/

$lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
$lockStmt->execute([LOCK_NAME]);

if ((int) $lockStmt->fetchColumn() !== 1) {
    exit("Já existe uma migração em execução.\n");
}

try {
    /*
    |--------------------------------------------------------------------------
    | Inicializa ou recupera a execução semanal
    |--------------------------------------------------------------------------
    */

    $weekStart = (new DateTimeImmutable('monday this week'))
        ->format('Y-m-d');

    $pdo->beginTransaction();

    $runStmt = $pdo->prepare("
        SELECT *
        FROM tb_product_migration_runs
        WHERE source_shop_id = ?
          AND destination_shop_id = ?
          AND week_start = ?
        FOR UPDATE
    ");

    $runStmt->execute([
        SOURCE_SHOP_ID,
        DESTINATION_SHOP_ID,
        $weekStart
    ]);

    $run = $runStmt->fetch(PDO::FETCH_ASSOC);

    if (!$run) {
        $target = random_int(
            MIN_WEEKLY_TARGET,
            MAX_WEEKLY_TARGET
        );

        $createRun = $pdo->prepare("
            INSERT INTO tb_product_migration_runs (
                source_shop_id,
                destination_shop_id,
                week_start,
                target_products,
                status,
                started_at
            ) VALUES (?, ?, ?, ?, 'running', NOW())
        ");

        $createRun->execute([
            SOURCE_SHOP_ID,
            DESTINATION_SHOP_ID,
            $weekStart,
            $target
        ]);

        $runId = (int) $pdo->lastInsertId();
    } else {
        $runId = (int) $run['id'];
        $target = (int) $run['target_products'];

        if (in_array(
            $run['status'],
            ['completed', 'no_candidates'],
            true
        )) {
            $pdo->commit();

            exit("A execução semanal já foi encerrada.\n");
        }

        $updateRun = $pdo->prepare("
            UPDATE tb_product_migration_runs
            SET status = 'running',
                started_at = COALESCE(started_at, NOW()),
                finished_at = NULL
            WHERE id = ?
        ");

        $updateRun->execute([$runId]);
    }

    $pdo->commit();

    /*
    |--------------------------------------------------------------------------
    | Valida esquema
    |--------------------------------------------------------------------------
    */

    $columns = $pdo->query("
        SHOW COLUMNS FROM tb_products
    ")->fetchAll(PDO::FETCH_ASSOC);

    $columnNames = array_column($columns, 'Field');

    foreach ([
        'id',
        'shop_id',
        'product_id',
        'related',
        'name',
        'link',
        'description',
        'ai_description',
        'seo_description',
        'ai_status',
        'ai_updated_at'
    ] as $required) {
        if (!in_array($required, $columnNames, true)) {
            throw new RuntimeException(
                "Coluna obrigatória ausente em tb_products: {$required}"
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Atualiza o índice de duplicidade do destino
    |--------------------------------------------------------------------------
    */

    rebuildDestinationKeys($pdo, DESTINATION_SHOP_ID);

    /*
    |--------------------------------------------------------------------------
    | Consultas preparadas
    |--------------------------------------------------------------------------
    */

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM tb_product_migrations m
        INNER JOIN tb_products p
            ON p.id = m.destination_product_id
        AND p.shop_id = m.destination_shop_id
        WHERE m.run_id = ?
        AND m.status = 'migrated'
    ");

    $countStmt->execute([$runId]);
    $migrated = (int) $countStmt->fetchColumn();

    $maxStmt = $pdo->prepare("
        SELECT COALESCE(MAX(id), 0)
        FROM tb_products
        WHERE shop_id = ?
    ");

    $maxStmt->execute([SOURCE_SHOP_ID]);
    $maxId = (int) $maxStmt->fetchColumn();

    if ($maxId === 0) {
        throw new RuntimeException('A loja de origem está vazia.');
    }

    $pivot = random_int(1, $maxId);

    $handledStmt = $pdo->prepare("
        SELECT
            m.status,
            m.reason,
            m.destination_product_id,
            p.id AS existing_destination_id
        FROM tb_product_migrations m
        LEFT JOIN tb_products p
            ON p.id = m.destination_product_id
        AND p.shop_id = m.destination_shop_id
        WHERE m.source_shop_id = ?
        AND m.source_product_id = ?
        AND m.destination_shop_id = ?
        LIMIT 1
    ");

    $getProduct = $pdo->prepare("
        SELECT *
        FROM tb_products
        WHERE id = ?
          AND shop_id = ?
        LIMIT 1
    ");

    $lookupKey = $pdo->prepare("
        SELECT product_id
        FROM tb_product_migration_keys
        WHERE shop_id = ?
          AND key_type = ?
          AND key_hash = ?
        ORDER BY product_id ASC
        LIMIT 1
    ");

    $getDestination = $pdo->prepare("
        SELECT id, ai_status
        FROM tb_products
        WHERE id = ?
          AND shop_id = ?
        LIMIT 1
    ");

    $updateDescription = $pdo->prepare("
        UPDATE tb_products
        SET
            description = COALESCE(NULLIF(?, ''), description),
            ai_description = COALESCE(NULLIF(?, ''), ai_description),
            seo_description = COALESCE(NULLIF(?, ''), seo_description),
            ai_status = 'done',
            ai_updated_at = COALESCE(?, NOW())
        WHERE id = ?
          AND shop_id = ?
          AND (
              ai_status IS NULL
              OR LOWER(TRIM(ai_status)) <> 'done'
          )
        LIMIT 1
    ");

    /*
    |--------------------------------------------------------------------------
    | Categorias dos produtos
    |--------------------------------------------------------------------------
    */

    $getProductCategories = $pdo->prepare("
        SELECT
            pc.category_id,
            pc.main
        FROM tb_product_categories pc
        INNER JOIN tb_categories c
            ON c.id = pc.category_id
        AND c.shop_id = ?
        WHERE pc.shop_id = ?
        AND pc.product_id = ?
        ORDER BY
            pc.main DESC,
            pc.id ASC
    ");

    $insertProductCategory = $pdo->prepare("
        INSERT INTO tb_product_categories (
            shop_id,
            product_id,
            category_id,
            main
        )
        SELECT ?, ?, ?, ?
        WHERE NOT EXISTS (
            SELECT 1
            FROM tb_product_categories
            WHERE shop_id = ?
            AND product_id = ?
            AND category_id = ?
        )
    ");

    /*
    |--------------------------------------------------------------------------
    | Preparação da cópia dos registros de imagens
    |--------------------------------------------------------------------------
    |
    | Reutiliza os arquivos existentes no bucket.
    | Não copia arquivos físicos nem altera s3_path.
    |
    */

    $copyImages = $pdo->prepare("
        INSERT INTO imagens (
            nome_imagem,
            s3_path,
            usuario_id
        )
        SELECT
            nome_imagem,
            s3_path,
            ?
        FROM imagens
        WHERE usuario_id = ?
    ");

    /*
    |--------------------------------------------------------------------------
    | Preparação do INSERT de produtos
    |--------------------------------------------------------------------------
    |
    | Copia as colunas existentes, exceto o ID auto_increment.
    | O shop_id é substituído pelo destino.
    |
    */

    $copyColumns = array_values(array_filter(
        $columnNames,
        static fn(string $column): bool => $column !== 'id'
    ));

    $quotedColumns = array_map(
        static fn(string $column): string =>
            '`' . str_replace('`', '``', $column) . '`',
        $copyColumns
    );

    $insert = $pdo->prepare(
        'INSERT INTO tb_products (' .
        implode(', ', $quotedColumns) .
        ') VALUES (' .
        implode(', ', array_fill(0, count($quotedColumns), '?')) .
        ')'
    );

    $duplicates = 0;
    $errors = 0;
    $scanned = 0;

    $categoryCache = [];

    /*
    |--------------------------------------------------------------------------
    | Migração
    |--------------------------------------------------------------------------
    |
    | Primeiro produtos com IA concluída.
    | Depois produtos sem IA concluída.
    |
    | Faixa 1: pivot < id <= maxId
    | Faixa 2: 0 < id <= pivot
    |
    | O pivô não é ignorado e não há ORDER BY RAND().
    |
    */

    foreach ([true, false] as $preferAi) {
        if ($migrated >= $target) {
            break;
        }

        $aiCondition = $preferAi
            ? "p.ai_status = 'done'"
            : "(p.ai_status IS NULL OR p.ai_status <> 'done')";

        foreach ([true, false] as $afterPivot) {
            if ($migrated >= $target) {
                break;
            }

            $cursor = $afterPivot ? $pivot : 0;
            $upper = $afterPivot ? $maxId : $pivot;

            while ($migrated < $target) {
                $candidateSql = "
                    SELECT p.id
                    FROM tb_products p
                    WHERE p.shop_id = ?
                      AND {$aiCondition}
                      AND p.id > ?
                      AND p.id <= ?
                    ORDER BY p.id ASC
                    LIMIT " . BATCH_SIZE;

                $candidateStmt = $pdo->prepare($candidateSql);

                $candidateStmt->execute([
                    SOURCE_SHOP_ID,
                    $cursor,
                    $upper
                ]);

                $ids = $candidateStmt->fetchAll(PDO::FETCH_COLUMN);

                if (!$ids) {
                    break;
                }

                foreach ($ids as $rawId) {
                    $sourceId = (int) $rawId;
                    $cursor = $sourceId;
                    $scanned++;

                    if ($migrated >= $target) {
                        break;
                    }

                    /*
                    * Já processados são ignorados, exceto duplicados
                    * que aguardam a conclusão da IA na origem.
                    */
                    $handledStmt->execute([
                        SOURCE_SHOP_ID,
                        $sourceId,
                        DESTINATION_SHOP_ID
                    ]);

                    $handled = $handledStmt->fetch(PDO::FETCH_ASSOC);

                    if ($handled) {
                        if (
                            $handled['status'] === 'migrated' &&
                            $handled['existing_destination_id'] !== null
                        ) {
                            continue;
                        }

                        /*
                        * Existe registro de migração, mas o produto de destino
                        * não existe mais.
                        *
                        * Permite recriar o produto.
                        */
                        if (
                            $handled['status'] === 'migrated' &&
                            $handled['existing_destination_id'] === null
                        ) {
                            echo sprintf(
                                "[RECUPERAÇÃO] origem=%d | destino antigo=%d não existe mais; recriando.\n",
                                $sourceId,
                                (int) $handled['destination_product_id']
                            );
                        }

                        if (
                            $handled['status'] === 'duplicate' &&
                            !str_contains(
                                (string) $handled['reason'],
                                'reavaliar IA'
                            )
                        ) {
                            continue;
                        }
                    }

                    $getProduct->execute([
                        $sourceId,
                        SOURCE_SHOP_ID
                    ]);

                    $product = $getProduct->fetch(PDO::FETCH_ASSOC);

                    if (
                        !$product ||
                        trim((string) $product['name']) === ''
                    ) {
                        saveMigration(
                            $pdo,
                            $runId,
                            SOURCE_SHOP_ID,
                            $sourceId,
                            DESTINATION_SHOP_ID,
                            null,
                            'error',
                            'Produto sem nome ou inexistente'
                        );

                        $errors++;
                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Verifica duplicidade
                    |--------------------------------------------------------------------------
                    */

                    $duplicate = findDestinationDuplicate(
                        $lookupKey,
                        DESTINATION_SHOP_ID,
                        $product
                    );

                    $destinationId = $duplicate['id'];
                    $reason = $duplicate['reason'];

                    if ($destinationId !== null) {
                        $getDestination->execute([
                            $destinationId,
                            DESTINATION_SHOP_ID
                        ]);

                        $existing = $getDestination->fetch(PDO::FETCH_ASSOC);

                        if (!$existing) {
                            throw new RuntimeException(
                                "Destino {$destinationId} não encontrado."
                            );
                        }

                        $destinationAiDone =
                            strtolower(trim(
                                (string) ($existing['ai_status'] ?? '')
                            )) === 'done';

                        /*
                        * Destino já tem IA concluída:
                        * não sobrescreve nem atualiza a descrição.
                        */
                        if ($destinationAiDone) {
                            saveMigration(
                                $pdo,
                                $runId,
                                SOURCE_SHOP_ID,
                                $sourceId,
                                DESTINATION_SHOP_ID,
                                $destinationId,
                                'duplicate',
                                $reason . '; destino já possui IA concluída'
                            );

                            $duplicates++;
                            continue;
                        }

                        $sourceAiDone =
                            strtolower(trim(
                                (string) ($product['ai_status'] ?? '')
                            )) === 'done';

                        $sourceDescription = trim(
                            (string) ($product['description'] ?? '')
                        );

                        $sourceAiDescription = trim(
                            (string) ($product['ai_description'] ?? '')
                        );

                        $sourceSeoDescription = trim(
                            (string) ($product['seo_description'] ?? '')
                        );

                        $hasAiText =
                            $sourceDescription !== '' ||
                            $sourceAiDescription !== '' ||
                            $sourceSeoDescription !== '';

                        /*
                        * Só sincroniza quando a origem tem IA concluída
                        * e pelo menos um campo de descrição preenchido.
                        */
                        if ($sourceAiDone && $hasAiText) {
                            try {
                                $pdo->beginTransaction();

                                $updateDescription->execute([
                                    $sourceDescription,
                                    $sourceAiDescription,
                                    $sourceSeoDescription,
                                    $product['ai_updated_at'] ?? null,
                                    $destinationId,
                                    DESTINATION_SHOP_ID
                                ]);

                                saveMigration(
                                    $pdo,
                                    $runId,
                                    SOURCE_SHOP_ID,
                                    $sourceId,
                                    DESTINATION_SHOP_ID,
                                    $destinationId,
                                    'duplicate',
                                    $reason . '; descrição de IA sincronizada'
                                );

                                $pdo->commit();

                                echo sprintf(
                                    "[DUPLICADO] origem=%d destino=%d; IA sincronizada ou já concluída.\n",
                                    $sourceId,
                                    $destinationId
                                );
                            } catch (Throwable $e) {
                                if ($pdo->inTransaction()) {
                                    $pdo->rollBack();
                                }

                                saveMigration(
                                    $pdo,
                                    $runId,
                                    SOURCE_SHOP_ID,
                                    $sourceId,
                                    DESTINATION_SHOP_ID,
                                    $destinationId,
                                    'error',
                                    mb_substr($e->getMessage(), 0, 250)
                                );

                                $errors++;

                                error_log(
                                    "[Migração Dropi] Erro ao sincronizar " .
                                    "descrição {$destinationId}: " .
                                    $e->getMessage()
                                );
                            }

                            $duplicates++;
                            continue;
                        }

                        /*
                        * Sem IA concluída na origem: registra o duplicado,
                        * mas permite reavaliá-lo na próxima execução semanal.
                        */
                        saveMigration(
                            $pdo,
                            $runId,
                            SOURCE_SHOP_ID,
                            $sourceId,
                            DESTINATION_SHOP_ID,
                            $destinationId,
                            'duplicate',
                            $reason .
                            '; origem sem IA concluída; reavaliar IA'
                        );

                        $duplicates++;
                        continue;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Insere um produto novo
                    |--------------------------------------------------------------------------
                    */

                    try {
                        $pdo->beginTransaction();

                        $product['shop_id'] = DESTINATION_SHOP_ID;

                        /*
                        |--------------------------------------------------------------------------
                        | Gera link otimizado para a loja de destino
                        |--------------------------------------------------------------------------
                        |
                        | Não reutilizamos o link da loja de origem.
                        | O slug é recriado a partir do nome atual do produto.
                        |
                        */

                        $productLanguage = trim(
                            (string) ($product['language'] ?? 'pt')
                        );

                        if (!in_array(
                            $productLanguage,
                            ['pt', 'en', 'de'],
                            true
                        )) {
                            $productLanguage = 'pt';
                        }

                        $sourceLink = (string) (
                            $product['link'] ?? ''
                        );

                        $product['link'] = gerarLinkUnico(
                            $pdo,
                            (string) $product['name'],
                            DESTINATION_SHOP_ID,
                            $productLanguage
                        );

                        echo sprintf(
                            "[LINK] origem=%s | destino=%s\n",
                            $sourceLink,
                            $product['link']
                        );

                        $values = [];

                        foreach ($copyColumns as $column) {
                            $values[] = $product[$column] ?? null;
                        }

                        $insert->execute($values);

                        $destinationId = (int) $pdo->lastInsertId();

                        /*
                        |--------------------------------------------------------------------------
                        | Copia os registros das imagens do produto
                        |--------------------------------------------------------------------------
                        |
                        | sourceId: ID do produto original (loja 25).
                        | destinationId: ID do novo produto (loja 142).
                        |
                        | nome_imagem e s3_path permanecem inalterados.
                        | usuario_id passa a apontar para o novo produto.
                        | Nenhum arquivo é duplicado no bucket.
                        |
                        */

                        $copyImages->execute([
                            $destinationId,
                            $sourceId
                        ]);

                        $imagesCopied = $copyImages->rowCount();

                        /*
                        |--------------------------------------------------------------------------
                        | Migra categorias do produto
                        |--------------------------------------------------------------------------
                        */

                        $getProductCategories->execute([
                            SOURCE_SHOP_ID,
                            SOURCE_SHOP_ID,
                            $sourceId
                        ]);

                        $sourceCategories =
                            $getProductCategories->fetchAll(PDO::FETCH_ASSOC);

                        $categoriesCopied = 0;

                        foreach ($sourceCategories as $sourceCategoryRelation) {
                            $sourceCategoryId =
                                (int) $sourceCategoryRelation['category_id'];

                            $destinationCategoryId =
                                getOrCreateDestinationCategory(
                                    $pdo,
                                    $sourceCategoryId,
                                    SOURCE_SHOP_ID,
                                    DESTINATION_SHOP_ID,
                                    $categoryCache
                                );

                            if ($destinationCategoryId === null) {
                                continue;
                            }

                            $insertProductCategory->execute([
                                DESTINATION_SHOP_ID,
                                $destinationId,
                                $destinationCategoryId,
                                (int) $sourceCategoryRelation['main'],

                                DESTINATION_SHOP_ID,
                                $destinationId,
                                $destinationCategoryId
                            ]);

                            $categoriesCopied +=
                                $insertProductCategory->rowCount();
                        }

                        echo sprintf(
                            "[CATEGORIAS] Produto origem=%d | destino=%d | associações=%d\n",
                            $sourceId,
                            $destinationId,
                            $categoriesCopied
                        );

                        /*
                        |--------------------------------------------------------------------------
                        | Registra a migração
                        |--------------------------------------------------------------------------
                        */

                        saveMigration(
                            $pdo,
                            $runId,
                            SOURCE_SHOP_ID,
                            $sourceId,
                            DESTINATION_SHOP_ID,
                            $destinationId,
                            'migrated',
                            null
                        );

                        echo sprintf(
                            "[MIGRADO] origem=%d destino=%d | imagens=%d | categorias=%d\n",
                            $sourceId,
                            $destinationId,
                            $imagesCopied,
                            $categoriesCopied
                        );

                        /*
                        * Registra as chaves dentro da mesma transação.
                        * Assim, o próximo produto já encontra este produto.
                        */
                        addProductKeys(
                            $pdo,
                            DESTINATION_SHOP_ID,
                            $destinationId,
                            $product
                        );

                        $pdo->commit();

                        /*
                        |--------------------------------------------------------------------------
                        | INDEXNOW
                        |--------------------------------------------------------------------------
                        |
                        | O IndexNow só é enfileirado depois que toda a migração do produto
                        | foi confirmada no banco.
                        |
                        | Uma falha no IndexNow não deve desfazer ou marcar como erro uma
                        | migração que já foi concluída com sucesso.
                        |
                        */

                        try {
                            $indexNowQueued = IndexNowService::enqueueUrl(
                                $pdo,
                                DESTINATION_SHOP_ID,
                                (string) $product['link'],
                                'created'
                            );

                            echo sprintf(
                                "[INDEXNOW] produto=%d | link=%s | notificações=%d\n",
                                $destinationId,
                                (string) $product['link'],
                                $indexNowQueued
                            );
                        } catch (Throwable $e) {
                            error_log(
                                sprintf(
                                    'IndexNow: falha ao enfileirar produto migrado. ' .
                                    'shop_id=%d; product_id=%d; link=%s; erro=%s',
                                    DESTINATION_SHOP_ID,
                                    $destinationId,
                                    (string) $product['link'],
                                    $e->getMessage()
                                )
                            );

                            echo sprintf(
                                "[INDEXNOW ERRO] produto=%d | link=%s | erro=%s\n",
                                $destinationId,
                                (string) $product['link'],
                                $e->getMessage()
                            );
                        }

                        $migrated++;

                        if ($migrated % 100 === 0) {
                            echo sprintf(
                                "[PROGRESSO] Migrados: %d/%d | Duplicados: %d | Erros: %d\n",
                                $migrated,
                                $target,
                                $duplicates,
                                $errors
                            );
                        }
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        saveMigration(
                            $pdo,
                            $runId,
                            SOURCE_SHOP_ID,
                            $sourceId,
                            DESTINATION_SHOP_ID,
                            null,
                            'error',
                            mb_substr($e->getMessage(), 0, 250)
                        );

                        $errors++;

                        error_log(
                            "[Migração Dropi] Produto {$sourceId}: " .
                            $e->getMessage()
                        );
                    }
                }

                if (count($ids) < BATCH_SIZE) {
                    break;
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Finalização
    |--------------------------------------------------------------------------
    */

    $countStmt->execute([$runId]);
    $migrated = (int) $countStmt->fetchColumn();

    if ($migrated >= $target) {
        $finalStatus = 'completed';
    } elseif ($errors > 0) {
        // Permite que a próxima chamada tente novamente os erros.
        $finalStatus = 'error';
    } else {
        $finalStatus = 'no_candidates';
    }

    $finish = $pdo->prepare("
        UPDATE tb_product_migration_runs
        SET status = ?,
            migrated_count = ?,
            finished_at = NOW()
        WHERE id = ?
    ");

    $finish->execute([
        $finalStatus,
        $migrated,
        $runId
    ]);

    echo "\n========== MIGRAÇÃO ENCERRADA ==========\n";
    echo "Semana: {$weekStart}\n";
    echo "Meta sorteada: {$target}\n";
    echo "Novos produtos migrados: {$migrated}\n";
    echo "Duplicados encontrados: {$duplicates}\n";
    echo "Produtos analisados: {$scanned}\n";
    echo "Erros: {$errors}\n";
    echo "Status: {$finalStatus}\n";
    echo "========================================\n";

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('[Migração Dropi] ' . $e->getMessage());

    echo "[Migração Dropi] Erro: " . $e->getMessage() . "\n";

    /*
    * Se já existe um run_id, marca a execução como error.
    * O próximo cron poderá retomá-la.
    */
    if (isset($runId) && isset($weekStart)) {
        try {
            $errorStmt = $pdo->prepare("
                UPDATE tb_product_migration_runs
                SET status = 'error',
                    finished_at = NOW()
                WHERE id = ?
            ");

            $errorStmt->execute([$runId]);
        } catch (Throwable $ignored) {
            error_log(
                '[Migração Dropi] Não foi possível atualizar o estado da execução.'
            );
        }
    }

} finally {
    $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $release->execute([LOCK_NAME]);
}