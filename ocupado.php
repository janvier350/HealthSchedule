<?php
/**
 * ocupado.php — Página "servidor ocupado".
 *
 * Se muestra cuando una página no pudo conectarse a la base de datos
 * (p. ej. MySQL saturado por un pico de conexiones, o el hosting con
 * problemas). En vez de un "HTTP 500" crudo y alarmante, el usuario ve
 * un aviso claro, con reintento automático en pocos segundos.
 *
 * IMPORTANTE: esta página NO toca la base de datos ni ninguna clase que
 * la use, para que funcione justamente cuando la BD no está disponible.
 *
 * Parámetro opcional ?from=archivo.php — la página a la que se reintenta.
 * Se valida estrictamente (solo un nombre de archivo .php local) para no
 * abrir una redirección a sitios externos.
 */
$from = $_GET['from'] ?? '';
if (!preg_match('/^[A-Za-z0-9_]+\.php$/', $from)) {
    $from = 'home.php';
}
$fromSafe = htmlspecialchars($from, ENT_QUOTES, 'UTF-8');

// Idioma: respeta la cookie de idioma si existe, por defecto inglés (UI prod).
$lang = $_COOKIE['lang'] ?? 'en';
$en = ($lang !== 'es');

$t = $en ? [
    'title'   => 'Server busy',
    'h'       => 'The server is busy right now',
    'p1'      => 'We could not reach the database for a moment. This is usually temporary and clears on its own in a few seconds.',
    'p2'      => 'We will retry automatically. You can also retry now.',
    'retry'   => 'Retry now',
    'count'   => 'Retrying in',
    'secs'    => 'seconds',
    'safe'    => 'Your information is safe — nothing was lost.',
] : [
    'title'   => 'Servidor ocupado',
    'h'       => 'El servidor está ocupado en este momento',
    'p1'      => 'No pudimos conectar con la base de datos por un instante. Suele ser temporal y se normaliza solo en unos segundos.',
    'p2'      => 'Reintentaremos automáticamente. También puedes reintentar ahora.',
    'retry'   => 'Reintentar ahora',
    'count'   => 'Reintentando en',
    'secs'    => 'segundos',
    'safe'    => 'Tu información está segura — no se perdió nada.',
];
?>
<!DOCTYPE html>
<html lang="<?php echo $en ? 'en' : 'es'; ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $t['title']; ?></title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh;
            display: flex; align-items: center; justify-content: center;
            background: #f3f4f6; padding: 24px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            color: #33475b;
        }
        .card {
            background: #fff; max-width: 460px; width: 100%;
            border-radius: 14px; box-shadow: 0 10px 30px rgba(0,0,0,.08);
            padding: 34px 30px; text-align: center;
        }
        .ico {
            width: 68px; height: 68px; margin: 0 auto 18px;
            border-radius: 50%; background: #fff4e5;
            display: flex; align-items: center; justify-content: center;
            font-size: 34px;
        }
        h1 { font-size: 1.25rem; margin: 0 0 12px; color: #c05621; }
        p { font-size: .98rem; line-height: 1.5; margin: 0 0 14px; color: #475569; }
        .count { font-size: .9rem; color: #94a3b8; margin: 6px 0 20px; }
        .count b { color: #334155; }
        .btn {
            display: inline-block; cursor: pointer;
            background: #2563eb; color: #fff; border: 0;
            padding: 12px 26px; border-radius: 9px;
            font-size: 1rem; font-weight: 600; text-decoration: none;
        }
        .btn:hover { background: #1d4ed8; }
        .safe { margin-top: 20px; font-size: .86rem; color: #16a34a; }
    </style>
</head>
<body>
    <div class="card">
        <div class="ico">⏳</div>
        <h1><?php echo $t['h']; ?></h1>
        <p><?php echo $t['p1']; ?></p>
        <p><?php echo $t['p2']; ?></p>
        <div class="count"><?php echo $t['count']; ?> <b id="c">10</b> <?php echo $t['secs']; ?></div>
        <a class="btn" id="retryBtn" href="<?php echo $fromSafe; ?>"><?php echo $t['retry']; ?></a>
        <div class="safe"><?php echo $t['safe']; ?></div>
    </div>
    <script>
        (function () {
            var target = <?php echo json_encode($from); ?>;
            var n = 10;
            var el = document.getElementById('c');
            var timer = setInterval(function () {
                n--;
                if (el) el.textContent = n;
                if (n <= 0) {
                    clearInterval(timer);
                    window.location.href = target;
                }
            }, 1000);
            var btn = document.getElementById('retryBtn');
            if (btn) btn.addEventListener('click', function (e) {
                e.preventDefault();
                clearInterval(timer);
                window.location.href = target;
            });
        })();
    </script>
</body>
</html>
