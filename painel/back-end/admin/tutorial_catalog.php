<?php

require_once __DIR__ . '/../tutorials.php';

function tutorialUploadBanner(?array $file): ?string
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $tmp = $file['tmp_name'] ?? null;
    if ($error !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Não foi possível receber o banner. Confira o tamanho do arquivo.');
    }

    $size = filesize($tmp);
    if ($size === false || $size < 1 || $size > MAX_IMAGE_SIZE) {
        throw new InvalidArgumentException('O banner excede o tamanho permitido ou está vazio.');
    }
    $mime = mime_content_type($tmp);
    $allowed = ['image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp']];
    $extension = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    $image = @getimagesize($tmp);
    if (!isset($allowed[$mime]) || !in_array($extension, $allowed[$mime], true)
        || ($image['mime'] ?? null) !== $mime) {
        throw new InvalidArgumentException('Envie uma imagem válida em JPG, PNG ou WebP.');
    }

    $directory = __DIR__ . '/../../uploads/tutorials';
    if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Não foi possível preparar o diretório de banners.');
    }
    $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime][0];
    if (!move_uploaded_file($tmp, $directory . '/' . $name)) {
        throw new RuntimeException('Não foi possível salvar o banner.');
    }
    return $name;
}

function tutorialRemoveUnusedBanner(PDO $pdo, ?string $name): void
{
    if ($name === null || !preg_match('/\A[a-f0-9]{32}\.(?:jpg|png|webp)\z/', $name)) {
        return;
    }
    try {
        $check = $pdo->prepare('SELECT 1 FROM tb_tutorials WHERE banner = ? LIMIT 1');
        $check->execute([$name]);
        $path = __DIR__ . '/../../uploads/tutorials/' . $name;
        if (!$check->fetchColumn() && is_file($path) && !@unlink($path)) {
            error_log('[TUTORIALS] Falha ao remover banner sem referência.');
        }
    } catch (Throwable $exception) {
        error_log('[TUTORIALS] Falha ao verificar referência do banner.');
    }
}

function tutorialParseLinks($raw): array
{
    if ($raw === null || $raw === '' || $raw === []) {
        return [];
    }
    if (!is_array($raw)) {
        throw new InvalidArgumentException('Links úteis inválidos.');
    }
    $links = [];
    foreach ($raw as $item) {
        if (!is_array($item)) {
            throw new InvalidArgumentException('Links úteis inválidos.');
        }
        $label = is_string($item['label'] ?? null) ? trim($item['label']) : '';
        $url = is_string($item['url'] ?? null) ? trim($item['url']) : '';
        if ($label === '' && $url === '') {
            continue;
        }
        if ($label === '' || mb_strlen($label, 'UTF-8') > 120 || !mb_check_encoding($label, 'UTF-8')) {
            throw new InvalidArgumentException('Informe um nome de até 120 caracteres para cada link útil.');
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($url === '' || strlen($url) > 500 || !in_array($scheme, ['http', 'https'], true)
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Informe links úteis válidos começando com http:// ou https://.');
        }
        $links[] = ['label' => $label, 'url' => $url];
    }
    if (count($links) > TUTORIAL_MAX_LINKS) {
        throw new InvalidArgumentException('Cadastre no máximo ' . TUTORIAL_MAX_LINKS . ' links úteis por tutorial.');
    }
    return $links;
}

function tutorialReplaceLinks(PDO $pdo, int $tutorialId, array $links): void
{
    $pdo->prepare('DELETE FROM tb_tutorial_links WHERE tutorial_id = ?')->execute([$tutorialId]);
    if (!$links) {
        return;
    }
    $stmt = $pdo->prepare('INSERT INTO tb_tutorial_links (tutorial_id, label, url, position) VALUES (?, ?, ?, ?)');
    foreach ($links as $position => $link) {
        $stmt->execute([$tutorialId, $link['label'], $link['url'], $position]);
    }
}

function tutorialSave(PDO $pdo, array $input, ?array $file): string
{
    $action = $input['action'] ?? '';
    if (!in_array($action, ['create', 'edit', 'status', 'delete'], true)) {
        throw new InvalidArgumentException('Ação inválida.');
    }
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($action !== 'create' && !$id) {
        throw new InvalidArgumentException('Tutorial inválido.');
    }
    $status = $action === 'create' ? '1' : ($input['status'] ?? '');
    if ($action !== 'delete' && !in_array($status, ['0', '1'], true)) {
        throw new InvalidArgumentException('Status inválido.');
    }

    $newBanner = null;
    $oldBanner = null;
    $links = [];
    try {
        if ($action === 'create' || $action === 'edit') {
            $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
            $url = is_string($input['youtube_url'] ?? null) ? $input['youtube_url'] : '';
            $videoId = tutorialYouTubeId($url);
            if ($title === '' || !mb_check_encoding($title, 'UTF-8') || mb_strlen($title, 'UTF-8') > 255) {
                throw new InvalidArgumentException('Informe um nome de até 255 caracteres.');
            }
            if ($videoId === null) {
                throw new InvalidArgumentException('Informe um link válido de vídeo do YouTube.');
            }
            $links = tutorialParseLinks($input['links'] ?? null);
            $newBanner = tutorialUploadBanner($file);
            if ($action === 'create' && $newBanner === null) {
                throw new InvalidArgumentException('Selecione o banner do tutorial.');
            }
        }

        $pdo->beginTransaction();
        if ($action !== 'create') {
            $find = $pdo->prepare('SELECT banner FROM tb_tutorials WHERE id = ? FOR UPDATE');
            $find->execute([$id]);
            $oldBanner = $find->fetchColumn();
            if ($oldBanner === false) {
                throw new InvalidArgumentException('Tutorial não encontrado.');
            }
        }
        switch ($action) {
            case 'create':
                $stmt = $pdo->prepare('INSERT INTO tb_tutorials (title, banner, youtube_url, status) VALUES (?, ?, ?, 1)');
                $stmt->execute([$title, $newBanner, tutorialWatchUrl($videoId)]);
                tutorialReplaceLinks($pdo, (int) $pdo->lastInsertId(), $links);
                $message = 'Tutorial cadastrado.';
                break;
            case 'edit':
                $stmt = $pdo->prepare('UPDATE tb_tutorials SET title = ?, banner = ?, youtube_url = ?, status = ? WHERE id = ?');
                $stmt->execute([$title, $newBanner ?? $oldBanner, tutorialWatchUrl($videoId), $status, $id]);
                tutorialReplaceLinks($pdo, $id, $links);
                $message = 'Tutorial atualizado.';
                break;
            case 'status':
                $stmt = $pdo->prepare('UPDATE tb_tutorials SET status = ? WHERE id = ?');
                $stmt->execute([$status, $id]);
                $message = $status === '1' ? 'Tutorial ativado.' : 'Tutorial inativado.';
                break;
            case 'delete':
                $stmt = $pdo->prepare('DELETE FROM tb_tutorials WHERE id = ?');
                $stmt->execute([$id]);
                $message = 'Tutorial excluído.';
                break;
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        tutorialRemoveUnusedBanner($pdo, $newBanner);
        throw $exception;
    }
    if ($action === 'delete' || ($action === 'edit' && $newBanner !== null)) {
        tutorialRemoveUnusedBanner($pdo, $oldBanner);
    }
    return $message;
}
