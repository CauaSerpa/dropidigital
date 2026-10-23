<?php

declare(strict_types=1);

final class IndexNowService
{
    /**
     * Registra a URL de um produto para cada domínio ativo
     * e habilitado para IndexNow.
     *
     * $link deve ser o caminho relativo armazenado em tb_products.link.
     *
     * Retorna a quantidade de notificações inseridas na fila.
     */
    public static function enqueueUrl(
        PDO $pdo,
        int $shopId,
        string $link,
        string $eventType
    ): int {
        $allowedEvents = ['created', 'updated', 'deleted'];

        if (!in_array($eventType, $allowedEvents, true)) {
            throw new InvalidArgumentException(
                'Tipo de evento IndexNow inválido.'
            );
        }

        if ($shopId <= 0) {
            return 0;
        }

        $link = trim($link);

        // O serviço recebe um caminho relativo, nunca uma URL completa.
        $link = trim($link, '/');

        if (
            $link === '' ||
            preg_match('~^[a-z][a-z0-9+.-]*://~i', $link) ||
            str_contains($link, '?') ||
            str_contains($link, '#') ||
            str_contains($link, '\\') ||
            preg_match('/[\x00-\x1F\x7F]/', $link)
        ) {
            throw new InvalidArgumentException(
                'O link precisa ser um caminho de produto válido.'
            );
        }

        $stmt = $pdo->prepare("
            SELECT
                d.id AS domain_id,
                d.shop_id,
                d.subdomain,
                d.domain
            FROM tb_domains AS d
            INNER JOIN tb_shop_indexnow AS i
                ON i.domain_id = d.id
               AND i.shop_id = d.shop_id
               AND i.enabled = 1
            WHERE d.shop_id = :shop_id
              AND d.status = 1
        ");

        $stmt->execute([':shop_id' => $shopId]);

        $domains = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $queued = 0;

        $check = $pdo->prepare("
            SELECT id
            FROM tb_indexnow_queue
            WHERE domain_id = :domain_id
              AND url_hash = :url_hash
              AND status IN ('pending', 'processing')
            LIMIT 1
        ");

        $insert = $pdo->prepare("
            INSERT INTO tb_indexnow_queue (
                shop_id,
                domain_id,
                url,
                url_hash,
                event_type,
                status
            ) VALUES (
                :shop_id,
                :domain_id,
                :url,
                :url_hash,
                :event_type,
                'pending'
            )
        ");

        foreach ($domains as $domain) {
            $domainId = (int) $domain['domain_id'];

            $subdomain = strtolower(
                trim((string) $domain['subdomain'])
            );

            $rootDomain = strtolower(
                trim((string) $domain['domain'])
            );

            $host = $subdomain . '.' . $rootDomain;

            // Valida o hostname completo, incluindo os limites DNS.
            if (
                strlen($host) > 253 ||
                filter_var(
                    $host,
                    FILTER_VALIDATE_DOMAIN,
                    FILTER_FLAG_HOSTNAME
                ) === false
            ) {
                error_log(
                    'IndexNow: hostname inválido para domain_id=' .
                    $domainId
                );

                continue;
            }

            $url = 'https://' . $host . '/' . $link;

            // BINARY(32): o terceiro argumento precisa ser true.
            $urlHash = hash('sha256', $url, true);

            $check->execute([
                ':domain_id' => $domainId,
                ':url_hash' => $urlHash,
            ]);

            if ($check->fetchColumn() !== false) {
                continue;
            }

            $insert->execute([
                ':shop_id' => $shopId,
                ':domain_id' => $domainId,
                ':url' => $url,
                ':url_hash' => $urlHash,
                ':event_type' => $eventType,
            ]);

            $queued++;
        }

        return $queued;
    }
}
