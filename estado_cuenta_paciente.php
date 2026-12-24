<?php
/**
 * estado_cuenta_paciente.php — Estado de cuenta de PAGOS de un paciente,
 * en formato imprimible / PDF (para compartir con el paciente).
 * Usa el cobro por cita (PAGADO / MONTO_PAGADO / FECHA_PAGO / PAGO_NOTA).
 *
 * Página limpia (sin el menú del sistema) para imprimir o "Guardar como PDF".
 */
session_start();
require_once("class/funciones.php");
require_once("class/conexionBD.php");
require_once(__DIR__ . "/lang/i18n.php");
$conexion = conectarse();
if ($conexion) { $conexion->set_charset('utf8mb4'); }
require_once("class/permisos.php");
requerir('fact.cuentas');
function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
$en = (current_lang() === 'en');

$idPaciente = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($idPaciente <= 0) { die($en ? 'Patient not specified.' : 'Paciente no indicado.'); }

// Datos del paciente
$pac = null;
if ($st = $conexion->prepare("SELECT NOMBRES, APELLIDOS, CEDULA, FECHANACIMIENTO, TELEFONO, EMAIL, ADDRESS FROM AG_PACIENTE WHERE IDPACIENTE=? LIMIT 1")) {
    $st->bind_param('i', $idPaciente); $st->execute();
    $pac = $st->get_result()->fetch_assoc(); $st->close();
}
if (!$pac) { die($en ? 'Patient not found.' : 'Paciente no encontrado.'); }

// Visitas con cobro
$rows = []; $total = 0.0;
$colBill = (int)$conexion->query("SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='AG_CITA' AND COLUMN_NAME='MONTO_PAGADO'")->fetch_assoc()['c'] > 0;
if ($colBill) {
    $sql = "SELECT C.FECHA_CITA, C.MODALIDAD, C.FORMA_PAGO, C.PAGADO, C.MONTO_PAGADO, C.FECHA_PAGO, C.PAGO_NOTA,
                   TC.NOMBRES AS TIPO_CONSULTA
            FROM AG_CITA C LEFT JOIN AG_TIPOCONSULTA TC ON TC.IDTIPOCONSULTA = C.IDTIPOCONSULTA
            WHERE C.IDPACIENTE=? AND C.ESTADO='A'
              AND (C.PAGADO=1 OR (C.MONTO_PAGADO IS NOT NULL AND C.MONTO_PAGADO>0))
            ORDER BY C.FECHA_CITA DESC, C.HORA_INICIO DESC";
    if ($st = $conexion->prepare($sql)) {
        $st->bind_param('i', $idPaciente); $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();
        foreach ($rows as $r) { if ($r['MONTO_PAGADO'] !== null) $total += (float)$r['MONTO_PAGADO']; }
    }
}

