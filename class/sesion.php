<?php
/**
 * sesion.php — Arranque de sesión con COOKIE PERSISTENTE (24 h).
 *
 * Problema que resuelve: en el hosting la cookie de sesión salía con
 * lifetime=0 (cookie "de sesión"), por lo que al cambiar de app o cerrar el
 * navegador —sobre todo en iPhone/Safari, que descarta la pestaña en segundo
 * plano— la cookie se perdía y al volver la sacaba (tenía que iniciar sesión
 * otra vez), perdiendo la nota no guardada. La configuración .user.ini de 24 h
 * no estaba surtiendo efecto en este servidor LiteSpeed, así que se fija por
 * código, que es garantizado e independiente del hosting.
 *
 * Usar en lugar de session_start().
 */
if (!function_exists('iniciar_sesion_persistente')) {
    function iniciar_sesion_persistente($dur = 86400) {
        if (session_status() === PHP_SESSION_ACTIVE) { return; }

        $https = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
              || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        // ── Archivos de sesión en una carpeta PROPIA de la cuenta ────────────
        // Causa de que "saque" tan seguido (sobre todo en el teléfono): en el
        // hosting compartido, el recolector (gc) del servidor —con un
        // gc_maxlifetime corto por defecto, o disparado por otros sitios— borra
        // los archivos de sesión a los ~20-30 min de inactividad. En el móvil el
        // "keep-alive" no corre con la pantalla bloqueada, así que el archivo no
        // se refresca y, al volver, la sesión ya no existe → la saca.
        // Con una carpeta propia (fuera de public_html) SOLO nuestro gc de 24 h
        // toca estos archivos, y la sesión sobrevive toda la jornada.
        // Se prueba primero FUERA de public_html (ideal). Si el hosting lo
        // restringe (open_basedir), se usa un respaldo DENTRO de la app,
        // protegido con .htaccess para que no sea accesible desde la web.
        $candidatasSes = [
            dirname(__DIR__, 3) . '/php_sessions',   // .../<dominio>/php_sessions (fuera de la web)
            dirname(__DIR__, 1) . '/.hs_sessions',   // .../HealthSchedule/.hs_sessions (respaldo)
        ];
        foreach ($candidatasSes as $candSes) {
            if (!is_dir($candSes)) { @mkdir($candSes, 0700, true); }
            if (is_dir($candSes) && is_writable($candSes)) {
                // Si quedó dentro de la web, bloquear el acceso HTTP a los archivos.
                if (strpos($candSes, DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR) !== false
                    && !file_exists($candSes . '/.htaccess')) {
                    @file_put_contents($candSes . '/.htaccess', "Require all denied\nDeny from all\n");
                }
                @ini_set('session.save_path', $candSes);
                break;
            }
        }

        // La cookie debe quedar persistente (Max-Age) ANTES de iniciar la sesión.
        if (PHP_VERSION_ID >= 70300) {
            session_set_cookie_params([
                'lifetime' => $dur,
                'path'     => '/',
                'secure'   => $https,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        } else {
            session_set_cookie_params($dur, '/', '', $https, true);
        }
        // Que PHP no borre el archivo de sesión por inactividad antes de 24 h.
        @ini_set('session.gc_maxlifetime', (string)$dur);

        session_start();

        // Ventana deslizante: si ya hay sesión iniciada, refrescar la cookie en
        // cada carga para que los 24 h se cuenten desde la última actividad.
        if (isset($_SESSION['rol'])) {
            // Expiración DESLIZANTE del lado del servidor: mientras la sesión siga
            // válida, se renueva a 24 h desde AHORA (última actividad), en vez del
            // tope fijo de 24 h desde el login que la cortaba a mitad de jornada.
            // Si YA expiró, no se revive: la deja vencer para que la página cierre.
            // Además, escribir en $_SESSION fuerza a reescribir el archivo de sesión
            // (actualiza su fecha), evitando que el recolector de PHP lo borre.
            if (!isset($_SESSION['expire']) || time() <= $_SESSION['expire']) {
                $_SESSION['expire'] = time() + $dur;
            }
            if (PHP_VERSION_ID >= 70300) {
                @setcookie(session_name(), session_id(), [
                    'expires'  => time() + $dur,
                    'path'     => '/',
                    'secure'   => $https,
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            } else {
                @setcookie(session_name(), session_id(), time() + $dur, '/', '', $https, true);
            }
        }
    }
}
