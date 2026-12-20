<?php
/**
 * pagos_por_paciente.php
 * Reporte de PAGOS POR PACIENTE basado en el cobro por cita
 * (campos PAGADO / PROCESADO / MONTO_PAGADO de AG_CITA).
 * Lista cada visita cobrada con su monto, forma de pago y estado.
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

// ¿Existen las columnas de cobro? (las crea el panel Billing de la cita)
$dbName = $conexion->query("SELECT DATABASE() AS db")->fetch_assoc()['db'];
$colBill = (int)$conexion->query("SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$dbName' AND TABLE_NAME='AG_CITA' AND COLUMN_NAME='MONTO_PAGADO'")->fetch_assoc()['c'] > 0;

$q = trim($_GET['q'] ?? '');
$f = $_GET['f'] ?? 'todos';
$fValidos = ['todos','pagados','procesados','sinprocesar'];
if (!in_array($f, $fValidos, true)) $f = 'todos';

$rows = [];
$tot  = ['monto'=>0, 'n'=>0, 'pagados'=>0, 'procesados'=>0];

if ($colBill) {
    // Solo visitas con algún cobro registrado.
    $where = "C.ESTADO='A' AND (C.PAGADO=1 OR C.PROCESADO=1 OR (C.MONTO_PAGADO IS NOT NULL AND C.MONTO_PAGADO>0))";
    if ($f === 'pagados')         $where .= " AND C.PAGADO=1";
    elseif ($f === 'procesados')  $where .= " AND C.PROCESADO=1";
    elseif ($f === 'sinprocesar') $where .= " AND C.PROCESADO=0";
    $params = []; $types = '';
    if ($q !== '') {
        $where .= " AND (P.NOMBRES LIKE ? OR P.APELLIDOS LIKE ? OR CONCAT(P.NOMBRES,' ',P.APELLIDOS) LIKE ?)";
        $like = '%'.$q.'%'; $params = [$like,$like,$like]; $types = 'sss';
    }

    // Totales
    $sqlTot = "SELECT COALESCE(SUM(C.MONTO_PAGADO),0) monto, COUNT(*) n,
                      SUM(CASE WHEN C.PAGADO=1 THEN 1 ELSE 0 END) pagados,
                      SUM(CASE WHEN C.PROCESADO=1 THEN 1 ELSE 0 END) procesados
               FROM AG_CITA C INNER JOIN AG_PACIENTE P ON P.IDPACIENTE=C.IDPACIENTE
               WHERE $where";
    if ($st = $conexion->prepare($sqlTot)) {
        if ($types) $st->bind_param($types, ...$params);
        $st->execute();
        if ($rt = $st->get_result()->fetch_assoc()) {
            $tot = ['monto'=>(float)$rt['monto'], 'n'=>(int)$rt['n'], 'pagados'=>(int)$rt['pagados'], 'procesados'=>(int)$rt['procesados']];
        }
        $st->close();
    }

    // Filas
    $sqlRows = "SELECT C.IDCITA, C.FECHA_CITA, C.HORA_INICIO, C.MODALIDAD, C.FORMA_PAGO,
                       C.PAGADO, C.PROCESADO, C.MONTO_PAGADO,
                       TC.NOMBRES AS TIPO_CONSULTA,
                       P.IDPACIENTE, P.NOMBRES, P.APELLIDOS
                FROM AG_CITA C
                INNER JOIN AG_PACIENTE P      ON P.IDPACIENTE     = C.IDPACIENTE
                LEFT  JOIN AG_TIPOCONSULTA TC ON TC.IDTIPOCONSULTA = C.IDTIPOCONSULTA
                WHERE $where
                ORDER BY P.APELLIDOS, P.NOMBRES, C.FECHA_CITA DESC, C.HORA_INICIO DESC
                LIMIT 1000";
    if ($st = $conexion->prepare($sqlRows)) {
        if ($types) $st->bind_param($types, ...$params);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
    }
}
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/svg+xml" href="images/favicon.svg">
    <title><?php echo $en ? 'Payments by patient' : 'Pagos por paciente'; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.8.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="./main.css" rel="stylesheet">
    <script src="js/jquery.min.js"></script>
</head>
<body>
<div class="app-container app-theme-white body-tabs-shadow fixed-sidebar fixed-header">
    <div class="app-header header-shadow">
        <div class="app-header__logo"><div class="logo-src"></div>
            <div class="header__pane ml-auto"><button type="button" class="hamburger close-sidebar-btn hamburger--elastic" data-class="closed-sidebar"><span class="hamburger-box"><span class="hamburger-inner"></span></span></button></div></div>
        <div class="app-header__mobile-menu"><button type="button" class="hamburger hamburger--elastic mobile-toggle-nav"><span class="hamburger-box"><span class="hamburger-inner"></span></span></button></div>
        <div class="app-header__menu"><button type="button" class="btn-icon btn-icon-only btn btn-primary btn-sm mobile-toggle-header-nav"><span class="btn-icon-wrapper"><i class="fa fa-ellipsis-v"></i></span></button></div>
        <div class="app-header__content"><div class="app-header-left"></div>
            <div class="app-header-right"><div class="header-btn-lg pr-0"><div class="widget-content p-0"><div class="widget-content-wrapper">
                <div class="widget-content-left ml-3 header-user-info">
                    <div class="widget-heading"><?php echo h($_SESSION['nombres'] ?? ''); ?></div>
                    <div class="widget-subheading"><?php echo h($_SESSION['rol'] ?? ''); ?></div>
                </div></div></div></div></div>
        </div>
    </div>
    <div class="app-main">
        <div class="app-sidebar sidebar-shadow"><?php include("./menu/menu_adm.php"); ?></div>
        <div class="app-main__outer"><div class="app-main__inner">

            <div class="app-page-title mb-3"><div class="page-title-wrapper"><div class="page-title-heading">
                <div class="page-title-icon"><i class="pe-7s-cash icon-gradient bg-plum-plate"></i></div>
                <div><?php echo $en ? 'Payments by patient' : 'Pagos por paciente'; ?>
                    <div class="page-title-subheading"><?php echo $en ? 'Payments recorded per visit (Billing).' : 'Cobros registrados por visita (Billing).'; ?></div></div>
            </div></div></div>

            <?php if (!$colBill): ?>
                <div class="alert alert-warning">
                    <?php echo $en
                        ? 'No billing records yet. Mark a visit as paid in the calendar → open the appointment → <b>Billing</b>.'
                        : 'Aún no hay registros de cobro. Marca una visita en el calendario → abre la cita → <b>Billing</b>.'; ?>
                </div>
            <?php else: ?>

                <!-- Overview -->
                <div class="row g-2 mb-3">
                    <div class="col"><div class="card shadow-sm text-center"><div class="card-body py-2">
                        <div class="text-muted small"><?php echo $en?'Total collected':'Total cobrado'; ?></div>
                        <div class="h5 mb-0 text-success">$<?php echo number_format($tot['monto'],2); ?></div></div></div></div>
                    <div class="col"><div class="card shadow-sm text-center"><div class="card-body py-2">
                        <div class="text-muted small"><?php echo $en?'Visits':'Visitas'; ?></div>
                        <div class="h5 mb-0"><?php echo number_format($tot['n']); ?></div></div></div></div>
                    <div class="col"><div class="card shadow-sm text-center"><div class="card-body py-2">
                        <div class="text-muted small"><?php echo $en?'Paid':'Pagadas'; ?></div>
                        <div class="h5 mb-0 text-success"><?php echo number_format($tot['pagados']); ?></div></div></div></div>
                    <div class="col"><div class="card shadow-sm text-center"><div class="card-body py-2">
                        <div class="text-muted small"><?php echo $en?'Processed':'Procesadas'; ?></div>
                        <div class="h5 mb-0 text-primary"><?php echo number_format($tot['procesados']); ?></div></div></div></div>
                </div>

                <!-- Buscador + filtro -->
                <div class="card shadow-sm mb-3"><div class="card-body py-2">
                    <form method="GET" class="row g-2 align-items-center">
                        <div class="col"><div class="input-group">
                            <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" name="q" class="form-control border-start-0" placeholder="<?php echo $en?'Search by patient':'Buscar por paciente'; ?>" value="<?php echo h($q); ?>">
                        </div></div>
                        <div class="col-auto">
                            <select name="f" class="form-select" onchange="this.form.submit()">
                                <option value="todos"       <?php echo $f==='todos'?'selected':''; ?>><?php echo $en?'All with payment':'Todas con cobro'; ?></option>
                                <option value="pagados"     <?php echo $f==='pagados'?'selected':''; ?>><?php echo $en?'Paid only':'Solo pagadas'; ?></option>
                                <option value="procesados"  <?php echo $f==='procesados'?'selected':''; ?>><?php echo $en?'Processed only':'Solo procesadas'; ?></option>
                                <option value="sinprocesar" <?php echo $f==='sinprocesar'?'selected':''; ?>><?php echo $en?'Not processed':'Sin procesar'; ?></option>
                            </select>
                        </div>
                        <div class="col-auto"><button class="btn btn-primary"><?php echo $en?'Search':'Buscar'; ?></button>
                            <?php if($q!==''): ?><a href="?f=<?php echo h($f); ?>" class="btn btn-outline-secondary"><?php echo $en?'Clear':'Limpiar'; ?></a><?php endif; ?>
                        </div>
                    </form>
                </div></div>

                <div class="card shadow-sm"><div class="card-body p-0"><div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light"><tr>
                            <th><?php echo $en?'Patient':'Paciente'; ?></th>
                            <th><?php echo $en?'Date':'Fecha'; ?></th>
                            <th><?php echo $en?'Type':'Tipo'; ?></th>
                            <th><?php echo $en?'Payment':'Forma de pago'; ?></th>
                            <th class="text-end"><?php echo $en?'Amount':'Monto'; ?></th>
                            <th class="text-center"><?php echo $en?'Paid':'Pagado'; ?></th>
                            <th class="text-center"><?php echo $en?'Processed':'Procesado'; ?></th>
                        </tr></thead>
                        <tbody>
                        <?php if ($rows): $pacPrev = null; foreach ($rows as $r):
                            $nombre = trim(($r['NOMBRES']??'').' '.($r['APELLIDOS']??''));
                            $nuevoPac = ($pacPrev !== $r['IDPACIENTE']); $pacPrev = $r['IDPACIENTE'];
                        ?>
                            <tr<?php echo $nuevoPac ? ' style="border-top:2px solid #dee2e6;"' : ''; ?>>
                                <td><small class="<?php echo $nuevoPac?'fw-semibold':'text-muted'; ?>"><?php echo $nuevoPac ? h($nombre) : ''; ?></small></td>
                                <td><small><?php echo $r['FECHA_CITA']?date('m/d/Y',strtotime($r['FECHA_CITA'])):'—'; ?></small></td>
                                <td><small><?php echo h($r['TIPO_CONSULTA'] ?? '—'); ?><?php echo (($r['MODALIDAD']??'')==='in_person')?' · '.($en?'In person':'Presencial'):''; ?></small></td>
                                <td><small>
                                    <?php if (($r['FORMA_PAGO']??'')==='seguro'): ?><span class="badge bg-primary"><?php echo $en?'Insurance':'Insurance'; ?></span>
                                    <?php elseif (($r['FORMA_PAGO']??'')==='cash'): ?><span class="badge bg-success">Cash</span>
                                    <?php else: ?>—<?php endif; ?>
                                </small></td>
                                <td class="text-end fw-semibold"><?php echo ($r['MONTO_PAGADO']!==null && $r['MONTO_PAGADO']!=='') ? '$'.number_format((float)$r['MONTO_PAGADO'],2) : '—'; ?></td>
                                <td class="text-center"><?php echo !empty($r['PAGADO']) ? '<span class="badge bg-success"><i class="bi bi-check-lg"></i></span>' : '<span class="text-muted">—</span>'; ?></td>
                                <td class="text-center"><?php echo !empty($r['PROCESADO']) ? '<span class="badge bg-primary"><i class="bi bi-check-lg"></i></span>' : '<span class="text-muted">—</span>'; ?></td>
                            </tr>
                        <?php endforeach; else: ?>
                            <tr><td colspan="7" class="text-center py-5 text-muted"><i class="bi bi-cash-stack fs-2 d-block mb-2"></i><?php echo $en?'No payments recorded yet.':'Aún no hay cobros registrados.'; ?></td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div></div></div>
                <?php if (count($rows)>=1000): ?><p class="text-muted small mt-2"><?php echo $en?'Showing the first 1000. Use the search to narrow.':'Mostrando los primeros 1000. Usa el buscador para acotar.'; ?></p><?php endif; ?>

            <?php endif; ?>
        </div></div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
