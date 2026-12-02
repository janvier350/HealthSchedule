<?php
/**
 * class/safe_boot.php — Red de seguridad para páginas de navegación (HTML).
 *
 * Si la página sufre un error FATAL, en vez de un "HTTP 500" crudo y
 * alarmante ("Esta página no funciona"), mostramos la página
 * "servidor ocupado" (ocupado.php) con reintento automático.
 *
 * El caso más común: MySQL inestable (hosting saturado). La conexión se
 * logra, pero una consulta devuelve false bajo carga y el código hace
 * $conexion->query(...)->fetch_assoc() sobre ese false → fatal → 500.
 * Esta red atrapa ESE caso (que el guardia if(!$conexion) no cubre, porque
 * la conexión sí existe) y también cualquier otro fatal inesperado.
 *
 * IMPORTANTE: incluir SOLO en páginas que muestran HTML de navegación.
 * No incluir en endpoints AJAX/JSON ni en procesos cron, porque el
 * redirect a una página HTML rompería una respuesta que el JavaScript
 * espera en otro formato.
 */
if (!defined('SAFE_BOOT')) {
    define('SAFE_BOOT', 1);

    register_shutdown_function(function () {
        $e = error_get_last();
        if (!$e) { return; }

        // Solo errores FATALES (no avisos/notices de operación normal).
        $fatales = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
        if (!in_array($e['type'], $fatales, true)) { return; }

        // Descartar cualquier salida parcial (las páginas usan ob_start()).
        while (ob_get_level() > 0) { @ob_end_clean(); }

        // Página a la que se reintenta (validada: solo nombre .php local).
        $self = basename($_SERVER['PHP_SELF'] ?? 'home.php');
        if (!preg_match('/^[A-Za-z0-9_]+\.php$/', $self)) { $self = 'home.php'; }
        $destino = 'ocupado.php?from=' . rawurlencode($self);

        if (!headers_sent()) {
            header('Location: ' . $destino);
        } else {
            echo '<!doctype html><meta http-equiv="refresh" content="0;url='
               . htmlspecialchars($destino, ENT_QUOTES, 'UTF-8') . '">';
        }
    });
}
