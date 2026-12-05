<?php
declare(strict_types=1);
// ============================================================
//  clubes.php — "Me falta gente": acceso para clubes
//  Cada club tiene uno o más accesos (uno por responsable), con usuario y contraseña que da el administrador.
//  Adentro publica partidos a los que les falta gente y ve quiénes se suman.
// ============================================================
require_once __DIR__ . '/lib-partidos.php';

session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

$pdo = getDB();
$e   = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf  = $_SESSION['csrf'];
$volver = (int) ($_GET['volver'] ?? $_POST['volver'] ?? 0);   // id de un partido para volver después de entrar
$error = '';

$cerrarClub = function (): void { unset($_SESSION['club_id'], $_SESSION['acceso_id'], $_SESSION['pv']); };

if (isset($_GET['salir'])) {
    $cerrarClub();
    header('Location: clubes.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $error = 'La página venció. Probá de nuevo.';
    } else {
        $usuario = preg_replace('/[^a-z0-9-]/', '', strtolower(trim((string) ($_POST['usuario'] ?? ''))));
        $pass    = (string) ($_POST['pass'] ?? '');
        $q = $pdo->prepare("SELECT a.id, a.club_id, a.pass_hash FROM club_accesos a
                            JOIN clubes cl ON cl.id = a.club_id JOIN ciudades ci ON ci.id = cl.ciudad_id
                            WHERE a.usuario = :u AND a.activo = 1 AND cl.activo = 1 AND ci.activa = 1");
        $q->execute([':u' => $usuario]);
        $c = $q->fetch();
        if ($c && password_verify($pass, $c['pass_hash'])) {
            session_regenerate_id(true);
            $_SESSION['club_id']   = (int) $c['club_id'];
            $_SESSION['acceso_id'] = (int) $c['id'];
            $_SESSION['pv']        = huellaAcceso($c['pass_hash']);
            $pdo->prepare("UPDATE club_accesos SET ultimo_ingreso = :t WHERE id = :id")->execute([':t' => date('Y-m-d H:i:s'), ':id' => (int) $c['id']]);
            header('Location: ' . ($volver > 0 ? 'partido.php?id=' . $volver : 'clubes.php'));
            exit;
        }
        sleep(2); // frena intentos por fuerza bruta
        $error = 'Usuario o contraseña incorrectos.';
    }
}

$club = accesoSesion($pdo);
if (!$club && (!empty($_SESSION['club_id']) || !empty($_SESSION['acceso_id']))) $cerrarClub();   // acceso pausado, borrado o con otra contraseña
if ($club && $volver > 0) { header('Location: partido.php?id=' . $volver); exit; }

$partidos = [];
if ($club) {
    limpiarPartidosVencidos($pdo);
    $q = $pdo->prepare(PARTIDO_SELECT . " WHERE p.club_id = :c AND p.expira_en >= :a ORDER BY p.fecha_juego, p.hora, p.id");
    $q->execute([':c' => $club['id'], ':a' => date('Y-m-d H:i:s')]);
    $partidos = array_map('partidoPublico', $q->fetchAll());
}
$ciudadSlug = $club['ciudad_slug'] ?? preg_replace('/[^a-z0-9-]/', '', (string) ($_COOKIE['pd_ciudad'] ?? ''));
$tablero = 'index.php' . ($ciudadSlug !== '' ? '?c=' . rawurlencode($ciudadSlug) : '');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<base href="<?= $e(rutaBase()) ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0e0e10">
<?= iconosHtml() ?><meta name="robots" content="noindex, nofollow">
<title><?= $club ? $e($club['nombre']) . ' — ' : '' ?>Me falta gente — ESTOY padel®</title>
<?= ogHtml('Me falta gente — ' . MARCA, 'Para clubes: publicá los partidos y americanitos a los que les falta gente, compartí el link y elegí a quién sumar.', urlBase() . 'clubes.php') ?><link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="partidos.css?v=11">
<link rel="stylesheet" href="app.css?v=20"><?= fotoHeaderCss() ?>
</head>
<body class="pg">
<div class="bar"><div class="in">
  <a href="<?= $e($tablero) ?>" aria-label="Ir al tablero de ESTOY padel"><?php if (LOGO_URL !== ''): ?><img src="<?= $e(LOGO_URL) ?>" alt="ESTOY padel"><?php else: ?><b>ESTOY padel<sup>®</sup></b><?php endif; ?></a>
  <div><?= rolHtml($pdo) ?><?php if ($club): ?><a class="pill" href="clubes.php?salir=1">Salir</a><?php endif; ?><?= menuBtnHtml() ?></div>
</div></div>
<main>
<?php if (!$club): ?>
  <section class="top">
    <span class="tag az">Para clubes</span>
    <h1 style="margin-top:10px">Me falta gente</h1>
    <p class="sub">Publicá los partidos y americanitos a los que les falta gente, compartí el link en tus grupos y elegí a quién sumar.</p>
  </section>
  <form class="box" method="post" action="clubes.php" autocomplete="on">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <?php if ($volver > 0): ?><input type="hidden" name="volver" value="<?= $volver ?>"><?php endif; ?>
    <div class="campo"><label class="lab" for="cU">Usuario</label><input class="txt" id="cU" name="usuario" autocomplete="username" autocapitalize="none" spellcheck="false" required placeholder="Ej: club-sur" value="<?= $e($_POST['usuario'] ?? '') ?>"></div>
    <div class="campo"><label class="lab" for="cP">Contraseña</label><input class="txt" id="cP" name="pass" type="password" autocomplete="current-password" required></div>
    <?php if ($error): ?><p class="err" role="alert" style="margin:0 0 14px"><?= $e($error) ?></p><?php endif; ?>
    <button class="go">Entrar</button>
  </form>
  <section class="box tip">
    <h2 style="font-size:17px">¿Tenés un club y no tenés usuario?</h2>
    <p class="sub" style="color:var(--soft2)">Pedíselo al administrador de <?= marcaHtml() ?>. Es gratis: te da el usuario y la contraseña para publicar los partidos de tu club.</p>
    <p class="sub" style="color:var(--soft2);margin-top:10px">Escribile a Germán Brüel:<br><a href="mailto:marketing.tresarroyos@gmail.com?subject=Quiero%20un%20usuario%20para%20mi%20club" style="color:var(--limaV);font-weight:700;overflow-wrap:anywhere">marketing.tresarroyos@gmail.com</a></p>
  </section>
  <a class="sec" href="<?= $e($tablero) ?>">Soy jugador: quiero jugar</a>

<?php else: ?>
  <?php if ((int) $club['ciudad_demo'] === 1): ?><div class="demo"><b>Ciudad de demostración.</b> Es para probar cómo funciona.</div><?php endif; ?>
  <section class="top">
    <div class="clubh"><?= logoClubHtml($club['nombre'], $club['logo'], 'clogo g') ?><div><span class="veri">Club verificado</span>
    <h1 style="margin-top:6px"><?= $e($club['nombre']) ?></h1></div></div>
    <p class="sub"><?= $club['direccion'] ? $e($club['direccion']) . ' · ' : '' ?><?= $e($club['ciudad_nombre']) ?></p>
    <p class="meta" style="margin:8px 0 0">Entraste como <b><?= $e($club['responsable']) ?></b> · usuario <?= $e($club['usuario']) ?></p>
  </section>
  <a class="go" href="partido.php?nuevo=1">Armar un partido</a>
  <section aria-labelledby="tP">
    <h2 id="tP" style="font-size:19px;margin-bottom:4px">Tus partidos</h2>
    <p class="meta" style="margin:0 0 10px">Tocá uno para compartir el link, ver quiénes se sumaron y escribirles.</p>
    <?php if ($partidos): ?>
      <div class="lista" style="margin:0"><?php foreach ($partidos as $p): ?>
        <a class="mini" href="<?= $e($p['link']) ?>"><b><?= $e($p['hora']) ?></b>
          <span><?= $e($p['dia'] === 'hoy' ? 'Hoy' : ($p['dia'] === 'manana' ? 'Mañana' : $p['fecha_txt'])) ?> · <?= $p['formato'] === 'americanito' ? 'Americanito · ' : '' ?><?= $p['estado'] === 'completo' ? 'Completo' : $e($p['faltan_txt']) ?> · <?= $e($p['categoria_txt']) ?><?= $p['cancha'] ? ' · ' . $e($p['cancha']) : '' ?></span>
          <?php if ($p['sumados']): ?><small class="tag ok"><?= (int) $p['sumados'] ?> se sumaron</small><?php endif; ?><i>Ver</i></a>
      <?php endforeach; ?></div>
    <?php else: ?>
      <p class="meta" style="margin:0">Todavía no publicaste partidos. Tocá "Armar un partido".</p>
    <?php endif; ?>
  </section>
  <a class="sec" href="club/<?= $e($club['slug']) ?>">Ver la página del club</a>
<?php endif; ?>
</main>
<?= tabbarHtml($tablero, 'ptds') ?><?= menuMovilHtml($pdo, $club['ciudad_nombre'] ?? ($ciudadSlug !== '' ? (resolverCiudad($pdo, $ciudadSlug, false)['nombre'] ?? null) : null), $club ? '<p class="mm-k">Tu sesión</p><a class="mm-i mm-salir" href="clubes.php?salir=1"><i></i><span class="mm-tx"><b>Salir</b><small>Cerrar la sesión del club en este celular</small></span></a>' : '') ?><?= rolJugadorJs() ?>
</body>
</html>
