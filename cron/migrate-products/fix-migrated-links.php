<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';

loadEnv(__DIR__ . '/.env');

$pdo = connectDB();

if (!$pdo instanceof PDO) {
    throw new RuntimeException('Conexão PDO inválida.');
}

$pdo->setAttribute(
    PDO::ATTR_ERRMODE,
    PDO::ERRMODE_EXCEPTION
);

const SOURCE_SHOP_ID = 25;
const DESTINATION_SHOP_ID = 142;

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
    string $lang = 'pt',
    ?int $ignoreProductId = null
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
          AND (? IS NULL OR id <> ?)
        LIMIT 1
    ");

    while (true) {
        $check->execute([
            $shopId,
            $novoLink,
            $ignoreProductId,
            $ignoreProductId
        ]);

        if (!$check->fetchColumn()) {
            return $novoLink;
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
}

/*
|--------------------------------------------------------------------------
| Busca somente produtos efetivamente migrados
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        p.id,
        p.name,
        p.language,
        p.link

    FROM tb_product_migrations m

    INNER JOIN tb_products p
        ON p.id = m.destination_product_id
       AND p.shop_id = m.destination_shop_id

    WHERE m.source_shop_id = ?
      AND m.destination_shop_id = ?
      AND m.status = 'migrated'

    ORDER BY p.id ASC
");

$stmt->execute([
    SOURCE_SHOP_ID,
    DESTINATION_SHOP_ID
]);

$update = $pdo->prepare("
    UPDATE tb_products
    SET link = ?
    WHERE id = ?
      AND shop_id = ?
    LIMIT 1
");

$total = 0;
$alterados = 0;
$inalterados = 0;
$erros = 0;

while ($product = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $total++;

    $productId = (int) $product['id'];

    $language = trim(
        (string) ($product['language'] ?? 'pt')
    );

    if (!in_array(
        $language,
        ['pt', 'en', 'de'],
        true
    )) {
        $language = 'pt';
    }

    try {
        $novoLink = gerarLinkUnico(
            $pdo,
            (string) $product['name'],
            DESTINATION_SHOP_ID,
            $language,
            $productId
        );

        $linkAtual = trim(
            (string) $product['link']
        );

        if ($novoLink === $linkAtual) {
            $inalterados++;
            continue;
        }

        $update->execute([
            $novoLink,
            $productId,
            DESTINATION_SHOP_ID
        ]);

        $alterados++;

        echo sprintf(
            "[ALTERADO] produto=%d | %s -> %s\n",
            $productId,
            $linkAtual,
            $novoLink
        );

    } catch (Throwable $e) {
        $erros++;

        echo sprintf(
            "[ERRO] produto=%d | %s\n",
            $productId,
            $e->getMessage()
        );
    }
}

echo "\n========== CORREÇÃO ENCERRADA ==========\n";
echo "Produtos analisados: {$total}\n";
echo "Links alterados: {$alterados}\n";
echo "Links já corretos: {$inalterados}\n";
echo "Erros: {$erros}\n";
echo "========================================\n";