$nombrePac = trim(($pac['NOMBRES'] ?? '').' '.($pac['APELLIDOS'] ?? ''));
$hoy = date('m/d/Y');
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo ($en?'Payment statement':'Estado de cuenta').' - '.h($nombrePac); ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.8.1/font/bootstrap-icons.css" rel="stylesheet">
<style>
  :root { color-scheme: light; }
  * { box-sizing: border-box; }
  body { margin:0; background:#f3f4f6; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; color:#222; }
  .hoja { max-width:820px; margin:18px auto; background:#fff; padding:34px 40px; box-shadow:0 6px 24px rgba(0,0,0,.08); border-radius:8px; }
  .barra { max-width:820px; margin:14px auto 0; display:flex; gap:8px; justify-content:flex-end; }
  .btn { border:0; border-radius:8px; padding:9px 18px; font-size:.95rem; font-weight:600; cursor:pointer; text-decoration:none; display:inline-block; }
  .btn-print { background:#2563eb; color:#fff; }
  .btn-back { background:#e5e7eb; color:#333; }
  .enc { display:flex; justify-content:space-between; align-items:flex-start; border-bottom:3px solid #0e1f55; padding-bottom:14px; margin-bottom:18px; gap:16px; }
  .enc .clinica { display:flex; align-items:center; gap:14px; }
  .enc .clinica img { height:58px; width:auto; }
  .enc .nombre { font-size:1.35rem; font-weight:800; color:#0e1f55; line-height:1.1; }
  .enc .sub { font-size:.85rem; color:#667; }
  .enc .doc { text-align:right; }
  .enc .doc .t { font-size:1.1rem; font-weight:700; color:#0e1f55; }
  .enc .doc .f { font-size:.85rem; color:#667; }
  .pac { background:#f8f9fb; border:1px solid #e5e7eb; border-radius:8px; padding:12px 16px; margin-bottom:18px; font-size:.92rem; }
  .pac b { color:#333; }
  table { width:100%; border-collapse:collapse; font-size:.9rem; }
  thead th { background:#0e1f55; color:#fff; text-align:left; padding:8px 10px; font-weight:600; }
  tbody td { padding:8px 10px; border-bottom:1px solid #eee; }
  tbody tr:nth-child(even){ background:#fafbfc; }
  .r { text-align:right; } .c { text-align:center; }
  .total { margin-top:14px; display:flex; justify-content:flex-end; }
  .total .box { background:#0e1f55; color:#fff; padding:10px 22px; border-radius:8px; font-size:1.1rem; font-weight:700; }
  .pie { margin-top:26px; font-size:.78rem; color:#889; text-align:center; border-top:1px solid #eee; padding-top:12px; }
  .badge { display:inline-block; padding:2px 8px; border-radius:10px; font-size:.78rem; font-weight:600; }
  .b-ok { background:#d1e7dd; color:#0f5132; } .b-cash { background:#d1e7dd; color:#0f5132; } .b-ins { background:#cfe2ff; color:#084298; }
  @media print {
    body { background:#fff; }
    .barra { display:none; }
    .hoja { box-shadow:none; margin:0; max-width:100%; border-radius:0; padding:0 6px; }
  }
</style>
</head>
<body>
  <div class="barra">
    <a href="pagos_por_paciente.php" class="btn btn-back"><i class="bi bi-arrow-left"></i> <?php echo $en?'Back':'Volver'; ?></a>
    <button class="btn btn-print" onclick="window.print()"><i class="bi bi-printer"></i> <?php echo $en?'Print / Save PDF':'Imprimir / Guardar PDF'; ?></button>
  </div>

  <div class="hoja">
    <div class="enc">
      <div class="clinica">
        <img src="images/logo_clinica.png" alt="" onerror="this.style.display='none'">
        <div>
          <div class="nombre">SRoss Nutrition PLLC</div>
          <div class="sub"><?php echo $en?'Nutrition Services':'Servicios de Nutrición'; ?></div>
        </div>
      </div>
      <div class="doc">
        <div class="t"><?php echo $en?'Payment statement':'Estado de cuenta'; ?></div>
        <div class="f"><?php echo ($en?'Date: ':'Fecha: ').$hoy; ?></div>
      </div>
    </div>

    <div class="pac">
      <b><?php echo $en?'Patient:':'Paciente:'; ?></b> <?php echo h($nombrePac); ?>
      <?php if (!empty($pac['CEDULA'])): ?> &nbsp;·&nbsp; <b>ID:</b> <?php echo h($pac['CEDULA']); ?><?php endif; ?>
      <?php if (!empty($pac['FECHANACIMIENTO'])): ?> &nbsp;·&nbsp; <b>DOB:</b> <?php echo h(date('m/d/Y', strtotime($pac['FECHANACIMIENTO']))); ?><?php endif; ?>
      <?php if (!empty($pac['TELEFONO'])): ?><br><b><?php echo $en?'Phone:':'Teléfono:'; ?></b> <?php echo h($pac['TELEFONO']); ?><?php endif; ?>
      <?php if (!empty($pac['EMAIL'])): ?> &nbsp;·&nbsp; <b>Email:</b> <?php echo h($pac['EMAIL']); ?><?php endif; ?>
      <?php if (!empty($pac['ADDRESS'])): ?><br><b><?php echo $en?'Address:':'Dirección:'; ?></b> <?php echo h($pac['ADDRESS']); ?><?php endif; ?>
    </div>

    <table>
      <thead><tr>
        <th><?php echo $en?'Visit date':'Fecha de visita'; ?></th>
        <th><?php echo $en?'Type':'Tipo'; ?></th>
        <th><?php echo $en?'Payment':'Forma de pago'; ?></th>
        <th class="r"><?php echo $en?'Amount':'Monto'; ?></th>
        <th><?php echo $en?'Payment date':'Fecha de pago'; ?></th>
        <th class="c"><?php echo $en?'Paid':'Pagado'; ?></th>
        <th><?php echo $en?'Notes':'Notas'; ?></th>
      </tr></thead>
      <tbody>
      <?php if ($rows): foreach ($rows as $r): ?>
        <tr>
          <td><?php echo $r['FECHA_CITA']?date('m/d/Y',strtotime($r['FECHA_CITA'])):'—'; ?></td>
          <td><?php echo h($r['TIPO_CONSULTA'] ?? '—'); ?><?php echo (($r['MODALIDAD']??'')==='in_person')?' ('.($en?'In person':'Presencial').')':''; ?></td>
          <td><?php if (($r['FORMA_PAGO']??'')==='seguro'): ?><span class="badge b-ins">Insurance</span><?php elseif (($r['FORMA_PAGO']??'')==='cash'): ?><span class="badge b-cash">Cash</span><?php else: ?>—<?php endif; ?></td>
          <td class="r"><?php echo ($r['MONTO_PAGADO']!==null && $r['MONTO_PAGADO']!=='') ? '$'.number_format((float)$r['MONTO_PAGADO'],2) : '—'; ?></td>
          <td><?php echo !empty($r['FECHA_PAGO']) ? date('m/d/Y',strtotime($r['FECHA_PAGO'])) : '—'; ?></td>
          <td class="c"><?php echo !empty($r['PAGADO']) ? '<span class="badge b-ok">'.($en?'Paid':'Pagado').'</span>' : '—'; ?></td>
          <td><?php echo h($r['PAGO_NOTA'] ?? '') ?: ''; ?></td>
        </tr>
      <?php endforeach; else: ?>
        <tr><td colspan="7" class="c" style="padding:26px;color:#889;"><?php echo $en?'No payments recorded.':'Sin pagos registrados.'; ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>

    <?php if ($rows): ?>
    <div class="total"><div class="box"><?php echo ($en?'Total paid: ':'Total pagado: '); ?>$<?php echo number_format($total,2); ?></div></div>
    <?php endif; ?>

    <div class="pie">
      SRoss Nutrition PLLC · <?php echo $en?'Generated on ':'Generado el '; ?><?php echo $hoy; ?>
    </div>
  </div>
</body>
</html>
