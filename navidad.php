<?php
/**
 * navidad.php — Decorado navideño ligero (nieve + gorro/árbol).
 *
 * Incluir justo antes de </body> en las páginas que se quieran decorar:
 *     <?php include __DIR__ . '/navidad.php'; ?>
 *
 * - Solo se activa en DICIEMBRE (se apaga solo en enero, sin tocar nada).
 * - Sin librerías externas (puro CSS/JS). pointer-events:none => nunca
 *   bloquea clics ni botones.
 * - Respeta "prefers-reduced-motion".
 */
if ((int)date('n') === 12):
?>
<style>
#xmas-snow{position:fixed;inset:0;pointer-events:none;z-index:9998;overflow:hidden;}
#xmas-snow .flake{position:absolute;top:-6vh;color:#fff;
  text-shadow:0 0 3px rgba(120,160,220,.7);will-change:transform;
  animation:xmas-fall linear infinite;}
@keyframes xmas-fall{
  0%{transform:translateY(-6vh) translateX(0) rotate(0deg);}
  100%{transform:translateY(106vh) translateX(var(--drift,0)) rotate(360deg);}
}
#xmas-greeting{position:fixed;right:14px;bottom:12px;z-index:9999;pointer-events:none;
  font-size:1.7rem;filter:drop-shadow(0 2px 4px rgba(0,0,0,.25));
  animation:xmas-sway 3s ease-in-out infinite;transform-origin:bottom center;}
@keyframes xmas-sway{0%,100%{transform:rotate(-6deg);}50%{transform:rotate(6deg);}}
@media (prefers-reduced-motion: reduce){
  #xmas-snow{display:none;}
  #xmas-greeting{animation:none;}
}
</style>
<div id="xmas-snow" aria-hidden="true"></div>
<div id="xmas-greeting" aria-hidden="true" title="Feliz Navidad / Merry Christmas">🎅🎄</div>
<script>
(function(){
  var cont = document.getElementById('xmas-snow');
  if (!cont) return;
  var glyphs = ['❄','❅','❆','•']; // ❄ ❅ ❆ •
  var N = 42;
  for (var i = 0; i < N; i++) {
    var f = document.createElement('div');
    f.className = 'flake';
    f.textContent = glyphs[Math.floor(Math.random() * glyphs.length)];
    f.style.left = (Math.random() * 100).toFixed(2) + 'vw';
    f.style.fontSize = (Math.random() * 14 + 8).toFixed(1) + 'px';   // 8–22 px
    f.style.animationDuration = (Math.random() * 8 + 6).toFixed(1) + 's'; // 6–14 s
    f.style.animationDelay = (-Math.random() * 14).toFixed(1) + 's';      // escalonado
    f.style.setProperty('--drift', (Math.random() * 120 - 60).toFixed(0) + 'px');
    f.style.opacity = (Math.random() * 0.5 + 0.4).toFixed(2);
    cont.appendChild(f);
  }
})();
</script>
<?php endif; ?>
