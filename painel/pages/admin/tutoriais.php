<?php
require_once __DIR__ . '/../../back-end/tutorials.php';
if (!tutorialAdminAllowed($permissions ?? null)) {
    http_response_code(403);
    exit;
}

$base = INCLUDE_PATH_DASHBOARD . 'tutoriais';
$save = INCLUDE_PATH_DASHBOARD . 'back-end/admin/save_tutorial.php';
$csrf = tutorialEscape($_SESSION['csrf_token']);
$notice = $_SESSION['tutorial_notice'] ?? null;
unset($_SESSION['tutorial_notice']);
$creating = ($_GET['novo'] ?? '') === '1';
$editing = null;
if (!$creating && isset($_GET['editar'])) {
    $id = filter_var($_GET['editar'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $stmt = $conn_pdo->prepare('SELECT id, title, banner, youtube_url, status FROM tb_tutorials WHERE id = ?');
    $stmt->execute([$id ?: 0]);
    $editing = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$editing) {
        http_response_code(404);
        $notice = ['danger', 'Tutorial não encontrado.'];
    } else {
        $editing['links'] = tutorialLinksByTutorial($conn_pdo, [(int) $editing['id']])[(int) $editing['id']] ?? [];
    }
}
$showForm = $creating || $editing;
if (!$showForm) {
    $count = (int) $conn_pdo->query('SELECT COUNT(*) FROM tb_tutorials')->fetchColumn();
    $pages = max(1, (int) ceil($count / 10));
    $page = min($pages, max(1, filter_var($_GET['pagina'] ?? 1, FILTER_VALIDATE_INT) ?: 1));
    $stmt = $conn_pdo->prepare('SELECT id, title, banner, youtube_url, status, created_at FROM tb_tutorials ORDER BY id DESC LIMIT 10 OFFSET :offset');
    $stmt->bindValue(':offset', ($page - 1) * 10, PDO::PARAM_INT);
    $stmt->execute();
    $tutorials = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>

<?php if ($showForm): ?>
    <nav aria-label="Localização">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= tutorialEscape($base) ?>">Tutoriais</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= $creating ? 'Novo tutorial' : 'Editar tutorial' ?></li>
        </ol>
    </nav>
<?php endif; ?>
<div class="page__header center">
    <div class="header__title">
        <h2 class="title"><?= $creating ? 'Novo tutorial' : ($editing ? 'Editar tutorial' : 'Tutoriais') ?></h2>
        <?php if (!$showForm): ?>
            <p class="shop-counter"><?= $count ?> <?= $count === 1 ? 'tutorial' : 'tutoriais' ?></p>
        <?php endif; ?>
    </div>
    <?php if (!$showForm): ?>
        <div class="header__actions">
            <div class="container__button">
                <a class="button button--flex new text-decoration-none" href="<?= tutorialEscape($base) ?>?novo=1">+ Novo tutorial</a>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php if ($notice): ?>
    <div class="alert alert-<?= $notice[0] === 'success' ? 'success' : 'danger' ?>" role="status"><?= tutorialEscape($notice[1]) ?></div>
<?php endif; ?>

<?php if ($showForm): ?>
    <form class="card mb-3 p-0" method="post" enctype="multipart/form-data" action="<?= tutorialEscape($save) ?>">
        <div class="card-header fw-semibold px-4 py-3 bg-transparent">Dados do tutorial</div>
        <div class="card-body px-4 py-3">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="<?= $creating ? 'create' : 'edit' ?>">
            <?php if ($editing): ?>
                <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
            <?php endif; ?>
            <label class="form-label" for="tutorial-title">Nome</label>
            <input class="form-control mb-3" id="tutorial-title" name="title" maxlength="255" required value="<?= tutorialEscape($editing['title'] ?? '') ?>">
            <label class="form-label" for="tutorial-video">Link do YouTube</label>
            <input class="form-control mb-3" id="tutorial-video" name="youtube_url" type="url" maxlength="255" required value="<?= tutorialEscape($editing['youtube_url'] ?? '') ?>">
            <label class="form-label" for="tutorial-banner">Banner</label>
            <?php if ($editing): ?>
                <div class="row mb-2">
                    <div class="col-8 col-sm-5 col-lg-3">
                        <img src="<?= tutorialEscape(tutorialBannerUrl($editing['banner'])) ?>" class="img-fluid rounded-2" alt="Banner atual">
                    </div>
                </div>
            <?php endif; ?>
            <input class="form-control" id="tutorial-banner" name="banner" type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="tutorial-banner-help" <?= $creating ? 'required' : '' ?>>
            <div class="form-text mb-3" id="tutorial-banner-help">
                JPG, PNG ou WebP até <?= number_format(MAX_IMAGE_SIZE / 1048576, 0, ',', '.') ?> MB. <?= $editing ? 'Deixe em branco para manter o banner atual.' : 'O tutorial será publicado como ativo.' ?>
            </div>
            <?php if ($editing): ?>
                <label class="form-label" for="tutorial-status">Status</label>
                <select id="tutorial-status" name="status" class="form-select mb-3">
                    <option value="1" <?= (int) $editing['status'] === 1 ? 'selected' : '' ?>>Ativo</option>
                    <option value="0" <?= (int) $editing['status'] === 0 ? 'selected' : '' ?>>Inativo</option>
                </select>
            <?php endif; ?>
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="form-label fw-semibold mb-0" id="tutorial-links-label">Links úteis</span>
                <button type="button" class="btn btn-outline-primary btn-sm" id="tutorial-link-add">+ Adicionar link</button>
            </div>
            <div id="tutorial-links" class="vstack gap-2" aria-labelledby="tutorial-links-label">
                <?php foreach ($editing['links'] ?? [] as $index => $link): ?>
                    <div class="row g-2 align-items-start tutorial-link-row">
                        <div class="col-md-5">
                            <input class="form-control" name="links[<?= $index ?>][label]" maxlength="120" placeholder="Nome do link" aria-label="Nome do link" value="<?= tutorialEscape($link['label']) ?>">
                        </div>
                        <div class="col-md-6">
                            <input class="form-control" type="url" name="links[<?= $index ?>][url]" maxlength="500" placeholder="https://" aria-label="URL do link" value="<?= tutorialEscape($link['url']) ?>">
                        </div>
                        <div class="col-md-1">
                            <button type="button" class="btn btn-outline-danger w-100 tutorial-link-remove" aria-label="Remover link">&times;</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="form-text mb-3">Opcional. Aparecem abaixo do vídeo para o usuário. Máximo de <?= TUTORIAL_MAX_LINKS ?> links.</div>
            <template id="tutorial-link-template">
                <div class="row g-2 align-items-start tutorial-link-row">
                    <div class="col-md-5">
                        <input class="form-control" name="links[__INDEX__][label]" maxlength="120" placeholder="Nome do link" aria-label="Nome do link">
                    </div>
                    <div class="col-md-6">
                        <input class="form-control" type="url" name="links[__INDEX__][url]" maxlength="500" placeholder="https://" aria-label="URL do link">
                    </div>
                    <div class="col-md-1">
                        <button type="button" class="btn btn-outline-danger w-100 tutorial-link-remove" aria-label="Remover link">&times;</button>
                    </div>
                </div>
            </template>
            <button class="btn btn-success" type="submit">Salvar tutorial</button>
            <a class="btn btn-secondary" href="<?= tutorialEscape($base) ?>">Cancelar</a>
        </div>
    </form>
    <script>
        (function () {
            var container = document.getElementById('tutorial-links');
            var template = document.getElementById('tutorial-link-template');
            var addButton = document.getElementById('tutorial-link-add');
            var nextIndex = container.querySelectorAll('.tutorial-link-row').length;

            addButton.addEventListener('click', function () {
                if (container.querySelectorAll('.tutorial-link-row').length >= <?= TUTORIAL_MAX_LINKS ?>) {
                    return;
                }
                var html = template.innerHTML.replace(/__INDEX__/g, String(nextIndex++));
                container.insertAdjacentHTML('beforeend', html);
                container.lastElementChild.querySelector('input').focus();
            });

            container.addEventListener('click', function (event) {
                var button = event.target.closest('.tutorial-link-remove');
                if (button) {
                    button.closest('.tutorial-link-row').remove();
                }
            });
        })();
    </script>
<?php else: ?>
    <div class="card__container grid one tabPanel d-grid">
        <div class="card__box grid">
            <div class="card table">
                <?php if (!$tutorials): ?>
                    <div class="p-5 text-center"><p class="fw-semibold mb-0">Nenhum tutorial cadastrado.</p></div>
                <?php else: ?>
                    <table>
                        <thead><tr>
                            <th scope="col" class="small">ID</th>
                            <th scope="col" class="small">Banner</th>
                            <th scope="col" class="small">Nome</th>
                            <th scope="col" class="small">Vídeo</th>
                            <th scope="col" class="small">Status</th>
                            <th scope="col" class="small">Criado em</th>
                            <th scope="col" class="small">Ações</th>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($tutorials as $tutorial): ?>
                                <?php $id = (int) $tutorial['id']; $active = (int) $tutorial['status'] === 1; ?>
                                <tr>
                                    <td><?= $id ?></td>
                                    <td><img src="<?= tutorialEscape(tutorialBannerUrl($tutorial['banner'])) ?>" width="96" class="rounded-2" loading="lazy" alt=""></td>
                                    <td><?= tutorialEscape($tutorial['title']) ?></td>
                                    <td><a href="<?= tutorialEscape($tutorial['youtube_url']) ?>" target="_blank" rel="noopener noreferrer">YouTube <i class="bx bx-link-external" aria-hidden="true"></i></a></td>
                                    <td><span class="badge <?= $active ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary' ?>"><?= $active ? 'Ativo' : 'Inativo' ?></span></td>
                                    <td class="text-nowrap"><?= date('d/m/Y H:i', strtotime($tutorial['created_at'])) ?></td>
                                    <td>
                                        <div class="d-flex flex-wrap align-items-center gap-1">
                                            <a class="btn btn-primary btn-sm" href="<?= tutorialEscape($base) ?>?editar=<?= $id ?>">Editar</a>
                                            <form method="post" action="<?= tutorialEscape($save) ?>" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                                <input type="hidden" name="action" value="status">
                                                <input type="hidden" name="id" value="<?= $id ?>">
                                                <input type="hidden" name="status" value="<?= $active ? '0' : '1' ?>">
                                                <button class="btn btn-sm <?= $active ? 'btn-secondary' : 'btn-success' ?>" type="submit"><?= $active ? 'Inativar' : 'Ativar' ?></button>
                                            </form>
                                            <button class="btn btn-danger btn-sm" type="button" data-bs-toggle="modal" data-bs-target="#deleteTutorial" data-tutorial-id="<?= $id ?>">Excluir</button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php if ($pages > 1): ?>
        <nav class="mt-3" aria-label="Paginação de tutoriais">
            <ul class="pagination justify-content-end align-items-center">
                <?php if ($page > 1): ?><li class="page-item"><a class="page-link" href="<?= tutorialEscape($base) ?>?pagina=<?= $page - 1 ?>">Anterior</a></li><?php endif; ?>
                <li class="page-item active"><span class="page-link" aria-current="page"><?= $page ?> / <?= $pages ?></span></li>
                <?php if ($page < $pages): ?><li class="page-item"><a class="page-link" href="<?= tutorialEscape($base) ?>?pagina=<?= $page + 1 ?>">Próxima</a></li><?php endif; ?>
            </ul>
        </nav>
    <?php endif; ?>
    <?php if ($tutorials): ?>
        <div class="modal fade" id="deleteTutorial" tabindex="-1" aria-labelledby="deleteTutorialLabel" aria-hidden="true">
            <div class="modal-dialog">
                <form class="modal-content" method="post" action="<?= tutorialEscape($save) ?>">
                    <div class="modal-header">
                        <h3 class="modal-title fs-5" id="deleteTutorialLabel">Excluir tutorial</h3>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="">
                        <p class="mb-0">Deseja excluir este tutorial e seu banner?</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-danger">Excluir tutorial</button>
                    </div>
                </form>
            </div>
        </div>
        <script>
            document.getElementById('deleteTutorial').addEventListener('show.bs.modal', function (event) {
                this.querySelector('input[name="id"]').value = event.relatedTarget?.dataset.tutorialId ?? '';
            });
        </script>
    <?php endif; ?>
<?php endif; ?>
