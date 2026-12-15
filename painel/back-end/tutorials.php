<?php

function tutorialYouTubeId(string $value, bool $allowId = false): ?string
{
    $value = trim($value);
    $idPattern = '/\A[A-Za-z0-9_-]{11}\z/';
    if ($allowId && preg_match($idPattern, $value)) {
        return $value;
    }
    if ($allowId && !str_contains($value, '://')) {
        $value = 'https://' . $value;
    }
    $parts = parse_url($value);
    if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
        return null;
    }

    $host = strtolower($parts['host'] ?? '');
    $path = $parts['path'] ?? '';
    $id = null;
    if ($host === 'youtu.be') {
        $id = substr($path, 1);
    } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
        if ($path === '/watch') {
            parse_str($parts['query'] ?? '', $query);
            $id = $query['v'] ?? null;
        } elseif (preg_match('~\A/(?:shorts|embed)/([^/]+)/?\z~', $path, $matches)) {
            $id = $matches[1];
        }
    }
    return is_string($id) && preg_match($idPattern, $id) ? $id : null;
}

function tutorialWatchUrl(string $id): string
{
    return 'https://www.youtube.com/watch?v=' . rawurlencode($id);
}

function tutorialEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tutorialBannerUrl(string $name): string
{
    return INCLUDE_PATH_DASHBOARD . 'uploads/tutorials/' . rawurlencode($name);
}

function tutorialAdminAllowed($permission): bool
{
    return in_array((string) $permission, ['1', '2'], true) && !isset($_SESSION['ready_site']);
}

function tutorialPageVideos(PDO $pdo, array $publicRoutes): array
{
    $routes = $pdo->query(
        "SELECT page, url, title, name, tutorial_video FROM tb_routes
         WHERE status = 1 AND tutorial_video IS NOT NULL AND TRIM(tutorial_video) <> ''
         ORDER BY title, id"
    );
    $videos = [];
    foreach ($routes->fetchAll(PDO::FETCH_ASSOC) as $route) {
        // Only routes that resolve to a user page in the dashboard.
        if (in_array($route['page'], $publicRoutes, true) || $route['page'] === 'sair'
            || !preg_match('/\A[a-zA-Z0-9_-]+\z/', $route['url'])
            || !is_file(__DIR__ . '/../pages/user/' . $route['url'] . '.php')) {
            continue;
        }
        $id = tutorialYouTubeId($route['tutorial_video'], true);
        if ($id !== null) {
            $videos[] = [
                'title' => trim($route['title']) ?: (trim($route['name']) ?: $route['page']),
                'image' => 'https://img.youtube.com/vi/' . $id . '/hqdefault.jpg',
                'url' => tutorialWatchUrl($id)
            ];
        }
    }
    return $videos;
}
