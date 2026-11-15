<?php

$shop_id = (int) $id;

$article_id = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT
);

if (!empty($article_id)) {

    $tabela = "tb_articles";

    /*
     * Busca o artigo garantindo que pertence à loja atual
     */
    $sql = "
        SELECT *
        FROM $tabela
        WHERE id = :id
        AND shop_id = :shop_id
        LIMIT 1
    ";

    $stmt = $conn_pdo->prepare($sql);

    $stmt->bindValue(
        ':id',
        $article_id,
        PDO::PARAM_INT
    );

    $stmt->bindValue(
        ':shop_id',
        $shop_id,
        PDO::PARAM_INT
    );

    $stmt->execute();

    $article = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($article) {

        /*
         * Busca todos os produtos vinculados ao artigo
         */
        $stmtProducts = $conn_pdo->prepare("
            SELECT
                p.id,
                p.name
            FROM tb_article_products ap
            INNER JOIN tb_products p
                ON p.id = ap.product_id
            WHERE ap.article_id = :article_id
            AND p.shop_id = :shop_id
            ORDER BY p.name ASC
        ");

        $stmtProducts->bindValue(
            ':article_id',
            $article['id'],
            PDO::PARAM_INT
        );

        $stmtProducts->bindValue(
            ':shop_id',
            $shop_id,
            PDO::PARAM_INT
        );

        $stmtProducts->execute();

        $productsSelected =
            $stmtProducts->fetchAll(PDO::FETCH_ASSOC);


        /*
         * Busca a categoria vinculada ao artigo
         */
        $categorySelected = null;

        if (!empty($article['category_id'])) {

            $stmtCategory = $conn_pdo->prepare("
                SELECT
                    id,
                    name
                FROM tb_categories
                WHERE id = :category_id
                AND shop_id = :shop_id
                LIMIT 1
            ");

            $stmtCategory->bindValue(
                ':category_id',
                $article['category_id'],
                PDO::PARAM_INT
            );

            $stmtCategory->bindValue(
                ':shop_id',
                $shop_id,
                PDO::PARAM_INT
            );

            $stmtCategory->execute();

            $categorySelected =
                $stmtCategory->fetch(PDO::FETCH_ASSOC);
        }


        /*
         * Define o tipo atual de relacionamento.
         *
         * Categoria tem prioridade porque artigos antigos
         * podem eventualmente possuir category_id e também
         * registros em tb_article_products.
         */
        $relatedType = !empty($article['category_id'])
            ? 'category'
            : 'product';

?>
<?php
    /*
    * Busca todos os produtos vinculados ao artigo
    */
    $stmtProducts = $conn_pdo->prepare("
        SELECT 
            p.id,
            p.name
        FROM tb_article_products ap
        INNER JOIN tb_products p
            ON p.id = ap.product_id
        WHERE ap.article_id = :article_id
        ORDER BY p.name ASC
    ");

    $stmtProducts->bindValue(
        ':article_id',
        $article['id'],
        PDO::PARAM_INT
    );

    $stmtProducts->execute();

    $productsSelected = $stmtProducts->fetchAll(PDO::FETCH_ASSOC);
?>
<!-- Codigo do site -->
<style>
    .image-preview-container {
        position: relative;
        text-align: center;

        background-color: #f9f9f9;
        width: 100%;
        padding: 3.12em 1.87em;
        border: 2px dashed #c4c4c4;
        border-radius: 0.5em;
        cursor: pointer;
    }

    .image-preview {
        max-width: 100%;
        max-height: 400px;
        margin: 0 auto;
        display: none; /* A imagem está oculta inicialmente */
    }

    .file-input {
        display: none; /* Ocultar o input de arquivo original */
    }
</style>
<!-- SEO Preview -->
<style>
    .seo-preview
    {
        border: 2px dashed #ddd;
    }
</style>

<div class="page__header center">
    <div class="header__title">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb align-items-center mb-3">
                <li class="breadcrumb-item"><a href="<?php echo INCLUDE_PATH_DASHBOARD ?>artigos" class="fs-5 text-decoration-none text-reset">Artigos</a></li>
                <li class="breadcrumb-item fs-4 fw-semibold active" aria-current="page">Editar Artigo</li>
            </ol>
        </nav>
    </div>
    <div class="header__actions">
        <div class="container__button">
            <a href="<?php echo INCLUDE_PATH_DASHBOARD; ?>ajuda/criar-artigo" class="link-secondary link-offset-2 link-underline-opacity-25 link-underline-opacity-100-hover text-decoration-none d-flex align-items-center">
                <i class='bx bx-help-circle me-1' ></i>
                <b>Obtenha ajuda sobre</b>
            </a>
        </div>
    </div>
</div>

<form id="myForm" class="position-relative" action="<?php echo INCLUDE_PATH_DASHBOARD ?>back-end/edit_article.php" method="post" enctype="multipart/form-data">
    <div class="card mb-3 p-0">
        <div class="card-header fw-semibold px-4 py-3 bg-transparent">Artigo</div>
        <div class="card-body px-5 py-3">
            <div class="row">
                <div class="col-md-6 d-flex justify-content-between mb-3">
                    <div>
                        <label for="activeArticle" class="form-label small">Artigo ativo?</label>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="status" id="activeArticle" value="1" <?php echo ($article['status'] == 1) ? "checked" : ""; ?>>
                            <label class="form-check-label" id="activeCheckbox" for="activeArticle"><?php echo ($article['status'] == 1) ? "Sim" : "Não"; ?></label>
                        </div>
                    </div>
                    <div>
                        <label for="emphasisArticle" class="form-label small">Destacar artigo?</label>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="emphasis" role="switch" id="emphasisArticle" value="1" <?php echo ($article['emphasis'] == 1) ? "checked" : ""; ?>>
                            <label class="form-check-label" id="emphasisCheckbox" for="emphasisArticle"><?php echo ($article['emphasis'] == 1) ? "Sim" : "Não"; ?></label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="mb-3">
                <label for="name" class="form-label small">Nome do artigo *</label>
                <input type="text" class="form-control" name="name" id="name" maxlength="120" aria-describedby="nameHelp" value="<?php echo $article['name']; ?>" required>
                <p class="small text-decoration-none" style="color: #01C89B;">https://sua-loja.dropidigital.com.br/blog/<span class="fw-semibold" id="linkPreview"><?php echo $article['link']; ?></span></p>
            </div>
            <div class="mb-3">
                <label for="editor" class="form-label small">Conteúdo do artigo</label>
                <textarea name="content" id="editor"><?php echo $article['content']; ?></textarea>
            </div>
            <div class="mb-3">
                <label for="related_type" class="form-label small">
                    Relacionado a
                </label>

                <select
                    class="form-select"
                    name="related_type"
                    id="related_type">
                    <option
                        value="product"
                        <?php echo ($relatedType === 'product') ? 'selected' : ''; ?>>
                        Produto(s)
                    </option>
                    <option
                        value="category"
                        <?php echo ($relatedType === 'category') ? 'selected' : ''; ?>>
                        Categoria
                    </option>
                </select>
            </div>

            <div
                class="mb-3 <?php echo ($relatedType === 'category') ? 'd-none' : ''; ?>"
                id="related_products_container">

                <label for="product_id" class="form-label small">
                    Selecionar produtos
                </label>

                <select
                    class="form-control select2-product"
                    name="product_id[]"
                    id="product_id"
                    multiple
                    <?php echo ($relatedType === 'category') ? 'disabled' : ''; ?>>
                </select>

                <small class="text-muted">
                    Digite o nome do produto para pesquisar e selecione um ou mais produtos.
                </small>
            </div>

            <div
                class="mb-3 <?php echo ($relatedType === 'product') ? 'd-none' : ''; ?>"
                id="related_category_container">

                <label for="category_id" class="form-label small">
                    Selecionar categoria
                </label>

                <select
                    class="form-control select2-category"
                    name="category_id"
                    id="category_id"
                    <?php echo ($relatedType === 'product') ? 'disabled' : ''; ?>>
                </select>

                <small class="text-muted">
                    Digite o nome da categoria para pesquisar e selecione uma categoria.
                </small>
            </div>
        </div>
    </div>

    <div class="card mb-3 p-0">
        <div class="card-header d-flex justify-content-between fw-semibold px-4 py-3 bg-transparent">
            Upload da imagem
            <label for="file-input" class="small" style="cursor: pointer;">Selecionar imagem</label>
        </div>
        <div class="card-body px-5 py-3">
            <label for="file-input" class="image-preview-container mt-3">
                <img src="<?php echo INCLUDE_PATH_DASHBOARD . 'back-end/articles/' . $article['id'] . '/' . $article['image']; ?>" alt="Image Preview" class="image-preview" id="image-preview" <?php echo (!empty($article['image'])) ? "style='display: block;'" : ""; ?>>
                <div class="center-text <?php echo (!empty($article['image'])) ? "d-none" : ""; ?>" style="padding: 1em 0;">
                    <i class='bx bx-image fs-1'></i>
                    <p class="fs-5 fw-semibold">Faça upload das imagens aqui</p>
                </div>
            </label>
            <input type="file" name="image" accept="image/*" class="file-input" id="file-input">
            <p class="small text-end mt-3">Máximo de 1 imagem. Tamanho máximo 500KB. Para maior qualidade envie a imagem no formato JPG ou PNG.</p>
        </div>
    </div>
    
    <div class="card mb-3 p-0">
        <div class="card-header fw-semibold px-4 py-3 bg-transparent d-flex justify-content-between">Google / SEO</div>
        <div class="card-body row px-4 py-3">
            <div class="row">
                <div class="col-md-6">
                    <div class="mb-3">
                        <div class="d-flex justify-content-between">
                            <label for="textInput1" class="form-label small">Nome da página *</label>
                            <small id="textCounter1" class="form-text text-muted">0 de 70 caracteres</small>
                        </div>
                        <input type="text" class="form-control" name="seo_name" id="textInput1" maxlength="70" aria-describedby="emailHelp" value="<?php echo $article['seo_name']; ?>">
                    </div>
                    <div class="mb-3">
                        <label for="textInput2" class="form-label small">Link da página</label>
                        <input type="text" class="form-control" name="seo_link" id="textInput2" placeholder="link-da-pagina" aria-label="link-da-pagina" aria-describedby="emailHelp" value="<?php echo $article['link']; ?>">
                    </div>
                    <div class="mb-3">
                        <div class="d-flex justify-content-between">
                            <label for="textInput3" class="form-label small">Descrição da página</label>
                            <small id="textCounter3" class="form-text text-muted">0 de 160 caracteres</small>
                        </div>
                        <textarea class="form-control" name="seo_description" id="textInput3" maxlength="160" rows="3"><?php echo $article['seo_description']; ?></textarea>
                    </div>
                </div>
                <div class="col-md-6">
                    <label for="exampleInputEmail2" class="form-label small">Visualização</label>
                    <div class="seo-preview p-3 rounded-2">
                        <h5 class="mb-0" id="textPreview1"><?php echo ($article['seo_name'] == "") ? $article['seo_name'] : "Título da página"; ?></h5>
                        <p class="text-decoration-none" style="color: #01C89B;">https://sua-loja.dropidigital.com.br/<span class="fw-semibold" id="textPreview2"><?php echo ($article['link'] == "") ? $article['link'] : "link-da-pagina"; ?></span></p>
                        <p class="small" id="textPreview3"><?php echo ($article['seo_description'] == "") ? $article['seo_description'] : "Descrição da página"; ?></p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <input type="hidden" name="id" value="<?php echo $article['id']; ?>">

    <!-- Botao salvar -->
    <div class="container-save-button save fw-semibold bg-transparent d-flex align-items-center justify-content-between mb-3">
        <a href="<?php echo INCLUDE_PATH_DASHBOARD; ?>artigos" class="text-decoration-none text-reset">Cancelar</a>
        <button type="submit" name="SendAddProduct" class="btn btn-success fw-semibold px-4 py-2 small">Salvar</button>
    </div>

    <div class="save-button bg-white px-6 py-3 align-item-right" id="saveButton" style="position: fixed;width: calc(100% - 78px);left: 78px;bottom: 0px;z-index: 999; display: none;">
        <div class="container-save-button container fw-semibold bg-transparent d-flex align-items-center justify-content-between">
            <a href="<?php echo INCLUDE_PATH_DASHBOARD; ?>artigos" class="text-decoration-none text-reset">Cancelar</a>
            <button type="submit" name="SendAddProduct" class="btn btn-success fw-semibold px-4 py-2 small">Salvar</button>
        </div>
    </div>

</form>

<!-- TinyMCE -->
<script src="https://cdn.tiny.cloud/1/<?= $tinyKey; ?>/tinymce/5/tinymce.min.js" referrerpolicy="origin"></script>

<!-- jQuery -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>

<!-- jQuery UI -->
<link rel="stylesheet" href="https://code.jquery.com/ui/1.12.1/themes/base/jquery-ui.css">
<script src="https://code.jquery.com/ui/1.12.1/jquery-ui.js"></script>

<!-- Select2 -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" />
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
    $(document).ready(function () {

        const $relatedType = $('#related_type');
        const $product = $('#product_id');
        const $category = $('#category_id');

        const searchUrl =
            '<?php echo INCLUDE_PATH_DASHBOARD ?>back-end/article_search_related.php';


        /*
         * ============================================================
         * SELECT2 - PRODUTOS
         * ============================================================
         */
        $product.select2({
            theme: 'bootstrap-5',
            placeholder: "Digite o nome do produto",
            minimumInputLength: 3,
            allowClear: true,
            closeOnSelect: false,
            width: '100%',

            ajax: {
                url: searchUrl,
                type: 'POST',
                dataType: 'json',
                delay: 300,

                data: function(params) {
                    return {
                        search: params.term || '',
                        type: 'product'
                    };
                },

                processResults: function(data) {
                    return {
                        results: data
                    };
                },

                cache: true
            }
        });


        /*
         * ============================================================
         * SELECT2 - CATEGORIA
         * ============================================================
         */
        $category.select2({
            theme: 'bootstrap-5',
            placeholder: "Digite o nome da categoria",
            minimumInputLength: 3,
            allowClear: true,
            closeOnSelect: true,
            width: '100%',

            ajax: {
                url: searchUrl,
                type: 'POST',
                dataType: 'json',
                delay: 300,

                data: function(params) {
                    return {
                        search: params.term || '',
                        type: 'category'
                    };
                },

                processResults: function(data) {
                    return {
                        results: data
                    };
                },

                cache: true
            }
        });


        /*
         * ============================================================
         * PRODUTOS JÁ ASSOCIADOS
         * ============================================================
         */
        <?php if (!empty($productsSelected)) : ?>

            const selectedProducts = <?php echo json_encode(
                $productsSelected,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            ); ?>;

            selectedProducts.forEach(function(product) {

                const option = new Option(
                    product.name,
                    product.id,
                    true,
                    true
                );

                $product.append(option);
            });

            $product.trigger('change');

        <?php endif; ?>


        /*
         * ============================================================
         * CATEGORIA JÁ ASSOCIADA
         * ============================================================
         */
        <?php if (!empty($categorySelected)) : ?>

            const selectedCategory = <?php echo json_encode(
                $categorySelected,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            ); ?>;

            const categoryOption = new Option(
                selectedCategory.name,
                selectedCategory.id,
                true,
                true
            );

            $category.append(categoryOption);

            $category.trigger('change');

        <?php endif; ?>


        /*
         * ============================================================
         * ALTERAÇÃO DO TIPO DE RELACIONAMENTO
         * ============================================================
         */
        function updateRelatedFields(clearSelection = false) {

            const type = $relatedType.val();

            if (type === 'category') {

                $('#related_products_container').addClass('d-none');
                $('#related_category_container').removeClass('d-none');

                if (clearSelection) {
                    $product.val(null).trigger('change');
                }

                $product.prop('disabled', true);
                $category.prop('disabled', false);

            } else {

                $('#related_category_container').addClass('d-none');
                $('#related_products_container').removeClass('d-none');

                if (clearSelection) {
                    $category.val(null).trigger('change');
                }

                $category.prop('disabled', true);
                $product.prop('disabled', false);
            }
        }


        /*
         * Na inicialização não apagamos os dados existentes.
         */
        updateRelatedFields(false);


        /*
         * Quando o usuário altera manualmente o relacionamento,
         * limpamos a seleção anterior.
         */
        $relatedType.on('change', function () {
            updateRelatedFields(true);
        });

    });
</script>

<!-- Link -->
<script>
    function atualizarLink() {
        var input = $("#name");
        var span = $("#linkPreview");

        var valor = input.val();

        if (valor === '') {
            valor = '...';
        }

        valor = valor.replace(/\s+/g, "-").toLowerCase();

        span.text(valor);
    }

    $(document).ready(function() {
        // Chame a função quando a página estiver pronta
        atualizarLink();

        // Adicione um ouvinte de evento de entrada ao campo de entrada
        $("#name").on("input", atualizarLink);
    });
</script>

<!-- Link -->
<script>
    // Aguarde o documento estar pronto
    $(document).ready(function() {
        // Selecione o campo de entrada e o span
        var input = $("#name");
        var span = $("#linkPreview");

        var inputText2 = $('#textInput2');
        var textPreview2 = $('#textPreview2');

        input.on("input", function() {
            var value = input.val();

            // Remover acentos e substituir espaços por traço
            value = removerAcentosEespacos(value);
            
            span.text(value);

            inputText2.val(value);
            textPreview2.text(value);

            if (value === '') {
                span.text("...");
                textPreview2.text("link-da-pagina");
            }
        });

        function removerAcentosEespacos(texto) {
            // Remove acentos usando normalize e substitui espaços por traço
            return texto.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, "-").toLowerCase();
        }
    });
</script>

<!-- Checkbox -->
<script>
    function updateCheckboxText(checkbox, contentText, trueText, falseText) {
        if (!checkbox || !contentText) {
            return;
        }

        checkbox.addEventListener("change", function () {
            contentText.textContent = this.checked ? trueText : falseText;
        });
    }

    const activeArticle = document.getElementById("activeArticle");
    const activeCheckbox = document.getElementById("activeCheckbox");
    updateCheckboxText(activeArticle, activeCheckbox, "Sim", "Não");
    
    const emphasisArticle = document.getElementById("emphasisArticle");
    const emphasisCheckbox = document.getElementById("emphasisCheckbox");
    updateCheckboxText(emphasisArticle, emphasisCheckbox, "Sim", "Não");
</script>

<!-- Imagem -->
<script>
    const imagePreview = document.getElementById("image-preview");
    const fileInput = document.getElementById("file-input");
    
    fileInput.addEventListener("change", function () {
        const file = fileInput.files[0];
        if (file) {
            const reader = new FileReader();
            reader.onload = function (e) {
                imagePreview.src = e.target.result;
                imagePreview.style.display = "block";
                document.querySelector(".center-text").style.display = "none";
            };
            reader.readAsDataURL(file);
        } else {
            imagePreview.src = "";
            imagePreview.style.display = "none";
            document.querySelector(".center-text").style.display = "block";
        }
    });
</script>

<!-- Editor de texto -->
<script>
    tinymce.init({
        selector: '#editor',
        plugins: 'link image lists',
        toolbar: 'undo redo | styleselect | bold italic | alignleft aligncenter alignright | bullist numlist outdent indent | link image',
        width: '100%',
        height: 300,
        menubar: false,
        images_upload_url: '<?php echo INCLUDE_PATH_DASHBOARD ?>back-end/upload_image.php',
        images_upload_handler: function (blobInfo, success, failure) {
            var xhr, formData;

            xhr = new XMLHttpRequest();
            xhr.withCredentials = false;
            xhr.open('POST', '<?php echo INCLUDE_PATH_DASHBOARD ?>back-end/upload_image.php');

            xhr.onload = function() {
                var json;

                if (xhr.status != 200) {
                    failure('HTTP Error: ' + xhr.status);
                    return;
                }

                json = JSON.parse(xhr.responseText);

                if (!json || typeof json.location != 'string') {
                    failure('Invalid JSON: ' + xhr.responseText);
                    return;
                }

                success(json.location);
            };

            formData = new FormData();
            formData.append('file', blobInfo.blob(), blobInfo.filename());
            formData.append('shop_id', '<?php echo $shop_id; ?>'); // Passando o id da loja
            xhr.send(formData);
        },
        setup: function (editor) {
            editor.on('RemoveNode', function (e) {
                if (e.node.nodeName === 'IMG') {
                    var src = e.node.src;
                    deleteImage(src);
                }
            });
        }
    });

    function deleteImage(src) {
        var xhr = new XMLHttpRequest();
        xhr.open('POST', '<?php echo INCLUDE_PATH_DASHBOARD ?>back-end/delete_image.php', true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhr.onreadystatechange = function() {
            if (xhr.readyState === 4 && xhr.status === 200) {
                var response = JSON.parse(xhr.responseText);
                if (response.status === 'success') {
                    console.log('Imagem deletada com sucesso');
                } else {
                    console.error('Erro ao deletar imagem: ' + response.message);
                }
            }
        };
        xhr.send('src=' + encodeURIComponent(src));
    }
</script>

<!-- Tooltip -->
<script>
    $(document).ready(function(){
        $('[data-toggle="tooltip"]').tooltip();
    });
</script>

<!-- SEO -->
<script>
    $(document).ready(function(){
        var inputText1 = $('#textInput1');
        var inputText2 = $('#textInput2');
        var inputText3 = $('#textInput3');
        var textPreview1 = $('#textPreview1');
        var textPreview2 = $('#textPreview2');
        var linkPreview = $('#linkPreview');
        var textPreview3 = $('#textPreview3');

        inputText1.on('input', function () {
            var newText = inputText1.val();
            if (newText === '') {
                newText = 'Título da página';
            }
            textPreview1.text(newText);
        });

        inputText2.on("input", function() {
            var text = inputText2.val();
            if (text === '') {
                text = 'link-da-categoria';
                linkPreview.text('...');
            }
            // Remover acentos e substituir espaços por traço
            newText = removerAcentosEespacos(text);
            $(this).val($(this).val().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, "-").toLowerCase());
            textPreview2.text(newText);
            linkPreview.text(newText);
        });

        inputText3.on('input', function () {
            var newText = inputText3.val();
            if (newText === '') {
                newText = 'Descrição da Página';
            }
            textPreview3.text(newText);
        });

        function removerAcentosEespacos(texto) {
            // Remove acentos usando normalize e substitui espaços por traço
            return texto.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, "-").toLowerCase();
        }
    });
</script>

<!-- Text Counter -->
<script>
    $(document).ready(function() {
        $('#textInput1').on('input', function() {
            var currentText = $(this).val();
            var currentLength = currentText.length;
            var maxLength = parseInt($(this).attr('maxlength'));
            $('#textCounter1').text(currentLength + ' de ' + maxLength + ' caracteres');
        });
    });
</script>

<!-- Text Counter -->
<script>
    $(document).ready(function() {
        $('#textInput3').on('input', function() {
            var currentText = $(this).val();
            var currentLength = currentText.length;
            var maxLength = parseInt($(this).attr('maxlength'));
            $('#textCounter3').text(currentLength + ' de ' + maxLength + ' caracteres');
        });
    });
</script>

<!-- Save Button -->
<script>
    $(document).ready(function(){
        var originalFormValues = {};
        var formChanged = false;

        // Salva os valores originais dos campos do formulário
        $('input, textarea, select, input[type="checkbox"]').each(function () {
            if ($(this).is('input[type="checkbox"]')) {
                originalFormValues[$(this).attr('id')] = $(this).is(':checked');
            } else {
                originalFormValues[$(this).attr('id')] = $(this).val();
            }
        });

        // Função para verificar alterações
function checkChanges() {
    formChanged = false;
    $('input, textarea, select, input[type="checkbox"]').each(function () {
        if ($(this).is('input[type="checkbox"]')) {
            if ($(this).is(':checked') !== originalFormValues[$(this).attr('id')]) {
                formChanged = true;
            }
        } else {
            if ($(this).val() !== originalFormValues[$(this).attr('id')]) {
                formChanged = true;
            }
        }
    });

    if (formChanged) {
        $('#saveButton').show();
        $('.main.container').addClass('save-button-show');
    } else {
        $('#saveButton').hide();
        $('.main.container').removeClass('save-button-show');
    }
}

        // Atualize a função de verificação quando um campo do formulário for modificado
        $('input, textarea, select, input[type="checkbox"]').on('input change', function () {
            checkChanges();
        });

        // Verifica quando os campos do formulário voltam ao valor original
        $('input, textarea, select, input[type="checkbox"]').on('input change', function () {
            checkChanges();
        });

        // Inicialize a verificação das alterações
        checkChanges();

        // Manipulador para o botão de salvar
        $('#saveButton button').click(function () {
            if (formChanged) {
                formChanged = false;
                $('#saveButton').hide();
                $('.main.container').removeClass('save-button-show');
                // Atualize os valores originais
                $('input, textarea, select, input[type="checkbox"]').each(function () {
                    if ($(this).is('input[type="checkbox"]')) {
                        originalFormValues[$(this).attr('id')] = $(this).is(':checked');
                    } else {
                        originalFormValues[$(this).attr('id')] = $(this).val();
                    }
                });
            }
        });
    });
</script>

<!-- Cor no article Selecionado -->
<script>
    $(document).ready(function () {
        // Detecta a mudança na seleção do <select>
        $("#location").change(function () {
            // Obtém o valor selecionado
            var selectedValue = $(this).val();

            // Remove a classe "selecionado" de todas as divs
            $(".selecionado").removeClass("selecionado");
            
            // Adiciona a classe "selecionado" apenas à div correspondente à opção selecionada
            $("." + selectedValue).addClass("selecionado");
        });
    });
</script>
<?php

    } else {
        // ID não encontrado ou não existente
        echo "ID não encontrado.";
    }
} else {
    echo "É necessário selecionar um artigo!";
}
?>