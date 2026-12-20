<?php
declare(strict_types=1);
// ============================================================
//  elegir-ciudad.php — Pantalla para elegir ciudad.
//  La incluye index.php cuando hay varias ciudades y el jugador
//  todavía no eligió una. No se abre directo.
// ============================================================
if (!isset($ciudades)) {
    header('Location: index.php');
    exit;
}
$e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<?= etiquetaGoogle() ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="description" content="Jugadores de pádel disponibles para completar partidos. Elegí tu ciudad.">
<meta name="theme-color" content="#0e0e10">
<?= iconosHtml() ?><title>ESTOY padel® — Elegí tu ciudad</title>
<?= ogHtml(MARCA . ' — Armá tu partido en minutos', OG_DESC, urlBase()) ?><link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{color-scheme:dark;--bg:#111;--solid:#1c1c1c;--ink:#fff;--soft:#a3a3a3;--line:#ffffff14;--fill:#ffffff12;--g1:#ffd447;--g2:#ffb300;--ball:#ffc107;--onGold:#1a1400}
*{box-sizing:border-box}
body{margin:0;min-height:100dvh;background:var(--bg);color:var(--ink);font:17px/1.47 Inter,-apple-system,system-ui,sans-serif;letter-spacing:-.011em;-webkit-font-smoothing:antialiased;display:flex;flex-direction:column}
body:before{content:"";position:fixed;inset:-20% -10% auto;height:70vh;z-index:-1;pointer-events:none;background:radial-gradient(40% 50% at 20% 30%,#ffc10733,transparent 70%),radial-gradient(35% 45% at 80% 20%,#ffb30033,transparent 70%);filter:blur(20px)}
.wrap{width:100%;max-width:560px;margin:0 auto;padding:0 max(5vw,20px)}
.logo{display:flex;align-items:center;gap:8px;font-weight:600;font-size:17px;min-height:56px;padding:6px 0}
.logo b{color:var(--ball)}
.logo img{height:50px;width:auto;max-width:260px;object-fit:contain}
main{flex:1;padding:40px 0 60px}
h1{font-size:clamp(32px,7vw,44px);line-height:1.05;letter-spacing:-.03em;margin:0 0 10px}
p.sub{color:var(--soft);margin:0 0 26px}
.buscar{width:100%;background:var(--fill);border:1px solid var(--line);border-radius:14px;color:var(--ink);font:inherit;padding:14px 16px;margin-bottom:14px}
.buscar:focus{outline:3px solid #ffc10780;outline-offset:2px}
.lista{display:grid;gap:10px}
.lista a{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:18px 20px;border-radius:18px;background:var(--solid);border:1px solid var(--line);color:var(--ink);text-decoration:none;font-weight:600;font-size:18px;transition:border-color .2s,transform .2s}
.lista a:hover,.lista a:focus-visible{border-color:#ffc10780;transform:translateY(-1px);outline:none}
.lista a span{display:grid;place-items:center;width:34px;height:34px;border-radius:50%;color:var(--onGold);background:linear-gradient(135deg,var(--g1),var(--g2));font-size:18px}
.vacio{color:var(--soft);padding:30px 0}
.lista a span{background:linear-gradient(135deg,#ffe14d,#ffb020)}
.lista a:hover,.lista a:focus-visible{border-color:#ffd23f99}
</style>
<link rel="stylesheet" href="app.css?v=25">
</head>
<body>
<?php require __DIR__ . '/onboarding.php'; ?>
<div class="wrap">
  <?php if (LOGO_URL !== ''): ?><div class="logo"><img src="<?= $e(LOGO_URL) ?>" alt="ESTOY padel"></div>
  <?php else: ?><div class="logo"><svg width="26" height="26" viewBox="0 0 42 42" aria-hidden="true"><defs><linearGradient id="lg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffc107"/><stop offset="1" stop-color="#ffb300"/></linearGradient></defs><circle cx="21" cy="21" r="19" fill="url(#lg)"/><path d="M7 13c8 4 8 12 0 16M35 13c-8 4-8 12 0 16" stroke="#fff" stroke-width="2.4" fill="none" stroke-linecap="round"/></svg><span>ESTOY <b>padel<sup>®</sup></b></span></div><?php endif; ?>
</div>
<main class="wrap">
  <h1>¿Dónde jugás?</h1>
  <p class="sub">Elegí tu ciudad para ver los jugadores disponibles. La vamos a recordar para la próxima.</p>
  <?php if (!$ciudades): ?>
    <p class="vacio">Muy pronto vas a poder usar <?= marcaHtml() ?> en tu ciudad.</p>
  <?php else: ?>
    <?php if (count($ciudades) > 8): ?><input class="buscar" id="buscar" type="search" placeholder="Buscar ciudad" aria-label="Buscar ciudad" autocomplete="off"><?php endif; ?>
    <nav class="lista" id="lista" aria-label="Ciudades">
      <?php foreach ($ciudades as $c): ?>
        <a href="?c=<?= $e($c['slug']) ?>" data-n="<?= $e(mb_strtolower($c['nombre'])) ?>"><?= $e($c['nombre']) ?><span aria-hidden="true">›</span></a>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>
</main>
<script>
const b = document.getElementById('buscar');
if (b) b.addEventListener('input', () => {
  const q = b.value.trim().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
  document.querySelectorAll('#lista a').forEach(a => { a.hidden = !a.dataset.n.normalize('NFD').replace(/[̀-ͯ]/g, '').includes(q); });
});
</script>
</body>
</html>
