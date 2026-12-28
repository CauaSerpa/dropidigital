<?php
require_once __DIR__ . '/../../back-end/tutorials.php';

$sections = [
    'Tutoriais da plataforma' => tutorialPlatformVideos($conn_pdo),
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
                    <button type="button"
                            class="d-block w-100 border-0 bg-transparent p-0 text-reset text-decoration-none"
                            data-bs-toggle="modal"
                            data-bs-target="#tutorialVideoModal"
                            data-tutorial-title="<?= tutorialEscape($video['title']) ?>"
                            data-tutorial-video-id="<?= tutorialEscape($video['video_id']) ?>"
                            data-tutorial-links="<?= tutorialEscape(json_encode($video['links'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">

                        <div class="ratio ratio-16x9">
                            <img src="<?= tutorialEscape($video['image']) ?>"
                                 class="w-100 rounded-2 object-fit-cover"
                                 loading="lazy"
                                 alt="">
                        </div>

                        <p class="text-center fw-semibold mt-1 mb-2">
                            <?= tutorialEscape($video['title']) ?>
                        </p>
                    </button>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

<?php endforeach; ?>

<?php
// Modal reutilizável: incluído uma vez por página (também poderá ser usado na página inicial).
require __DIR__ . '/../../includes/tutorial_video_modal.php';
?>
