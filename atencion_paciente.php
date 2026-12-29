<?php
ob_start();
require_once(__DIR__ . "/class/safe_boot.php"); // fatal -> "servidor ocupado" (no 500 crudo)
require_once(__DIR__ . "/class/sesion.php");
iniciar_sesion_persistente(); // cookie persistente 24 h: evita que la saque al cambiar de app (iPhone)

require_once("class/funciones.php");
require_once("class/conexionBD.php");
require_once(__DIR__ . "/class/auditoria.php");
require_once(__DIR__ . "/lang/i18n.php");
$conexion = conectarse();
if ($conexion) { $conexion->set_charset('utf8mb4'); }
$snLang = (current_lang() === 'en') ? 'en-US' : 'es-ES';

if(!isset($_SESSION["rol"])){
    header("Location: break.php");
    exit();
}
if (isset($_SESSION['expire']) && time() > $_SESSION['expire']) {
    session_destroy();
    header("Location: expirada.php");
    exit();
}

if(!isset($_GET['idCita']) || empty($_GET['idCita'])){
    die(htmlspecialchars(t('att.errNoId')));
}

$idCita = $conexion->real_escape_string($_GET['idCita']);

// ¿Existen las columnas NPI y LICENSE_ID en ADM_USUARIO? (las agrega migrar_credenciales_doctor.php)
$dbName = $conexion->query("SELECT DATABASE() AS db")->fetch_assoc()['db'];
$colDocExiste = function ($col) use ($conexion, $dbName) {
    return (int)$conexion->query(
        "SELECT COUNT(*) c FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA='$dbName' AND TABLE_NAME='ADM_USUARIO' AND COLUMN_NAME='$col'"
    )->fetch_assoc()['c'] > 0;
};
$tieneNpi     = $colDocExiste('NPI');
$tieneLicense = $colDocExiste('LICENSE_ID');
$tieneFirma   = $colDocExiste('FIRMA_IMG');

// ¿Existen columnas opcionales en AG_PACIENTE? (dirección completa + alerta/notas).
// Se consultan de forma defensiva por si alguna instalación no las tiene.
$colPacExiste = function ($col) use ($conexion, $dbName) {
    return (int)$conexion->query(
        "SELECT COUNT(*) c FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA='$dbName' AND TABLE_NAME='AG_PACIENTE' AND COLUMN_NAME='$col'"
    )->fetch_assoc()['c'] > 0;
};
$selPacExtra  = ($colPacExiste('CITY')   ? ", P.CITY   AS CITY"   : ", '' AS CITY")
              . ($colPacExiste('STATE')  ? ", P.STATE  AS STATE"  : ", '' AS STATE")
              . ($colPacExiste('ZIP')    ? ", P.ZIP    AS ZIP"    : ", '' AS ZIP")
              . ($colPacExiste('ALERTA') ? ", P.ALERTA AS ALERTA" : ", '' AS ALERTA")
              . ($colPacExiste('NOTES')  ? ", P.NOTES  AS NOTES"  : ", '' AS NOTES");
// Modalidad de la cita (Telehealth / In person), defensivo por si no existe.
$selCitaMod = ((int)$conexion->query("SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$dbName' AND TABLE_NAME='AG_CITA' AND COLUMN_NAME='MODALIDAD'")->fetch_assoc()['c'] > 0)
    ? ", A.MODALIDAD AS MODALIDAD" : ", '' AS MODALIDAD";
// Forma de pago elegida al crear la cita (Cash / Insurance), defensivo.
$selCitaPago = ((int)$conexion->query("SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$dbName' AND TABLE_NAME='AG_CITA' AND COLUMN_NAME='FORMA_PAGO'")->fetch_assoc()['c'] > 0)
    ? ", A.FORMA_PAGO AS FORMA_PAGO" : ", '' AS FORMA_PAGO";
$selDocCreds  = ($tieneNpi     ? ", D.NPI        AS DOC_NPI"        : ", '' AS DOC_NPI")
              . ($tieneLicense ? ", D.LICENSE_ID AS DOC_LICENSE_ID" : ", '' AS DOC_LICENSE_ID")
              . ($tieneFirma   ? ", D.FIRMA_IMG  AS DOC_FIRMA_IMG"  : ", '' AS DOC_FIRMA_IMG");
// Credenciales del usuario de sesión (para la firma cuando el que atiende es el logueado)
$selUsrCreds  = ($tieneNpi     ? ", U.NPI        AS USR_NPI"        : ", '' AS USR_NPI")
              . ($tieneLicense ? ", U.LICENSE_ID AS USR_LICENSE_ID" : ", '' AS USR_LICENSE_ID")
              . ($tieneFirma   ? ", U.FIRMA_IMG  AS USR_FIRMA_IMG"  : ", '' AS USR_FIRMA_IMG");
$idUserSesion = (int)($_SESSION['iduser'] ?? 0);

$sql = "SELECT
            P.IDPACIENTE, P.NOMBRES, P.APELLIDOS, P.FECHANACIMIENTO, P.SEX,
            P.EMAIL, P.TELEFONO, P.CEDULA, P.ADDRESS $selPacExtra,
            A.FECHA_CITA, A.HORA_INICIO, A.IDDOCTOR, A.IDAGENCIA $selCitaMod $selCitaPago,
            D.NOMBRES  AS DOC_NOMBRES,
            D.APELLIDOS AS DOC_APELLIDOS
            $selDocCreds
            $selUsrCreds,
            AG.DESCRIPCION AS AGENCIA_NOMBRE,
            AG.DIRECCION  AS AGENCIA_DIRECCION,
            AG.TELEFONO   AS AGENCIA_TEL,
            TC.NOMBRES    AS TIPO_CONSULTA
        FROM AG_CITA A
        INNER JOIN AG_PACIENTE     P  ON A.IDPACIENTE      = P.IDPACIENTE
        LEFT  JOIN ADM_USUARIO     D  ON A.IDDOCTOR         = D.IDADM_USUARIO
        LEFT  JOIN ADM_USUARIO     U  ON U.IDADM_USUARIO    = $idUserSesion
        LEFT  JOIN ADM_AGENCIA     AG ON AG.IDAGENCIA        = COALESCE(A.IDAGENCIA, 1)
        LEFT  JOIN AG_TIPOCONSULTA TC ON A.IDTIPOCONSULTA   = TC.IDTIPOCONSULTA
        WHERE A.IDCITA = '$idCita'";

$res = $conexion->query($sql);
if (!$res || $res->num_rows == 0) {
    die(htmlspecialchars(t('att.errNotFound')));
}
$d = $res->fetch_assoc();

// ── Nota de ESTA cita (si ya fue atendida antes) y de la consulta ANTERIOR ──
$idCitaInt   = (int)$idCita;
$idPacienteA = (int)$d['IDPACIENTE'];

// Bitácora: registrar que se ABRIÓ la atención (inicio). Permite seguir el
// patrón de uso —p. ej. una atención "Abrió" sin su "Guardó" después indica una
// sesión perdida; varias aperturas de la misma cita, que se tuvo que rehacer— y
// calcular la duración al guardar. Se guarda la hora de apertura en la sesión.
if (isset($_SESSION['rol'])) {
    $nomPacA = trim(($d['NOMBRES'] ?? '') . ' ' . ($d['APELLIDOS'] ?? ''));
    auditar($conexion, 'Atención', 'abrir', 'AG_CITA', $idCitaInt, 'Abrió la atención de ' . $nomPacA);
    $_SESSION['att_open_' . $idCitaInt] = time();
}

// Nota ya guardada para esta misma cita (permite reabrir/editar una atención)
$informeActual = '';
if ($sa = $conexion->prepare("SELECT CONTENIDO_INFORME FROM AG_HISTORIAL WHERE IDCITA=? LIMIT 1")) {
    $sa->bind_param('i', $idCitaInt); $sa->execute();
    $ra = $sa->get_result()->fetch_assoc(); $sa->close();
    if ($ra) $informeActual = (string)$ra['CONTENIDO_INFORME'];
}

