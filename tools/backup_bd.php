<?php
/**
 * tools/backup_bd.php — Backup automático de la base de datos (para cron).
 *
 * Vuelca TODA la base (estructura + datos) a un archivo comprimido .sql.gz,
 * con rotación (conserva los últimos N) y guardándolo FUERA de public_html
 * para que no sea accesible desde la web.
 *
 * Diseñado para ejecutarse por CRON (CLI). Por seguridad se NIEGA a correr
 * desde el navegador: así nadie puede descargar la base por una URL.
 *
 * ── Cómo programarlo (DirectAdmin → Advanced Features → Cron Jobs) ──
 *   Comando (ajusta la ruta de php si el hosting usa otra):
 *     /usr/local/bin/php /home/srossnut/domains/srossnutritions.com/public_html/HealthSchedule/tools/backup_bd.php
 *   Frecuencia sugerida: diaria (p. ej. 3:00 am)  ->  min 0, hour 3, * * *
 *
 * ── Restaurar un backup ──
 *   1) Descarga el .sql.gz y descomprímelo (gunzip) para obtener el .sql.
 *   2) Impórtalo desde phpMyAdmin (Import) o:  mysql -u USUARIO -p BASE < archivo.sql
 *
 * Carpeta de salida: por defecto  <home>/backups  (fuera de public_html).
 *   Se puede forzar otra con la variable de entorno HS_BACKUP_DIR.
 */

// ── Seguridad: solo por línea de comandos (cron), nunca por web ───────────────
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Este script solo se ejecuta por cron (CLI), no desde el navegador.\n");
}

@set_time_limit(0);
date_default_timezone_set('America/New_York');

require_once(__DIR__ . '/../class/conexionBD.php');

// ── ¿Dónde guardar? Fuera de public_html. ─────────────────────────────────────
// Por defecto, <home>/backups: subimos desde .../public_html/<dominio>/.../tools
// hasta la carpeta home. Se puede sobreescribir con HS_BACKUP_DIR.
$dirBackups = getenv('HS_BACKUP_DIR');
if (!$dirBackups) {
    // .../public_html/HealthSchedule/tools  ->  5 niveles arriba = /home/<user>
    $dirBackups = dirname(__DIR__, 5) . '/backups';
}
if (!is_dir($dirBackups)) {
    @mkdir($dirBackups, 0700, true);
}
if (!is_dir($dirBackups) || !is_writable($dirBackups)) {
    fwrite(STDERR, "ERROR: no puedo escribir en la carpeta de backups: $dirBackups\n");
    exit(1);
}
// Por si la carpeta quedara dentro de un área web, bloquear acceso HTTP.
@file_put_contents($dirBackups . '/.htaccess', "Require all denied\nDeny from all\n");

$conexion = conectarse();
if (!bd_disponible($conexion)) {
    fwrite(STDERR, "ERROR: la base de datos no responde; no se pudo hacer el backup.\n");
    exit(1);
}
$conexion->set_charset('utf8mb4');

// ── Nombre del archivo ────────────────────────────────────────────────────────
$sello   = date('Ymd_His');
$archivo = $dirBackups . "/agenda_{$sello}.sql.gz";
$tmp     = $archivo . '.part';

$gz = gzopen($tmp, 'wb6');
if (!$gz) {
    fwrite(STDERR, "ERROR: no pude crear el archivo de backup.\n");
    exit(1);
}

gzwrite($gz, "-- Backup HealthSchedule (srossnut_agenda)\n");
gzwrite($gz, "-- Generado: " . date('Y-m-d H:i:s') . "\n");
gzwrite($gz, "SET NAMES utf8mb4;\n");
gzwrite($gz, "SET FOREIGN_KEY_CHECKS=0;\n\n");

// ── Listar tablas ─────────────────────────────────────────────────────────────
$tablas = [];
if ($rt = mysqli_query($conexion, "SHOW FULL TABLES")) {
    while ($row = mysqli_fetch_row($rt)) {
        $tablas[] = ['nombre' => $row[0], 'tipo' => ($row[1] ?? 'BASE TABLE')];
    }
    mysqli_free_result($rt);
}

$totalFilas = 0;
foreach ($tablas as $tb) {
    $t     = $tb['nombre'];
    $esVista = (strtoupper($tb['tipo']) === 'VIEW');
    $tEsc  = str_replace('`', '``', $t);

    // Estructura
    if ($rc = mysqli_query($conexion, "SHOW CREATE TABLE `$tEsc`")) {
        $cr = mysqli_fetch_assoc($rc);
        mysqli_free_result($rc);
        $create = $cr['Create Table'] ?? ($cr['Create View'] ?? '');
        if ($esVista) {
            gzwrite($gz, "\n-- Vista $t\nDROP VIEW IF EXISTS `$tEsc`;\n$create;\n\n");
            continue; // las vistas no llevan datos
        }
        gzwrite($gz, "\n-- Tabla $t\nDROP TABLE IF EXISTS `$tEsc`;\n$create;\n\n");
    }

    // Datos (en streaming, para no agotar memoria con tablas grandes)
    $res = mysqli_query($conexion, "SELECT * FROM `$tEsc`", MYSQLI_USE_RESULT);
    if ($res) {
        while ($row = mysqli_fetch_row($res)) {
            $vals = [];
            foreach ($row as $v) {
                $vals[] = ($v === null) ? 'NULL' : "'" . mysqli_real_escape_string($conexion, $v) . "'";
            }
            gzwrite($gz, "INSERT INTO `$tEsc` VALUES (" . implode(',', $vals) . ");\n");
            $totalFilas++;
        }
        mysqli_free_result($res);
    }
}

gzwrite($gz, "\nSET FOREIGN_KEY_CHECKS=1;\n");
gzclose($gz);
$conexion->close();

// Renombrar de .part al nombre final (así un backup a medias nunca se confunde
// con uno completo si el proceso se corta).
@rename($tmp, $archivo);
$tam = @filesize($archivo);

// ── Rotación: conservar solo los últimos N ────────────────────────────────────
$conservar = 14;
$previos = glob($dirBackups . '/agenda_*.sql.gz');
if ($previos) {
    sort($previos); // por nombre = por fecha (ascendente)
    while (count($previos) > $conservar) {
        $viejo = array_shift($previos);
        @unlink($viejo);
    }
}

echo "OK  backup: $archivo  (" . ($tam !== false ? round($tam / 1024, 1) . ' KB' : '?') .
     ", $totalFilas filas)\n";
exit(0);
