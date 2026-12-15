<?php
require_once __DIR__ . '/../../back-end/tutorials.php';

$platformVideos = $conn_pdo->query(
    'SELECT title, banner, youtube_url FROM tb_tutorials WHERE status = 1 ORDER BY id DESC'
)->fetchAll(PDO::FETCH_ASSOC);

$sections = [
    'Tutoriais da plataforma' => array_map(static fn ($tutorial) => [
        'title' => $tutorial['title'],
        'image' => tutorialBannerUrl($tutorial['banner']),
        'url' => $tutorial['youtube_url']
    ], $platformVideos),
    'Tutoriais das páginas' => tutorialPageVideos($conn_pdo, $publicRoutes)
];
?>

<div class="page__header center">
    <div class="header__title">
        <h2 class="title">Dropi Tutoriais</h2>
    </div>
</div>

<?php foreach ($sections as $heading => $videos): ?>

    <?php if (empty($videos)) continue; ?>

    <section class="mb-4">
        <h3 class="h4 mb-3"><?= tutorialEscape($heading) ?></h3>

        <div class="row g-3">
            <?php foreach ($videos as $video): ?>
                <div class="col-sm-4">
                    <a href="<?= tutorialEscape($video['url']) ?>"
                       target="_blank"
                       rel="noopener noreferrer"
                       class="d-block text-reset text-decoration-none">

                        <div class="ratio ratio-16x9">
                            <img src="<?= tutorialEscape($video['image']) ?>"
                                 class="w-100 rounded-2 object-fit-cover"
                                 loading="lazy"
                                 alt="">
                        </div>

                        <p class="text-center fw-semibold mt-1 mb-2">
                            <?= tutorialEscape($video['title']) ?>
                        </p>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

<?php endforeach; ?>