// Nota de la consulta anterior del mismo paciente (para precargar en follow-ups)
$prevInforme = ''; $prevFecha = ''; $prevTipo = '';
if ($sp = $conexion->prepare(
    "SELECT H.CONTENIDO_INFORME, C.FECHA_CITA, TC.NOMBRES AS TIPO
     FROM AG_HISTORIAL H
     INNER JOIN AG_CITA C ON C.IDCITA = H.IDCITA
     LEFT  JOIN AG_TIPOCONSULTA TC ON TC.IDTIPOCONSULTA = C.IDTIPOCONSULTA
     WHERE C.IDPACIENTE = ? AND H.IDCITA <> ?
       AND TRIM(COALESCE(H.CONTENIDO_INFORME,'')) <> ''
     ORDER BY C.FECHA_CITA DESC, C.HORA_INICIO DESC, H.IDHISTORIAL DESC
     LIMIT 1")) {
    $sp->bind_param('ii', $idPacienteA, $idCitaInt); $sp->execute();
    $rp = $sp->get_result()->fetch_assoc(); $sp->close();
    if ($rp) { $prevInforme = (string)$rp['CONTENIDO_INFORME']; $prevFecha = (string)$rp['FECHA_CITA']; $prevTipo = (string)($rp['TIPO'] ?? ''); }
}

// Peso/talla de la atención anterior (para mostrarlos en el encabezado y no preguntar)
$prevPeso = null; $prevTalla = null; $prevPesoFecha = '';
if ($sp2 = $conexion->prepare(
    "SELECT H.PESO, H.TALLA, C.FECHA_CITA
     FROM AG_HISTORIAL H
     INNER JOIN AG_CITA C ON C.IDCITA = H.IDCITA
     WHERE C.IDPACIENTE = ? AND H.IDCITA <> ? AND H.PESO IS NOT NULL AND H.PESO > 0
     ORDER BY C.FECHA_CITA DESC, C.HORA_INICIO DESC, H.IDHISTORIAL DESC
     LIMIT 1")) {
    $sp2->bind_param('ii', $idPacienteA, $idCitaInt); $sp2->execute();
    $rp2 = $sp2->get_result()->fetch_assoc(); $sp2->close();
    if ($rp2) { $prevPeso = (float)$rp2['PESO']; $prevTalla = (float)$rp2['TALLA']; $prevPesoFecha = (string)$rp2['FECHA_CITA']; }
}

// Serie completa de peso/IMC del paciente (para insertar la gráfica en el informe).
$evolLabels = []; $evolPesos = []; $evolImcs = [];
if ($sp3 = $conexion->prepare(
    "SELECT C.FECHA_CITA fecha, H.PESO peso, H.IMC imc
       FROM AG_HISTORIAL H INNER JOIN AG_CITA C ON C.IDCITA = H.IDCITA
      WHERE C.IDPACIENTE = ? AND H.PESO IS NOT NULL AND H.PESO > 0
      ORDER BY C.FECHA_CITA ASC, C.HORA_INICIO ASC")) {
    $sp3->bind_param('i', $idPacienteA); $sp3->execute();
    $rs3 = $sp3->get_result();
    while ($r3 = $rs3->fetch_assoc()) {
        $evolLabels[] = date('m/d/Y', strtotime($r3['fecha']));
        $evolPesos[]  = ($r3['peso'] !== null) ? round((float)$r3['peso'], 1) : null;
        $evolImcs[]   = ($r3['imc'] !== null && (float)$r3['imc'] > 0) ? round((float)$r3['imc'], 1) : null;
    }
    $sp3->close();
}

// ── Signos y laboratorio (glucosa, presión arterial, perfil lipídico) ──────
// Se guardan como números por cita para poder graficar su evolución por fecha,
// igual que el peso. Tabla self-healing (no requiere migración).
@$conexion->query("CREATE TABLE IF NOT EXISTS atencion_signos (
    id_cita INT NOT NULL PRIMARY KEY,
    id_paciente INT NULL,
    glucosa DECIMAL(6,1) NULL,
    hba1c DECIMAL(4,1) NULL,
    pa_sistolica SMALLINT NULL,
    pa_diastolica SMALLINT NULL,
    col_total SMALLINT NULL,
    col_ldl SMALLINT NULL,
    col_hdl SMALLINT NULL,
    triglic SMALLINT NULL,
    fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$_sigCols = ['glucosa','hba1c','pa_sistolica','pa_diastolica','col_total','col_ldl','col_hdl','triglic'];
// Valores ya guardados para ESTA cita (para precargar el panel).
$sig = array_fill_keys($_sigCols, '');
if ($ss = @$conexion->prepare("SELECT glucosa,hba1c,pa_sistolica,pa_diastolica,col_total,col_ldl,col_hdl,triglic FROM atencion_signos WHERE id_cita=? LIMIT 1")) {
    $ss->bind_param('i', $idCitaInt); $ss->execute();
    if ($r = $ss->get_result()->fetch_assoc()) {
        foreach ($_sigCols as $k) { $sig[$k] = ($r[$k] !== null) ? $r[$k] : ''; }
    }
    $ss->close();
}
// Histórico del paciente (todas las citas con algún valor) para el gráfico.
$evSig = ['labels' => []];
foreach ($_sigCols as $k) { $evSig[$k] = []; }
if ($sq = @$conexion->prepare(
    "SELECT C.FECHA_CITA fecha, s.glucosa, s.hba1c, s.pa_sistolica, s.pa_diastolica, s.col_total, s.col_ldl, s.col_hdl, s.triglic
       FROM atencion_signos s INNER JOIN AG_CITA C ON C.IDCITA = s.id_cita
      WHERE C.IDPACIENTE = ?
      ORDER BY C.FECHA_CITA ASC, C.HORA_INICIO ASC")) {
    $sq->bind_param('i', $idPacienteA); $sq->execute();
    $rsg = $sq->get_result();
    while ($rg = $rsg->fetch_assoc()) {
        $evSig['labels'][] = date('m/d/Y', strtotime($rg['fecha']));
        foreach ($_sigCols as $k) { $evSig[$k][] = ($rg[$k] !== null) ? (float)$rg[$k] : null; }
    }
    $sq->close();
}

// ── Borrador de la nota guardado EN EL SERVIDOR (autoguardado por cita) ────
// Permite recuperar lo que se estaba escribiendo en cualquier dispositivo,
// incluso tras cerrarse la sesión (no depende del localStorage del navegador).
$srvDraftHtml = ''; $srvDraftTsMs = 0;
@$conexion->query("CREATE TABLE IF NOT EXISTS atencion_borradores (
    id_cita INT NOT NULL PRIMARY KEY,
    id_paciente INT NULL,
    id_usuario INT NULL,
    informe LONGTEXT NULL,
    fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
if ($bb = @$conexion->prepare("SELECT informe, UNIX_TIMESTAMP(fecha) ts FROM atencion_borradores WHERE id_cita=? LIMIT 1")) {
    $bb->bind_param('i', $idCitaInt); $bb->execute();
    if ($rbb = $bb->get_result()->fetch_assoc()) { $srvDraftHtml = (string)$rbb['informe']; $srvDraftTsMs = ((int)$rbb['ts']) * 1000; }
    $bb->close();
}

// ── Diagnósticos ICD-10: catálogo + los ya asignados al paciente ──────────
$catIcd10 = [];
$icdTieneActivo = (int)$conexion->query("SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ENFE_DIAG_COD' AND COLUMN_NAME='ACTIVO'")->fetch_assoc()['c'] > 0;
$icdFiltro = $icdTieneActivo ? "WHERE COALESCE(ACTIVO,1)=1" : "";
$rc = $conexion->query("SELECT ID_ENFE_DIAG_COD AS id, CODIGO AS codigo, DESCRIPCION AS descripcion FROM ENFE_DIAG_COD $icdFiltro ORDER BY CODIGO");
if ($rc) while ($x = $rc->fetch_assoc()) $catIcd10[] = $x;

$icd10Paciente = [];
$tieneTablaIcd = (int)$conexion->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paciente_icd10'")->fetch_assoc()['c'] > 0;
if ($tieneTablaIcd) {
    if ($si = $conexion->prepare("SELECT C.ID_ENFE_DIAG_COD AS id, C.CODIGO AS codigo, C.DESCRIPCION AS descripcion
                                    FROM paciente_icd10 R
                                    INNER JOIN ENFE_DIAG_COD C ON C.ID_ENFE_DIAG_COD = R.ID_ENFE_DIAG_COD
                                   WHERE R.IDPACIENTE = ? ORDER BY R.id ASC")) {
        $si->bind_param('i', $idPacienteA); $si->execute();
        $rs = $si->get_result(); while ($x = $rs->fetch_assoc()) $icd10Paciente[] = $x; $si->close();
    }
}

// ── Catálogo de diagnósticos NCP/PES (en el idioma actual) ────────────────
$ncpDiag = [];
$tieneNcp = (int)$conexion->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ncp_diagnosticos'")->fetch_assoc()['c'] > 0;
if ($tieneNcp) {
    $L = (current_lang() === 'en') ? 'en' : 'es';
    $q = $conexion->query("SELECT id, codigo,
                                  enfermedad_$L AS enfermedad, problema_$L AS problema,
                                  etiologia_$L AS etiologia, signos_$L AS signos,
                                  intervencion_$L AS intervencion, monitoreo_$L AS monitoreo
                             FROM ncp_diagnosticos WHERE activo=1 ORDER BY orden, enfermedad_$L");
    if ($q) while ($x = $q->fetch_assoc()) $ncpDiag[] = $x;
}

$sessionNombres   = $_SESSION['nombres']   ?? '';
$sessionApellidos = $_SESSION['apellidos'] ?? '';
$docNombreCompleto = trim($d['DOC_NOMBRES'] . ' ' . $d['DOC_APELLIDOS']);
$doctorAtiende = ($sessionNombres || $sessionApellidos)
    ? trim($sessionNombres . ' ' . $sessionApellidos)
    : $docNombreCompleto;

// Mapea el sexo del paciente a 0 (male) / 1 (female) para las tablas WHO/CDC.
$sexoTexto = strtolower(trim($d['SEX'] ?? ''));
if (in_array($sexoTexto, ['male','m','masculino','hombre'], true))       $pacienteSexIdx = 0;
elseif (in_array($sexoTexto, ['female','fame','f','femenino','mujer'], true)) $pacienteSexIdx = 1;
else                                                                          $pacienteSexIdx = -1;

// Credenciales para la firma: si el usuario logueado tiene NPI/License, se usan
// las suyas (él es quien firma); si no, se caen al doctor asignado a la cita.
$firmaNpi     = trim($d['USR_NPI'] ?? '') !== '' ? $d['USR_NPI'] : ($d['DOC_NPI'] ?? '');
$firmaLicense = trim($d['USR_LICENSE_ID'] ?? '') !== '' ? $d['USR_LICENSE_ID'] : ($d['DOC_LICENSE_ID'] ?? '');
$firmaImg     = trim($d['USR_FIRMA_IMG'] ?? '') !== '' ? $d['USR_FIRMA_IMG'] : ($d['DOC_FIRMA_IMG'] ?? '');
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- Favicon de la app -->
    <link rel="icon" type="image/svg+xml" href="images/favicon.svg?v=dyn1">
    <link rel="alternate icon" type="image/png" href="images/favicon.png?v=dyn1">
    <link rel="apple-touch-icon" href="images/favicon.png?v=dyn1">
    <title><?php te('att.title'); ?> - <?php echo htmlspecialchars($d['NOMBRES'].' '.$d['APELLIDOS']); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.8.1/font/bootstrap-icons.css">
    <link href="https://cdn.jsdelivr.net/npm/summernote@0.8.18/dist/summernote-lite.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="main.css?v=dyn3" rel="stylesheet">
    <script src="js/jquery.min.js"></script>
    <style>
        .unit-toggle .btn { padding: 2px 8px; font-size: 0.78rem; }
        .medicion-group { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
        .medicion-group input { max-width: 100px; }
        /* Los inputs de pies/pulgadas comparten el ancho disponible */
        #grpFtIn { flex: 1 1 100%; min-width: 0; }
        #grpFtIn .input-group { flex: 1 1 0; min-width: 0; }
        #grpFtIn .input-group input { max-width: none; min-width: 0; }

        /* En pantallas pequeñas: apilar inputs y selector de unidad para que
           pies/pulgadas no se vean apretados. */
        @media (max-width: 575.98px) {
            .medicion-group { flex-direction: column; align-items: stretch; gap: 8px; }
            .medicion-group input { max-width: none; width: 100%; }
            .unit-toggle { display: flex; width: 100%; }
            .unit-toggle .btn { flex: 1 1 0; padding: 5px 4px; }
        }

        /* ── Tarjetas de medición (acorde a la plantilla de la app) ── */
        /* select2 a la altura de los inputs de Bootstrap 5 */
        .select2-container .select2-selection--single { height: calc(2.375rem + 2px); display:flex; align-items:center; }
        .select2-container--default .select2-selection--single { border:1px solid #ced4da; border-radius:.375rem; }
        .select2-container--default .select2-selection--single .select2-selection__rendered { line-height:1.5; padding-left:.75rem; }
        .select2-container--default .select2-selection--single .select2-selection__arrow { height: calc(2.375rem); }
        .select2-container { width: 100% !important; }
        /* Chips de diagnósticos ICD-10 */
        .icd10-chip{ display:inline-flex; align-items:center; gap:6px; background:#eef2ff; color:#3730a3; border:1px solid #c7d2fe; border-radius:16px; padding:3px 6px 3px 10px; font-size:.82rem; }
        .icd10-chip .code{ font-weight:700; }
        .icd10-chip button{ border:0; background:transparent; color:#4338ca; line-height:1; padding:0 2px; cursor:pointer; }
        .att-metrics .att-tile {
            background:#fff; border:1px solid #e6e9f0; border-radius:12px;
            padding:12px 14px; height:100%; box-shadow:0 1px 2px rgba(16,31,85,.04);
        }
        .att-tile-label {
            font-size:.72rem; font-weight:700; text-transform:uppercase;
            letter-spacing:.04em; color:#5b6b8c; margin-bottom:6px; display:block;
        }
        #imc { font-size:1.15rem; }
        #estado_imc { width:100%; }
        .att-toolbar { background:#f6f8fc; border:1px solid #e6e9f0; border-radius:12px; }
        /* Editor y cabecera de marca */
        .note-editor.note-frame { border-radius:12px; border-color:#e6e9f0; }
        .att-actionbar { border-top:1px solid #eef1f6; padding-top:16px; margin-top:4px; }

        /* ── Dictado por voz ── */
        @keyframes micPulse { 0%,100%{opacity:1} 50%{opacity:.25} }
        .mic-pulse { animation: micPulse 1s infinite; display:inline-block; }
        #btnMic { transition: all .2s; }
        #interimText {
            max-width: 520px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
    </style>
</head>
<body>
<div class="app-container app-theme-white body-tabs-shadow fixed-sidebar fixed-header">

    <!-- HEADER -->
    <div class="app-header header-shadow">
        <div class="app-header__logo">
            <div class="logo-src"></div>
            <div class="header__pane ml-auto">
                <button type="button" class="hamburger close-sidebar-btn hamburger--elastic" data-class="closed-sidebar">
                    <span class="hamburger-box"><span class="hamburger-inner"></span></span>
                </button>
            </div>
        </div>
        <div class="app-header__mobile-menu">
            <button type="button" class="hamburger hamburger--elastic mobile-toggle-nav">
                <span class="hamburger-box"><span class="hamburger-inner"></span></span>
            </button>
        </div>
        <div class="app-header__menu">
            <button type="button" class="btn-icon btn-icon-only btn btn-primary btn-sm mobile-toggle-header-nav">
                <span class="btn-icon-wrapper"><i class="fa fa-ellipsis-v fa-w-6"></i></span>
            </button>
        </div>
        <div class="app-header__content">
            <div class="app-header-left"></div>
            <div class="app-header-right">
                <div class="header-btn-lg pr-0">
                    <div class="widget-content p-0">
                        <div class="widget-content-wrapper">
                            <div class="widget-content-left ml-3 header-user-info">
                                <div class="widget-heading"><?php echo htmlspecialchars($sessionNombres); ?></div>
                                <div class="widget-subheading"><?php echo htmlspecialchars($_SESSION['rol'] ?? ''); ?></div>
                            </div>
                            <div class="widget-content-left ms-3">
                                <div class="btn-group">
                                    <a data-toggle="dropdown" class="p-0 btn" href="#">
                                        <i class="fa fa-angle-down ml-2 opacity-8"></i>
                                    </a>
                                    <div class="dropdown-menu dropdown-menu-right">
                                        <a href="salir.php" class="dropdown-item"><?php te('menu.logout'); ?></a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="app-main">
        <!-- SIDEBAR -->
        <div class="app-sidebar sidebar-shadow">
            <?php include("./menu/menu_adm.php"); ?>
        </div>

        <div class="app-main__outer">
            <div class="app-main__inner">

<?php
if (!function_exists('h')) { function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
// Datos de cabecera del paciente: fecha de nacimiento + edad
$dobRaw  = $d['FECHANACIMIENTO'] ?? '';
$dobTxt  = ''; $edadTxt = '';
if ($dobRaw && $dobRaw !== '0000-00-00') {
    $ts = strtotime($dobRaw);
    if ($ts) { $dobTxt = date('m/d/Y', $ts); $edadTxt = (string)(new DateTime($dobRaw))->diff(new DateTime('today'))->y; }
}
// Texto de peso/talla anteriores (peso en kg, talla guardada en cm → m)
$prevPesoTxt = ($prevPeso && $prevPeso > 0) ? number_format($prevPeso, 1) . ' kg' : '';
$prevTallaTxt = '';
if ($prevTalla && $prevTalla > 0) {
    $prevTallaM = $prevTalla > 3 ? $prevTalla / 100 : $prevTalla;
    $prevTallaTxt = number_format($prevTallaM, 2) . ' m';
}
$prevMedidas = trim($prevPesoTxt . ($prevPesoTxt && $prevTallaTxt ? ' · ' : '') . $prevTallaTxt);
?>
<div class="app-page-title">
    <div class="page-title-wrapper">
        <div class="page-title-heading">
            <div class="page-title-icon">
                <i class="pe-7s-note2 icon-gradient bg-tempting-azure"></i>
            </div>
            <div>
                <?php echo htmlspecialchars($d['NOMBRES'].' '.$d['APELLIDOS']); ?>
                <div class="page-title-subheading">
                    <i class="bi bi-person-lines-fill me-1"></i>
                    <?php te('att.title'); ?> &nbsp;·&nbsp; <?php te('att.appt'); ?> #<?php echo $idCita; ?>
                    &nbsp;·&nbsp;
                    <?php if (($d['MODALIDAD'] ?? '') === 'in_person'): ?>
                        <span class="badge bg-info text-dark"><i class="bi bi-hospital me-1"></i><?php te('cal.inPerson'); ?></span>
                    <?php else: ?>
                        <span class="badge bg-light text-secondary border"><?php te('cal.telehealth'); ?></span>
                    <?php endif; ?>
                    <?php if (($d['FORMA_PAGO'] ?? '') === 'seguro'): ?>
                        <span class="badge bg-primary"><i class="bi bi-shield-check me-1"></i><?php te('cal.paymentInsurance'); ?></span>
                    <?php elseif (($d['FORMA_PAGO'] ?? '') === 'cash'): ?>
                        <span class="badge bg-success"><i class="bi bi-cash me-1"></i><?php te('cal.paymentCash'); ?></span>
                    <?php endif; ?>
                </div>
                <div class="page-title-subheading att-pac-info mt-1" style="opacity:1;">
                    <span class="me-3" title="<?php te('pf.id'); ?>"><i class="bi bi-card-text me-1"></i><?php echo h($d['CEDULA'] ?: '—'); ?></span>
                    <span class="me-3" title="<?php te('pf.dob'); ?>"><i class="bi bi-calendar-heart me-1"></i><?php echo $dobTxt ?: '—'; ?><?php echo $edadTxt !== '' ? ' ('.$edadTxt.' '.t('att.years').')' : ''; ?></span>
                    <span class="me-3" title="<?php te('pf.sex'); ?>"><i class="bi bi-gender-ambiguous me-1"></i><?php echo h($d['SEX'] ?: '—'); ?></span>
                    <?php if ($prevMedidas !== ''): ?>
                    <span class="me-3" title="<?php te('att.prevMeasures'); ?>"><i class="bi bi-clipboard2-pulse me-1"></i><?php echo h($prevMedidas); ?><?php echo $prevPesoFecha ? ' <span style="opacity:.75;">('.date('m/d/Y', strtotime($prevPesoFecha)).')</span>' : ''; ?></span>
                    <?php endif; ?>
                    <span class="me-3" title="<?php te('pf.phone'); ?>"><i class="bi bi-telephone me-1"></i><?php echo h($d['TELEFONO'] ?: '—'); ?></span>
                    <span class="me-3" title="<?php te('pf.email'); ?>"><i class="bi bi-envelope me-1"></i><?php echo h($d['EMAIL'] ?: '—'); ?></span>
                    <?php
                    // Dirección COMPLETA (calle · ciudad, estado ZIP) — la Dra. la
                    // necesita a la vista para enviar productos a los pacientes.
                    $locPac = trim((string)($d['CITY'] ?? ''));
                    if (!empty($d['STATE'])) $locPac = trim($locPac . ($locPac !== '' ? ', ' : '') . $d['STATE']);
                    if (!empty($d['ZIP']))   $locPac = trim($locPac . ' ' . $d['ZIP']);
                    $dirPartes = [];
                    if (!empty($d['ADDRESS'])) $dirPartes[] = $d['ADDRESS'];
                    if ($locPac !== '')        $dirPartes[] = $locPac;
                    $dirFull = implode(' · ', $dirPartes);
                    ?>
                    <?php if ($dirFull !== ''): ?>
                    <span class="me-3" title="<?php te('pf.address'); ?>"><i class="bi bi-geo-alt me-1"></i><?php echo h($dirFull); ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="page-title-actions">
            <button type="button" class="btn btn-outline-info btn-sm me-2" data-bs-toggle="modal" data-bs-target="#modalAyudaAtencion">
                <i class="bi bi-question-circle me-1"></i><?php te('help.howItWorks'); ?>
            </button>
            <span class="badge rounded-pill fs-6" style="background:linear-gradient(135deg,#0e1f55,#1a3a8c);color:#fff;padding:.55rem .9rem;">
                <i class="bi bi-hash"></i><?php echo $idCita; ?>
            </span>
        </div>
    </div>
</div>

<?php
// ── Alerta / notas importantes del paciente ───────────────────────────────────
// La Dra. escribe avisos en la ficha (campo Alert / Important notes) que antes
// quedaban escondidos. Ahora saltan al abrir la atención: pop-up + franja roja fija.
$alertaTxt = trim((string)($d['ALERTA'] ?? ''));
$notesTxt  = trim((string)($d['NOTES']  ?? ''));
$enA = (current_lang() === 'en');
?>
<?php if ($alertaTxt !== '' || $notesTxt !== ''): ?>
<div class="alert d-flex align-items-start gap-2 mb-3" role="alert"
     style="background:#fde8e8;border:1px solid #f5b5b5;color:#842029;border-radius:10px;">
    <i class="bi bi-exclamation-triangle-fill" style="font-size:1.2rem;line-height:1.4;"></i>
    <div>
        <?php if ($alertaTxt !== ''): ?>
            <div><strong><?php echo $enA ? 'Alert:' : 'Alerta:'; ?></strong> <?php echo nl2br(h($alertaTxt)); ?></div>
        <?php endif; ?>
        <?php if ($notesTxt !== ''): ?>
            <div class="mt-1"><strong><?php echo $enA ? 'Important notes:' : 'Notas importantes:'; ?></strong> <?php echo nl2br(h($notesTxt)); ?></div>
        <?php endif; ?>
    </div>
</div>

<!-- Pop-up PROPIO (sin Bootstrap) que salta al abrir la atención.
     La plantilla del tema interfiere con el modal de Bootstrap (no dejaba
     cerrarlo), así que usamos un overlay autónomo con su propio cierre. -->
<div id="alertaPacOverlay" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;
     z-index:100000;background:rgba(0,0,0,.45);align-items:center;justify-content:center;padding:16px;">
  <div role="dialog" aria-modal="true" style="background:#fff;max-width:460px;width:100%;
       border-radius:12px;border-top:5px solid #dc3545;box-shadow:0 12px 40px rgba(0,0,0,.3);overflow:hidden;">
    <div style="display:flex;align-items:center;justify-content:space-between;background:#fde8e8;padding:14px 18px;">
      <strong style="color:#842029;font-size:1.05rem;">
        <i class="bi bi-exclamation-triangle-fill me-2"></i><?php echo $enA ? 'Patient alert' : 'Alerta del paciente'; ?>
      </strong>
      <button type="button" id="alertaPacX" aria-label="Close"
              style="border:0;background:transparent;font-size:1.6rem;line-height:1;cursor:pointer;color:#842029;">&times;</button>
    </div>
    <div style="padding:18px;">
      <div style="margin-bottom:8px;"><strong><?php echo h($d['NOMBRES'].' '.$d['APELLIDOS']); ?></strong></div>
      <?php if ($alertaTxt !== ''): ?>
        <div style="margin-bottom:10px;"><span class="badge bg-danger"><?php echo $enA ? 'Alert' : 'Alerta'; ?></span>
          <div style="margin-top:4px;white-space:pre-wrap;word-break:break-word;"><?php echo h($alertaTxt); ?></div></div>
      <?php endif; ?>
      <?php if ($notesTxt !== ''): ?>
        <div><span class="badge bg-secondary"><?php echo $enA ? 'Important notes' : 'Notas importantes'; ?></span>
          <div style="margin-top:4px;white-space:pre-wrap;word-break:break-word;"><?php echo h($notesTxt); ?></div></div>
      <?php endif; ?>
    </div>
    <div style="padding:12px 18px;text-align:right;border-top:1px solid #eee;">
      <button type="button" id="alertaPacOk"
              style="background:#dc3545;color:#fff;border:0;padding:9px 24px;border-radius:8px;font-weight:600;cursor:pointer;">
        <?php echo $enA ? 'Got it' : 'Entendido'; ?></button>
    </div>
  </div>
</div>
<script>
(function(){
  var ov = document.getElementById('alertaPacOverlay');
  if (!ov) return;
  // Sacarlo fuera de cualquier ancestro con 'transform' (del tema), que rompe
  // el position:fixed y atrapa los clics.
  if (ov.parentNode !== document.body) document.body.appendChild(ov);
  function cerrar(){ ov.style.display = 'none'; }
  function abrir(){ ov.style.display = 'flex'; }
  var ok = document.getElementById('alertaPacOk');
  var x  = document.getElementById('alertaPacX');
  if (ok) ok.addEventListener('click', cerrar);
  if (x)  x.addEventListener('click', cerrar);
  ov.addEventListener('click', function(e){ if (e.target === ov) cerrar(); }); // clic afuera cierra
  document.addEventListener('keydown', function(e){ if (e.key === 'Escape') cerrar(); }); // Esc cierra
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', abrir);
  else abrir();
})();
</script>
<?php endif; ?>

<div class="main-card mb-3 card">
    <div class="card-body">

        <!-- ── MEDICIONES ──────────────────────────────────────────── -->
        <div class="row g-3 mb-4 att-metrics align-items-stretch">

            <div class="col-6 col-md-3">
                <div class="att-tile">
                    <span class="att-tile-label"><i class="bi bi-speedometer2 me-1"></i><?php te('att.weight'); ?></span>
                    <div class="medicion-group">
                        <input type="number" id="peso" class="form-control" step="0.1"
                               placeholder="0.0" oninput="calcularIMC()">
                        <div class="btn-group unit-toggle" role="group">
                            <input type="radio" class="btn-check" name="unidadPeso" id="uKg" value="kg" checked onchange="calcularIMC()">
                            <label class="btn btn-outline-secondary" for="uKg">kg</label>
                            <input type="radio" class="btn-check" name="unidadPeso" id="uLbs" value="lbs" onchange="calcularIMC()">
                            <label class="btn btn-outline-secondary" for="uLbs">lbs</label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-md-3">
                <div class="att-tile">
                    <span class="att-tile-label"><i class="bi bi-rulers me-1"></i><?php te('att.heightLbl'); ?></span>
                    <div class="medicion-group">
                        <!-- Talla en un solo número (cm / m) -->
                        <input type="number" id="talla" class="form-control" step="0.1"
                               placeholder="0.0" oninput="calcularIMC()">
                        <!-- Talla en pies + pulgadas (se muestra al elegir ft/in) -->
                        <div id="grpFtIn" class="d-flex gap-1" style="display:none!important;">
                            <div class="input-group input-group-sm">
                                <input type="number" id="tallaFt" class="form-control" step="1" min="0" placeholder="0" oninput="calcularIMC()">
                                <span class="input-group-text">ft</span>
                            </div>
                            <div class="input-group input-group-sm">
                                <input type="number" id="tallaIn" class="form-control" step="0.1" min="0" placeholder="0" oninput="calcularIMC()">
                                <span class="input-group-text">in</span>
                            </div>
                        </div>
                        <div class="btn-group unit-toggle" role="group">
                            <input type="radio" class="btn-check" name="unidadTalla" id="uCm" value="cm" checked onchange="toggleTallaUnidad()">
                            <label class="btn btn-outline-secondary" for="uCm">cm</label>
                            <input type="radio" class="btn-check" name="unidadTalla" id="uM" value="m" onchange="toggleTallaUnidad()">
                            <label class="btn btn-outline-secondary" for="uM">m</label>
                            <input type="radio" class="btn-check" name="unidadTalla" id="uFtIn" value="ftin" onchange="toggleTallaUnidad()">
                            <label class="btn btn-outline-secondary" for="uFtIn">ft/in</label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-md-2">
                <div class="att-tile">
                    <span class="att-tile-label"><?php te('common.bmi'); ?></span>
                    <input type="text" id="imc" class="form-control bg-white fw-bold border-0 px-0" readonly>
                </div>
            </div>

            <div class="col-6 col-md-2">
                <div class="att-tile">
                    <span class="att-tile-label"><?php te('att.status'); ?></span>
                    <div id="estado_imc" class="badge p-2 d-block fs-6">---</div>
                </div>
            </div>

            <div class="col-12 col-md-2">
                <div class="att-tile">
                    <span class="att-tile-label"><?php te('att.reportTemplate'); ?></span>
                    <select id="selPlantilla" class="form-select" onchange="cargarPlantilla(this.value)">
                        <option value=""><?php te('att.selectNoteType'); ?></option>
                        <?php
                        $plantillas = $conexion->query(
                            "SELECT id, nombre_plantilla FROM cat_plantillas_nutricion ORDER BY categoria, nombre_plantilla"
                        );
                        while($p = $plantillas->fetch_assoc()):
                        ?>
                        <option value="<?php echo $p['id']; ?>"><?php echo htmlspecialchars($p['nombre_plantilla']); ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
            </div>
        </div>

        <!-- ── SIGNOS Y LABORATORIO (opcional) ───────────────────────── -->
        <div class="card shadow-sm mb-3">
            <div class="card-body py-2">
                <button class="btn btn-link text-decoration-none p-0 att-tile-label d-flex align-items-center" type="button" data-bs-toggle="collapse" data-bs-target="#panelSignos" aria-expanded="false">
                    <i class="bi bi-heart-pulse me-1"></i>
                    <?php echo current_lang()==='en' ? 'Vitals &amp; labs (optional) — glucose, blood pressure, lipids' : 'Signos y laboratorio (opcional) — glucosa, presión, lípidos'; ?>
                    <i class="bi bi-chevron-down ms-2"></i>
                </button>
                <div class="collapse mt-3" id="panelSignos">
                    <div class="row g-3">
                        <div class="col-6 col-md-3">
                            <label class="form-label small mb-1"><?php echo current_lang()==='en'?'Fasting glucose (mg/dL)':'Glucosa en ayunas (mg/dL)'; ?></label>
                            <input type="number" step="0.1" min="0" id="sgGlucosa" class="form-control" value="<?php echo htmlspecialchars($sig['glucosa']); ?>" placeholder="—">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small mb-1">HbA1c (%)</label>
                            <input type="number" step="0.1" min="0" id="sgHba1c" class="form-control" value="<?php echo htmlspecialchars($sig['hba1c']); ?>" placeholder="—">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small mb-1"><?php echo current_lang()==='en'?'Blood pressure (mmHg)':'Presión arterial (mmHg)'; ?></label>
                            <div class="input-group">
                                <input type="number" min="0" id="sgPaSis" class="form-control" value="<?php echo htmlspecialchars($sig['pa_sistolica']); ?>" placeholder="sys">
                                <span class="input-group-text">/</span>
                                <input type="number" min="0" id="sgPaDia" class="form-control" value="<?php echo htmlspecialchars($sig['pa_diastolica']); ?>" placeholder="dia">
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small mb-1"><?php echo current_lang()==='en'?'Triglycerides (mg/dL)':'Triglicéridos (mg/dL)'; ?></label>
                            <input type="number" min="0" id="sgTriglic" class="form-control" value="<?php echo htmlspecialchars($sig['triglic']); ?>" placeholder="—">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small mb-1"><?php echo current_lang()==='en'?'Total cholesterol (mg/dL)':'Colesterol total (mg/dL)'; ?></label>
                            <input type="number" min="0" id="sgColTotal" class="form-control" value="<?php echo htmlspecialchars($sig['col_total']); ?>" placeholder="—">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small mb-1">LDL (mg/dL)</label>
                            <input type="number" min="0" id="sgColLdl" class="form-control" value="<?php echo htmlspecialchars($sig['col_ldl']); ?>" placeholder="—">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small mb-1">HDL (mg/dL)</label>
                            <input type="number" min="0" id="sgColHdl" class="form-control" value="<?php echo htmlspecialchars($sig['col_hdl']); ?>" placeholder="—">
                        </div>
                        <div class="col-6 col-md-3 d-flex align-items-end">
                            <div class="dropdown w-100">
                                <button class="btn btn-outline-primary w-100 dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                    <i class="bi bi-graph-up-arrow"></i> <?php echo current_lang()==='en'?'Insert evolution':'Insertar evolución'; ?>
                                </button>
                                <ul class="dropdown-menu">
                                    <li><a class="dropdown-item" href="#" onclick="insertarEvolucionSignos('glucosa');return false;"><?php echo current_lang()==='en'?'Glucose + HbA1c':'Glucosa + HbA1c'; ?></a></li>
                                    <li><a class="dropdown-item" href="#" onclick="insertarEvolucionSignos('presion');return false;"><?php echo current_lang()==='en'?'Blood pressure':'Presión arterial'; ?></a></li>
                                    <li><a class="dropdown-item" href="#" onclick="insertarEvolucionSignos('lipidos');return false;"><?php echo current_lang()==='en'?'Lipid profile':'Perfil lipídico'; ?></a></li>
                                </ul>
                            </div>
                        </div>
                    </div>
                    <div class="form-text"><?php echo current_lang()==='en'?'Optional. Saved when you finish the consultation. The chart builds over time by date.':'Opcional. Se guarda al finalizar la atención. El gráfico se arma por fecha con el tiempo.'; ?></div>
                </div>
            </div>
        </div>

        <!-- ── DIAGNÓSTICOS ICD-10 (asignables en la consulta) ─────── -->
        <div class="card shadow-sm mb-3">
            <div class="card-body">
                <div class="att-tile-label mb-2"><i class="bi bi-clipboard2-pulse me-1"></i><?php te('att.icd10.title'); ?></div>
                <?php if (!$tieneTablaIcd): ?>
                    <div class="alert alert-warning py-2 mb-0">
                        <?php te('att.icd10.needMig'); ?>
                        <a href="migrar_icd10_paciente_multi.php" class="alert-link"><?php te('att.icd10.needMigLink'); ?></a>.
                    </div>
                <?php else: ?>
                    <div id="icd10Chips" class="d-flex flex-wrap gap-2 mb-2"></div>
                    <div class="row g-2 align-items-center">
                        <div class="col-md-9">
                            <select id="icd10Select" class="form-select">
                                <option value=""></option>
                                <?php foreach ($catIcd10 as $c): ?>
                                <option value="<?php echo (int)$c['id']; ?>"><?php echo htmlspecialchars($c['codigo'].' — '.$c['descripcion']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 d-grid">
                            <button type="button" class="btn btn-outline-primary" onclick="agregarIcd10()">
                                <i class="bi bi-plus-lg"></i> <?php te('att.icd10.add'); ?>
                            </button>
                        </div>
                    </div>
                    <div class="form-text"><?php te('att.icd10.help'); ?></div>
                <?php endif; ?>

                <!-- Diagnóstico nutricional NCP/PES: insertar en la nota -->
                <hr class="my-3">
                <div class="att-tile-label mb-2 d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <span><i class="bi bi-card-checklist me-1"></i><?php te('att.ncp.diagTitle'); ?></span>
                    <button type="button" class="btn btn-sm btn-outline-secondary py-0" data-bs-toggle="modal" data-bs-target="#modalNcpAyuda">
                        <i class="bi bi-question-circle"></i> <?php te('att.ncp.howto'); ?>
                    </button>
                </div>
                <?php if (!empty($ncpDiag)): ?>
                    <button type="button" class="btn btn-outline-success" data-bs-toggle="modal" data-bs-target="#modalNcp">
                        <i class="bi bi-clipboard2-plus"></i> <?php te('att.ncp.insert'); ?>
                    </button>
                    <div class="form-text"><?php te('att.ncp.help'); ?></div>
                <?php elseif (strtoupper($_SESSION['rol'] ?? '') === 'SISTEMA'): ?>
                    <div class="alert alert-warning py-2 mb-0">
                        <?php te('att.ncp.needMig'); ?>
                        <a href="migrar_ncp_diagnosticos.php" class="alert-link"><?php te('att.ncp.needMigLink'); ?></a>.
                    </div>
                <?php else: ?>
                    <div class="text-muted small"><?php te('att.ncp.needMigUser'); ?></div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ── VALORACIÓN PEDIÁTRICA (auto, WHO 2-19 años) ───────── -->
        <div id="pedAssess" class="mb-3 d-none">
            <div class="card border-0" style="background:#e8f4f4;">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                        <div class="fw-bold text-uppercase small" style="color:#0e2c3a;letter-spacing:.05em;">
                            <i class="bi bi-clipboard2-pulse me-1"></i>
                            <?php te('att.ped.title'); ?>
                        </div>
                        <button type="button" id="btnInsertPed"
                                class="btn btn-sm btn-outline-primary"
                                onclick="insertarTablaPediatrica()">
                            <i class="bi bi-file-earmark-plus me-1"></i>
                            <?php te('att.ped.insertIntoReport'); ?>
                        </button>
                    </div>
                    <div id="pedTableWrap"></div>
                </div>
            </div>
        </div>

        <!-- ── BARRA DE DICTADO ────────────────────────────────────── -->
        <div class="d-flex align-items-center gap-3 mb-2 p-2 att-toolbar">
            <button type="button" id="btnMic"
                    class="btn btn-outline-danger btn-sm d-flex align-items-center gap-1"
                    onclick="toggleDictado()">
                <i class="bi bi-mic-fill"></i> <?php te('att.startDictation'); ?>
            </button>

            <!-- Toggle idioma -->
            <div class="d-flex align-items-center gap-1" title="<?php te('att.micLanguage'); ?>">
                <span id="langES" class="badge"
                      style="cursor:pointer;background:#0264d6;font-size:.7rem;"
                      onclick="setLang('es')">ES</span>
                <span id="langEN" class="badge bg-secondary"
                      style="cursor:pointer;font-size:.7rem;"
                      onclick="setLang('en')">EN</span>
            </div>

            <div id="micStatus" class="d-none d-flex align-items-center gap-2">
                <span class="badge bg-danger d-flex align-items-center gap-1">
                    <span class="mic-pulse">●</span> <?php te('att.listening'); ?>
                </span>
                <small id="interimText" class="text-muted fst-italic"></small>
            </div>

            <small class="text-muted ms-auto d-none d-sm-inline">
                <i class="bi bi-info-circle me-1"></i>
                Chrome / Edge
            </small>
            <button type="button"
                    class="btn btn-outline-primary btn-sm d-flex align-items-center gap-1"
                    data-bs-toggle="modal" data-bs-target="#modalDictadoAyuda"
                    title="<?php te('att.helpBtn'); ?>">
                <i class="bi bi-question-circle"></i>
                <span class="d-none d-md-inline"><?php te('att.helpBtn'); ?></span>
            </button>
        </div>

        <!-- ── AVISO: consulta anterior precargada ─────────────────── -->
        <div id="avisoPrevio" class="alert alert-info d-none align-items-center justify-content-between flex-wrap gap-2 py-2">
            <span><i class="bi bi-clock-history me-1"></i><span id="avisoPrevioTxt"></span></span>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="empezarEnBlanco()">
                <i class="bi bi-eraser"></i> <?php te('att.prev.blank'); ?>
            </button>
        </div>

        <!-- ── AVISO: borrador local recuperado ────────────────────── -->
        <div id="avisoBorrador" class="alert alert-warning d-none align-items-center justify-content-between flex-wrap gap-2 py-2">
            <span><i class="bi bi-arrow-counterclockwise me-1"></i><span id="avisoBorradorTxt"></span></span>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="descartarBorrador()">
                <i class="bi bi-x-circle"></i> <span id="btnDescartarBorradorTxt"></span>
            </button>
        </div>

        <!-- ── EDITOR ──────────────────────────────────────────────── -->
        <div class="mb-1 d-flex justify-content-end flex-wrap gap-2">
            <?php if (!empty($ncpDiag)): ?>
            <button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#modalNcp">
                <i class="bi bi-clipboard2-plus"></i> <?php te('att.ncp.insert'); ?>
            </button>
            <?php endif; ?>
            <button type="button" id="btnCargarPrevia" class="btn btn-sm btn-outline-primary d-none" onclick="cargarConsultaAnterior()">
                <i class="bi bi-arrow-clockwise"></i> <?php te('att.prev.load'); ?>
            </button>
            <button type="button" class="btn btn-sm btn-outline-primary" onclick="insertarEvolucionPeso()">
                <i class="bi bi-graph-up-arrow"></i> <?php te('att.insertWeightChart'); ?>
            </button>
            <button type="button" class="btn btn-sm btn-success" onclick="guardarBorradorManual()">
                <i class="bi bi-cloud-arrow-up"></i> <?php echo (current_lang()==='en' ? 'Save draft' : 'Guardar borrador'); ?>
            </button>
        </div>
        <canvas id="chartEvolucionOculto" width="760" height="380" style="display:none;"></canvas>
        <div class="mb-1">
            <textarea id="editorInforme" name="informe"></textarea>
        </div>
        <div id="draftStatus" class="text-muted small mb-3 d-none">
            <i class="bi bi-cloud-check me-1"></i><span id="draftStatusTxt"></span>
        </div>

        <!-- ── BOTONES ─────────────────────────────────────────────── -->
        <div class="d-flex justify-content-between align-items-center att-actionbar flex-wrap gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <a href="SCH_Calendar.php" class="btn btn-secondary">
                    <i class="bi bi-arrow-left"></i> <?php te('att.back'); ?>
                </a>
                <span class="badge rounded-pill" id="attTimeRange"
                      style="background:#eef1f6;color:#33475b;font-weight:600;font-size:.8rem;padding:.5rem .7rem;">
                    <i class="bi bi-clock me-1"></i>
                    <span id="attTimeText">—</span>
                </span>
                <div class="dropdown">
                    <button type="button" id="btnAjustarHora"
                            class="btn btn-outline-warning btn-sm d-flex align-items-center gap-1"
                            data-bs-toggle="dropdown" data-bs-auto-close="outside"
                            aria-expanded="false" title="<?php te('att.adjustTip'); ?>">
                        <i class="bi bi-clock-history"></i>
                        <span><?php te('att.adjustBtn'); ?></span>
                    </button>
                    <div class="dropdown-menu p-3 shadow" style="min-width:260px;">
                        <label class="form-label small fw-semibold mb-1" for="inpHoraFin">
                            <?php te('att.adjustEndLabel'); ?>
                        </label>
                        <input type="time" id="inpHoraFin" class="form-control form-control-sm mb-2">
                        <div class="small text-muted mb-1"><?php te('att.adjustQuick'); ?></div>
                        <div class="btn-group btn-group-sm w-100 mb-2" role="group">
                            <button type="button" class="btn btn-outline-secondary" onclick="extenderCita(15)">+15</button>
                            <button type="button" class="btn btn-outline-secondary" onclick="extenderCita(30)">+30</button>
                            <button type="button" class="btn btn-outline-secondary" onclick="extenderCita(60)">+60</button>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-primary btn-sm flex-grow-1" onclick="ajustarHoraFin()">
                                <i class="bi bi-check-lg"></i> <?php te('att.adjustSave'); ?>
                            </button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="bootstrap.Dropdown.getInstance(document.getElementById('btnAjustarHora'))?.hide()">
                                <?php te('att.adjustCancel'); ?>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <button class="btn btn-outline-info" type="button" onclick="abrirCalculadora()">
                    <i class="bi bi-calculator"></i> <?php te('nc.title'); ?>
                </button>
                <button class="btn btn-outline-primary" onclick="imprimirInforme()">
                    <i class="bi bi-printer"></i> <?php te('att.previewPrint'); ?>
                </button>
                <button id="btnGuardarFinalizar" class="btn btn-success px-4" onclick="guardarAtencion()">
                    <i class="bi bi-file-earmark-check"></i> <?php te('att.saveFinish'); ?>
                </button>
            </div>
        </div>

    </div>
</div><!-- /main-card -->

<!-- ══ MODAL CALCULADORA NUTRICIONAL ══════════════════════════════════ -->
<div class="modal fade" id="modalNutriCalc" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2" style="background:#5a2d82;">
                <h6 class="modal-title text-white mb-0"><i class="bi bi-calculator me-2"></i><?php te('nc.title'); ?></h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <?php include(__DIR__ . '/calculadora_nutricional_widget.php'); ?>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?php te('common.close'); ?></button>
            </div>
        </div>
    </div>
</div>

            </div><!-- /app-main__inner -->
        </div><!-- /app-main__outer -->
    </div><!-- /app-main -->
</div><!-- /app-container -->

<script>
const DATOS_CITA = {
    idCita:          "<?php echo $idCita; ?>",
    idPaciente:      <?php echo (int)$idPacienteA; ?>,
    pacienteNombre:  "<?php echo addslashes(htmlspecialchars($d['NOMBRES'].' '.$d['APELLIDOS'])); ?>",
    pacienteDOB:     "<?php echo $d['FECHANACIMIENTO']; ?>",
    pacienteEmail:   "<?php echo addslashes($d['EMAIL']); ?>",
    pacienteTel:     "<?php echo addslashes($d['TELEFONO']); ?>",
    pacienteCedula:  "<?php echo addslashes($d['CEDULA']); ?>",
    pacienteSexIdx:  <?php echo (int)$pacienteSexIdx; ?>,
    horaInicio:      "<?php echo substr($d['HORA_INICIO'] ?? '', 0, 5); ?>",
    horaFin:         "<?php echo substr($d['HORA_FIN']    ?? '', 0, 5); ?>",
    docNombre:       "<?php echo addslashes($docNombreCompleto); ?>",
    docApellido:     "<?php echo addslashes($d['DOC_APELLIDOS']); ?>",
    docEspecialidad: "",
    atiendNombre:    "<?php echo addslashes($doctorAtiende); ?>",
    atiendApellido:  "<?php echo addslashes($sessionApellidos); ?>",
    agenciaNombre:   "<?php echo addslashes($d['AGENCIA_NOMBRE']); ?>",
    agenciaDirec:    "<?php echo addslashes($d['AGENCIA_DIRECCION']); ?>",
    agenciaTel:      "<?php echo addslashes($d['AGENCIA_TEL']); ?>",
    tipoConsulta:    "<?php echo addslashes($d['TIPO_CONSULTA']); ?>",
    fechaCita:       "<?php echo $d['FECHA_CITA'] ? date('m/d/Y', strtotime($d['FECHA_CITA'])) : ''; ?>",
    fechaHoy:        "<?php echo date('m/d/Y'); ?>",
    firmaNpi:        "<?php echo addslashes($firmaNpi); ?>",
    firmaLicense:    "<?php echo addslashes($firmaLicense); ?>",
    firmaImg:        <?php echo json_encode($firmaImg ?: ''); ?>,
    informeActual:   <?php echo json_encode($informeActual); ?>,
    prevInforme:     <?php echo json_encode($prevInforme); ?>,
    prevFecha:       <?php echo json_encode($prevFecha ? date('m/d/Y', strtotime($prevFecha)) : ''); ?>,
    prevTipo:        <?php echo json_encode($prevTipo); ?>
};
// Borrador autoguardado en el SERVIDOR (para recuperar en cualquier dispositivo).
const SRV_DRAFT = { html: <?php echo json_encode($srvDraftHtml); ?>, ts: <?php echo (int)$srvDraftTsMs; ?> };

// ── Textos traducibles (i18n) ────────────────────────────────────────
const ATT = {
    snLang:            <?php echo json_encode($snLang); ?>,
    editorPlaceholder: <?php echo json_encode(t('att.js.editorPlaceholder')); ?>,
    prev: {
        loadedMsg:      <?php echo json_encode(t('att.prev.loadedMsg')); ?>,
        confirmReplace: <?php echo json_encode(t('att.prev.confirmReplace')); ?>,
        confirmBlank:   <?php echo json_encode(t('att.prev.confirmBlank')); ?>
    },
    icd10: {
        searchPh:   <?php echo json_encode(t('att.icd10.searchPh')); ?>,
        noResults:  <?php echo json_encode(t('att.icd10.noResults')); ?>,
        none:       <?php echo json_encode(t('att.icd10.none')); ?>,
        remove:     <?php echo json_encode(t('att.icd10.remove')); ?>,
        confirmDel: <?php echo json_encode(t('att.icd10.confirmDel')); ?>,
        saveError:  <?php echo json_encode(t('att.icd10.saveError')); ?>,
        connError:  <?php echo json_encode(t('common.js.connError')); ?>
    },
    ncp: {
        heading:     <?php echo json_encode(t('att.ncp.heading')); ?>,
        intervLabel: <?php echo json_encode(t('att.ncp.intervLabel')); ?>,
        monitLabel:  <?php echo json_encode(t('att.ncp.monitLabel')); ?>
    },
    templateLoadError: <?php echo json_encode(t('att.js.templateLoadError')); ?>,
    emptyReport:       <?php echo json_encode(t('att.js.emptyReport')); ?>,
    confirmFinish:     <?php echo json_encode(t('att.js.confirmFinish')); ?>,
    savedOk:           <?php echo json_encode(t('att.js.savedOk')); ?>,
    savedPartial:      <?php echo json_encode(t('att.js.savedPartial')); ?>,
    saveError:         <?php echo json_encode(t('att.js.saveError')); ?>,
    saveConnError:     <?php echo json_encode(t('att.js.saveConnError')); ?>,
    reportTitle:       <?php echo json_encode(t('att.js.reportTitle')); ?>,
    noSpeech:          <?php echo json_encode(t('att.js.noSpeech')); ?>,
    micDenied:         <?php echo json_encode(t('att.js.micDenied')); ?>,
    underweight:       <?php echo json_encode(t('att.js.underweight')); ?>,
    normal:            <?php echo json_encode(t('att.js.normal')); ?>,
    overweight:        <?php echo json_encode(t('att.js.overweight')); ?>,
    obesity:           <?php echo json_encode(t('att.js.obesity')); ?>,
    extendOk:          <?php echo json_encode(t('att.js.extendOk')); ?>,
    extendOutOfRange:  <?php echo json_encode(t('att.js.extendOutOfRange')); ?>,
    extendError:       <?php echo json_encode(t('att.js.extendError')); ?>,
    adjustOk:          <?php echo json_encode(t('att.js.adjustOk')); ?>,
    endBeforeStart:    <?php echo json_encode(t('att.js.endBeforeStart')); ?>,
    invalidTime:       <?php echo json_encode(t('att.js.invalidTime')); ?>,
    ped: {
        inserted:      <?php echo json_encode(t('att.js.pedInserted')); ?>
    },
    // Etiquetas pediátricas WHO (2-19)
    imc: {
        severeUnderweight: <?php echo json_encode(t('att.js.pedSevereUnderweight')); ?>,
        underweight:       <?php echo json_encode(t('att.js.pedUnderweight')); ?>,
        healthyWeight:     <?php echo json_encode(t('att.js.pedHealthy')); ?>,
        overweight:        <?php echo json_encode(t('att.js.pedOverweight')); ?>,
        obesity:           <?php echo json_encode(t('att.js.pedObesity')); ?>,
        severeObesity:     <?php echo json_encode(t('att.js.pedSevereObesity')); ?>
    },
    startDictation:    <?php echo json_encode(t('att.startDictation')); ?>,
    stopDictation:     <?php echo json_encode(t('att.stopDictation')); ?>,
    drTitle:           <?php echo json_encode(t('att.drTitle')); ?>,
    ph: {
        biochem:           <?php echo json_encode(t('att.ph.biochem')); ?>,
        physical:          <?php echo json_encode(t('att.ph.physical')); ?>,
        clientHistory:     <?php echo json_encode(t('att.ph.clientHistory')); ?>,
        nutritionPlan:     <?php echo json_encode(t('att.ph.nutritionPlan')); ?>,
        objectives:        <?php echo json_encode(t('att.ph.objectives')); ?>,
        recommendations:   <?php echo json_encode(t('att.ph.recommendations')); ?>,
        diagnosis:         <?php echo json_encode(t('att.ph.diagnosis')); ?>,
        treatment:         <?php echo json_encode(t('att.ph.treatment')); ?>,
        nutritionDiagnosis:<?php echo json_encode(t('att.ph.nutritionDiagnosis')); ?>,
        intervention:      <?php echo json_encode(t('att.ph.intervention')); ?>,
        monitoring:        <?php echo json_encode(t('att.ph.monitoring')); ?>,
        nutritionHistory:  <?php echo json_encode(t('att.ph.nutritionHistory')); ?>,
        pesDiagnosis:      <?php echo json_encode(t('att.ph.pesDiagnosis')); ?>,
        prescription:      <?php echo json_encode(t('att.ph.prescription')); ?>,
        actionPlan:        <?php echo json_encode(t('att.ph.actionPlan')); ?>,
        indicator:         <?php echo json_encode(t('att.ph.indicator')); ?>,
        goal:              <?php echo json_encode(t('att.ph.goal')); ?>,
        progress:          <?php echo json_encode(t('att.ph.progress')); ?>
    },
    draft: {
        saved:    <?php echo json_encode(t('att.draft.saved')); ?>,
        restored: <?php echo json_encode(t('att.draft.restored')); ?>,
        discard:  <?php echo json_encode(t('att.draft.discard')); ?>
    },
    weightChart: {
        noData: <?php echo json_encode(t('att.js.weightChartNoData')); ?>,
        title:  <?php echo json_encode(t('att.js.weightChartTitle')); ?>,
        insertError: <?php echo json_encode(current_lang()==='en' ? 'The chart could not be inserted into the note; it will open in a new tab instead.' : 'No se pudo insertar la gráfica en la nota; se abrirá en una pestaña nueva.'); ?>,
        error: <?php echo json_encode(current_lang()==='en' ? 'Could not generate the weight chart' : 'No se pudo generar la gráfica de peso'); ?>
    }
};
</script>

<!-- ── MODAL: ¿Cómo se usa el diagnóstico NCP/PES? ─────────────────── -->
<div class="modal fade" id="modalNcpAyuda" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-question-circle me-2"></i><?php te('att.ncp.howtoTitle'); ?></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <?php if (current_lang() === 'en'): ?>
          <p class="text-muted">Add a nutrition diagnosis (NCP/PES) to the note without memorizing the format.</p>
          <ol class="mb-3" style="line-height:1.8;">
            <li>In the <b>Diagnoses</b> card, click <b>Insert NCP/PES diagnosis</b>.</li>
            <li>Pick the <b>disease / case</b> (e.g. Obesity/MASLD, Type 2 Diabetes, CKD…).</li>
            <li>Check which parts to include: <b>PES statement</b> (Problem / related to / as evidenced by), <b>Intervention</b>, <b>Monitoring</b>.</li>
            <li>Check the <b>Preview</b>.</li>
            <li>Click <b>Insert into note</b> — the text drops into the report.</li>
            <li><b>Edit it in the note</b>: adjust the numbers and add the patient's details.</li>
            <li><b>Save the visit</b> as usual. The diagnosis stays in the patient's record.</li>
          </ol>
          <div class="alert alert-info py-2 mb-2"><b>ICD-10:</b> above, you can also search and <b>Add</b> one or more ICD-10 codes to the patient.</div>
          <div class="text-muted small"><b>Admin:</b> to add more diseases to the library, go to menu → <b>NCP/PES Diagnoses</b>.</div>
        <?php else: ?>
          <p class="text-muted">Añade un diagnóstico nutricional (NCP/PES) a la nota sin tener que memorizar el formato.</p>
          <ol class="mb-3" style="line-height:1.8;">
            <li>En la tarjeta de <b>Diagnósticos</b>, pulsa <b>Insertar diagnóstico NCP/PES</b>.</li>
            <li>Elige la <b>enfermedad / caso</b> (ej. Obesidad/MASLD, Diabetes tipo 2, ERC…).</li>
            <li>Marca qué partes incluir: <b>Enunciado PES</b> (Problema / relacionado con / evidenciado por), <b>Intervención</b>, <b>Monitoreo</b>.</li>
            <li>Revisa la <b>Vista previa</b>.</li>
            <li>Pulsa <b>Insertar en la nota</b> — el texto entra en el informe.</li>
            <li><b>Edítalo en la nota</b>: ajusta las cifras y agrega los datos del paciente.</li>
            <li><b>Guarda la atención</b> como siempre. El diagnóstico queda en la información del paciente.</li>
          </ol>
          <div class="alert alert-info py-2 mb-2"><b>ICD-10:</b> arriba también puedes buscar y <b>Añadir</b> uno o varios códigos ICD-10 al paciente.</div>
          <div class="text-muted small"><b>Admin:</b> para agregar más enfermedades a la biblioteca, ve al menú → <b>Diagnósticos NCP/PES</b>.</div>
        <?php endif; ?>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php te('common.close'); ?></button>
      </div>
    </div>
  </div>
</div>

<!-- ── MODAL: ¿Cómo atender una cita? (guía para doctores) ──────────── -->
<div class="modal fade" id="modalAyudaAtencion" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header bg-info text-white">
        <h5 class="modal-title"><i class="bi bi-clipboard2-pulse me-2"></i><?php te('help.attendTitle'); ?></h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <?php if (current_lang() === 'en'): ?>
          <ol style="line-height:1.9;">
            <li><b>Weight &amp; height →</b> type them and the <b>BMI is calculated automatically</b>. You can switch units (kg/lbs, cm/m or ft+in). The patient's <b>previous weight/height</b> shows in the header.</li>
            <li><b>Previous note →</b> for follow-ups the <b>last visit's note is pre-loaded</b> so you only edit what changed.</li>
            <li><b>ICD-10 diagnoses →</b> search a code or description and press <b>Add</b>; add as many as needed. They stay in the patient's record.</li>
            <li><b>NCP/PES diagnosis →</b> click <b>Insert NCP/PES diagnosis</b>, pick the case, and it drops the ready-made statement into the note.</li>
            <li><b>Nutrition Calculator →</b> opens with the patient's data already filled. It computes <b>BMR, TEE, ideal &amp; adjusted weight, BMI, fluids (Holliday-Segar)</b>; in <b>Pediatric</b> mode: <b>EER, protein, fluids, fiber</b>; plus <b>heart-rate zones</b>, <b>muscle gain</b>, and a <b>manual per-kg</b> box. Press <b>Insert into report</b> on any card to drop it into the note.</li>
            <li><b>Report templates →</b> load a template; auto fields like <code>{{fecha_actual}}</code>, <code>{{paciente_dob}}</code>, <code>{{firma_nombre}}</code> fill in by themselves (dates in month/day/year).</li>
            <li><b>Finish →</b> <b>Save &amp; Finish Consultation</b> stores the note and marks the visit attended. <b>Preview &amp; Print</b> prints it.</li>
          </ol>
          <div class="alert alert-info py-2 mb-0"><b>Tip:</b> "Insert into report" always adds the block to the <b>end</b> of the note — you can then move or edit it.</div>
        <?php else: ?>
          <ol style="line-height:1.9;">
            <li><b>Peso y estatura →</b> escríbelos y el <b>IMC se calcula solo</b>. Puedes cambiar las unidades (kg/lbs, cm/m o pies+pulgadas). El <b>peso/talla anterior</b> del paciente aparece en el encabezado.</li>
            <li><b>Nota anterior →</b> en los seguimientos se <b>precarga la nota de la visita anterior</b>; solo editas lo que cambió.</li>
            <li><b>Diagnósticos ICD-10 →</b> busca un código o descripción y pulsa <b>Añadir</b>; agrega los que necesites. Quedan en la ficha del paciente.</li>
            <li><b>Diagnóstico NCP/PES →</b> pulsa <b>Insertar diagnóstico NCP/PES</b>, elige el caso y coloca el enunciado ya redactado en la nota.</li>
            <li><b>Calculadora nutricional →</b> abre con los datos del paciente ya cargados. Calcula <b>TMB (BMR), GET (TEE), peso ideal y ajustado, IMC, líquidos (Holliday-Segar)</b>; en modo <b>Pediátrico</b>: <b>EER, proteínas, líquidos, fibra</b>; además <b>zonas de frecuencia cardíaca</b>, <b>aumento muscular</b> y un cuadro <b>manual por kg</b>. Pulsa <b>Insertar en el informe</b> en cualquier tarjeta para pasarlo a la nota.</li>
            <li><b>Plantillas de informe →</b> carga una plantilla; los campos automáticos como <code>{{fecha_actual}}</code>, <code>{{paciente_dob}}</code>, <code>{{firma_nombre}}</code> se llenan solos (fechas en mes/día/año).</li>
            <li><b>Terminar →</b> <b>Guardar y finalizar</b> guarda la nota y marca la cita como atendida. <b>Vista previa e imprimir</b> la imprime.</li>
          </ol>
          <div class="alert alert-info py-2 mb-0"><b>Tip:</b> "Insertar en el informe" siempre agrega el bloque al <b>final</b> de la nota — después puedes moverlo o editarlo.</div>
        <?php endif; ?>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php te('common.close'); ?></button>
      </div>
    </div>
  </div>
</div>
<script>(function(){var m=document.getElementById('modalAyudaAtencion');if(m&&m.parentNode!==document.body)document.body.appendChild(m);})();</script>

<?php if (!empty($ncpDiag)): ?>
<!-- ── MODAL: Insertar diagnóstico NCP/PES ─────────────────────────── -->
<div class="modal fade" id="modalNcp" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-clipboard2-pulse me-2"></i><?php te('att.ncp.modalTitle'); ?></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <label class="form-label small fw-semibold"><?php te('att.ncp.select'); ?></label>
        <select id="ncpSelect" class="form-select mb-3" onchange="ncpPreview()">
          <option value=""><?php te('att.ncp.selectPh'); ?></option>
          <?php foreach ($ncpDiag as $n): ?>
          <option value="<?php echo (int)$n['id']; ?>"><?php echo h($n['enfermedad'].($n['codigo']?' ('.$n['codigo'].')':'')); ?></option>
          <?php endforeach; ?>
        </select>
        <div class="d-flex flex-wrap gap-3 mb-3">
          <div class="form-check"><input class="form-check-input" type="checkbox" id="ncpPES" checked onchange="ncpPreview()"><label class="form-check-label" for="ncpPES"><?php te('att.ncp.partPES'); ?></label></div>
          <div class="form-check"><input class="form-check-input" type="checkbox" id="ncpInterv" onchange="ncpPreview()"><label class="form-check-label" for="ncpInterv"><?php te('att.ncp.partInterv'); ?></label></div>
          <div class="form-check"><input class="form-check-input" type="checkbox" id="ncpMonit" onchange="ncpPreview()"><label class="form-check-label" for="ncpMonit"><?php te('att.ncp.partMonit'); ?></label></div>
        </div>
        <label class="form-label small fw-semibold"><?php te('att.ncp.preview'); ?></label>
        <div id="ncpPreview" class="border rounded p-2 bg-light" style="min-height:80px;"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php te('common.cancel'); ?></button>
        <button type="button" class="btn btn-success" onclick="insertarNcp()"><i class="bi bi-check-lg"></i> <?php te('att.ncp.doInsert'); ?></button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/summernote@0.8.18/dist/summernote-lite.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
<script type="text/javascript" src="./assets/scripts/main.js"></script>
<script src="js/who_growth.js?v=<?php echo @filemtime(__DIR__.'/js/who_growth.js'); ?>"></script>
<script src="js/cdc_growth.js"></script>
<script src="js/nutri_calc.js?v=<?php echo @filemtime(__DIR__.'/js/nutri_calc.js'); ?>"></script>
<script src="js/nutri_calc_ui.js?v=<?php echo @filemtime(__DIR__.'/js/nutri_calc_ui.js'); ?>"></script>
<script>
// ── DIAGNÓSTICOS ICD-10 (asignar/quitar en la consulta) ──────────────
$(function(){
    if (!document.getElementById('icd10Select')) return; // migración no ejecutada
    $('#icd10Select').select2({
        placeholder: ATT.icd10.searchPh,
        allowClear: true,
        width: '100%',
        language: { noResults: function(){ return ATT.icd10.noResults; } }
    });
    renderIcd10Chips(<?php echo json_encode($icd10Paciente); ?>);
});

function renderIcd10Chips(list){
    var $c = $('#icd10Chips'); if(!$c.length) return; $c.empty();
    if (!list || !list.length){ $c.append($('<span class="text-muted small"></span>').text(ATT.icd10.none)); return; }
    list.forEach(function(it){
        var chip = $('<span class="icd10-chip"></span>');
        chip.append($('<span class="code"></span>').text(it.codigo));
        chip.append(document.createTextNode(' ' + (it.descripcion || '')));
        var btn = $('<button type="button">&times;</button>').attr('title', ATT.icd10.remove);
        btn.on('click', function(){ eliminarIcd10(it.id); });
        chip.append(btn);
        $c.append(chip);
    });
}

function agregarIcd10(){
    var id = parseInt($('#icd10Select').val() || '0', 10);
    if (!id) return;
    $.post('paciente_icd10.php', { accion:'agregar', idPaciente: DATOS_CITA.idPaciente, idIcd10: id }, function(res){
        if (res && res.ok){ renderIcd10Chips(res.lista); $('#icd10Select').val('').trigger('change'); }
        else { alert(ATT.icd10.saveError + (res && res.error ? res.error : '')); }
    }, 'json').fail(function(){ alert(ATT.icd10.connError); });
}

function eliminarIcd10(id){
    if (!confirm(ATT.icd10.confirmDel)) return;
    $.post('paciente_icd10.php', { accion:'eliminar', idPaciente: DATOS_CITA.idPaciente, idIcd10: id }, function(res){
        if (res && res.ok){ renderIcd10Chips(res.lista); }
        else { alert(ATT.icd10.saveError + (res && res.error ? res.error : '')); }
    }, 'json').fail(function(){ alert(ATT.icd10.connError); });
}

// ── DIAGNÓSTICOS NCP/PES (insertar en la nota) ───────────────────────
var NCP_LIST = <?php echo json_encode($ncpDiag); ?>;
var NCP_DATA = {}; NCP_LIST.forEach(function(n){ NCP_DATA[n.id] = n; });
function ncpEsc(s){ return (s==null?'':String(s)).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
function ncpBuildHtml(){
    var sel = document.getElementById('ncpSelect'); if(!sel) return '';
    var n = NCP_DATA[sel.value]; if(!n) return '';
    var html = '';
    if (document.getElementById('ncpPES').checked){
        var titulo = ATT.ncp.heading + ' — ' + n.enfermedad + (n.codigo ? ' ('+n.codigo+')' : '');
        html += '<p><strong>'+ncpEsc(titulo)+'</strong></p><ul>';
        if(n.problema)  html += '<li><strong>P:</strong> '+ncpEsc(n.problema)+'</li>';
        if(n.etiologia) html += '<li><strong>E:</strong> '+ncpEsc(n.etiologia)+'</li>';
        if(n.signos)    html += '<li><strong>S:</strong> '+ncpEsc(n.signos)+'</li>';
        html += '</ul>';
    }
    if (document.getElementById('ncpInterv').checked && n.intervencion)
        html += '<p><strong>'+ncpEsc(ATT.ncp.intervLabel)+':</strong> '+ncpEsc(n.intervencion)+'</p>';
    if (document.getElementById('ncpMonit').checked && n.monitoreo)
        html += '<p><strong>'+ncpEsc(ATT.ncp.monitLabel)+':</strong> '+ncpEsc(n.monitoreo)+'</p>';
    return html;
}
function ncpPreview(){ var p=document.getElementById('ncpPreview'); if(p) p.innerHTML = ncpBuildHtml() || '<span class="text-muted small">—</span>'; }

// ── Insertar la gráfica de evolución de peso/IMC en el informe (como imagen) ──
var _chartEvolucion = null;
// Datos incrustados en la página (sin depender de una petición aparte).
var EVOL_PESO = {
    labels: <?php echo json_encode($evolLabels); ?>,
    pesos:  <?php echo json_encode($evolPesos); ?>,
    imcs:   <?php echo json_encode($evolImcs); ?>
};
// Histórico de signos/laboratorio del paciente (glucosa, presión, lípidos).
var EVOL_SIGNOS = <?php echo json_encode($evSig); ?>;
// Definición de cada gráfico de signos: qué columnas, color, eje y unidad.
var SG_DEF = {
    glucosa: { titulo: <?php echo json_encode(current_lang()==='en'?'Glucose / HbA1c evolution':'Evolución de glucosa / HbA1c'); ?>, metr: [
        { col:'glucosa', label: <?php echo json_encode(current_lang()==='en'?'Glucose (mg/dL)':'Glucosa (mg/dL)'); ?>, color:'#d9534f', axis:'y1', unit:'mg/dL' },
        { col:'hba1c',   label:'HbA1c (%)', color:'#6f42c1', axis:'y2', unit:'%' } ]},
    presion: { titulo: <?php echo json_encode(current_lang()==='en'?'Blood pressure evolution':'Evolución de presión arterial'); ?>, metr: [
        { col:'pa_sistolica',  label: <?php echo json_encode(current_lang()==='en'?'Systolic (mmHg)':'Sistólica (mmHg)'); ?>, color:'#d9534f', axis:'y1', unit:'mmHg' },
        { col:'pa_diastolica', label: <?php echo json_encode(current_lang()==='en'?'Diastolic (mmHg)':'Diastólica (mmHg)'); ?>, color:'#2f6fb0', axis:'y1', unit:'mmHg' } ]},
    lipidos: { titulo: <?php echo json_encode(current_lang()==='en'?'Lipid profile evolution':'Evolución del perfil lipídico'); ?>, metr: [
        { col:'col_total', label: <?php echo json_encode(current_lang()==='en'?'Total cholesterol':'Colesterol total'); ?>, color:'#d9534f', axis:'y1', unit:'mg/dL' },
        { col:'col_ldl',   label:'LDL', color:'#e0962f', axis:'y1', unit:'mg/dL' },
        { col:'col_hdl',   label:'HDL', color:'#2e9e5b', axis:'y1', unit:'mg/dL' },
        { col:'triglic',   label: <?php echo json_encode(current_lang()==='en'?'Triglycerides':'Triglicéridos'); ?>, color:'#2f6fb0', axis:'y1', unit:'mg/dL' } ]}
};
var SG_TXT = { noData: <?php echo json_encode(current_lang()==='en'?'No values yet to chart. Enter values and finish consultations over time.':'Aún no hay valores para graficar. Ingresa valores y finaliza consultas con el tiempo.'); ?> };
function insertarEvolucionPeso(){
  try {
    (function(){
        var d = EVOL_PESO || {};
        var labels = (d.labels||[]).slice(), pesos = (d.pesos||[]).slice(), imcs = (d.imcs||[]).slice();
        // Incluir el peso/IMC de la consulta ACTUAL (lo que se acaba de ingresar),
        // para que se pueda insertar aunque el paciente aún no tenga histórico.
        var uPeso = ($('input[name="unidadPeso"]:checked').val()) || 'kg';
        var pesoInput = parseFloat((document.getElementById('peso')||{}).value) || 0;
        var pesoKgNow = uPeso === 'lbs' ? pesoInput * 0.453592 : pesoInput;
        var imcNow = parseFloat((document.getElementById('imc')||{}).value) || 0;
        if (pesoKgNow > 0) {
            var h = new Date();
            var hoyLbl = ('0'+(h.getMonth()+1)).slice(-2)+'/'+('0'+h.getDate()).slice(-2)+'/'+h.getFullYear();
            if (labels.length && labels[labels.length-1] === hoyLbl) {
                pesos[pesos.length-1] = Math.round(pesoKgNow*10)/10;
                if (imcNow > 0) imcs[imcs.length-1] = Math.round(imcNow*10)/10;
            } else {
                labels.push(hoyLbl); pesos.push(Math.round(pesoKgNow*10)/10); imcs.push(imcNow>0 ? Math.round(imcNow*10)/10 : null);
            }
        }
        if (labels.length === 0) { alert(ATT.weightChart.noData); return; }

        // La gráfica se genera dentro de un IFRAME AISLADO que carga su propio
        // Chart.js v4 limpio. Así no depende de window.Chart de esta página, que
        // el bundle del tema (assets/scripts/main.js) sobrescribe con su Chart.js v2
        // incompatible (causa del error "reading 'options'"). El iframe es del mismo
        // origen, por lo que podemos leer su imagen (toDataURL) sin problemas.
        _generarGraficaPesoAislada(labels, pesos, imcs, ATT.weightChart.title);
    })();
  } catch (err) {
    alert((ATT.weightChart.error || 'Error') + '\n' + (err && err.message ? err.message : err));
  }
}

// Inserta en la nota la imagen PNG de la gráfica (o avisa y abre la gráfica aparte).
function _insertarImagenGrafica(png, titulo){
    if (!png || png.indexOf('data:image') !== 0) {
        alert(ATT.weightChart.insertError);
        window.open('evolucion_peso.php?idPaciente=' + encodeURIComponent(DATOS_CITA.idPaciente), '_blank');
        return;
    }
    var html = '<div style="text-align:center;margin:8px 0;">'
             + '<img src="'+png+'" style="max-width:100%;height:auto;" alt="'+titulo+'">'
             + '<br><small>'+titulo+'</small></div>';
    var $ed = $('#editorInforme');
    var inserted = false;
    try {
        var cur = $ed.summernote('code') || '';
        $ed.summernote('code', cur + '<p><br></p>' + html);
        inserted = true;
    } catch (e) {
        try { $ed.summernote('focus'); $ed.summernote('pasteHTML', html); inserted = true; } catch (e2) {}
    }
    if (!inserted) {
        alert(ATT.weightChart.insertError);
        window.open('evolucion_peso.php?idPaciente=' + encodeURIComponent(DATOS_CITA.idPaciente), '_blank');
    }
}

// Renderiza la gráfica en un iframe aislado (Chart.js v4 limpio) y devuelve el PNG.
function _generarGraficaPesoAislada(labels, pesos, imcs, titulo){
    // Etiquetas según el idioma del usuario: BMI/Weight en inglés, IMC/Peso en español.
    var datos = { labels: labels, pesos: pesos, imcs: imcs, title: titulo,
        pesoLbl: <?php echo json_encode(current_lang()==='en' ? 'Weight (kg)' : 'Peso (kg)'); ?>,
        imcLbl:  <?php echo json_encode(current_lang()==='en' ? 'BMI' : 'IMC'); ?> };
    var frame = document.createElement('iframe');
    frame.setAttribute('aria-hidden', 'true');
    frame.style.cssText = 'position:fixed;left:-10000px;top:0;width:800px;height:430px;border:0;visibility:hidden;';
    var terminado = false;
    var timer = null;
    function limpiar(){
        try { window.removeEventListener('message', onMsg); } catch(e){}
        try { if (frame.parentNode) frame.parentNode.removeChild(frame); } catch(e){}
        if (timer) { clearTimeout(timer); timer = null; }
    }
    function fallback(){
        if (terminado) return; terminado = true; limpiar();
        _insertarImagenGrafica(null, titulo); // avisa y abre la gráfica aparte
    }
    function onMsg(ev){
        if (!ev.data || ev.data.__wchart !== true) return;
        if (frame.contentWindow && ev.source && ev.source !== frame.contentWindow) return;
        if (terminado) return; terminado = true; limpiar();
        _insertarImagenGrafica(ev.data.png, titulo);
    }
    window.addEventListener('message', onMsg);

    var fuenteChart = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js';
    var srcdoc =
        '<!doctype html><html><head><meta charset="utf-8">'
      + '<scr' + 'ipt src="' + fuenteChart + '"></scr' + 'ipt></head>'
      + '<body style="margin:0"><canvas id="c" width="760" height="380"></canvas>'
      + '<scr' + 'ipt>(function(){'
      +   'var D=' + JSON.stringify(datos).replace(/</g, '\\u003c') + ';'
      +   'function post(p){ try{ parent.postMessage({__wchart:true,png:p},"*"); }catch(e){} }'
      +   'var n=0;'
      +   'function draw(){'
      +     'if(typeof Chart==="undefined"){ if(++n>120){post("");return;} return setTimeout(draw,50); }'
      +     'try{'
      +       'var fondo={id:"fondo",beforeDraw:function(c){var x=c.canvas.getContext("2d");x.save();x.globalCompositeOperation="destination-over";x.fillStyle="#ffffff";x.fillRect(0,0,c.width,c.height);x.restore();}};'
      +       'var ctx=document.getElementById("c").getContext("2d");'
      +       'new Chart(ctx,{type:"line",data:{labels:D.labels,datasets:['
      +         '{label:D.pesoLbl,data:D.pesos,yAxisID:"yPeso",borderColor:"#3d5af1",backgroundColor:"rgba(61,90,241,.12)",tension:.3,spanGaps:true,pointRadius:3,fill:true},'
      +         '{label:D.imcLbl,data:D.imcs,yAxisID:"yImc",borderColor:"#e67e22",backgroundColor:"rgba(230,126,34,.10)",tension:.3,spanGaps:true,pointRadius:3,fill:false}]},'
      +       'options:{responsive:false,animation:false,plugins:{legend:{position:"top"},title:{display:true,text:D.title}},'
      +       'scales:{yPeso:{type:"linear",position:"left",grace:"12%",title:{display:true,text:D.pesoLbl}},yImc:{type:"linear",position:"right",grace:"12%",title:{display:true,text:D.imcLbl},grid:{drawOnChartArea:false}}}},plugins:[fondo]});'
      +       'setTimeout(function(){ try{ post(document.getElementById("c").toDataURL("image/png",1.0)); }catch(e){ post(""); } },80);'
      +     '}catch(e){ post(""); }'
      +   '}'
      +   'draw();'
      + '})();</scr' + 'ipt></body></html>';
    frame.srcdoc = srcdoc;
    document.body.appendChild(frame);
    timer = setTimeout(fallback, 9000); // si el CDN no responde, no quedarse colgado
}

// ── Evolución de signos/laboratorio (glucosa, presión, lípidos) ──────
function _sgNum(id){ var v = parseFloat((document.getElementById(id) || {}).value); return (isFinite(v) && v > 0) ? v : null; }
function _sgHoy(){ var h = new Date(); return ('0'+(h.getMonth()+1)).slice(-2)+'/'+('0'+h.getDate()).slice(-2)+'/'+h.getFullYear(); }
function _sgValoresActuales(){
    return {
        glucosa:_sgNum('sgGlucosa'), hba1c:_sgNum('sgHba1c'),
        pa_sistolica:_sgNum('sgPaSis'), pa_diastolica:_sgNum('sgPaDia'),
        col_total:_sgNum('sgColTotal'), col_ldl:_sgNum('sgColLdl'), col_hdl:_sgNum('sgColHdl'), triglic:_sgNum('sgTriglic')
    };
}
function insertarEvolucionSignos(tipo){
  try {
    var def = SG_DEF[tipo]; if (!def) return;
    var E = EVOL_SIGNOS || { labels: [] };
    var labs = (E.labels || []).slice();
    var data = {};
    def.metr.forEach(function (m) { data[m.col] = (E[m.col] || []).slice(); });
    // Agregar el punto de la consulta ACTUAL (lo que se acaba de ingresar).
    var act = _sgValoresActuales();
    var hayActual = def.metr.some(function (m) { return act[m.col] != null; });
    if (hayActual) {
        var hoy = _sgHoy();
        if (labs.length && labs[labs.length - 1] === hoy) {
            def.metr.forEach(function (m) { if (act[m.col] != null) data[m.col][data[m.col].length - 1] = act[m.col]; });
        } else {
            labs.push(hoy);
            def.metr.forEach(function (m) { data[m.col].push(act[m.col] != null ? act[m.col] : null); });
        }
    }
    // Quedarse solo con las métricas que tienen al menos un valor.
    var activos = def.metr.filter(function (m) { return data[m.col].some(function (v) { return v != null; }); });
    if (activos.length === 0) { alert(SG_TXT.noData); return; }
    var usaY2 = activos.some(function (m) { return m.axis === 'y2'; });
    function unidadEje(ax){ for (var i = 0; i < activos.length; i++) { if (activos[i].axis === ax) return activos[i].unit; } return ''; }
    var scales = { y1: { type:'linear', position:'left', grace:'12%', title:{ display:true, text: unidadEje('y1') } } };
    if (usaY2) scales.y2 = { type:'linear', position:'right', grace:'12%', title:{ display:true, text: unidadEje('y2') }, grid:{ drawOnChartArea:false } };
    var cfg = {
        type:'line',
        data:{ labels: labs, datasets: activos.map(function (m) {
            return { label:m.label, data:data[m.col], yAxisID:m.axis, borderColor:m.color, backgroundColor:m.color+'22', tension:.3, spanGaps:true, pointRadius:3, fill:false };
        })},
        options:{ responsive:false, animation:false, plugins:{ legend:{ position:'top' }, title:{ display:true, text:def.titulo } }, scales: scales }
    };
    _generarGraficaGenericaAislada(cfg, def.titulo);
  } catch (err) {
    alert((ATT.weightChart.error || 'Error') + '\n' + (err && err.message ? err.message : err));
  }
}
// Igual que la gráfica de peso, pero recibe una configuración de Chart.js completa
// (sirve para cualquier gráfico) y la dibuja en un iframe aislado con Chart.js v4.
function _generarGraficaGenericaAislada(config, titulo){
    var frame = document.createElement('iframe');
    frame.setAttribute('aria-hidden', 'true');
    frame.style.cssText = 'position:fixed;left:-10000px;top:0;width:800px;height:430px;border:0;visibility:hidden;';
    var terminado = false, timer = null;
    function limpiar(){ try{window.removeEventListener('message',onMsg);}catch(e){} try{if(frame.parentNode)frame.parentNode.removeChild(frame);}catch(e){} if(timer){clearTimeout(timer);timer=null;} }
    function fallback(){ if(terminado)return; terminado=true; limpiar(); _insertarImagenGrafica(null, titulo); }
    function onMsg(ev){
        if (!ev.data || ev.data.__wchart !== true) return;
        if (frame.contentWindow && ev.source && ev.source !== frame.contentWindow) return;
        if (terminado) return; terminado = true; limpiar();
        _insertarImagenGrafica(ev.data.png, titulo);
    }
    window.addEventListener('message', onMsg);
    var fuenteChart = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js';
    var srcdoc =
        '<!doctype html><html><head><meta charset="utf-8">'
      + '<scr' + 'ipt src="' + fuenteChart + '"></scr' + 'ipt></head>'
      + '<body style="margin:0"><canvas id="c" width="760" height="380"></canvas>'
      + '<scr' + 'ipt>(function(){'
      +   'var CFG=' + JSON.stringify(config).replace(/</g, '\\u003c') + ';'
      +   'function post(p){ try{ parent.postMessage({__wchart:true,png:p},"*"); }catch(e){} }'
      +   'var n=0;'
      +   'function draw(){'
      +     'if(typeof Chart==="undefined"){ if(++n>120){post("");return;} return setTimeout(draw,50); }'
      +     'try{'
      +       'var fondo={id:"fondo",beforeDraw:function(c){var x=c.canvas.getContext("2d");x.save();x.globalCompositeOperation="destination-over";x.fillStyle="#ffffff";x.fillRect(0,0,c.width,c.height);x.restore();}};'
      +       'CFG.plugins=[fondo];'
      +       'var ctx=document.getElementById("c").getContext("2d");'
      +       'new Chart(ctx,CFG);'
      +       'setTimeout(function(){ try{ post(document.getElementById("c").toDataURL("image/png",1.0)); }catch(e){ post(""); } },80);'
      +     '}catch(e){ post(""); }'
      +   '}'
      +   'draw();'
      + '})();</scr' + 'ipt></body></html>';
    frame.srcdoc = srcdoc;
    document.body.appendChild(frame);
    timer = setTimeout(fallback, 9000);
}
function insertarNcp(){
    var html = ncpBuildHtml(); if(!html) return;
    var el = document.getElementById('modalNcp');
    var m = el ? bootstrap.Modal.getInstance(el) : null; if(m) m.hide();
    var $ed = $('#editorInforme');
    try {
        var cur = $ed.summernote('code') || '';
        $ed.summernote('code', cur + '<p><br></p>' + html);
        $ed.summernote('focus');
    } catch (e) {
        try { $ed.summernote('focus'); $ed.summernote('pasteHTML', html); } catch (e2) {}
    }
}
</script>
<script>

// ── INICIALIZAR EDITOR ───────────────────────────────────────────────
$(document).ready(function(){
    $('#editorInforme').summernote({
        placeholder: ATT.editorPlaceholder,
        tabsize: 2,
        height: 520,
        lang: ATT.snLang,
        toolbar: [
            ['style',  ['style']],
            ['font',   ['bold','underline','clear']],
            ['color',  ['color']],
            ['para',   ['ul','ol','paragraph']],
            ['table',  ['table']],
            ['insert', ['link','picture']],
            ['view',   ['fullscreen','codeview','help']]
        ]
    });

    // Precarga de contenido del informe:
    //  1) Si esta cita ya tiene nota guardada → cargarla (reabrir/editar atención).
    //  2) Si no, y el paciente tiene una consulta anterior → precargarla (follow-up).
    var actual = (DATOS_CITA.informeActual || '').trim();
    var previa = (DATOS_CITA.prevInforme   || '').trim();
    if (actual !== '') {
        $('#editorInforme').summernote('code', DATOS_CITA.informeActual);
    } else if (previa !== '') {
        $('#editorInforme').summernote('code', DATOS_CITA.prevInforme);
        var txt = ATT.prev.loadedMsg
            .replace('%d', DATOS_CITA.prevFecha || '')
            .replace('%t', DATOS_CITA.prevTipo || '');
        $('#avisoPrevioTxt').text(txt);
        $('#avisoPrevio').removeClass('d-none').addClass('d-flex');
    }
    // El botón para (re)cargar la consulta anterior sólo si existe una.
    if (previa !== '') $('#btnCargarPrevia').removeClass('d-none');

    // ── AUTOGUARDADO LOCAL (borrador) ────────────────────────────────
    // Si existe un borrador local para esta cita y difiere de lo cargado,
    // se restaura automáticamente (recupera lo que la Dra. estaba escribiendo
    // aunque se haya cerrado la sesión o la página).
    // Elegir el borrador MÁS RECIENTE entre el del servidor y el local.
    try {
        var mejor = null;
        if (window.SRV_DRAFT && SRV_DRAFT.html && SRV_DRAFT.ts) mejor = { html: SRV_DRAFT.html, ts: SRV_DRAFT.ts };
        try {
            var raw = localStorage.getItem(_draftKey);
            if (raw) { var dl = JSON.parse(raw); if (dl && dl.html && (!mejor || (dl.ts || 0) > mejor.ts)) mejor = { html: dl.html, ts: dl.ts }; }
        } catch (e) {}
        if (mejor) {
            var cargado  = ($('#editorInforme').summernote('code') || '').replace(/\s+/g, '');
            var borrador = (mejor.html || '').replace(/\s+/g, '');
            var borradorTxt = (mejor.html || '').replace(/<[^>]*>/g, '').trim();
            if (borradorTxt.length > 0 && borrador !== cargado) {
                $('#editorInforme').summernote('code', mejor.html);
                $('#avisoBorradorTxt').text((ATT.draft.restored || '').replace('%t', _fmtHoraBorrador(mejor.ts)));
                document.getElementById('btnDescartarBorradorTxt').textContent = ATT.draft.discard || '';
                $('#avisoBorrador').removeClass('d-none').addClass('d-flex');
            }
        }
    } catch (e) {}

    // Guardar el borrador al escribir. El respaldo LOCAL (navegador) es rápido y
    // no toca la red. El guardado en SERVIDOR es MUCHO menos frecuente y solo
    // cuando de verdad cambió el texto, para que el cortafuegos del hosting
    // (cPGuard) no confunda el autoguardado con tráfico de bot y lo bloquee.
    $('#editorInforme').on('summernote.change', function () {
        clearTimeout(_draftTimer);
        _draftTimer = setTimeout(_guardarBorrador, 1200);                 // local (rápido)
        clearTimeout(_draftTimerSrv);
        _draftTimerSrv = setTimeout(function () { _guardarBorradorServidor(false); }, 15000); // servidor (tras ~15 s sin escribir)
    });
    // Red de seguridad poco frecuente (solo guarda si hubo cambios).
    setInterval(function () { _guardarBorrador(); _guardarBorradorServidor(false); }, 60000);
    // Keep-alive de sesión (cada 10 min): mantiene viva la sesión en consultas
    // largas aunque no se escriba. Es 1 petición cada 10 min, nada "de bot".
    setInterval(function () {
        $.post('borrador_atencion.php', { accion: 'ping' }, null, 'json')
            .done(function (res) { if (res && res.ok === false) _indicadorBorrador('error', 'SIN_SESION'); });
    }, 600000);
    window.addEventListener('beforeunload', function () { _guardarBorrador(); _guardarBorradorServidor(true); });
    // iOS/Safari: en segundo plano el temporizador se congela y 'beforeunload' no
    // es confiable en móvil. Guardar también cuando la pestaña se oculta o se
    // descarga — se dispara justo cuando la Dra. cambia de app/pestaña.
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') { _guardarBorrador(); _guardarBorradorServidor(true); }
    });
    window.addEventListener('pagehide', function () { _guardarBorrador(); _guardarBorradorServidor(true); });
});

// ── Helpers de autoguardado local (borrador de la nota) ──────────────
var _draftKey      = 'att_draft_' + DATOS_CITA.idCita;
var _draftTimer    = null;   // rebote guardado local
var _draftTimerSrv = null;   // rebote guardado en servidor
var _ultimoGuardadoSrv = null; // último contenido enviado al servidor (evita POSTs repetidos)
var _DRAFT_TXT = {
    savingSrv: <?php echo json_encode(current_lang()==='en' ? 'Saving…' : 'Guardando…'); ?>,
    savedSrv:  <?php echo json_encode(current_lang()==='en' ? 'Draft saved on server at %t' : 'Borrador guardado en el servidor a las %t'); ?>,
    errSrv:    <?php echo json_encode(current_lang()==='en' ? 'Could not save on the server — press "Save draft"' : 'No se pudo guardar en el servidor — pulsa "Guardar borrador"'); ?>,
    errSesion: <?php echo json_encode(current_lang()==='en' ? 'Your session expired — log in again (your text is kept on this device)' : 'Tu sesión expiró — vuelve a iniciar sesión (tu texto queda en este dispositivo)'); ?>,
    errOcupada:<?php echo json_encode(current_lang()==='en' ? 'Server busy right now — it will retry; or press "Save draft"' : 'Servidor ocupado en este momento — reintentará; o pulsa "Guardar borrador"'); ?>,
    errWaf:    <?php echo json_encode(current_lang()==='en' ? 'The host firewall blocked the save. Your text is kept on this device. Try "Save draft" again in a few seconds (or use the computer).' : 'El cortafuegos del hosting bloqueó el guardado. Tu texto queda en este equipo. Intenta "Guardar borrador" otra vez en unos segundos (o usa la computadora).'); ?>,
    okAlert:   <?php echo json_encode(current_lang()==='en' ? 'Draft saved on the server ✓ (%t)' : 'Borrador guardado en el servidor ✓ (%t)'); ?>,
    errAlert:  <?php echo json_encode(current_lang()==='en' ? 'Could not save the draft on the server. Check your connection and try again.' : 'No se pudo guardar el borrador en el servidor. Revisa tu conexión e inténtalo de nuevo.'); ?>
};
function _fmtHoraBorrador(ts) {
    try { return new Date(ts).toLocaleTimeString(); } catch (e) { return ''; }
}
// Indicador honesto: refleja el guardado EN EL SERVIDOR (ok / guardando / error).
function _indicadorBorrador(estado, tsOrTxt) {
    var box = document.getElementById('draftStatus');
    var txt = document.getElementById('draftStatusTxt');
    if (!box || !txt) return;
    box.classList.remove('d-none');
    if (estado === 'ok') {
        txt.textContent = _DRAFT_TXT.savedSrv.replace('%t', _fmtHoraBorrador(tsOrTxt || Date.now()));
        box.classList.remove('text-danger'); box.classList.add('text-muted');
    } else if (estado === 'saving') {
        txt.textContent = _DRAFT_TXT.savingSrv;
        box.classList.remove('text-danger'); box.classList.add('text-muted');
    } else { // error
        var motivo = (typeof tsOrTxt === 'string') ? tsOrTxt : '';
        if (motivo === 'SIN_SESION')      txt.textContent = _DRAFT_TXT.errSesion;
        else if (motivo === 'DB_OCUPADA') txt.textContent = _DRAFT_TXT.errOcupada;
        else if (motivo === 'WAF')        txt.textContent = _DRAFT_TXT.errWaf;
        else                              txt.textContent = _DRAFT_TXT.errSrv;
        box.classList.remove('text-muted'); box.classList.add('text-danger');
    }
}
// Detecta si la respuesta fue el reto del cortafuegos del hosting (cPGuard)
// en lugar de nuestro JSON: así podemos explicar el bloqueo en vez de un error vago.
function _esRespuestaWaf(xhr) {
    try {
        var t = (xhr && xhr.responseText) ? String(xhr.responseText) : '';
        return /cpguard|verify you are human|unusual traffic|human verification/i.test(t);
    } catch (e) { return false; }
}
// Guarda SOLO en el navegador (respaldo instantáneo). No toca el indicador:
// el indicador lo maneja el guardado en servidor (para no engañar).
function _guardarBorrador() {
    try {
        var html = $('#editorInforme').summernote('code') || '';
        if (html.replace(/<[^>]*>/g, '').trim().length === 0) return;   // no guardar vacío
        localStorage.setItem(_draftKey, JSON.stringify({ html: html, ts: Date.now() }));
    } catch (e) {}
}
// Guarda el borrador EN EL SERVIDOR (sobrevive al cierre de sesión y a cambiar
// de dispositivo). viaBeacon=true al salir/ocultar la página (no da respuesta).
function _guardarBorradorServidor(viaBeacon, forzar) {
    try {
        var html = $('#editorInforme').summernote('code') || '';
        if (html.replace(/<[^>]*>/g, '').trim().length === 0) return;
        // No reenviar si no cambió desde el último guardado en servidor: así el
        // autoguardado solo manda datos cuando de verdad hay cambios (muchas
        // menos peticiones → el cortafuegos del hosting no lo toma por un bot).
        if (!forzar && html === _ultimoGuardadoSrv) return;
        if (viaBeacon && navigator.sendBeacon) {
            var params = 'accion=guardar&idCita=' + encodeURIComponent(DATOS_CITA.idCita)
                       + '&idPaciente=' + encodeURIComponent(DATOS_CITA.idPaciente)
                       + '&informe=' + encodeURIComponent(html);
            navigator.sendBeacon('borrador_atencion.php', new Blob([params], { type: 'application/x-www-form-urlencoded' }));
            _ultimoGuardadoSrv = html; // optimista: el beacon no devuelve respuesta
        } else {
            $.post('borrador_atencion.php', { accion: 'guardar', idCita: DATOS_CITA.idCita, idPaciente: DATOS_CITA.idPaciente, informe: html }, null, 'json')
                .done(function (res) {
                    if (res && res.ok) { _ultimoGuardadoSrv = html; _indicadorBorrador('ok'); }
                    else { _indicadorBorrador('error', (res && res.error) || ''); }
                })
                .fail(function (xhr) { _indicadorBorrador('error', _esRespuestaWaf(xhr) ? 'WAF' : ''); });
        }
    } catch (e) { _indicadorBorrador('error'); }
}
// Botón manual "Guardar borrador": guarda en el servidor de inmediato y avisa.
function guardarBorradorManual() {
    _guardarBorrador();                 // respaldo local
    _indicadorBorrador('saving');
    try {
        var html = $('#editorInforme').summernote('code') || '';
        $.post('borrador_atencion.php', {
            accion: 'guardar',
            idCita: DATOS_CITA.idCita,
            idPaciente: DATOS_CITA.idPaciente,
            informe: html
        }, null, 'json')
        .done(function (res) {
            if (res && res.ok) {
                _ultimoGuardadoSrv = html;
                _indicadorBorrador('ok');
                alert(_DRAFT_TXT.okAlert.replace('%t', _fmtHoraBorrador(Date.now())));
            } else {
                _indicadorBorrador('error', (res && res.error) || '');
                alert(_DRAFT_TXT.errAlert);
            }
        })
        .fail(function (xhr) {
            if (_esRespuestaWaf(xhr)) { _indicadorBorrador('error', 'WAF'); alert(_DRAFT_TXT.errWaf); }
            else { _indicadorBorrador('error'); alert(_DRAFT_TXT.errAlert); }
        });
    } catch (e) {
        _indicadorBorrador('error');
        alert(_DRAFT_TXT.errAlert);
    }
}
function descartarBorrador() {
    try { localStorage.removeItem(_draftKey); } catch (e) {}
    try { $.post('borrador_atencion.php', { accion: 'descartar', idCita: DATOS_CITA.idCita }); } catch (e) {}
    var b = document.getElementById('avisoBorrador');
    if (b) { b.classList.add('d-none'); b.classList.remove('d-flex'); }
}
function _limpiarBorrador() {
    try { localStorage.removeItem(_draftKey); } catch (e) {}
    try { $.post('borrador_atencion.php', { accion: 'descartar', idCita: DATOS_CITA.idCita }); } catch (e) {}
}

// Carga (o recarga) la nota de la consulta anterior en el editor.
function cargarConsultaAnterior(){
    var previa = (DATOS_CITA.prevInforme || '').trim();
    if (previa === '') return;
    var actual = ($('#editorInforme').summernote('code') || '').replace(/<[^>]*>/g,'').trim();
    if (actual !== '' && !confirm(ATT.prev.confirmReplace)) return;
    $('#editorInforme').summernote('code', DATOS_CITA.prevInforme);
}

// Vacía el editor para empezar la nota desde cero.
function empezarEnBlanco(){
    if (!confirm(ATT.prev.confirmBlank)) return;
    $('#editorInforme').summernote('code', '');
    $('#avisoPrevio').addClass('d-none').removeClass('d-flex');
}

// ── CALCULAR IMC ─────────────────────────────────────────────────────
// Edad del paciente en meses (a partir del DOB); null si no hay fecha válida.
function edadPacienteMeses(){
    var dobStr = DATOS_CITA.pacienteDOB || '';
    if (!/^\d{4}-\d{2}-\d{2}/.test(dobStr)) return null;
    var dob = new Date(dobStr + 'T00:00:00');
    if (isNaN(dob)) return null;
    var hoy = new Date();
    var meses = (hoy.getFullYear() - dob.getFullYear()) * 12 + (hoy.getMonth() - dob.getMonth());
    if (hoy.getDate() < dob.getDate()) meses -= 1;
    return meses;
}

// Última tabla pediátrica generada (para poder insertarla en el informe).
var _pedTablaHtml = null;

function renderPediatricAssessment(sexIdx, meses, pesoKg, tallaCm) {
    var wrap = document.getElementById('pedAssess');
    var body = document.getElementById('pedTableWrap');
    if (!wrap || !body) return;
    if (!window.WHO_GROWTH || meses == null || meses < 24 || meses > 228 || !(sexIdx === 0 || sexIdx === 1) || !(pesoKg > 0) || !(tallaCm > 0)) {
        wrap.classList.add('d-none');
        _pedTablaHtml = null;
        return;
    }
    var lang = (document.documentElement.lang || 'es').toLowerCase().slice(0, 2);
    var r = WHO_GROWTH.buildTable(sexIdx, meses, pesoKg, tallaCm, lang);
    if (!r || !r.html) { wrap.classList.add('d-none'); _pedTablaHtml = null; return; }
    body.innerHTML = r.html;
    _pedTablaHtml = r.html;
    wrap.classList.remove('d-none');
}

function insertarTablaPediatrica() {
    if (!_pedTablaHtml) return;
    var $ed = $('#editorInforme');
    if ($ed.length && $ed.summernote) {
        $ed.summernote('pasteHTML', '<div>' + _pedTablaHtml + '<br></div>');
        alert(ATT.ped.inserted);
    }
}

// ── Talla: helpers centralizados (soportan cm / m / ft+in) ───────────
function getTallaCm(){
    const u = $('input[name="unidadTalla"]:checked').val();
    if (u === 'ftin') {
        const ft   = parseFloat($('#tallaFt').val()) || 0;
        const inch = parseFloat($('#tallaIn').val()) || 0;
        return (ft * 12 + inch) * 2.54;
    }
    const v = parseFloat($('#talla').val()) || 0;
    return u === 'm' ? v * 100 : v;   // cm
}
function getTallaDisplay(){
    const u = $('input[name="unidadTalla"]:checked').val();
    if (u === 'ftin') {
        const ft   = parseFloat($('#tallaFt').val()) || 0;
        const inch = parseFloat($('#tallaIn').val()) || 0;
        if (!ft && !inch) return { text: '---', unit: '' };
        return { text: ft + "' " + inch + '"', unit: '' };
    }
    return { text: ($('#talla').val() || '---'), unit: u };
}
// Muestra/oculta los inputs según la unidad elegida
function toggleTallaUnidad(){
    const u = $('input[name="unidadTalla"]:checked').val();
    if (u === 'ftin') {
        document.getElementById('talla').style.display = 'none';
        document.getElementById('grpFtIn').style.setProperty('display','flex','important');
    } else {
        document.getElementById('talla').style.display = '';
        document.getElementById('grpFtIn').style.setProperty('display','none','important');
    }
    calcularIMC();
}

function calcularIMC(){
    const pesoInput  = parseFloat($('#peso').val());
    const uPeso  = $('input[name="unidadPeso"]:checked').val();
    const uTalla = $('input[name="unidadTalla"]:checked').val();
    const tallaCmVal = getTallaCm();

    var meses = edadPacienteMeses();
    var sexIdx = (typeof DATOS_CITA.pacienteSexIdx === 'number') ? DATOS_CITA.pacienteSexIdx : -1;

    if(!pesoInput || !tallaCmVal) { renderPediatricAssessment(sexIdx, meses, 0, 0); return; }
    const pesoKg  = uPeso  === 'lbs' ? pesoInput  * 0.453592 : pesoInput;
    const tallaM  = tallaCmVal / 100;
    const tallaCm = tallaCmVal;
    const imcNum  = pesoKg / (tallaM * tallaM);
    const imc     = imcNum.toFixed(2);
    $('#imc').val(imc);
    const est = $('#estado_imc');

    // Pediátrico (2-19 años): actualiza tarjeta con tabla PediTools-style + insignia.
    if (window.WHO_GROWTH && meses !== null && meses >= 24 && meses <= 228 && (sexIdx === 0 || sexIdx === 1)) {
        renderPediatricAssessment(sexIdx, meses, pesoKg, tallaCm);
        var r = WHO_BMI.classify(sexIdx, meses, imcNum);
        if (r) {
            // Regla adicional (AAP/CDC): IMC >= 35 kg/m² siempre es obesidad severa.
            if (imcNum >= 35 && r.key !== 'severeObesity') {
                r.key = 'severeObesity'; r.label = 'Severe obesity'; r.badgeClass = 'bg-dark';
            }
            var label = ATT.imc[r.key] || r.label;
            est.text(label).attr('class', 'badge p-2 d-block fs-6 ' + r.badgeClass)
               .attr('title', 'z=' + r.z.toFixed(2) + '  ·  P' + r.percentile.toFixed(1) + '  ·  WHO 2-19');
            return;
        }
    }
    // Pediátrico (0-2 años / 0-23 meses): insignia de estado con OMS IMC-para-edad 0-2.
    // La tabla detallada (2-19) no aplica a menores de 2 años; aquí solo se calcula el ESTADO.
    if (window.WHO_BMI && meses !== null && meses >= 0 && meses < 24 && (sexIdx === 0 || sexIdx === 1)) {
        renderPediatricAssessment(sexIdx, meses, 0, 0); // ocultar la tarjeta 2-19
        var r0 = WHO_BMI.classify(sexIdx, meses, imcNum);
        if (r0) {
            if (imcNum >= 35 && r0.key !== 'severeObesity') {
                r0.key = 'severeObesity'; r0.label = 'Severe obesity'; r0.badgeClass = 'bg-dark';
            }
            var label0 = ATT.imc[r0.key] || r0.label;
            est.text(label0).attr('class', 'badge p-2 d-block fs-6 ' + r0.badgeClass)
               .attr('title', 'z=' + r0.z.toFixed(2) + '  ·  P' + r0.percentile.toFixed(1) + '  ·  WHO 0-2');
            return;
        }
    }
    // Adulto: oculta la tarjeta pediátrica
    renderPediatricAssessment(sexIdx, meses, 0, 0);

    // Adulto (>= 20 años) o pediátrico sin datos suficientes: clasificación adulto (OMS).
    est.removeAttr('title');
    if      (imcNum < 18.5) est.text(ATT.underweight).attr('class','badge p-2 d-block fs-6 bg-info');
    else if (imcNum < 25)   est.text(ATT.normal)     .attr('class','badge p-2 d-block fs-6 bg-success');
    else if (imcNum < 30)   est.text(ATT.overweight) .attr('class','badge p-2 d-block fs-6 bg-warning text-dark');
    else                    est.text(ATT.obesity)    .attr('class','badge p-2 d-block fs-6 bg-danger');
}

// Quita anchos/max-width fijos y márgenes-auto de los contenedores
// más externos del HTML de una plantilla, para que ocupe todo el ancho
// del editor en vez de verse encolumnada al centro.
function _expandirAnchoTemplate(html){
    var wrap = document.createElement('div');
    wrap.innerHTML = html;

    function limpiar(el){
        if (!el || !el.style) return;
        if (el.style.maxWidth) el.style.maxWidth = '';
        if (el.style.width && /^\s*\d+(\.\d+)?\s*px\s*$/i.test(el.style.width)) el.style.width = '';
        if (/auto/i.test(el.style.marginLeft) && /auto/i.test(el.style.marginRight)) {
            el.style.marginLeft = '';
            el.style.marginRight = '';
        }
        if (el.getAttribute && el.getAttribute('width') && /^\d+$/.test(el.getAttribute('width'))) {
            el.removeAttribute('width');
        }
    }

    // Nivel raíz y primer nivel (donde suele estar el wrapper max-width)
    Array.prototype.forEach.call(wrap.children, function(child){
        limpiar(child);
        if (child.tagName === 'DIV' || child.tagName === 'SECTION' || child.tagName === 'ARTICLE') {
            Array.prototype.forEach.call(child.children, limpiar);
        }
    });

    // <table> con width fijo → 100 %
    Array.prototype.forEach.call(wrap.querySelectorAll('table'), function(t){
        if (t.getAttribute('width') && /^\d+$/.test(t.getAttribute('width'))) t.removeAttribute('width');
        if (t.style && t.style.width && /^\s*\d+(\.\d+)?\s*px\s*$/i.test(t.style.width)) t.style.width = '100%';
        if (t.style && t.style.maxWidth) t.style.maxWidth = '';
    });

    return wrap.innerHTML;
}

// ── CARGAR PLANTILLA ─────────────────────────────────────────────────
function cargarPlantilla(id){
    if(!id) return;
    const uPeso  = $('input[name="unidadPeso"]:checked').val()  || 'kg';
    const uTalla = $('input[name="unidadTalla"]:checked').val() || 'cm';
    const pesoVal  = $('#peso').val()  || '---';
    const _tallaDisp = getTallaDisplay();
    const tallaVal  = _tallaDisp.text;   // "170.0" (cm/m) o "5' 7\"" (ft/in)
    const tallaUnit = _tallaDisp.unit;   // "cm"/"m" o "" (ft/in ya incluye símbolos)
    const imcVal   = $('#imc').val()   || '---';
    const fechaNacJS = new Date(DATOS_CITA.pacienteDOB + 'T00:00:00');
    const _pad2 = function(n){ return String(n).padStart(2,'0'); };
    const dobFormateada = isNaN(fechaNacJS.getTime()) ? ''
        : (_pad2(fechaNacJS.getMonth()+1) + '/' + _pad2(fechaNacJS.getDate()) + '/' + fechaNacJS.getFullYear());
    // Firma: nombre del profesional + credenciales (NPI, License ID)
    const credsLines = [];
    if (DATOS_CITA.firmaNpi)     credsLines.push('NPI: '        + DATOS_CITA.firmaNpi);
    if (DATOS_CITA.firmaLicense) credsLines.push('License ID: ' + DATOS_CITA.firmaLicense);
    const credsHtml = credsLines.length
        ? credsLines.map(function(l){ return '<span>' + l + '</span>'; }).join('<br>') + '<br>'
        : '';
    const firmaImgHtml = DATOS_CITA.firmaImg
        ? '<img src="' + DATOS_CITA.firmaImg + '" alt="firma" style="max-height:80px;max-width:260px;margin-bottom:4px;"><br>'
        : '';
    const firmaHtml = `<br><br>
        <div style="margin-top:40px;border-top:1px solid #ccc;padding-top:10px;font-family:Arial,sans-serif;">
            ${firmaImgHtml}<strong>${DATOS_CITA.atiendNombre}</strong><br>
            ${credsHtml}
        </div>`;
    // Edad y sexo del paciente para plantillas
    var _meses = edadPacienteMeses();
    var edadStr = '';
    if (_meses !== null && _meses >= 0) {
        var _y = Math.floor(_meses / 12);
        var _m = _meses % 12;
        edadStr = _y + ' año' + (_y === 1 ? '' : 's') + ' y ' + _m + ' mes' + (_m === 1 ? '' : 'es');
    }
    var sexoStr = (DATOS_CITA.pacienteSexIdx === 1) ? 'Femenino' : (DATOS_CITA.pacienteSexIdx === 0 ? 'Masculino' : '');

    $.ajax({
        url: 'get_plantilla_html.php', type: 'GET', data: { id: id },
        success: function(html){
            // ¿La plantilla ya trae su propio bloque de firma?
            // Marcadores: cualquiera de los placeholders de firma o los textos habituales.
            const yaTraeFirma = /\{\{firma_(nombre|credenciales|npi|licencia|imagen)\}\}|Electronically Signed By|Firmado electr[oó]nicamente/i.test(html);
            // Si la plantilla ya trae la firma pero NO tiene {{firma_imagen}}, colocamos
            // la imagen justo antes de {{firma_nombre}} (o de "Electronically Signed By")
            // para que aparezca encima del nombre del profesional.
            if (yaTraeFirma && firmaImgHtml && html.indexOf('{{firma_imagen}}') === -1) {
                if (html.indexOf('{{firma_nombre}}') !== -1) {
                    html = html.replace('{{firma_nombre}}', firmaImgHtml + '{{firma_nombre}}');
                } else {
                    html = html.replace(/(Electronically Signed By|Firmado electr[oó]nicamente por)/i, firmaImgHtml + '$1');
                }
            }
            const vars = {
                '{{fecha_actual}}': DATOS_CITA.fechaHoy,
                '{{fecha_evaluacion}}': DATOS_CITA.fechaHoy,
                '{{fecha_cita}}': DATOS_CITA.fechaCita,
                '{{hora_inicio}}': DATOS_CITA.horaInicio || '',
                '{{hora_fin}}': DATOS_CITA.horaFin || '',
                '{{edad_paciente}}': edadStr,
                '{{sexo_paciente}}': sexoStr,
                '{{paciente_nombre}}': DATOS_CITA.pacienteNombre,
                '{{paciente_dob}}': dobFormateada,
                '{{paciente_email}}': DATOS_CITA.pacienteEmail,
                '{{paciente_telefono}}': DATOS_CITA.pacienteTel,
                '{{paciente_cedula}}': DATOS_CITA.pacienteCedula,
                '{{doctor_nombre}}': DATOS_CITA.docNombre,
                '{{nombre_doctor}}': DATOS_CITA.docNombre,
                '{{apellido_doctor}}': DATOS_CITA.docApellido,
                '{{titulo_doctor}}': ATT.drTitle,
                '{{especialidad}}': DATOS_CITA.docEspecialidad,
                '{{firma_nombre}}': DATOS_CITA.atiendNombre,
                '{{firma_credenciales}}': credsLines.join(' · '),
                '{{firma_npi}}': DATOS_CITA.firmaNpi,
                '{{firma_licencia}}': DATOS_CITA.firmaLicense,
                '{{firma_imagen}}': firmaImgHtml,
                '{{practica_nombre}}': DATOS_CITA.agenciaNombre,
                '{{direccion_1}}': DATOS_CITA.agenciaDirec,
                '{{direccion_2}}': '',
                '{{ciudad}}': DATOS_CITA.agenciaNombre,
                '{{estado}}': '',
                '{{codigo_postal}}': '',
                '{{telefono_clinica}}': DATOS_CITA.agenciaTel,
                '{{tipo_consulta}}': DATOS_CITA.tipoConsulta,
                '{{diagnostico_referencia}}': DATOS_CITA.tipoConsulta,
                '{{peso}}': `${pesoVal} ${uPeso}`,
                '{{talla}}': `${tallaVal} ${tallaUnit}`.trim(),
                '{{imc}}': imcVal,
                '{{antropometria}}': `<?php echo t('att.weight'); ?>: ${pesoVal} ${uPeso}, <?php echo t('att.heightLbl'); ?>: ${tallaVal} ${tallaUnit}, <?php echo t('common.bmi'); ?>: ${imcVal}`,
                '{{bioquimica}}': ATT.ph.biochem,
                '{{hallazgos_fisicos}}': ATT.ph.physical,
                '{{historial_cliente}}': ATT.ph.clientHistory,
                '{{plan_nutricional}}': ATT.ph.nutritionPlan,
                '{{objetivos}}': ATT.ph.objectives,
                '{{recomendaciones}}': ATT.ph.recommendations,
                '{{diagnostico}}': ATT.ph.diagnosis,
                '{{tratamiento}}': ATT.ph.treatment,
                '{{diagnostico_nutricional}}': ATT.ph.nutritionDiagnosis,
                '{{intervencion}}': ATT.ph.intervention,
                '{{monitoreo}}': ATT.ph.monitoring,
                '{{historial_nutricional_seguimiento}}': ATT.ph.nutritionHistory,
                '{{datos_seguimiento}}': `<?php echo t('att.weight'); ?>: ${pesoVal} ${uPeso}, <?php echo t('att.heightLbl'); ?>: ${tallaVal} ${tallaUnit}, <?php echo t('common.bmi'); ?>: ${imcVal}`,
                '{{diagnostico_pes_seguimiento}}': ATT.ph.pesDiagnosis,
                '{{prescripcion_nutricional}}': ATT.ph.prescription,
                '{{plan_accion_seguimiento}}': ATT.ph.actionPlan,
                '{{monitoreo_indicador}}': ATT.ph.indicator,
                '{{monitoreo_meta}}': ATT.ph.goal,
                '{{monitoreo_progreso}}': ATT.ph.progress,
                '{{req_energia}}': '---',
                '{{ingesta_energia}}': '---',
                '{{req_proteina}}': '---',
                '{{ingesta_proteina}}': '---',
                '{{req_fluidos}}': '---',
                '{{ingesta_fluidos}}': '---',
            };
            for(const [tag, val] of Object.entries(vars)){
                const regex = new RegExp(tag.replace(/[.*+?^${}()|[\]\\]/g,'\\$&'),'g');
                html = html.replace(regex, val);
            }
            // Sólo agregamos el bloque de firma auto-generado si la plantilla NO
            // trae uno propio; en caso contrario ya se sustituyó/insertó dentro
            // del propio texto de la plantilla (ver `yaTraeFirma` arriba).
            if (!yaTraeFirma) {
                html += firmaHtml;
            }

            // Gráficos CDC (Height / Weight / BMI for age) para plantillas pediátricas
            // en pacientes de 2 a 20 años. Se insertan justo antes del bloque de firma.
            var esPediatric = /pediatric|pediátric/i.test(html);
            var pesoKg  = uPeso  === 'lbs' ? (parseFloat(pesoVal)  || 0) * 0.453592 : (parseFloat(pesoVal)  || 0);
            var tallaCm = getTallaCm();
            var imcNum  = (tallaCm > 0) ? (pesoKg / ((tallaCm/100)*(tallaCm/100))) : 0;
            if (esPediatric && window.CDC_GROWTH && _meses !== null && _meses >= 24 && _meses <= 240
                && (DATOS_CITA.pacienteSexIdx === 0 || DATOS_CITA.pacienteSexIdx === 1)) {
                var langChart = ATT.snLang && ATT.snLang.indexOf('es') === 0 ? 'es' : 'en';
                var partes = [
                    CDC_GROWTH.buildSvg({ kind:'stat', sexIdx:DATOS_CITA.pacienteSexIdx, ageMonths:_meses, value: tallaCm > 0 ? tallaCm : null, lang: langChart }),
                    CDC_GROWTH.buildSvg({ kind:'wt',   sexIdx:DATOS_CITA.pacienteSexIdx, ageMonths:_meses, value: pesoKg  > 0 ? pesoKg  : null, lang: langChart }),
                    CDC_GROWTH.buildSvg({ kind:'bmi',  sexIdx:DATOS_CITA.pacienteSexIdx, ageMonths:_meses, value: imcNum  > 0 ? imcNum  : null, lang: langChart })
                ];
                var graficosHtml = '<div class="cdc-charts" style="margin-top:16px;">'
                    + partes.map(function(svg){ return '<div style="margin:8px 0;">' + svg + '</div>'; }).join('')
                    + '</div>';
                // Insertar antes del texto "Electronically Signed By" / firma dibujada;
                // si no encuentra el marcador, va al final.
                if (/Electronically Signed By/i.test(html)) {
                    html = html.replace(/(Electronically Signed By)/i, graficosHtml + '$1');
                } else if (firmaImgHtml && html.indexOf(firmaImgHtml) !== -1) {
                    html = html.replace(firmaImgHtml, graficosHtml + firmaImgHtml);
                } else {
                    html += graficosHtml;
                }
            }

            html = _expandirAnchoTemplate(html);
            $('#editorInforme').summernote('code', html);
        },
        error: function(){ alert(ATT.templateLoadError); }
    });
}

// ── GUARDAR ATENCIÓN ─────────────────────────────────────────────────
function guardarAtencion(){
    const contenido = $('#editorInforme').summernote('code');
    if(contenido.replace(/<[^>]+>/g,'').trim().length < 10){
        alert(ATT.emptyReport);
        return;
    }
    const uPeso  = $('input[name="unidadPeso"]:checked').val()  || 'kg';
    let pesoVal  = parseFloat($('#peso').val())  || 0;
    const pesoKg  = uPeso  === 'lbs' ? pesoVal  * 0.453592 : pesoVal;
    const tallaCm = getTallaCm();   // canónico en cm (soporta cm/m/ft+in)
    const imcVal  = parseFloat($('#imc').val()) || 0;
    if(!confirm(ATT.confirmFinish)) return;
    var sg = _sgValoresActuales();
    // Bloquear el botón y mostrar "Guardando…" para evitar envíos múltiples y
    // dar feedback claro (en el móvil se presionaba varias veces por no ver
    // respuesta: en la bitácora se vio el mismo guardado 5 veces en un minuto).
    var _MSG_SAVING = <?php echo json_encode(current_lang()==='en'?'Saving…':'Guardando…'); ?>;
    var _btnFin = document.getElementById('btnGuardarFinalizar');
    var _btnFinHtml = _btnFin ? _btnFin.innerHTML : '';
    if (_btnFin) { _btnFin.disabled = true; _btnFin.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + _MSG_SAVING; }
    function _restaurarBtnFin(){ if (_btnFin){ _btnFin.disabled = false; _btnFin.innerHTML = _btnFinHtml; } }
    // Mensajes claros si falla el "Guardar y finalizar": siempre recordando que
    // el texto quedó como borrador en el servidor (no se pierde).
    var _MSG_FINISH_FAIL = <?php echo json_encode(current_lang()==='en'
        ? 'Could not finish the consultation right now. Your text IS saved as a draft on the server — try "Save & Finish" again, or finish it from the computer (the draft is recovered there).'
        : 'No se pudo finalizar la consulta en este momento. Tu texto SÍ quedó guardado como borrador en el servidor — intenta "Guardar y finalizar" otra vez, o finalízala desde la computadora (ahí se recupera el borrador).'); ?>;
    var _MSG_FINISH_WAF = <?php echo json_encode(current_lang()==='en'
        ? 'The host firewall blocked finishing the consultation. Your text is saved as a draft — wait a few seconds and press "Save & Finish" again, or finish it from the computer.'
        : 'El cortafuegos del hosting bloqueó el finalizar la consulta. Tu texto está guardado como borrador — espera unos segundos y vuelve a pulsar "Guardar y finalizar", o finalízala desde la computadora.'); ?>;
    $.ajax({
        url: 'guardar_atencion.php', type: 'POST',
        data: { idCita: DATOS_CITA.idCita, informe: contenido,
                peso: pesoKg.toFixed(2), talla: tallaCm.toFixed(1), imc: imcVal,
                idPaciente: DATOS_CITA.idPaciente,
                sg_glucosa: sg.glucosa, sg_hba1c: sg.hba1c,
                sg_pa_sistolica: sg.pa_sistolica, sg_pa_diastolica: sg.pa_diastolica,
                sg_col_total: sg.col_total, sg_col_ldl: sg.col_ldl, sg_col_hdl: sg.col_hdl, sg_triglic: sg.triglic },
        success: function(res){
            var r = (res || '').trim();
            if (r === 'OK') {
                _limpiarBorrador();   // nota guardada en el servidor: ya no hace falta el borrador local
                alert(ATT.savedOk);
                window.location.href = 'SCH_Calendar.php';
            } else if (r.indexOf('PARCIAL:') === 0) {
                // Informe guardado, pero no se pudo marcar la cita como Atendida.
                _limpiarBorrador();
                alert(ATT.savedPartial + '\n\n' + r.substring(8).trim());
                window.location.href = 'SCH_Calendar.php';
            } else if (r === 'DATOS_INCOMPLETOS') {
                _restaurarBtnFin();
                alert(ATT.emptyReport);
            } else if (r === 'SIN_SESION') {
                alert(ATT.saveConnError);
                window.location.href = 'index.php';
            } else {
                _restaurarBtnFin();
                alert(_MSG_FINISH_FAIL + '\n\n(' + r + ')');
            }
        },
        error: function(xhr){
            _restaurarBtnFin();
            if (typeof _esRespuestaWaf === 'function' && _esRespuestaWaf(xhr)) alert(_MSG_FINISH_WAF);
            else alert(_MSG_FINISH_FAIL);
        }
    });
}

// ── AJUSTAR HORA FIN DE LA CITA ───────────────────────────────────────
function renderTimeRange(){
    var span = document.getElementById('attTimeText');
    if (!span) return;
    var ini = DATOS_CITA.horaInicio || '';
    var fin = DATOS_CITA.horaFin || '';
    if (!ini) { span.textContent = '—'; return; }
    span.textContent = fin ? (ini + '  →  ' + fin) : ini;
}

function _postAjuste(payload, feedbackOk){
    if (!DATOS_CITA.idCita) return;
    var btn = document.getElementById('btnAjustarHora');
    if (btn) btn.disabled = true;
    payload.idCita = DATOS_CITA.idCita;
    $.post('extender_cita.php', payload, function(res){
        if (btn) btn.disabled = false;
        var d = null;
        try { d = (typeof res === 'string') ? JSON.parse(res) : res; } catch(e){}
        if (d && d.ok) {
            DATOS_CITA.horaFin = d.horaFin;
            renderTimeRange();
            var inp = document.getElementById('inpHoraFin');
            if (inp) inp.value = d.horaFin;
            alert(feedbackOk.replace('{min}', d.minutos).replace('{fin}', d.horaFin));
            var dd = bootstrap.Dropdown.getInstance(btn);
            if (dd) dd.hide();
        } else {
            var err = (d && d.error) ? d.error : 'ERROR';
            if      (err === 'FUERA_DE_RANGO')   alert(ATT.extendOutOfRange);
            else if (err === 'FIN_ANTES_INICIO') alert(ATT.endBeforeStart);
            else if (err === 'HORA_INVALIDA')    alert(ATT.invalidTime);
            else if (err === 'SIN_SESION')       { alert(ATT.saveConnError); window.location.href='index.php'; }
            else                                   alert(ATT.extendError + ' ' + err);
        }
    }, 'json').fail(function(){
        if (btn) btn.disabled = false;
        alert(ATT.saveConnError);
    });
}

// Chips rápidos (+15 / +30 / +60) — mantiene el contrato antiguo
function extenderCita(min){
    _postAjuste({ minutos: (min || 30) }, ATT.extendOk);
}

// Hora fin exacta desde el input
function ajustarHoraFin(){
    var inp = document.getElementById('inpHoraFin');
    var val = inp ? inp.value : '';
    if (!/^([01]\d|2[0-3]):([0-5]\d)$/.test(val || '')) { alert(ATT.invalidTime); return; }
    _postAjuste({ horaFin: val }, ATT.adjustOk);
}

// Al abrir el dropdown, precargar el input con la hora fin actual
$(document).on('shown.bs.dropdown', function(ev){
    if (ev.target && ev.target.id === 'btnAjustarHora') {
        var inp = document.getElementById('inpHoraFin');
        if (inp && !inp.value) inp.value = DATOS_CITA.horaFin || '';
    }
});

// Renderizar rango al cargar la página
$(document).ready(renderTimeRange);

// ── CALCULADORA NUTRICIONAL ──────────────────────────────────────────
// Mover el modal a <body> para escapar del stacking context del
// .app-container (evita que el backdrop de Bootstrap tape el modal).
(function(){
    function moverAlBody(){
        var el = document.getElementById('modalNutriCalc');
        if (el && el.parentNode !== document.body) document.body.appendChild(el);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', moverAlBody);
    else moverAlBody();
})();

var _nutriCalcMounted = false;
function abrirCalculadora(){
    var modal = new bootstrap.Modal(document.getElementById('modalNutriCalc'));
    modal.show();
    if (!_nutriCalcMounted) {
        _nutriCalcMounted = true;
        NutriCalcUI.mount('#ncRoot', { lang: <?php echo json_encode(current_lang()); ?> });
    }
    // Prefill con datos del paciente actual
    var uPeso  = $('input[name="unidadPeso"]:checked').val()  || 'kg';
    var pesoV  = parseFloat($('#peso').val())  || 0;
    var pesoKg  = uPeso  === 'lbs' ? pesoV  * 0.453592 : pesoV;
    var tallaCm = getTallaCm();   // soporta cm/m/ft+in
    // Edad en años (desde meses). Para pediatría se conserva la fracción
    // (ej. 6 meses = 0.5 años) y se activa el modo pediátrico automáticamente.
    var meses = edadPacienteMeses();
    var ageExact = meses != null ? (meses / 12) : 0;
    var isPed = ageExact > 0 && ageExact < 18;
    var ageOut = isPed ? (Math.round(ageExact * 10) / 10) : Math.floor(ageExact);
    var sex = (DATOS_CITA.pacienteSexIdx === 1) ? 'F' : 'M';
    NutriCalcUI.prefill({ sex: sex, age: ageOut, weightKg: pesoKg, heightCm: tallaCm, mode: isPed ? 'ped' : 'adult' });
}
// Handler global que la calculadora invoca al pulsar "Insertar en el informe"
window._nutriInsertHandler = function(html){
    // Cerrar el modal primero: mientras está abierto, el editor no tiene el
    // cursor y summernote('pasteHTML') no inserta nada.
    var m = bootstrap.Modal.getInstance(document.getElementById('modalNutriCalc'));
    if (m) m.hide();
    var $ed = $('#editorInforme');
    // Inserción fiable: añade el bloque al final del informe (no depende del cursor).
    try {
        var cur = $ed.summernote('code') || '';
        $ed.summernote('code', cur + '<p><br></p>' + html);
        $ed.summernote('focus');
    } catch (e) {
        try { $ed.summernote('focus'); $ed.summernote('pasteHTML', html); } catch (e2) {}
    }
};

// ── IMPRIMIR ──────────────────────────────────────────────────────────
function imprimirInforme(){
    const contenido = $('#editorInforme').summernote('code');
    const ventana = window.open('','_blank','height=800,width=900');
    ventana.document.write(`<html><head>
        <title>${ATT.reportTitle} - ${DATOS_CITA.pacienteNombre}</title>
        <style>body{font-family:Arial,sans-serif;padding:40px;color:#333;}</style>
        </head><body>${contenido}</body></html>`);
    ventana.document.close();
    ventana.focus();
    setTimeout(() => ventana.print(), 500);
}

// ── DICTADO POR VOZ ───────────────────────────────────────────────────
let recognition   = null;
let dictadoActivo = false;
let savedRange    = null;   // guarda posición del cursor al iniciar dictado
let micLang       = 'es-EC';

function setLang(lang) {
    if (dictadoActivo) return; // no cambiar mientras escucha
    if (lang === 'es') {
        micLang = 'es-EC';
        document.getElementById('langES').style.background = '#0264d6';
        document.getElementById('langES').classList.remove('bg-secondary');
        document.getElementById('langEN').style.background = '';
        document.getElementById('langEN').classList.add('bg-secondary');
    } else {
        micLang = 'en-US';
        document.getElementById('langEN').style.background = '#198754';
        document.getElementById('langEN').classList.remove('bg-secondary');
        document.getElementById('langES').style.background = '';
        document.getElementById('langES').classList.add('bg-secondary');
    }
}

function toggleDictado() {
    if (!dictadoActivo) {
        iniciarDictado();
    } else {
        detenerDictado();
    }
}

function iniciarDictado() {
    const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!SR) {
        alert(ATT.noSpeech);
        return;
    }

    // Guardar posición actual del cursor en el editor antes de empezar
    var sel = window.getSelection();
    savedRange = (sel && sel.rangeCount > 0) ? sel.getRangeAt(0).cloneRange() : null;

    recognition = new SR();
    recognition.lang         = micLang;
    recognition.continuous   = true;       // sigue escuchando sin timeout
    recognition.interimResults = true;     // muestra texto parcial en tiempo real

    recognition.onresult = function(event) {
        let interim = '';
        let finalText = '';
        for (let i = event.resultIndex; i < event.results.length; i++) {
            if (event.results[i].isFinal) {
                finalText += event.results[i][0].transcript + ' ';
            } else {
                interim += event.results[i][0].transcript;
            }
        }
        // Mostrar texto parcial en vivo
        document.getElementById('interimText').textContent = interim;

        // Insertar texto final en el editor Summernote
        if (finalText) {
            var $editable = $('.note-editable').first();
            $editable[0].focus();

            // Restaurar posición guardada; si no hay, ir al final
            var sel2 = window.getSelection();
            sel2.removeAllRanges();
            if (savedRange) {
                try { sel2.addRange(savedRange); } catch(e) { savedRange = null; }
            }
            if (!savedRange || sel2.rangeCount === 0) {
                var range = document.createRange();
                range.selectNodeContents($editable[0]);
                range.collapse(false);
                sel2.removeAllRanges();
                sel2.addRange(range);
            }

            $('#editorInforme').summernote('insertText', finalText);

            // Actualizar savedRange a la nueva posición (después del texto insertado)
            var sel3 = window.getSelection();
            savedRange = (sel3 && sel3.rangeCount > 0) ? sel3.getRangeAt(0).cloneRange() : null;

            document.getElementById('interimText').textContent = '';
        }
    };

    recognition.onerror = function(event) {
        if (event.error === 'no-speech') return; // silencio temporal, ignorar
        detenerDictado();
        if (event.error === 'not-allowed') {
            alert(ATT.micDenied);
        } else {
            console.warn('Error de reconocimiento:', event.error);
        }
    };

    // Si el browser detiene el reconocimiento y sigue activo → reiniciar
    recognition.onend = function() {
        if (dictadoActivo) recognition.start();
    };

    recognition.start();
    dictadoActivo = true;

    // UI: estado activo
    document.getElementById('btnMic').innerHTML =
        '<i class="bi bi-mic-mute-fill"></i> ' + ATT.stopDictation;
    document.getElementById('btnMic').className =
        'btn btn-danger btn-sm d-flex align-items-center gap-1';
    document.getElementById('micStatus').classList.remove('d-none');
}

function detenerDictado() {
    dictadoActivo = false;
    if (recognition) { recognition.stop(); recognition = null; }

    // UI: estado inactivo
    document.getElementById('btnMic').innerHTML =
        '<i class="bi bi-mic-fill"></i> ' + ATT.startDictation;
    document.getElementById('btnMic').className =
        'btn btn-outline-danger btn-sm d-flex align-items-center gap-1';
    document.getElementById('micStatus').classList.add('d-none');
    document.getElementById('interimText').textContent = '';
}
</script>

<!-- ── MODAL: Instrucciones de uso del dictado por voz ─────────── -->
<div class="modal fade" id="modalDictadoAyuda" tabindex="-1" aria-labelledby="modalDictadoAyudaLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#0e1f55,#1a3a8c);color:#fff;">
                <h5 class="modal-title d-flex align-items-center gap-2" id="modalDictadoAyudaLabel">
                    <i class="bi bi-mic-fill"></i> <?php te('att.help.title'); ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?php te('common.close'); ?>"></button>
            </div>
            <div class="modal-body">

                <!-- Requisitos -->
                <h6 class="fw-bold text-primary mb-2"><i class="bi bi-check2-circle me-1"></i><?php te('att.help.req.title'); ?></h6>
                <ul class="mb-3">
                    <li><?php te('att.help.req.browser'); ?></li>
                    <li><?php te('att.help.req.mic'); ?></li>
                    <li><?php te('att.help.req.https'); ?></li>
                </ul>

                <!-- Pasos -->
                <h6 class="fw-bold text-primary mb-2"><i class="bi bi-list-ol me-1"></i><?php te('att.help.steps.title'); ?></h6>
                <ol class="mb-3">
                    <li><?php te('att.help.steps.s1'); ?></li>
                    <li><?php te('att.help.steps.s2'); ?></li>
                    <li><?php te('att.help.steps.s3'); ?></li>
                    <li><?php te('att.help.steps.s4'); ?></li>
                    <li><?php te('att.help.steps.s5'); ?></li>
                </ol>

                <!-- Sugerencias generales -->
                <h6 class="fw-bold text-primary mb-2"><i class="bi bi-lightbulb me-1"></i><?php te('att.help.tips.title'); ?></h6>
                <ul class="mb-3">
                    <li><?php te('att.help.tips.t1'); ?></li>
                    <li><?php te('att.help.tips.t2'); ?></li>
                    <li><?php te('att.help.tips.t3'); ?></li>
                    <li><?php te('att.help.tips.t4'); ?></li>
                    <li><?php te('att.help.tips.t5'); ?></li>
                </ul>

                <!-- Uso desde el celular -->
                <div class="alert alert-info d-flex gap-2 align-items-start mb-3">
                    <i class="bi bi-phone fs-4 flex-shrink-0"></i>
                    <div>
                        <div class="fw-bold mb-1"><?php te('att.help.mobile.title'); ?></div>
                        <ul class="mb-0 ps-3">
                            <li><?php te('att.help.mobile.m1'); ?></li>
                            <li><?php te('att.help.mobile.m2'); ?></li>
                            <li><?php te('att.help.mobile.m3'); ?></li>
                            <li><?php te('att.help.mobile.m4'); ?></li>
                            <li><?php te('att.help.mobile.m5'); ?></li>
                        </ul>
                    </div>
                </div>

                <!-- Problemas comunes -->
                <h6 class="fw-bold text-primary mb-2"><i class="bi bi-exclamation-triangle me-1"></i><?php te('att.help.trouble.title'); ?></h6>
                <ul class="mb-0">
                    <li><strong><?php te('att.help.trouble.p1.title'); ?>:</strong> <?php te('att.help.trouble.p1.body'); ?></li>
                    <li><strong><?php te('att.help.trouble.p2.title'); ?>:</strong> <?php te('att.help.trouble.p2.body'); ?></li>
                    <li><strong><?php te('att.help.trouble.p3.title'); ?>:</strong> <?php te('att.help.trouble.p3.body'); ?></li>
                    <li><strong><?php te('att.help.trouble.p4.title'); ?>:</strong> <?php te('att.help.trouble.p4.body'); ?></li>
                </ul>

            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal"><?php te('common.close'); ?></button>
            </div>
        </div>
    </div>
</div>

</body>
</html>
