<?php
/*
 * Modal reutilizável de vídeo tutorial (Bootstrap 5).
 *
 * Inclua uma única vez por página. Qualquer elemento que abra o modal deve usar:
 *   data-bs-toggle="modal" data-bs-target="#tutorialVideoModal"
 *   data-tutorial-title="Nome do vídeo"
 *   data-tutorial-video-id="ID_DO_YOUTUBE"          (11 caracteres)
 *   data-tutorial-links='[{"label":"Doc","url":"https://..."}]'   (opcional)
 */
?>
<div class="modal fade" id="tutorialVideoModal" tabindex="-1" aria-labelledby="tutorialVideoModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header px-4 py-3 bg-transparent">
                <h5 class="modal-title" id="tutorialVideoModalTitle"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <div class="ratio ratio-16x9">
                    <iframe id="tutorialVideoFrame" src="" title="Vídeo tutorial" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>
                </div>
                <div id="tutorialVideoLinks" class="mt-3 d-none">
                    <h6 class="fw-semibold mb-2">Links úteis</h6>
                    <ul class="list-unstyled mb-0" id="tutorialVideoLinksList"></ul>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
    (function () {
        var modal = document.getElementById('tutorialVideoModal');
        if (!modal || modal.dataset.ready === '1') {
            return;
        }
        modal.dataset.ready = '1';

        var title = document.getElementById('tutorialVideoModalTitle');
        var frame = document.getElementById('tutorialVideoFrame');
        var linksBox = document.getElementById('tutorialVideoLinks');
        var linksList = document.getElementById('tutorialVideoLinksList');

        modal.addEventListener('show.bs.modal', function (event) {
            var trigger = event.relatedTarget;
            if (!trigger) {
                return;
            }

            var name = trigger.dataset.tutorialTitle || '';
            var videoId = trigger.dataset.tutorialVideoId || '';
            title.textContent = name;
            frame.title = name || 'Vídeo tutorial';
            frame.src = /^[A-Za-z0-9_-]{11}$/.test(videoId)
                ? 'https://www.youtube.com/embed/' + videoId
                : '';

            var links = [];
            try {
                links = JSON.parse(trigger.dataset.tutorialLinks || '[]');
            } catch (error) {
                links = [];
            }

            linksList.textContent = '';
            links.forEach(function (link) {
                if (!link || typeof link.url !== 'string' || !/^https?:\/\//i.test(link.url)) {
                    return;
                }
                var item = document.createElement('li');
                item.className = 'mb-2';
                var anchor = document.createElement('a');
                anchor.href = link.url;
                anchor.target = '_blank';
                anchor.rel = 'noopener noreferrer';
                anchor.textContent = link.label || link.url;
                var icon = document.createElement('i');
                icon.className = 'bx bx-link-external ms-1';
                icon.setAttribute('aria-hidden', 'true');
                anchor.appendChild(icon);
                item.appendChild(anchor);
                linksList.appendChild(item);
            });
            linksBox.classList.toggle('d-none', linksList.children.length === 0);
        });

        // Para o vídeo ao fechar o modal.
        modal.addEventListener('hidden.bs.modal', function () {
            frame.src = '';
        });
    })();
</script>
