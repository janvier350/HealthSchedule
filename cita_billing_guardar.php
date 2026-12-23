<?php
/**
 * cita_billing_guardar.php — Guarda el COBRO por cita.
 * Campos: Pagado, Monto pagado, Fecha de pago, Información extra.
 * Campos directos en AG_CITA (self-healing). Deja rastro en la bitácora.
 */
session_start();
require_once("class/funciones.php");
require_once("class/conexionBD.php");
require_once("class/auditoria.php");
$conexion = conectarse();
if (!$conexion) { echo 'ERROR: sin conexión a la base de datos'; exit; }

if (!isset($_SESSION['rol'])) { echo 'SIN_SESION'; exit; }

$idCita   = isset($_POST['idCita']) ? (int)$_POST['idCita'] : 0;
$pagado   = (!empty($_POST['pagado']) && $_POST['pagado'] != '0') ? 1 : 0;
$montoRaw = trim((string)($_POST['monto'] ?? ''));
$monto    = ($montoRaw === '' || !is_numeric($montoRaw)) ? null : round((float)$montoRaw, 2);
if ($monto !== null && $monto < 0) { $monto = 0.0; }
// Fecha de pago: solo se acepta formato YYYY-MM-DD; si no, NULL.
$fechaRaw = trim((string)($_POST['fechaPago'] ?? ''));
$fechaPago = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaRaw) ? $fechaRaw : null;
// Información extra (máx 255).
$nota = trim((string)($_POST['nota'] ?? ''));
if ($nota === '') { $nota = null; }
elseif (function_exists('mb_substr')) { $nota = mb_substr($nota, 0, 255); }
else { $nota = substr($nota, 0, 255); }

if ($idCita <= 0) { echo 'DATOS_INCOMPLETOS'; exit; }

// Columnas de cobro (self-healing).
$dbName = $conexion->query("SELECT DATABASE() AS db")->fetch_assoc()['db'];
$colExiste = function ($c) use ($conexion, $dbName) {
    return (int)$conexion->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$dbName' AND TABLE_NAME='AG_CITA' AND COLUMN_NAME='$c'")->fetch_assoc()['n'] > 0;
};
if (!$colExiste('PAGADO'))       @$conexion->query("ALTER TABLE AG_CITA ADD COLUMN PAGADO TINYINT(1) NOT NULL DEFAULT 0");
if (!$colExiste('MONTO_PAGADO')) @$conexion->query("ALTER TABLE AG_CITA ADD COLUMN MONTO_PAGADO DECIMAL(10,2) NULL");
if (!$colExiste('FECHA_PAGO'))   @$conexion->query("ALTER TABLE AG_CITA ADD COLUMN FECHA_PAGO DATE NULL");
if (!$colExiste('PAGO_NOTA'))    @$conexion->query("ALTER TABLE AG_CITA ADD COLUMN PAGO_NOTA VARCHAR(255) NULL");

$stmt = $conexion->prepare("UPDATE AG_CITA SET PAGADO = ?, MONTO_PAGADO = ?, FECHA_PAGO = ?, PAGO_NOTA = ? WHERE IDCITA = ? AND ESTADO = 'A'");
if (!$stmt) { echo 'ERROR: ' . $conexion->error; exit; }
// mysqli envía NULL cuando la variable ligada es null, aunque el tipo sea 'd'/'s'.
$stmt->bind_param('idssi', $pagado, $monto, $fechaPago, $nota, $idCita);
if (!$stmt->execute()) {
    $err = $stmt->error; $stmt->close();
    echo 'ERROR: ' . $err; exit;
}
$stmt->close();

// Bitácora
$detalle = 'Cobro — ' . ($pagado ? 'Pagado' : 'No pagado') .
           ', Monto: ' . ($monto === null ? '—' : '$' . number_format($monto, 2)) .
           ', Fecha: ' . ($fechaPago ?: '—') .
           ($nota ? ', Info: ' . $nota : '');
auditar($conexion, 'Facturación', 'editar', 'AG_CITA', $idCita, $detalle);

$conexion->close();
echo 'OK';
