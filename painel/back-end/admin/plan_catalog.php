<?php

// =====================================================
// PERMISSÃO ADMINISTRATIVA
// =====================================================

function isPlanCatalogAdmin($permission): bool
{
    return (string) $permission === '1';
}


// =====================================================
// VALIDAR ID
// =====================================================

function planCatalogId($value): int
{
    return filter_var(
        $value,
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1,
                'max_range' => 2147483647
            ]
        ]
    ) ?: 0;
}


// =====================================================
// NORMALIZAR E VALIDAR PREÇO
// =====================================================

function planCatalogPrice($value): string
{
    $price = is_string($value)
        ? trim($value)
        : '';

    // Converte formatos brasileiros:
    //
    // 99,90       => 99.90
    // R$ 99,90    => 99.90
    // R$ 1.299,90 => 1299.90

    if (preg_match(
        '/^(?:R\$\h*)?(\d{1,8}|\d{1,3}(?:\.\d{3})+),(\d{2})$/uD',
        $price,
        $parts
    )) {

        $price = str_replace(
            '.',
            '',
            $parts[1]
        ) . '.' . $parts[2];
    }

    if (!preg_match(
        '/^(\d{1,8})(?:\.(\d{1,2}))?$/D',
        $price,
        $parts
    )) {

        throw new InvalidArgumentException(
            'Informe um preço válido com até duas casas decimais.'
        );
    }

    $normalized = (int) $parts[1] . '.' . str_pad(
        $parts[2] ?? '',
        2,
        '0'
    );

    if ($normalized === '0.00') {

        throw new InvalidArgumentException(
            'O preço de um ciclo comercial deve ser maior que zero.'
        );
    }

    return $normalized;
}


// =====================================================
// VALIDAR CICLOS SELECIONADOS NO FORMULÁRIO
// =====================================================

function planCatalogSelectedCycles(array $input): array
{
    $cycles = $input['cycles'] ?? [];

    if (!is_array($cycles)) {

        throw new InvalidArgumentException(
            'Os ciclos informados são inválidos.'
        );
    }

    $allowedCycles = [
        'monthly' => 'Mensal',
        'yearly' => 'Anual'
    ];

    $selectedCycles = [];

    foreach ($cycles as $cycle => $data) {

        // Impede ciclos desconhecidos enviados manualmente.

        if (!array_key_exists($cycle, $allowedCycles)) {

            throw new InvalidArgumentException(
                'Selecione somente ciclos mensais ou anuais.'
            );
        }

        if (!is_array($data)) {

            throw new InvalidArgumentException(
                'Os dados do ciclo são inválidos.'
            );
        }

        // Ignora os ciclos que não foram selecionados.

        if (($data['enabled'] ?? null) !== '1') {
            continue;
        }

        try {

            $price = planCatalogPrice(
                $data['price'] ?? null
            );

        } catch (InvalidArgumentException $exception) {

            throw new InvalidArgumentException(
                'Ciclo ' .
                $allowedCycles[$cycle] .
                ': ' .
                $exception->getMessage()
            );
        }

        $selectedCycles[$cycle] = $price;
    }

    if (!$selectedCycles) {

        throw new InvalidArgumentException(
            'Selecione pelo menos um ciclo de assinatura.'
        );
    }

    return $selectedCycles;
}


// =====================================================
// VERIFICAR PRECISÃO MONETÁRIA APÓS GRAVAÇÃO
// =====================================================

