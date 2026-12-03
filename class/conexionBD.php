<?php
function conectarse()
{
    // Esta aplicación está escrita para el modo clásico de mysqli: cada consulta
    // devuelve false ante un error y el código lo comprueba (o usa "or die").
    // En PHP 8.1+ el modo por defecto lanza excepciones, lo que convertía
    // cualquier error de consulta en un HTTP 500. Restauramos el modo clásico.
    if (function_exists('mysqli_report')) { mysqli_report(MYSQLI_REPORT_OFF); }

    $db_host   = "localhost";
    $db_nombre = "srossnut_agenda";
    $db_user   = "srossnut_agenda";
    $db_pass   = "nAGTDbMpym6nNv9aedHJ";

    // Reintentos cortos: el hosting limita las conexiones por usuario
    // ('max_user_connections'). Cuando se alcanza el tope, mysqli_connect falla
    // de forma transitoria; esperar unos ms permite que se libere una conexión
    // y evita que la página se caiga (500) o que el autoguardado falle.
    $link = false;
    for ($intento = 0; $intento < 5; $intento++) {
        $link = @mysqli_connect($db_host, $db_user, $db_pass);
        if ($link) break;
        usleep(150000); // 150 ms
    }
    if (!$link) {
        // Sigue sin poder conectar: devolver false para que el que llama lo
        // maneje (los endpoints AJAX responden JSON; las páginas, un aviso),
        // en vez de un error fatal poco claro.
        return false;
    }
    if (!@mysqli_select_db($link, $db_nombre)) { return false; }
    mysqli_set_charset($link, 'utf8mb4');   // ← línea correcta, procedural

    // Zona horaria de la aplicación — configurable por base de datos desde la
    // página "Zona horaria" (tabla app_config, clave 'timezone'). Se usa la
    // misma en PHP y en MySQL para que las horas (bitácora, "creado el", etc.)
    // sean consistentes sin importar la zona del servidor de hosting.
    // Por defecto Nueva York (Este). Cada instalación/BD tiene su propio valor.
    if (!defined('APP_TZ')) {
        $tzApp = 'America/New_York';
        $rz = @mysqli_query($link, "SELECT valor FROM app_config WHERE clave='timezone' LIMIT 1");
        if ($rz && ($rowz = mysqli_fetch_assoc($rz))) {
            $vz = trim((string)($rowz['valor'] ?? ''));
            if ($vz !== '') $tzApp = $vz;
        }
        define('APP_TZ', $tzApp);
    }
    @date_default_timezone_set(APP_TZ);
    try {
        // Offset actual con horario de verano correcto (p. ej. -04:00 / -05:00).
        $off = (new DateTime('now', new DateTimeZone(APP_TZ)))->format('P');
        @mysqli_query($link, "SET time_zone = '$off'");
    } catch (Exception $e) { /* si falla, se mantiene la zona del servidor */ }

    return $link;
}

/**
 * bd_disponible() — ¿la base de datos responde de verdad?
 *
 * No basta con que conectarse() devuelva un enlace: con el disco del servidor
 * lleno, la conexión se logra pero CUALQUIER consulta devuelve false, y el
 * código revienta con un fatal (Call to a member function fetch_assoc() on
 * false). Esta función hace una consulta trivial (SELECT 1) para confirmar
 * que el servidor realmente puede responder, y así las páginas pueden
 * redirigir a "servidor ocupado" limpiamente, sin generar un fatal en el log.
 */
function bd_disponible($conexion)
{
    if (!$conexion) { return false; }
    $r = @mysqli_query($conexion, "SELECT 1");
    if (!$r) { return false; }
    @mysqli_free_result($r);
    return true;
}
?>