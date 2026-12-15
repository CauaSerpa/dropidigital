<?php
    include_once __DIR__ . '/../../../config.php';
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    logoutUserSession($conn_pdo);
    session_id('');
    session_start();
    session_regenerate_id(true);
    ob_start();
    $_SESSION['msgcad'] = "Deslogado com sucesso!";
    header("Location: " . INCLUDE_PATH_DASHBOARD . "login");
    exit();