function planCatalogVerifyStoredPrice(
    PDO $pdo,
    int $intervalId,
    string $price
): void {

    $stored = $pdo->prepare("
        SELECT price
        FROM tb_plans_interval
        WHERE id = ?
    ");

    $stored->execute([
        $intervalId
    ]);

    $storedPrice = $stored->fetchColumn();

    if ($storedPrice === false) {

        throw new RuntimeException(
            'Não foi possível verificar o preço do intervalo.'
        );
    }

    try {

        $normalizedStoredPrice = planCatalogPrice(
            (string) $storedPrice
        );

    } catch (InvalidArgumentException $exception) {

        throw new InvalidArgumentException(
            'O banco ainda não suporta este preço. ' .
            'Verifique a atualização de precisão monetária.'
        );
    }

    if ($normalizedStoredPrice !== $price) {

        throw new InvalidArgumentException(
            'O banco ainda não suporta este preço. ' .
            'Verifique a atualização de precisão monetária.'
        );
    }
}


// =====================================================
// SALVAR CICLOS DO PLANO
//
// Deve ser executado dentro da transação responsável
// pela criação ou edição do plano.
// =====================================================

function savePlanCatalogCycles(
    PDO $pdo,
    int $planId,
    array $selectedCycles
): void {

    if (!$pdo->inTransaction()) {

        throw new LogicException(
            'O salvamento dos ciclos exige uma transação ativa.'
        );
    }

    // Bloqueia o plano para serializar alterações concorrentes.

    $plan = $pdo->prepare("
        SELECT id
        FROM tb_plans
        WHERE id = ?
        FOR UPDATE
    ");

    $plan->execute([
        $planId
    ]);

    if (!$plan->fetchColumn()) {

        throw new InvalidArgumentException(
            'Plano não encontrado.'
        );
    }


    // =============================================
    // BUSCAR CICLOS JÁ CADASTRADOS
    // =============================================

    $findCycles = $pdo->prepare("
        SELECT
            id,
            billing_interval,
            price
        FROM tb_plans_interval
        WHERE plan_id = ?
        FOR UPDATE
    ");

    $findCycles->execute([
        $planId
    ]);

    $existingCycles = [];

    foreach ($findCycles->fetchAll(PDO::FETCH_ASSOC) as $interval) {

        $cycle = $interval['billing_interval'];

        // Ciclos legados diferentes de mensal e anual
        // permanecem intactos.

        if (!in_array($cycle, ['monthly', 'yearly'], true)) {
            continue;
        }

        if (isset($existingCycles[$cycle])) {

            throw new InvalidArgumentException(
                'Existem intervalos duplicados neste plano. ' .
                'Revise o catálogo antes de continuar.'
            );
        }

        $existingCycles[$cycle] = $interval;
    }


    // =============================================
    // PROTEGER CICLOS EXISTENTES
    //
    // Não permitimos remover ciclos porque eles
    // podem possuir assinaturas vinculadas.
    // =============================================

    foreach ($existingCycles as $cycle => $interval) {

        if (!array_key_exists($cycle, $selectedCycles)) {

            throw new InvalidArgumentException(
                'Não é possível remover um ciclo já cadastrado.'
            );
        }
    }


    // =============================================
    // PREPARAR CONSULTAS
    // =============================================

    $insert = $pdo->prepare("
        INSERT INTO tb_plans_interval (
            mpago_id,
            plan_id,
            billing_interval,
            price
        ) VALUES (
            '',
            :plan_id,
            :billing_interval,
            :price
        )
    ");

    $update = $pdo->prepare("
        UPDATE tb_plans_interval
        SET price = :price
        WHERE id = :id
          AND plan_id = :plan_id
    ");


    // =============================================
    // CADASTRAR OU ATUALIZAR CICLOS
    // =============================================

    foreach ($selectedCycles as $cycle => $price) {

        if (isset($existingCycles[$cycle])) {

            // Mantém o ID original do intervalo.

            $intervalId = (int) $existingCycles[$cycle]['id'];

            $update->execute([
                'price' => $price,
                'id' => $intervalId,
                'plan_id' => $planId
            ]);

        } else {

            // Cadastra somente ciclos que ainda não existem.

            $insert->execute([
                'plan_id' => $planId,
                'billing_interval' => $cycle,
                'price' => $price
            ]);

            $intervalId = (int) $pdo->lastInsertId();
        }


        // Confirma que o banco armazenou corretamente
        // as casas decimais.

        planCatalogVerifyStoredPrice(
            $pdo,
            $intervalId,
            $price
        );
    }
}


// =====================================================
// SALVAR CATÁLOGO
// =====================================================

function savePlanCatalog(PDO $pdo, array $input): int
{
    $action = $input['action'] ?? '';

    $planId = planCatalogId(
        $input['plan_id'] ?? null
    );


    // =============================================
    // VALIDAR STATUS
    // =============================================

    if (in_array(
        $action,
        [
            'create_plan',
            'edit_plan',
            'set_status'
        ],
        true
    )) {

        $status = $input['status']
            ?? ($action === 'create_plan' ? '1' : null);

        if (!in_array($status, ['0', '1'], true)) {

            throw new InvalidArgumentException(
                'Selecione um status válido.'
            );
        }
    }


    // =============================================
    // ATIVAR OU INATIVAR PLANO
    // =============================================

    if ($action === 'set_status') {

        $stmt = $pdo->prepare("
            SELECT id
            FROM tb_plans
            WHERE id = ?
        ");

        $stmt->execute([
            $planId
        ]);

        if (!$stmt->fetchColumn()) {

            throw new InvalidArgumentException(
                'Plano não encontrado.'
            );
        }

        $stmt = $pdo->prepare("
            UPDATE tb_plans
            SET status = ?
            WHERE id = ?
        ");

        $stmt->execute([
            (int) $status,
            $planId
        ]);

        return $planId;
    }


    // =============================================
    // CRIAR OU EDITAR PLANO
    // =============================================

    if ($action === 'create_plan' || $action === 'edit_plan') {

        $fields = [];

        $fieldLimits = [
            'name' => 255,
            'sub_name' => 255,
            'description' => 65535,
            'resources' => 65535
        ];


        // =========================================
        // VALIDAR DADOS DO PLANO
        // =========================================

        foreach ($fieldLimits as $field => $limit) {

            $value = $input[$field] ?? '';

            if (
                !is_string($value)
                || strlen($value) > $limit
                || !preg_match('//u', $value)
            ) {

                throw new InvalidArgumentException(
                    'Revise o tamanho dos dados do plano.'
                );
            }

            $fields[$field] = trim($value);
        }


        // Preserva a validação existente para os
        // consumidores legados dos dados do plano.

        foreach (
            ['name', 'sub_name', 'description', 'resources']
            as $field
        ) {

            if (strpbrk($fields[$field], "<>\"'") !== false) {

                throw new InvalidArgumentException(
                    'Use texto simples, sem HTML ou aspas.'
                );
            }
        }

        if ($fields['name'] === '') {

            throw new InvalidArgumentException(
                'Informe o nome do plano.'
            );
        }


        // =========================================
        // CONVERTER BENEFÍCIOS PARA JSON
        // =========================================

        $fields['resources'] = json_encode(

            array_values(

                array_filter(

                    array_map(
                        'trim',
                        preg_split('/\R/u', $fields['resources'])
                    ),

                    static fn ($line) => $line !== ''
                )
            ),

            JSON_UNESCAPED_UNICODE
                | JSON_INVALID_UTF8_SUBSTITUTE
        );

        if (strlen($fields['resources']) > 65535) {

            throw new InvalidArgumentException(
                'Reduza o tamanho da lista de recursos.'
            );
        }


        // =========================================
        // VALIDAR CICLOS E PREÇOS ANTES DE GRAVAR
        // =========================================

        $selectedCycles = planCatalogSelectedCycles(
            $input
        );


        // =========================================
        // INICIAR TRANSAÇÃO
        // =========================================

        $pdo->beginTransaction();

        try {

            if ($action === 'create_plan') {

                // =================================
                // CRIAR PLANO
                // =================================

                $stmt = $pdo->prepare("
                    INSERT INTO tb_plans (
                        plan_id,
                        name,
                        sub_name,
                        description,
                        resources,
                        link_checkout,
                        status
                    ) VALUES (
                        '',
                        :name,
                        :sub_name,
                        :description,
                        :resources,
                        '',
                        :status
                    )
                ");

                $stmt->execute(
                    $fields + [
                        'status' => (int) $status
                    ]
                );

                $planId = (int) $pdo->lastInsertId();

            } else {

                // =================================
                // VALIDAR E BLOQUEAR PLANO EXISTENTE
                // =================================

                $stmt = $pdo->prepare("
                    SELECT id
                    FROM tb_plans
                    WHERE id = ?
                    FOR UPDATE
                ");

                $stmt->execute([
                    $planId
                ]);

                if (!$stmt->fetchColumn()) {

                    throw new InvalidArgumentException(
                        'Plano não encontrado.'
                    );
                }


                // =================================
                // ATUALIZAR PLANO
                // =================================

                $stmt = $pdo->prepare("
                    UPDATE tb_plans
                    SET
                        name = :name,
                        sub_name = :sub_name,
                        description = :description,
                        resources = :resources,
                        status = :status
                    WHERE id = :id
                ");

                $stmt->execute(
                    $fields + [
                        'id' => $planId,
                        'status' => (int) $status
                    ]
                );
            }


            // =====================================
            // SALVAR TODOS OS CICLOS SELECIONADOS
            // =====================================

            savePlanCatalogCycles(
                $pdo,
                $planId,
                $selectedCycles
            );


            // Confirma plano e ciclos juntos.

            $pdo->commit();

            return $planId;

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {

                $pdo->rollBack();
            }

            throw $exception;
        }
    }


    // =============================================
    // OPERAÇÕES LEGADAS DE INTERVALOS
    //
    // Mantidas para preservar compatibilidade com
    // possíveis outros consumidores do catálogo.
    // =============================================

    if (!in_array(
        $action,
        [
            'add_interval',
            'edit_interval'
        ],
        true
    )) {

        throw new InvalidArgumentException(
            'Operação inválida.'
        );
    }

    $price = planCatalogPrice(
        $input['price'] ?? null
    );

    $pdo->beginTransaction();

    try {

        // Serializa alterações de ciclo do mesmo plano,
        // inclusive a primeira inclusão.

        $plan = $pdo->prepare("
            SELECT id
            FROM tb_plans
            WHERE id = ?
            FOR UPDATE
        ");

        $plan->execute([
            $planId
        ]);

        if (!$plan->fetchColumn()) {

            throw new InvalidArgumentException(
                'Plano não encontrado.'
            );
        }


        if ($action === 'add_interval') {

            $cycle = $input['billing_interval'] ?? '';

            if (!in_array($cycle, ['monthly', 'yearly'], true)) {

                throw new InvalidArgumentException(
                    'Selecione um ciclo mensal ou anual.'
                );
            }

            $existing = $pdo->prepare("
                SELECT id
                FROM tb_plans_interval
                WHERE plan_id = ?
                  AND billing_interval = ?
            ");

            $existing->execute([
                $planId,
                $cycle
            ]);

            if ($existing->fetchColumn()) {

                throw new InvalidArgumentException(
                    'Este ciclo já existe no plano. ' .
                    'Edite o preço do ciclo existente.'
                );
            }

            $write = $pdo->prepare("
                INSERT INTO tb_plans_interval (
                    mpago_id,
                    plan_id,
                    billing_interval,
                    price
                ) VALUES (
                    '',
                    ?,
                    ?,
                    ?
                )
            ");

            $write->execute([
                $planId,
                $cycle,
                $price
            ]);

            $intervalId = (int) $pdo->lastInsertId();

        } else {

            $intervalId = planCatalogId(
                $input['interval_id'] ?? null
            );

            $existing = $pdo->prepare("
                SELECT id
                FROM tb_plans_interval
                WHERE id = ?
                  AND plan_id = ?
            ");

            $existing->execute([
                $intervalId,
                $planId
            ]);

            if (!$existing->fetchColumn()) {

                throw new InvalidArgumentException(
                    'Intervalo não encontrado neste plano.'
                );
            }

            $write = $pdo->prepare("
                UPDATE tb_plans_interval
                SET price = ?
                WHERE id = ?
                  AND plan_id = ?
            ");

            $write->execute([
                $price,
                $intervalId,
                $planId
            ]);
        }


        planCatalogVerifyStoredPrice(
            $pdo,
            $intervalId,
            $price
        );

        $pdo->commit();

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {

            $pdo->rollBack();
        }

        throw $exception;
    }

    return $planId;
}