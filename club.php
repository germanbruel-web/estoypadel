<?php
declare(strict_types=1);
// ============================================================
//  club.php — Página de un club (club/<slug>): sus partidos abiertos de hoy y mañana
// ============================================================
require_once __DIR__ . '/lib-partidos.php';

$pdo  = getDB();
$rolTop = rolHtml($pdo);   // antes de mandar la página: lee la sesión de club o admin
$e    = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
limpiarPartidosVencidos($pdo);
$club = clubPorSlug($pdo, preg_replace('/[^a-z0-9-]/', '', (string) ($_GET['s'] ?? '')));
if (!$club) {
    http_response_code(404);
}
$dias = [];
if ($club) {
    foreach (['hoy' => date('Y-m-d'), 'manana' => date('Y-m-d', strtotime('+1 day'))] as $k => $f) {
        if ($k === 'manana' && !PERMITIR_MANANA) continue;
        $dias[$k] = ['fecha' => $f, 'partidos' => partidosAbiertos($pdo, (int) $club['ciudad_id'], $f, (int) $club['id'])];
    }
}
$total   = array_sum(array_map(fn($d) => count($d['partidos']), $dias));
$tablero = 'index.php' . ($club ? '?c=' . rawurlencode($club['ciudad_slug']) : '');
$titulo  = $club ? $club['nombre'] . ' · ' . $club['ciudad_nombre'] : 'Club no encontrado';
$desc    = $club ? ($total ? "{$total} partido" . ($total > 1 ? 's buscan' : ' busca') . " jugadores en {$club['nombre']}. Tocá para sumarte." : "Partidos que buscan jugadores en {$club['nombre']}.") : MARCA;
?>
<!DOCTYPE html>
<html lang="es">
<head>
<?= etiquetaGoogle() ?>
<meta charset="UTF-8">
<base href="<?= $e(rutaBase()) ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0e0e10">
<?= iconosHtml() ?><title><?= $e($titulo) ?> — ESTOY padel®</title>
<meta name="description" content="<?= $e($desc) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="ESTOY padel®">
<meta property="og:title" content="<?= $e($titulo) ?>">
<meta property="og:description" content="<?= $e($desc) ?>">
<?php if ($club): ?><meta property="og:url" content="<?= $e(urlBase() . 'club/' . $club['slug']) ?>"><?php endif; ?>
<meta property="og:image" content="<?= $e(urlBase() . 'og-estoy.jpg') ?>">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta name="twitter:card" content="summary_large_image">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="partidos.css?v=13">
<link rel="stylesheet" href="app.css?v=24"><?= fotoHeaderCss() ?>
</head>
<body class="pg">
<div class="bar"><div class="in">
  <a href="<?= $e($tablero) ?>" aria-label="Ir al tablero de ESTOY padel"><?php if (LOGO_URL !== ''): ?><img src="<?= $e(LOGO_URL) ?>" alt="ESTOY padel"><?php else: ?><b>ESTOY padel<sup>®</sup></b><?php endif; ?></a>
  <div><?= $rolTop ?><?php if ($club): ?><a class="pill pill-city" href="<?= $e($tablero) ?>"><?= $e($club['ciudad_nombre']) ?></a><?php endif; ?><?= menuBtnHtml() ?></div>
</div></div>
<main>
<?php if (!$club): ?>
  <section class="box top"><h1>No encontramos ese club</h1><p class="sub">Puede que el link esté mal escrito o que el club ya no esté en <?= marcaHtml() ?>.</p></section>
<?php else: ?>
  <?php if ((int) $club['ciudad_demo'] === 1): ?><div class="demo"><b>Ciudad de demostración.</b> Es para probar cómo funciona.</div><?php endif; ?>
  <section class="top">
    <div class="clubh"><?= logoClubHtml($club['nombre'], $club['logo'], 'clogo g') ?><div><span class="tag az">Club</span>
    <h1 style="margin-top:6px"><?= $e($club['nombre']) ?></h1></div></div>
    <p class="sub"><?= $club['direccion'] ? $e($club['direccion']) . ' · ' : '' ?><?= $e($club['ciudad_nombre']) ?></p>
  </section>
  <?php foreach ($dias as $k => $d): ?>
    <section aria-labelledby="d-<?= $k ?>">
      <h2 id="d-<?= $k ?>" style="font-size:19px;margin-bottom:10px"><?= $k === 'hoy' ? 'Hoy' : 'Mañana' ?> <span class="meta" style="font-size:15px;font-weight:500">· <?= $e(fechaLarga($d['fecha'])) ?></span></h2>
      <?php if ($d['partidos']): ?>
        <div class="lista" style="margin:0"><?php foreach ($d['partidos'] as $p): ?>
          <a class="mini" href="<?= $e($p['link']) ?>"><b><?= $e($p['hora']) ?></b><span><?= $p['formato'] === 'americanito' ? 'Americanito · ' : '' ?><?= $e($p['faltan_txt']) ?> · <?= $e($p['categoria_txt']) ?> · <?= $e($p['tipo_txt']) ?><?= $p['cancha'] ? ' · ' . $e($p['cancha']) : '' ?></span><i>Ver</i></a>
        <?php endforeach; ?></div>
      <?php else: ?>
        <p class="meta" style="margin:0">No hay partidos buscando jugadores.</p>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
<?php endif; ?>
  <a class="sec" href="<?= $e($tablero) ?>">Ver todos los jugadores disponibles</a>
  <?php if ($club): ?><p style="text-align:center;margin:0"><a class="lnk" href="clubes.php">¿Sos de <?= $e($club['nombre']) ?>? Entrá para publicar partidos</a></p><?php endif; ?>
</main>
<?= tabbarHtml($tablero, 'ptds') ?><?= menuMovilHtml($pdo, $club['ciudad_nombre'] ?? null) ?><?= rolJugadorJs() ?>
</body>
</html>
