<?php
/**
 * cita_billing_guardar.php — Guarda el COBRO por cita (Pagado / Procesado / Monto).
 * Campos directos en AG_CITA (self-healing). Deja rastro en la bitácora.
 */
session_start();
require_once("class/funciones.php");
require_once("class/conexionBD.php");
require_once("class/auditoria.php");
$conexion = conectarse();
if (!$conexion) { echo 'ERROR: sin conexión a la base de datos'; exit; }

if (!isset($_SESSION['rol'])) { echo 'SIN_SESION'; exit; }

$idCita    = isset($_POST['idCita']) ? (int)$_POST['idCita'] : 0;
$pagado    = (!empty($_POST['pagado'])    && $_POST['pagado']    != '0') ? 1 : 0;
$procesado = (!empty($_POST['procesado']) && $_POST['procesado'] != '0') ? 1 : 0;
$montoRaw  = trim((string)($_POST['monto'] ?? ''));
$monto     = ($montoRaw === '' || !is_numeric($montoRaw)) ? null : round((float)$montoRaw, 2);
if ($monto !== null && $monto < 0) { $monto = 0.0; }

if ($idCita <= 0) { echo 'DATOS_INCOMPLETOS'; exit; }

// Columnas de cobro (self-healing).
$dbName = $conexion->query("SELECT DATABASE() AS db")->fetch_assoc()['db'];
$colExiste = function ($c) use ($conexion, $dbName) {
    return (int)$conexion->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$dbName' AND TABLE_NAME='AG_CITA' AND COLUMN_NAME='$c'")->fetch_assoc()['n'] > 0;
};
if (!$colExiste('PAGADO'))       @$conexion->query("ALTER TABLE AG_CITA ADD COLUMN PAGADO TINYINT(1) NOT NULL DEFAULT 0");
if (!$colExiste('PROCESADO'))    @$conexion->query("ALTER TABLE AG_CITA ADD COLUMN PROCESADO TINYINT(1) NOT NULL DEFAULT 0");
if (!$colExiste('MONTO_PAGADO')) @$conexion->query("ALTER TABLE AG_CITA ADD COLUMN MONTO_PAGADO DECIMAL(10,2) NULL");

$stmt = $conexion->prepare("UPDATE AG_CITA SET PAGADO = ?, PROCESADO = ?, MONTO_PAGADO = ? WHERE IDCITA = ? AND ESTADO = 'A'");
if (!$stmt) { echo 'ERROR: ' . $conexion->error; exit; }
// mysqli envía NULL cuando la variable ligada es null, aunque el tipo sea 'd'.
$stmt->bind_param('iidi', $pagado, $procesado, $monto, $idCita);
if (!$stmt->execute()) {
    $err = $stmt->error; $stmt->close();
    echo 'ERROR: ' . $err; exit;
}
$stmt->close();

// Bitácora
$detalle = 'Cobro — ' . ($pagado ? 'Pagado' : 'No pagado') . ', ' .
           ($procesado ? 'Procesado' : 'No procesado') . ', ' .
           'Monto: ' . ($monto === null ? '—' : '$' . number_format($monto, 2));
auditar($conexion, 'Facturación', 'editar', 'AG_CITA', $idCita, $detalle);

$conexion->close();
echo 'OK';
