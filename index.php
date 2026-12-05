<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib-partidos.php';

// ---- Ciudad: ?c=slug (link propio) → cookie recordada → única ciudad activa
$pdo       = getDB();
$rolTop    = rolHtml($pdo);   // se arma antes de mandar la página: lee la sesión de club o admin
$ciudades  = ciudadesActivas($pdo);
$elegir    = isset($_GET['elegir']);
$slugPedido = preg_replace('/[^a-z0-9-]/', '', (string) ($_GET['c'] ?? $_COOKIE['pd_ciudad'] ?? ''));
$ciudadActual = $elegir ? null : resolverCiudad($pdo, $slugPedido, false); // sin ciudad elegida: primero "¿Dónde jugás?"
if ($ciudadActual && ($_COOKIE['pd_ciudad'] ?? '') !== $ciudadActual['slug']) {
    setcookie('pd_ciudad', $ciudadActual['slug'], ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax']);
}
if (!$ciudadActual) {
    require __DIR__ . '/elegir-ciudad.php';   // pantalla para elegir ciudad
    exit;
}
$ciudadId = (int) $ciudadActual['id'];

// Contador de visitas (no cuenta bots)
try { registrarVisita($pdo, $ciudadId); } catch (Throwable $e) { /* el sitio sigue aunque falle el contador */ }

// Banners de auspiciantes activos, agrupados por ubicación
$bannersPorUbic = ['lateral_izq' => [], 'lateral_der' => [], 'footer' => [], 'logo' => []];
if (ajuste('banners_on', '1') === '1') try {
    // Banners de esta ciudad + los que van en todas las ciudades
    $qb = $pdo->prepare("SELECT nombre, imagen, imagen_movil, link, ubicacion, escala, fondo, ajuste, posicion FROM banners WHERE activo = 1 AND (ciudad_id IS NULL OR ciudad_id = :c) ORDER BY orden, id");
    $qb->execute([':c' => $ciudadId]);
    foreach ($qb as $b) {
        $bannersPorUbic[$b['ubicacion']][] = $b;
    }
} catch (Throwable $e) {
    // sin banners si la tabla no está disponible
}
/** Estilo de la imagen según el ajuste del panel: encaje, posición y tamaño */
function estiloImg(array $b): string
{
    $fit    = ($b['ajuste'] ?? '') === 'cover' ? 'cover' : 'contain';
    $pos    = in_array($b['posicion'] ?? '', ['left', 'center', 'right'], true) ? $b['posicion'] : 'center';
    $escala = max(40, min(200, (int) ($b['escala'] ?? 100))) / 100;
    return "object-fit:{$fit};object-position:{$pos} center;transform-origin:{$pos} center;transform:scale({$escala})";
}
function fondoImg(array $b): string
{
    return in_array($b['fondo'] ?? '', ['oscuro', 'claro', 'ninguno'], true) ? $b['fondo'] : 'oscuro';
}
function bannerHtml(array $b): string
{
    $e   = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $img = '<img src="' . $e($b['imagen']) . '" alt="' . $e($b['nombre']) . '" loading="lazy" style="' . estiloImg($b) . '">';
    $cls = 'ban ' . ($b['ubicacion'] === 'footer' ? 'b-footer' : 'b-lateral') . ' ' . fondoImg($b);
    // Footer con versión celular: en pantallas chicas se usa la pieza horizontal 2:1
    if ($b['ubicacion'] === 'footer' && !empty($b['imagen_movil'])) {
        $img = '<picture><source media="(max-width:640px)" srcset="' . $e($b['imagen_movil']) . '">' . $img . '</picture>';
        $cls .= ' tiene-movil';
    }
    return $b['link']
        ? '<a class="' . $cls . '" href="' . $e($b['link']) . '" target="_blank" rel="noopener sponsored">' . $img . '</a>'
        : '<div class="' . $cls . '">' . $img . '</div>';
}
/** Lateral en tablet/celular: usa la versión horizontal si la cargaron; si no, la vertical centrada */
function lateralMovilHtml(array $b): string
{
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $mov = (string) ($b['imagen_movil'] ?? '');
    $img = $mov !== ''
        ? '<img src="' . $e($mov) . '" alt="' . $e($b['nombre']) . '" loading="lazy">'
        : '<img class="vert" src="' . $e($b['imagen']) . '" alt="' . $e($b['nombre']) . '" loading="lazy">';
    $cls = 'lm ' . ($mov !== '' ? 'con-movil' : fondoImg($b));
    return $b['link']
        ? '<a class="' . $cls . '" href="' . $e($b['link']) . '" target="_blank" rel="noopener sponsored">' . $img . '</a>'
        : '<div class="' . $cls . '">' . $img . '</div>';
}
$hayLaterales = $bannersPorUbic['lateral_izq'] || $bannersPorUbic['lateral_der'];
$hayBanners   = $hayLaterales || $bannersPorUbic['footer'] || $bannersPorUbic['logo'];
// Carrusel de logos: se repiten hasta llenar la tira (mínimo 8) y se duplica para que el giro no tenga cortes
$tiraLogos = [];
if ($bannersPorUbic['logo']) {
    while (count($tiraLogos) < 8) {
        $tiraLogos = array_merge($tiraLogos, $bannersPorUbic['logo']);
    }
}
function logoHtml(array $b, bool $copia = false): string
{
    $e   = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $img = '<span class="lg-box ' . fondoImg($b) . '"><img src="' . $e($b['imagen']) . '" alt="' . ($copia ? '' : $e($b['nombre'])) . '" loading="lazy" style="' . estiloImg($b) . '"></span>';
    $aria = $copia ? ' aria-hidden="true" tabindex="-1"' : '';
    return $b['link']
        ? '<a class="lg" href="' . $e($b['link']) . '" target="_blank" rel="noopener sponsored"' . $aria . '>' . $img . '</a>'
        : '<span class="lg"' . ($copia ? ' aria-hidden="true"' : '') . '>' . $img . '</span>';
}

$jsConfig = json_encode([
    'pareja'     => PERMITIR_PAREJA,
    'manana'     => PERMITIR_MANANA,
    'tipos'      => $tipos,
    'estilos'    => $estilos,
    'duracion'   => DURACION_PARTIDO_MIN,
    'categorias' => $categorias,
    'lados'      => $lados,
    'franjas'    => $franjas,
    'ciudad'     => $ciudadActual['slug'],
    'demo'       => (int) ($ciudadActual['demo'] ?? 0) === 1,
    'emergencia' => ['llegada' => EMERGENCIA_LLEGADA_MIN, 'maximo' => EMERGENCIA_MAXIMO_MIN, 'juego' => EMERGENCIA_JUEGO_MIN, 'ofertas' => OFERTAS_EMERGENCIA],
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$ciudad    = htmlspecialchars($ciudadActual['nombre'], ENT_QUOTES, 'UTF-8');
$titulo    = htmlspecialchars(TITULO_PORTADA, ENT_QUOTES, 'UTF-8');
$subtitulo = str_replace('{ciudad}', '<b class="ciu">' . $ciudad . '</b>',htmlspecialchars(SUBTITULO_PORTADA, ENT_QUOTES, 'UTF-8'));
// Jugadores disponibles hoy en esta ciudad (para el hero)
$dispHoy = 0;
try {
    $qh = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN modalidad = 'pareja' THEN 2 ELSE 1 END), 0) FROM disponibilidades WHERE ciudad_id = :c AND fecha_juego = :f AND expira_en >= :a");
    $qh->execute([':c' => $ciudadId, ':f' => date('Y-m-d'), ':a' => date('Y-m-d H:i:s')]);
    $dispHoy = (int) $qh->fetchColumn();
} catch (Throwable $e) { $dispHoy = 0; }
// Resumen por día para el inicio (wizard): partidos abiertos de clubes y jugadores disponibles
$resumen = ['hoy' => ['j' => 0, 'p' => 0], 'manana' => ['j' => 0, 'p' => 0]];
try {
    $qj = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN modalidad = 'pareja' THEN 2 ELSE 1 END), 0) FROM disponibilidades WHERE ciudad_id = :c AND fecha_juego = :f AND expira_en >= :a");
    $qp = $pdo->prepare("SELECT COUNT(*) FROM partidos WHERE ciudad_id = :c AND fecha_juego = :f AND estado = 'abierto' AND expira_en >= :a");
    foreach (['hoy' => date('Y-m-d'), 'manana' => date('Y-m-d', strtotime('+1 day'))] as $k => $f) {
        $args = [':c' => $ciudadId, ':f' => $f, ':a' => date('Y-m-d H:i:s')];
        $qj->execute($args); $resumen[$k]['j'] = (int) $qj->fetchColumn();
        $qp->execute($args); $resumen[$k]['p'] = (int) $qp->fetchColumn();
    }
} catch (Throwable $e) { /* el inicio funciona igual sin números */ }
$resTxt = function (array $r): string {
    $t = [];
    if ($r['p'] > 0) $t[] = $r['p'] === 1 ? '1 partido de club' : $r['p'] . ' partidos de clubes';
    if ($r['j'] > 0) $t[] = $r['j'] === 1 ? '1 jugador' : $r['j'] . ' jugadores';
    return $t ? implode(' · ', $t) : 'Todavía sin avisos';
};
$heroImg = HERO_IMG !== '' ? htmlspecialchars(HERO_IMG, ENT_QUOTES, 'UTF-8') : '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="description" content="Jugadores de pádel buscando partido en <?= $ciudad ?>">
<meta name="theme-color" content="#0e0e10">
<?= iconosHtml() ?><title>ESTOY padel® — <?= $ciudad ?></title>
<?= ogHtml(MARCA . ' — ' . $ciudadActual['nombre'], OG_DESC, urlBase() . 'index.php?c=' . rawurlencode((string) $ciudadActual['slug'])) ?><link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{color-scheme:dark;
  /* Paleta germanbruel.com.ar: negro, gris carbón y amarillo dorado */
  --bg:#111111;--card:#1c1c1ccc;--solid:#1c1c1c;
  --ink:#ffffff;--soft:#a3a3a3;--line:#ffffff14;
  --fill:#ffffff12;--g1:#ffd447;--g2:#ffb300;--ball:#ffc107;--ballInk:#1a1400;--onGold:#1a1400;
  --em:#ff7a1a;--onEm:#1f0d00;
  /* Paleta: negro y azul oscuro de fondo; amarillo → lima para las acciones; lima = clubes e info,
     verde = confirmado/abierto, amarillo = nivel, naranja → rojo = propuestas y admin (naranja intenso = emergencias) */
  --lima:#c6f432;--limaF:#c6f4321f;--verde:#8ee04a;--verdeF:#8ee04a26;--amar:#ffd23f;--amarF:#ffd23f24;--coral:#ff6a3d;--rojo:#ff4d3a;--navy:#0b1633;
  --solo:#ffc107;--pareja:#e5e5e5;--sh:0 0 0 #0000}
:root[data-theme=light]{color-scheme:dark}:root[data-theme=dark]{color-scheme:dark}
*{box-sizing:border-box;min-width:0}
body{margin:0;background:var(--bg);color:var(--ink);font:17px/1.47 Inter,-apple-system,system-ui,sans-serif;letter-spacing:-.011em;overflow-x:clip;-webkit-font-smoothing:antialiased}
body:before{content:"";position:fixed;inset:-20% -10% auto;height:70vh;z-index:-1;pointer-events:none;
  background:radial-gradient(40% 50% at 20% 30%,#ffc10733,transparent 70%),radial-gradient(35% 45% at 80% 20%,#ffb30033,transparent 70%),radial-gradient(30% 40% at 60% 60%,#cdf03a26,transparent 70%);filter:blur(20px)}
button{font:inherit;color:inherit;cursor:pointer;-webkit-tap-highlight-color:transparent}
button:focus-visible,a:focus-visible,input:focus-visible{outline:3px solid #ffc10780;outline-offset:2px}
body{--ancho:1400px}
.wrap{max-width:var(--ancho);margin:0 auto;padding:0 max(5vw,20px)}
/* Con auspiciantes laterales: 1120px para dejarles lugar; en pantallas de 1800px+ vuelve a 1400px */
body.con-laterales{--ancho:1120px}
@media (min-width:1800px){body.con-laterales{--ancho:1400px}}
.grad{background:linear-gradient(135deg,var(--g1),var(--g2))}
.grad,.wa,.nav .go,.h[aria-pressed=true],.chip.end{box-shadow:inset 0 1px 0 #ffffff66,0 8px 22px #ffb30033}

/* Barra superior de vidrio */
.bar{position:sticky;top:0;z-index:10;backdrop-filter:saturate(180%) blur(20px);-webkit-backdrop-filter:saturate(180%) blur(20px);background:#111111cc;border-bottom:1px solid var(--line)}
.bar .wrap{display:flex;align-items:center;justify-content:space-between;min-height:56px;padding-top:6px;padding-bottom:6px}
.logo{display:flex;align-items:center;gap:8px;font-weight:600;font-size:17px}
.pub-top{border:0;border-radius:999px;padding:8px 18px;color:var(--onGold);font-weight:600;font-size:15px;min-height:36px;box-shadow:0 4px 14px #ffc10740}

header{padding:40px 0 8px}
.city{display:inline-flex;align-items:center;gap:6px;font-size:14px;font-weight:600;color:var(--ball);background:#ffc10714;border:1px solid #ffc10733;border-radius:999px;padding:5px 12px;margin-bottom:14px}
.demo-cinta{background:repeating-linear-gradient(-45deg,#ffc107 0 14px,#ffb300 14px 28px);color:#111;text-align:center;font-size:13px;font-weight:700;padding:7px 12px;letter-spacing:.2px}
.demo-cinta span{background:#111;color:#ffc107;border-radius:6px;padding:2px 8px;margin-right:8px;font-weight:800;letter-spacing:1px}
.demo-aviso{display:flex;gap:12px;align-items:flex-start;margin:0 0 16px;padding:14px 16px;border-radius:16px;border:2px solid var(--ball);background:#ffc1071f;color:var(--ink);font-size:15px;line-height:1.45;box-shadow:0 0 0 4px #ffc10714}
.demo-aviso svg{flex:none;color:var(--ball);margin-top:1px}
.demo-aviso b{display:block;color:var(--ball);font-size:17px;margin-bottom:2px}
.city a{color:var(--soft);font-weight:500;margin-left:4px;text-decoration:underline;text-underline-offset:3px}
.city a:hover{color:var(--ink)}
header h1{font-size:clamp(34px,6vw,52px);line-height:1.05;font-weight:700;letter-spacing:-.035em;margin:0;text-wrap:balance}
header p{color:var(--soft);font-size:19px;margin:8px 0 0}
header p .ciu{font-weight:700;color:var(--ink);white-space:nowrap}
/* Hero (desktop): foto en blanco y negro + llamado a la acción */
.hero-pill,.hero-cta,.hero-ok,.hero-foto{display:none}
@media (min-width:900px){
  header{padding-top:28px}
  .hero{position:relative;overflow:hidden;border-radius:28px;min-height:440px;display:flex;align-items:center;padding:56px 56px;margin-bottom:34px;background:radial-gradient(120% 140% at 100% 0%,#2a2a2a 0%,#141414 55%,#0d0d0d 100%);box-shadow:inset 0 0 0 1px var(--line)}
  .hero-foto{display:block;position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:70% 40%;filter:grayscale(1) contrast(1.18) brightness(.92)}
  .hero.con-foto:after{content:"";position:absolute;inset:0;background:linear-gradient(90deg,#0b0b0bf2 0%,#0b0b0bd9 34%,#0b0b0b66 62%,#0b0b0b1a 100%),linear-gradient(0deg,#0b0b0bb3 0%,transparent 40%)}
  .hero-txt{position:relative;z-index:1;max-width:860px}
  .hero h1{font-size:clamp(52px,5.6vw,80px);letter-spacing:-.045em;line-height:.98}
  .hero p{font-size:21px;color:#d4d4d4;margin-top:16px}
  .hero-pill{display:inline-flex;align-items:center;gap:8px;font-size:14px;font-weight:600;color:var(--ball);background:#ffc1071f;border:1px solid #ffc10755;border-radius:999px;padding:6px 14px;margin-bottom:20px;backdrop-filter:blur(6px)}
  .hero-pill i{width:8px;height:8px;border-radius:50%;background:var(--verde);box-shadow:0 0 0 0 #8ee04aaa;animation:latido 1.8s infinite}
  .hero-cta{display:flex;gap:12px;margin-top:30px;flex-wrap:wrap}
  .hero-btn{display:inline-flex;align-items:center;gap:8px;border:0;border-radius:999px;padding:15px 28px;font:inherit;font-size:17px;font-weight:700;cursor:pointer;text-decoration:none;min-height:54px}
  .hero-btn.grad{padding:20px 42px;font-size:21px;font-weight:800;min-height:66px}
  .hero-btn.grad{color:var(--onGold);box-shadow:inset 0 1px 0 #ffffff66,0 10px 30px #ffb30055}
  .hero-btn.grad:hover{transform:translateY(-1px)}
  .hero-btn.sec{background:#ffffff14;color:#fff;box-shadow:inset 0 0 0 1px #ffffff33;backdrop-filter:blur(6px)}
  .hero-btn.sec:hover{background:#ffffff22}
  .hero-ok{display:flex;gap:18px;list-style:none;padding:0;margin:22px 0 0;color:#bdbdbd;font-size:14px}
  .hero-ok li:before{content:"✓";color:var(--verde);font-weight:700;margin-right:6px}
}
@keyframes latido{0%{box-shadow:0 0 0 0 #8ee04aaa}70%{box-shadow:0 0 0 9px #8ee04a00}100%{box-shadow:0 0 0 0 #8ee04a00}}
@media (prefers-reduced-motion:reduce){.hero-pill i{animation:none}}

/* Control segmentado estilo iOS */
.seg{display:inline-grid;grid-template-columns:1fr 1fr;background:var(--fill);border-radius:10px;padding:2px;margin-top:26px;width:min(100%,280px)}
.seg button{border:0;background:none;border-radius:8px;padding:7px 0;font-size:15px;font-weight:500;min-height:36px}
.seg button[aria-pressed=true]{background:#2c2c2c;color:var(--ball);box-shadow:inset 0 0 0 1px #ffc10740,0 3px 8px #0006;font-weight:600}

/* Tira de horarios */
.hours{display:flex;gap:10px;overflow-x:auto;scroll-snap-type:x mandatory;padding:22px 2px 26px;scrollbar-width:none}
.hours::-webkit-scrollbar{display:none}
.h{flex:none;scroll-snap-align:start;width:62px;min-height:66px;border:0;background:var(--card);backdrop-filter:blur(20px);border-radius:16px;padding:10px 0;text-align:center;box-shadow:var(--sh),inset 0 0 0 1px var(--line);transition:transform .2s;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:5px}
.h:active{transform:scale(.95)}
.h b{display:block;font-size:20px;font-weight:600;letter-spacing:-.02em;font-variant-numeric:tabular-nums}
/* Con jugadores: un solo punto amarillo + la cantidad (entra aunque sean muchos). Libre: solo la hora. */
.h .hn{display:inline-flex;align-items:center;gap:4px;font-size:13px;font-weight:700;line-height:1;color:var(--g1);font-variant-numeric:tabular-nums}
.h .hn i{width:7px;height:7px;border-radius:50%;background:currentColor;flex:none}
.hlab .hl-p{display:inline-block;width:7px;height:7px;border-radius:50%;background:var(--g1);vertical-align:middle;margin:0 1px 2px}
.h.off{opacity:.3}
.h[aria-pressed=true]{background:linear-gradient(135deg,var(--g1),var(--g2));color:var(--onGold);box-shadow:0 8px 20px #ffc1074d}
.h[aria-pressed=true] .hn{color:var(--onGold)}

/* Filtros */
.chips{display:flex;flex-wrap:wrap;gap:8px}
.chip{border:0;background:var(--fill);border-radius:999px;padding:7px 15px;min-height:36px;font-size:15px;font-weight:500}
.chip[aria-pressed=true]{background:var(--ink);color:var(--bg)}
#chipsTipo .chip[aria-pressed=true]{background:var(--lima);color:#141a00}
.chip.solo[aria-pressed=true]{background:var(--solo);color:var(--onGold)}
.chip.pareja[aria-pressed=true]{background:var(--pareja);color:#111}
.count{color:var(--soft);font-size:15px;margin:22px 0 12px}
/* Partidos que buscan jugador */
.ptds{margin:0 0 34px;padding:16px 16px 14px;border-radius:22px;background:linear-gradient(180deg,#c6f4321c,#c6f43208);box-shadow:inset 0 0 0 1.5px #c6f43255}
.ptds-tag{display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:700;letter-spacing:.02em;text-transform:uppercase;color:#141a00;background:var(--lima);border-radius:999px;padding:4px 10px}
.ptds-h{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin:10px 0 2px}
.ptds-h h2{margin:0}
.ptds-h a{font-size:14px;font-weight:600;color:var(--lima);white-space:nowrap;margin-top:8px}
.ptds-sub{margin:0 0 12px;font-size:14px;color:#d6e4b0}
.ptds .chips{margin:0 0 10px!important;padding:0!important}
.jugs-t{margin:0;font-size:30px;font-weight:700;line-height:1.1;letter-spacing:-.03em}
.jugs-sub{margin:4px 0 14px;font-size:15px;color:var(--soft)}
#chips{margin-top:10px}
#chips .chip{min-height:32px;padding:5px 13px;font-size:14px}
.ptds .chip[aria-pressed=true]{background:var(--lima);color:#141a00}
.ptd b{font-size:26px;letter-spacing:-.03em;line-height:1.1}
/* Tarjeta de partido: mismo tamaño que la de jugadores, con el logo del club */
.ptds .list{margin:0}
@media (max-width:640px){.ptds{margin-inline:calc(-1 * max(5vw,20px));padding-inline:max(5vw,20px);border-radius:0;box-shadow:inset 0 1.5px 0 #c6f43255,inset 0 -1.5px 0 #c6f43255}}
.ptc{box-shadow:var(--sh),inset 0 0 0 1.5px #c6f43255}
.ptc-club{display:flex;align-items:center;gap:12px}
.clogo{width:54px;height:54px;border-radius:14px;overflow:hidden;flex:none;display:grid;place-items:center;background:#fff;box-shadow:0 0 0 1px #ffffff1f}
.clogo img{width:100%;height:100%;object-fit:contain}
.clogo.ini{background:linear-gradient(135deg,#c6f432,#8fd61a);color:#141a00;font-weight:800;font-size:19px;letter-spacing:-.02em}
.ptc-club strong{display:block;font-size:19px;line-height:1.2;letter-spacing:-.01em}
.ptc-club small{display:flex;align-items:center;gap:4px;margin-top:3px;color:#e3b341;font-weight:500;font-size:12px;letter-spacing:.01em}
.ptc-club small svg{flex:none;opacity:.9}
.ptc-club small span{color:var(--soft);font-weight:400}
.fmtx{color:#e3b341;font-weight:700}
.tag.ptf{background:var(--ball);color:var(--onGold);font-weight:700}
.tag.nivel{background:var(--amarF);color:var(--amar)}
.ptc-s{font-size:14px;color:var(--verde);font-weight:600;margin-top:-4px}
/* Ya me sumé a este partido */
.ptc-yo{display:flex;align-items:center;gap:6px;font-size:14px;font-weight:700;color:#5ac8fa;background:#5ac8fa14;border:1px solid #5ac8fa40;border-radius:12px;padding:8px 12px}
/* Tus partidos (etiqueta "Jugador · <nombre>") */
.tus h4{margin:14px 0 6px;font-size:13px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--soft)}
.tus h4:first-child{margin-top:0}
.tus-f{display:flex;align-items:center;gap:10px;padding:10px 0;border-top:1px solid #ffffff14}
.tus-i{flex:1;min-width:0;display:flex;align-items:center;gap:10px;color:inherit;text-decoration:none;background:none;border:0;padding:0;font:inherit;text-align:left;cursor:pointer}
.tus-i>b{font-size:17px;font-weight:800;min-width:48px}
.tus-i>span{flex:1;min-width:0;display:flex;flex-direction:column}
.tus-f strong{font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tus-f small{font-size:13px;color:var(--soft)}
.tus-b{flex:none;border:0;background:var(--fill);color:var(--ink);border-radius:12px;min-height:40px;padding:0 12px;font:inherit;font-size:14px;font-weight:600;text-decoration:none;display:inline-grid;place-items:center;cursor:pointer}
.tus-b.baja{color:#ff3b30}
.ptds-vacio{display:flex;align-items:center;gap:14px;padding:14px 16px;border-radius:18px;background:var(--limaF);box-shadow:inset 0 0 0 1px #c6f43240;color:#eef8d0;font-size:15px;text-decoration:none}
.ptds-vacio b{color:var(--ink)}.ptds-vacio span{flex:1}.ptds-vacio i{font-style:normal;color:var(--lima);font-weight:700;white-space:nowrap}
.ptds-vacio a{text-decoration:none}

/* Tarjetas */
main{padding-bottom:130px}
main:has(+ .rail),main:has(+ .sponsors){padding-bottom:40px}
.list{display:grid;gap:16px;grid-template-columns:repeat(auto-fill,minmax(min(100%,330px),1fr))}
.card{background:var(--card);backdrop-filter:blur(30px);-webkit-backdrop-filter:blur(30px);border-radius:22px;padding:20px;box-shadow:var(--sh),inset 0 0 0 1px var(--line);display:flex;flex-direction:column;gap:14px;animation:up .45s cubic-bezier(.2,.8,.2,1) both;transition:transform .25s,box-shadow .25s}
.card:hover{transform:translateY(-2px);box-shadow:0 12px 30px #00000066,inset 0 0 0 1px var(--line)}
.card.mine{box-shadow:inset 0 0 0 2px var(--g1)}
@keyframes up{from{opacity:0;transform:translateY(12px)}}
@media (prefers-reduced-motion:reduce){.card{animation:none}}
.head{display:flex;align-items:center;justify-content:space-between;gap:10px}
.time{font-size:34px;font-weight:700;letter-spacing:-.04em;line-height:1;font-variant-numeric:tabular-nums}
.time small{font-size:17px;color:var(--soft);font-weight:500;letter-spacing:0}
.tag{font-size:13px;font-weight:600;border-radius:999px;padding:4px 11px;white-space:nowrap}
.tag.solo{background:#ffc1071a;color:var(--solo)}
.tag.pareja{background:#ffffff14;color:var(--pareja)}
/* "Tu aviso": va sobre el borde de la tarjeta, así no empuja las etiquetas a otra línea */
.card.mine{position:relative}
.mio{position:absolute;top:-10px;left:18px;font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;line-height:1;padding:5px 10px;border-radius:999px;background:var(--ball);color:var(--ballInk);box-shadow:0 0 0 3px #0e0e10;pointer-events:none}
.players{display:flex;flex-direction:column;gap:10px}
.p{display:flex;align-items:center;gap:12px}
.av-ilu{overflow:hidden;padding:0;box-shadow:inset 0 0 0 1px #ffc10755}
.av-ilu svg{display:block;width:100%;height:100%}
.av-foto{overflow:hidden;padding:0;box-shadow:inset 0 0 0 1px #ffc10755}
.av-foto img{display:block;width:100%;height:100%;object-fit:cover}
/* Foto de perfil en el formulario */
.fotoc{display:flex;align-items:center;gap:14px}
.fotob{width:64px;height:64px;flex:none;border-radius:50%;padding:0;overflow:hidden;display:grid;place-items:center;border:1.5px dashed #ffc10780;background:#ffc1070d;color:var(--ball)}
.fotob.con{border-style:solid}
.fotob img{width:100%;height:100%;object-fit:cover}
.fotoc .hint{margin:2px 0 0}
.perf{display:flex;flex-wrap:wrap;align-items:center;gap:2px 8px;margin:-6px 0 18px;padding:10px 12px;border-radius:12px;background:#ffffff0a;color:var(--soft);font-size:14px}
.av{width:38px;height:38px;border-radius:50%;display:grid;place-items:center;font-weight:600;font-size:14px;color:var(--ball);flex:none;box-shadow:inset 0 0 0 1px #ffc10733}
.p strong{font-weight:600;display:block;line-height:1.2;font-size:16px}
.p small{color:var(--soft);font-size:14px}
.lvl{margin-left:auto;font-weight:600;font-size:14px;background:var(--amarF);color:var(--amar);border-radius:8px;padding:3px 9px;white-space:nowrap}
.note{color:var(--soft);font-size:15px;margin:0;line-height:1.4}
.actions{display:flex;gap:8px;margin-top:auto}
.wa{flex:1;display:flex;align-items:center;justify-content:center;gap:8px;color:var(--onGold);font-weight:600;font-size:16px;text-decoration:none;border-radius:14px;min-height:48px;background:linear-gradient(135deg,var(--g1),var(--g2));box-shadow:0 6px 16px #ffc10733;transition:filter .2s}
.wa:hover{filter:brightness(1.08)}
.tag.ig{display:inline-flex;align-items:center;gap:5px}
a.igl{display:flex;align-items:center;gap:12px;padding:10px 14px 10px 10px;border-radius:14px;margin-bottom:10px;background:var(--fill);border:1px solid #ffffff1f;color:var(--ink);text-decoration:none;transition:border-color .2s}
a.igl:hover{border-color:#ffc10780}
.igc{display:flex;color:var(--soft)}
.ig-aviso{margin:-4px 0 12px!important;font-size:12.5px!important;color:var(--soft);text-align:left;line-height:1.4}
.igmini{display:inline-flex;align-items:center;justify-content:center;vertical-align:-3px;margin-left:8px;width:22px;height:22px;padding:0;border:0;border-radius:7px;background:#ffc1071f;color:var(--ball);cursor:pointer}
.igmini:hover{background:#ffc10740}
button.tag.ig{border:0;font:inherit;cursor:pointer;color:var(--ball);background:#ffc1071a}
button.tag.ig:hover{background:#ffc10733}
.igb{flex:none;display:grid;place-items:center;width:40px;height:40px;border-radius:11px;background:#ffc10714;border:1px solid #ffc10740;color:var(--ball)}
.igt{flex:1;display:flex;flex-direction:column;line-height:1.25;min-width:0}
.igt b{font-size:16px;font-weight:600}
.igt small{font-size:14px;color:var(--soft);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.igc{color:var(--soft);font-size:24px;line-height:1}
.telw.at b{padding-right:2px;border-right:0}
.telw.at input.txt{padding-left:2px!important}
.opcional{font-weight:500;color:var(--soft);font-size:13px}
button.wa{border:0;cursor:pointer;font-family:inherit}
.dlg .lab{display:block;font-size:13px;font-weight:600;color:var(--soft);margin:0 0 6px}
.dlg .nota{font-size:12.5px;color:var(--soft);margin:-4px 0 14px;line-height:1.45}
.dlg a.wa{margin-bottom:10px}
.demo-pasos{list-style:none;counter-reset:paso;padding:0;margin:0 0 18px;display:grid;gap:16px}
.demo-pasos li{counter-increment:paso;position:relative;padding-left:40px;font-size:14.5px;line-height:1.4;color:var(--soft)}
.demo-pasos li:before{content:counter(paso);position:absolute;left:0;top:0;width:28px;height:28px;border-radius:50%;display:grid;place-items:center;font-weight:700;font-size:14px;color:var(--ball);background:#ffc1071f;box-shadow:inset 0 0 0 1px #ffc10755}
.demo-pasos b{display:block;color:var(--ink);font-size:16px;font-weight:600;line-height:1.3;margin-bottom:2px}
.demo-msg{display:block;white-space:pre-line;margin-top:8px;padding:12px 14px;border-radius:4px 14px 14px 14px;background:#ffffff12;color:var(--ink);font-size:14px;line-height:1.45}
.del{border:0;background:var(--fill);border-radius:14px;min-height:48px;padding:0 16px;font-size:15px;font-weight:500;color:#ff3b30}
.empty{grid-column:1/-1;text-align:center;padding:56px 20px;border-radius:22px;background:var(--card);color:var(--soft);box-shadow:inset 0 0 0 1px var(--line)}
.empty h3{color:var(--ink);font-size:22px;margin:0 0 6px;letter-spacing:-.02em}
.sample{color:var(--soft);font-size:13px;margin:28px 0 0;text-align:center}

/* Botón flotante en celular */
.fab{position:fixed;left:50%;bottom:calc(20px + env(safe-area-inset-bottom));transform:translateX(-50%);border:0;border-radius:999px;padding:0 28px;color:var(--onGold);font-weight:600;font-size:17px;min-height:54px;white-space:nowrap;box-shadow:0 12px 30px #ffc10759;display:none}
@media (max-width:640px){.fab{display:block}.pub-top{display:none}header{padding-top:28px}}

/* Hoja para publicar */
.sheet{position:fixed;inset:0;display:none;align-items:flex-end;justify-content:center;background:#0006;backdrop-filter:blur(6px);z-index:20}
.sheet.open{display:flex}
@media (min-width:641px){.sheet{align-items:center}}
.box{background:var(--solid);width:100%;max-width:500px;border-radius:28px 28px 0 0;padding:10px 22px calc(26px + env(safe-area-inset-bottom));max-height:92dvh;overflow:auto;animation:sh .35s cubic-bezier(.2,.8,.2,1)}
@keyframes sh{from{transform:translateY(40px);opacity:0}}
@media (min-width:641px){.box{border-radius:28px;padding-top:22px}}
.grab{width:36px;height:5px;border-radius:5px;background:var(--fill);margin:0 auto 16px}
@media (min-width:641px){.grab{display:none}}
.steps{display:flex;gap:6px;margin-bottom:20px}
.steps i{flex:1;height:4px;border-radius:4px;background:var(--fill)}
.steps i.on{background:linear-gradient(90deg,var(--g1),var(--g2))}
.box h2{font-size:28px;line-height:1.1;margin:0;letter-spacing:-.03em}
.box p.sub{color:var(--soft);margin:4px 0 22px;font-size:15px}
.opts{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:22px}
.opt{border:0;background:var(--fill);border-radius:18px;padding:16px;text-align:left;min-height:56px}
.opt b{display:block;font-size:17px;font-weight:600}
.opt small{color:var(--soft);font-size:14px}
.opt[aria-pressed=true]{background:linear-gradient(135deg,#ffc1071f,#ffb3001f);box-shadow:inset 0 0 0 2px var(--g1)}
.lab{font-weight:600;font-size:15px;margin:0 0 10px;display:block}
.row{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:22px}
/* Campo del PIN: ancho suficiente para ver los 4 dígitos, fuente monoespaciada (todos los puntos iguales) */
.pinw{position:relative;width:100%;max-width:260px;margin-bottom:16px}
.pinw input.txt.pin{margin:0}
.ojo{position:absolute;right:6px;top:50%;transform:translateY(-50%);width:40px;height:40px;display:grid;place-items:center;border:0;background:none;color:var(--soft);border-radius:10px}
.ojo:hover{color:var(--ink)}
.ojo[aria-pressed=true] .tacha{display:none}
/* El input real queda invisible encima; lo que se ve son 4 casilleros fijos (.pin-slots) que arma pintarPin() */
input.txt.pin{color:transparent;-webkit-text-fill-color:transparent;caret-color:transparent;font-size:16px;letter-spacing:0;text-indent:0;padding:0 52px 0 16px;min-height:66px;box-shadow:inset 0 0 0 1.5px #ffffff26;transition:box-shadow .2s}
input.txt.pin::placeholder{color:transparent;-webkit-text-fill-color:transparent}
input.txt.pin::selection{background:transparent}
input.txt.pin:focus-visible{outline:none;box-shadow:inset 0 0 0 1.5px #ffc10766}
.pin-slots{position:absolute;left:12px;right:52px;top:0;bottom:0;display:flex;align-items:center;justify-content:center;gap:10px;pointer-events:none}
.pin-slots i{width:36px;height:44px;border-radius:10px;display:grid;place-items:center;font:700 24px/1 Inter,system-ui,sans-serif;font-style:normal;color:var(--ink);background:#ffffff0a;box-shadow:inset 0 -2px 0 #ffffff33;transition:box-shadow .15s,background .15s}
.pin-slots i.lleno{background:#ffffff17;box-shadow:inset 0 -2px 0 #ffffff55}
.pin-slots i.on{box-shadow:inset 0 0 0 2px var(--g1)}
input.txt{width:100%;background:var(--fill);border:0;border-radius:14px;color:var(--ink);font-size:17px;padding:14px 16px;min-height:52px;margin-bottom:16px}
.nav{display:flex;gap:10px;margin-top:6px}
.nav button{flex:1;min-height:54px;border-radius:16px;border:0;background:var(--fill);font-weight:600;font-size:17px}
.nav .go{color:var(--onGold);background:linear-gradient(135deg,var(--g1),var(--g2))}
.hint{font-size:14px;color:var(--soft);margin:-6px 0 16px}
.aviso-msg{position:fixed;top:72px;left:50%;transform:translateX(-50%);background:linear-gradient(135deg,var(--g1),var(--g2));color:var(--onGold);padding:12px 20px;border-radius:999px;font-weight:600;font-size:15px;display:none;z-index:30;box-shadow:inset 0 1px 0 #ffffff66,0 10px 30px #0009;white-space:nowrap;max-width:calc(100vw - 32px);overflow:hidden;text-overflow:ellipsis}

.hidden{display:none!important}
.h{width:72px}.h b{font-size:17px}
.desde{font-size:13px;color:var(--soft);font-weight:500;margin-top:2px}
.chip.in{background:linear-gradient(135deg,#ffc10726,#ffb30026);color:var(--ink)}
.chip.end{background:linear-gradient(135deg,var(--g1),var(--g2));color:var(--onGold)}
.time.r{font-size:30px}
.time{white-space:nowrap}
.carr{position:relative}
.carr:before,.carr:after{content:"";position:absolute;top:0;bottom:0;width:36px;z-index:1;pointer-events:none}
.carr:before{left:0;background:linear-gradient(90deg,var(--bg),transparent)}
.carr:after{right:0;background:linear-gradient(-90deg,var(--bg),transparent)}
.arr{position:absolute;top:50%;transform:translateY(-50%);z-index:2;width:40px;height:40px;border-radius:50%;border:0;background:var(--solid);box-shadow:0 4px 14px #0000002e;font-size:24px;line-height:1;display:grid;place-items:center;padding-bottom:3px}
.arr.prev{left:0}.arr.next{right:0}
@media (min-width:641px){.carr{padding:0 50px}.carr:before{left:50px}.carr:after{right:50px}}
.carr.vacia:before,.carr.vacia:after,.carr.vacia .arr{display:none}
.arr[disabled]{opacity:0;pointer-events:none}
.hours{scroll-behavior:smooth;padding-inline:4px}
@media (max-width:640px){.arr{display:none}.carr:before,.carr:after{width:14px}}
.h.has{box-shadow:var(--sh),inset 0 0 0 1.5px #ffc10766}
.card>.tags{justify-content:flex-start}
.hlab{margin:22px 0 0!important}
.hours{padding-top:12px!important}
.card{gap:12px}
@media (max-width:640px){
  .chips{flex-wrap:nowrap;overflow-x:auto;scrollbar-width:none;margin-inline:calc(-1 * max(5vw,20px));padding-inline:max(5vw,20px)}
  .chips::-webkit-scrollbar{display:none}
  .chip{flex:none}
  .time,.time.r{font-size:28px}
  .card{padding:18px}
  header h1{font-size:34px}
}
.seg button{display:flex;flex-direction:column;align-items:center;line-height:1.15;padding:8px 0}
.seg button small{font-size:12px;color:var(--soft);font-weight:500}
.seg{width:min(100%,320px)}
.daytitle{font-size:clamp(24px,4vw,30px);font-weight:700;letter-spacing:-.03em;margin:26px 0 2px;line-height:1.1}
.daytitle span{color:var(--soft);font-weight:500}
.count{margin:0 0 14px}
.hlab{font-size:13px;color:var(--soft);margin:22px 0 -12px;font-weight:500}
.when{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap}
.date{font-size:15px;font-weight:600;color:var(--soft)}
.date b{color:var(--g1);font-weight:700}
.tags{display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end}
.tag.tipo{background:var(--limaF);color:var(--lima)}
.tag.estilo{background:var(--amarF);color:var(--amar)}
.chips + .chips{margin-top:8px}
.sum{background:var(--fill);border-radius:16px;padding:14px 16px;margin-bottom:18px;font-size:15px}
.sum b{display:block;font-size:20px;letter-spacing:-.02em}
.opts.three{grid-template-columns:repeat(3,1fr)}
.hp{position:absolute;left:-9999px;opacity:0}
.more{border:0;background:none;color:var(--soft);font-size:13px;padding:6px 4px;min-height:32px;text-decoration:underline;text-underline-offset:3px}
.err{color:#ff6b60;font-size:15px;margin:0 0 14px;font-weight:500;background:#ff3b301a;border:1px solid #ff3b3055;border-radius:14px;padding:12px 14px;line-height:1.4}
.telw{display:flex;align-items:center;background:var(--fill);border-radius:14px;margin-bottom:16px;min-height:52px}
.telw:focus-within{outline:3px solid #ffc10780;outline-offset:2px}
.telw b{padding:0 12px 0 16px;margin-right:2px;border-right:1px solid #ffffff26;color:var(--soft);font-weight:600;font-size:17px;white-space:nowrap;line-height:28px}
.telw input.txt{margin:0;background:none;padding-left:12px!important}
.telw input.txt:focus-visible{outline:none}
.telw.bad{box-shadow:0 0 0 1px #ff3b30aa}
.p2{border-top:1px solid var(--line);padding-top:18px;margin-top:4px}
.dlg::backdrop{background:#0006;backdrop-filter:blur(6px)}
/* Confirmación de aviso publicado: grande y centrada, se cierra solo con el botón */
.dlg-pub{border:0;border-radius:28px;padding:40px 32px 32px;background:var(--solid);color:var(--ink);width:min(92vw,520px);text-align:center;box-shadow:0 0 0 1px #ffc10755,0 30px 80px #000c}
.dlg-pub::backdrop{background:#000b;backdrop-filter:blur(8px)}
.dlg-pub[open]{animation:pubIn .35s cubic-bezier(.2,.9,.3,1.2)}
@keyframes pubIn{from{opacity:0;transform:scale(.9)}to{opacity:1;transform:none}}
.pub-ok-ico{width:96px;height:96px;margin:0 auto 20px;border-radius:50%;display:grid;place-items:center;color:var(--onGold);background:linear-gradient(135deg,var(--g1),var(--g2));box-shadow:0 0 0 10px #ffc1071f,0 12px 30px #ffb30055}
.dlg-pub h3{margin:0;font-size:clamp(26px,6vw,34px);line-height:1.1;letter-spacing:-.03em;text-wrap:balance}
.pub-ok-cuando{margin:10px 0 0;color:var(--ball);font-weight:600;font-size:18px}
.pub-ok-pasos{list-style:none;padding:0;margin:24px 0 28px;text-align:left;display:grid;gap:12px}
.pub-ok-pasos li{background:#ffffff0d;border-radius:14px;padding:12px 14px;font-size:15.5px;color:var(--soft);line-height:1.4}
.pub-ok-pasos b{color:var(--ink)}
.pub-ok-btn{width:100%;border:0;border-radius:16px;min-height:58px;font:inherit;font-size:19px;font-weight:700;color:var(--onGold);cursor:pointer;box-shadow:inset 0 1px 0 #ffffff66,0 10px 26px #ffb30044}
@media (max-width:640px){.dlg-pub{padding:32px 20px 22px}.pub-ok-ico{width:80px;height:80px}}
@media (prefers-reduced-motion:reduce){.dlg-pub[open]{animation:none}}
.brand{font-weight:800;letter-spacing:.01em}.brand b{color:var(--ball);font-weight:800}
.logo-img{height:50px;width:auto;max-width:260px;object-fit:contain;display:block}
/* Banners de auspiciantes */
.rail{display:none}
.ban{display:block;border-radius:14px;overflow:hidden;box-shadow:inset 0 0 0 1px var(--line);background:#0d0d0d}
.ban img{display:block;width:100%;height:100%}
.ban.b-footer{aspect-ratio:6/1}.ban.b-lateral{aspect-ratio:160/600}
.ban.claro{background:#fff}.ban.ninguno{background:none;box-shadow:none}
.sponsors{border-top:1px solid var(--line);padding:28px 0 120px;margin-top:10px}
.sp-lab{font-size:13px;color:var(--soft);margin:0 0 12px;font-weight:500}
.sp-row{display:flex;flex-wrap:wrap;gap:14px;justify-content:center;align-items:center}
.sp-row .ban{max-width:728px;width:100%}
.sp-full{display:grid;gap:14px;margin-bottom:18px}
/* Carrusel de logos: 7 por tira en compu, 4 en celular */
.marq{--n:7;overflow:hidden;margin-bottom:18px;-webkit-mask-image:linear-gradient(90deg,transparent,#000 6%,#000 94%,transparent);mask-image:linear-gradient(90deg,transparent,#000 6%,#000 94%,transparent)}
.marq-t{display:flex;width:max-content;animation:marq var(--dur,24s) linear infinite;will-change:transform}
.marq:hover .marq-t{animation-play-state:paused}
.lg{flex:none;width:calc((min(var(--ancho),100vw) - 2 * max(5vw,20px)) / var(--n));padding:0 10px;display:block}
.lg-box{display:flex;align-items:center;justify-content:center;height:80px;padding:10px 14px;border-radius:14px;overflow:hidden;box-shadow:inset 0 0 0 1px var(--line);transition:transform .25s,box-shadow .25s}
.lg-box.oscuro{background:#ffffff0a}.lg-box.claro{background:#fff}.lg-box.ninguno{background:none;box-shadow:none}
.lg-box img{display:block;width:100%;height:100%}
.lg:hover .lg-box{transform:translateY(-3px);box-shadow:inset 0 0 0 1px #ffc10780,0 8px 20px #0006}
@keyframes marq{to{transform:translateX(-50%)}}
@media (max-width:640px){.marq{--n:3.5}.lg-box{height:64px;padding:8px 10px}}
/* Footer con versión celular */
.ban picture{display:block;width:100%;height:100%}
@media (max-width:640px){.ban.b-footer.tiene-movil{aspect-ratio:2/1}.ban.tiene-movil img{object-fit:cover!important;object-position:center!important;transform:none!important}}
/* Laterales en tablet (2 columnas) y celular (1, rotando a todo el ancho) */
.latm{margin-bottom:18px}
.latm-t{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.lm{display:block;aspect-ratio:2/1;border-radius:14px;overflow:hidden;box-shadow:inset 0 0 0 1px var(--line);background:#0d0d0d}
.lm.claro{background:#fff}.lm.ninguno{background:none;box-shadow:none}
.lm img{display:block;width:100%;height:100%;object-fit:cover}
.lm img.vert{object-fit:contain;padding:8px}
.latm-dots{display:none}
@media (max-width:640px){
  .latm-t{display:flex;gap:0;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:none;border-radius:14px}
  .latm-t::-webkit-scrollbar{display:none}
  .latm-t .lm{flex:0 0 100%;scroll-snap-align:center;border-radius:14px}
  .latm-dots{display:flex;justify-content:center;gap:6px;margin-top:10px}
  .latm-dots button{width:7px;height:7px;padding:0;border:0;border-radius:99px;background:#ffffff33;transition:width .25s,background .25s}
  .latm-dots button.on{width:20px;background:var(--ball)}
}
@media (min-width:1500px){.latm{display:none}}
@media (min-width:1500px){
  .rail{display:flex;flex-direction:column;gap:14px;position:fixed;top:84px;width:160px;z-index:5}
  .rail-l{left:max(16px,calc(50vw - 560px - 200px))}
  .rail-r{right:max(16px,calc(50vw - 560px - 200px))}
  .sp-small{display:none}
}
@media (min-width:1800px){
  .rail-l{left:max(16px,calc(50vw - 700px - 200px))}
  .rail-r{right:max(16px,calc(50vw - 700px - 200px))}
}
.bar-r{display:flex;align-items:center;gap:14px}
.rol{flex:none;display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:700;border-radius:999px;padding:6px 11px;min-height:34px;text-decoration:none;white-space:nowrap;color:var(--lima);background:#c6f43214;border:1px solid #c6f43240}
.rol i{width:7px;height:7px;border-radius:50%;background:currentColor;flex:none}
.rol span{max-width:120px;overflow:hidden;text-overflow:ellipsis}
.rol:hover{color:var(--lima);border-color:var(--lima)}
.rol-club{color:var(--verde);background:#8ee04a18;border-color:#8ee04a55}.rol-club:hover{color:var(--verde);border-color:var(--verde)}
.rol-admin{color:#ff7a3d;background:linear-gradient(135deg,#ff8a1a1f,#ff3b301f);border-color:#ff5a3a66}.rol-admin:hover{color:#ff9a5a;border-color:#ff7a3d}
.rol-jug{color:#5ac8fa;background:#5ac8fa14;border-color:#5ac8fa55}.rol-jug:hover{color:#8ad9ff;border-color:#5ac8fa}
.rol b{font-weight:800}.rol b+span{font-weight:600}
.rol[hidden]{display:none}
@media (max-width:640px){.rol{font-size:12px;padding:5px 9px;min-height:32px}.rol span{max-width:76px}.rol-jug span{display:none}}   /* en el celu alcanza con "Jugador": la ciudad no se corta *//* Inicio en el celular: limpio, la ciudad manda. Sin "Paso 1 de 2" ni "Acceso Club" (los clubes entran por "Soy club").
   Si ya entraste como club, admin o jugador, ese indicador sí se ve. Selectores reforzados porque app.css carga después. */
@media (max-width:640px){
  .wiz-hola .wiz-k{display:none}
  .wiz-hola h1{margin-top:0}
  .wiz-pills .rol-acc{display:none}
  .wiz-pills .wiz-city span{max-width:180px}
}
.city-top{display:inline-flex;align-items:center;gap:6px;font-size:14px;font-weight:600;color:var(--ball);background:#ffc10714;border:1px solid #ffc10733;border-radius:999px;padding:7px 12px;min-height:36px;text-decoration:none;white-space:nowrap}
.city-top span{max-width:160px;overflow:hidden;text-overflow:ellipsis}
.city-top .chev{opacity:.8}
.city-top:hover{background:#ffc10726;border-color:#ffc10766}
.how{border:0;background:none;color:var(--soft);font-size:15px;font-weight:500;padding:8px 2px;text-decoration:underline;text-decoration-color:#ffc10766;text-underline-offset:4px}
.how:hover{color:var(--ball)}
@media (max-width:640px){.bar-r{gap:8px}.city-top{font-size:13px;padding:6px 10px}.city-top span{max-width:120px}.logo-img{max-width:150px}.how .how-t{display:none}.how{width:34px;height:34px;padding:0;border:1px solid var(--line);border-radius:999px;text-decoration:none;display:inline-grid;place-items:center}.how:before{content:"?";font-weight:700;font-size:16px;color:var(--ball)}}
@media (max-width:400px){.bar-r{gap:6px}.city-top .chev,.bar-r .rol-jug i,.wiz-pills .rol-jug i{display:none}.bar-r .city-top,.bar-r .rol{padding-left:8px;padding-right:8px}.bar-r .city-top{font-size:12.5px}}   /* celus angostos: la flechita cede lugar al nombre de la ciudad */
.faq{border:0;border-radius:24px;padding:0;background:var(--solid);color:var(--ink);width:min(94vw,620px);max-height:88dvh;box-shadow:0 30px 80px #000c,inset 0 0 0 1px var(--line)}
.faq::backdrop{background:#000a;backdrop-filter:blur(6px)}
.faq-head{position:sticky;top:0;background:var(--solid);display:flex;align-items:center;justify-content:space-between;padding:20px 22px 14px;border-bottom:1px solid var(--line);z-index:1}
.faq-head h2{margin:0;font-size:24px;letter-spacing:-.02em}
.faq-x{border:0;background:var(--fill);width:38px;height:38px;border-radius:50%;font-size:20px;line-height:1}
.faq-body{padding:8px 22px 24px}
.faq-body h3{font-size:13px;color:var(--ball);font-weight:600;margin:22px 0 6px;letter-spacing:.02em}
.faq-body details{border-bottom:1px solid var(--line)}
.faq-body summary{cursor:pointer;list-style:none;padding:14px 28px 14px 0;font-weight:600;font-size:16px;position:relative}
.faq-body summary::-webkit-details-marker{display:none}
.faq-body summary:after{content:"+";position:absolute;right:2px;top:12px;color:var(--ball);font-size:20px;font-weight:400}
.faq-body details[open] summary:after{content:"–"}
.faq-body details p,.faq-body li{color:var(--soft);font-size:15px;margin:0 0 12px}
.faq-body ul{padding-left:18px;margin:0 0 14px}
@media (max-width:640px){.how{font-size:14px}.faq{width:100vw;max-width:100vw;max-height:92dvh;margin:auto 0 0;border-radius:24px 24px 0 0}}
.dlg{border:0;border-radius:24px;padding:26px 22px;background:var(--solid);color:var(--ink);width:min(92vw,380px)}
.dlg h3{margin:0 0 6px;font-size:22px;letter-spacing:-.02em}
.dlg p{color:var(--soft);margin:0 0 16px;font-size:15px}
.loadbox{grid-column:1/-1;display:flex;justify-content:center;padding:60px 0;color:var(--soft)}
/* ===== Jugador de emergencias: en la tarjeta es un detalle secundario; manda el aviso común (dorado).
   El naranja queda solo dentro de su explicación, del formulario y de la oferta. ===== */
.emx{align-self:flex-start;display:inline-flex;align-items:center;gap:6px;min-height:40px;margin:-4px 0 -6px;padding:0;border:0;background:none;color:var(--soft);font-size:14px;font-weight:500}
.emx svg:first-child{color:var(--ball)}
.emx svg{flex:none}
.emx:hover{color:var(--ink)}
.tag.em{display:inline-flex;align-items:center;gap:4px;background:var(--em);color:var(--onEm)}
.wa.em{background:var(--em);color:var(--onEm);font-weight:700;box-shadow:inset 0 1px 0 #ffffff55,0 6px 16px #ff7a1a33}
.wa.em[disabled]{background:#3a3a3c;color:#c7c7cc;box-shadow:none;cursor:default;filter:none;font-size:14.5px;font-weight:600}
.emt{width:100%;border:0;display:flex;gap:12px;align-items:flex-start;text-align:left;background:#2a2019;border-radius:18px;padding:16px;box-shadow:inset 0 0 0 1px #ffffff1f}
.emt[aria-checked=true]{box-shadow:inset 0 0 0 2px var(--em)}
.emt-i{width:40px;height:40px;flex:none;border-radius:12px;display:grid;place-items:center;background:var(--em);color:var(--onEm)}
.emt-t{flex:1}.emt-t b{display:block;font-size:17px;font-weight:600;line-height:1.25}.emt-t small{display:block;margin-top:4px;font-size:14px;line-height:1.4;color:#d6c7bb}
.emt-s{width:48px;height:28px;flex:none;border-radius:999px;padding:3px;background:#48484a;transition:background .2s}
.emt-s i{display:block;width:22px;height:22px;border-radius:50%;background:#fff;transition:transform .2s}
.emt[aria-checked=true] .emt-s{background:var(--em)}.emt[aria-checked=true] .emt-s i{transform:translateX(20px)}
.emi{margin-top:10px;background:#ffffff0d;border-radius:16px;padding:16px;font-size:14px;line-height:1.45;color:#c7c7cc}
.emi p{margin:0}.emi h4{margin:0 0 4px;font-size:14px;font-weight:600;color:#ff9a4d}
.emi hr{border:0;border-top:1px solid #ffffff1f;margin:14px 0}
.emi-m{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:8px 0 10px}
.emi-m div{background:#3a2413;border-radius:12px;padding:10px 12px}
.emi-m b{display:block;font-size:24px;line-height:1.15;color:#fff}
.emk{width:100%;border:0;background:none;display:flex;align-items:center;gap:12px;min-height:48px;padding:0;text-align:left;color:var(--ink);font-size:15px;font-weight:600;line-height:1.35}
.emk i{width:26px;height:26px;flex:none;border-radius:8px;display:grid;place-items:center;color:transparent;box-shadow:inset 0 0 0 2px #a3a3a3}
.emk[aria-checked=true] i{background:var(--em);color:var(--onEm);box-shadow:none}
.ofs{display:grid;gap:10px;margin-bottom:18px}
.of{border:0;display:flex;align-items:center;gap:14px;text-align:left;border-radius:18px;padding:16px;min-height:72px;background:#ffffff0d;box-shadow:inset 0 0 0 1px #ffffff1f}
.of i{width:24px;height:24px;flex:none;border-radius:50%;border:2px solid #8e8e93}
.of b{display:block;font-size:17px;line-height:1.2}.of small{display:block;margin-top:3px;font-size:14px;color:#c7c7cc}
.of[aria-checked=true]{background:#3a2413;box-shadow:inset 0 0 0 2px var(--em)}
.of[aria-checked=true] i{border:7px solid var(--em)}
.emo{background:#3a2413;border-radius:14px;padding:12px 14px;margin-bottom:12px;font-size:13px;color:#d6c7bb}
.emo b{display:block;font-size:17px;color:#fff}
.emh{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:14px;text-align:center}
.emh div{background:#ffffff0d;border-radius:12px;padding:10px 4px;font-size:12px;color:#b5b5b5}
.emh b{display:block;font-size:20px;line-height:1.2;color:#fff}
/* ===== Formulario: campos para completar con contraste (estilo iOS, modo oscuro) =====
   Campos de texto: gris más claro que el fondo + borde fino; al escribir, borde dorado.
   Opciones para elegir: borde fino para que se lean como botones tocables. */
.campo{margin-bottom:22px}
.campo > :last-child{margin-bottom:0}
.campo .row,.campo .opts{margin-bottom:0}
.campo .hint:last-child{margin:8px 0 0}
.campo .sum{margin:12px 0 0}
.lab{margin:0 0 8px}
input.txt,.telw{background:#2c2c2e;box-shadow:inset 0 0 0 1px #ffffff24;transition:box-shadow .15s,background .15s}
input.txt::placeholder{color:#8e8e93;opacity:1}
input.txt:hover,.telw:hover{box-shadow:inset 0 0 0 1px #ffffff40}
input.txt:focus,input.txt:focus-visible{outline:none;background:#333336;box-shadow:inset 0 0 0 2px var(--g1),0 0 0 4px #ffc10724}
.telw:focus-within{outline:none;background:#333336;box-shadow:inset 0 0 0 2px var(--g1),0 0 0 4px #ffc10724}
.telw input.txt,.telw input.txt:hover,.telw input.txt:focus,.telw input.txt:focus-visible{background:none;box-shadow:none}
.telw b{color:#c7c7cc;border-right-color:#ffffff2e}
.telw.bad,.telw.bad:focus-within{box-shadow:inset 0 0 0 2px #ff453a,0 0 0 4px #ff453a26}
.pin-slots i{background:#3a3a3c;box-shadow:inset 0 0 0 1px #ffffff1f}
.pin-slots i.lleno{background:#48484a;box-shadow:inset 0 0 0 1px #ffffff38}
.pin-slots i.on{box-shadow:inset 0 0 0 2px var(--g1)}
.opt[aria-pressed=false],.box .chip[aria-pressed=false]{box-shadow:inset 0 0 0 1px #ffffff1a}
/* Formulario "Quiero jugar" en el celular: sin cajas rígidas que corten el texto.
   Tipo de partido → chips del ancho de la palabra. Opciones con explicación (solo/pareja, día, estilo) →
   filas de ancho completo tipo lista nativa, con círculo de selección a la derecha. Desktop queda igual. */
@media (max-width:640px){
  .box .opts.three{display:flex;flex-wrap:wrap;gap:8px}
  .box .opts.three .opt{min-height:44px;padding:10px 18px;border-radius:999px}
  .box .opts.three .opt b{font-size:16px}
  .box .opts:not(.three){grid-template-columns:1fr;gap:0;border-radius:16px;overflow:hidden;border:1px solid #ffffff1a}
  .box .opts:not(.three) .opt{display:grid;grid-template-columns:1fr auto;align-items:center;column-gap:12px;min-height:56px;padding:12px 16px;border-radius:0;box-shadow:none}
  .box .opts:not(.three) .opt + .opt{border-top:1px solid #ffffff1a}
  .box .opts:not(.three) .opt[aria-pressed=true]{background:#ffc10714;box-shadow:none}
  .box .opts:not(.three) .opt b,.box .opts:not(.three) .opt small{grid-column:1}
  .box .opts:not(.three) .opt small{display:block;margin-top:1px}
  .box .opts:not(.three) .opt::after{content:"";grid-column:2;grid-row:1 / span 2;width:22px;height:22px;border-radius:50%;box-shadow:inset 0 0 0 2px #636366;transition:box-shadow .15s}
  .box .opts:not(.three) .opt[aria-pressed=true]::after{box-shadow:inset 0 0 0 7px var(--g1)}
  .box .opts:not(.three) .opt:focus-visible{outline:2px solid var(--g1);outline-offset:-2px}
}
/* Chips de elección del formulario (categoría y lado, tuyos y de tu pareja): mismo criterio que "Tipo de partido".
   Seleccionado = fondo dorado suave + borde dorado (antes era blanco). Los horarios ([data-r]) tienen su propio estilo. */
.box .chip[data-f]{font-weight:600}
.box .chip[data-f][aria-pressed=true]{background:linear-gradient(135deg,#ffc1071f,#ffb3001f);color:var(--ink);box-shadow:inset 0 0 0 2px var(--g1)}
@media (max-width:640px){.box .chip[data-f]{min-height:44px;padding:10px 18px;font-size:16px}}
/* Títulos de cada campo del formulario (Tipo de partido, Tu nombre, Tu categoría, Tu lado…) en amarillo de la marca, 1 px más grandes.
   "(opcional)" conserva su gris. */
.box .lab{color:var(--amarillo);font-size:16px}
</style>
<link rel="stylesheet" href="app.css?v=17"><?= fotoHeaderCss() ?>
<!-- CSS fijo de Tailwind (reset + utilidades usadas) y spinner. Va último, como lo inyectaba el CDN. -->
<link rel="stylesheet" href="tw.css?v=2">
</head>
<body<?= ($bannersPorUbic['lateral_izq'] || $bannersPorUbic['lateral_der']) ? ' class="con-laterales"' : '' ?>>
<?php require __DIR__ . '/onboarding.php'; ?>
<div class="wiz" id="wiz" hidden>
  <div class="wiz-top">
    <svg class="wiz-topo" viewBox="0 0 400 300" preserveAspectRatio="xMidYMid slice" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="1.3"><path d="M-20 70c60-30 120 20 180-5s110-60 260-10"/><path d="M-20 110c70-25 115 25 185 0s120-55 255-8"/><path d="M-20 150c60-20 130 30 190 5s120-50 250-5"/><path d="M-20 190c80-30 120 30 200 4s110-40 240 0"/><path d="M-20 230c70-20 140 25 200 0s120-35 240 6"/><path d="M270 30c30 10 50 40 30 70s-70 20-75-10 15-68 45-60z"/></g></svg>
    <div class="wiz-bar">
      <span class="wiz-logo"><?php if (LOGO_URL !== ''): ?><img src="<?= htmlspecialchars(LOGO_URL, ENT_QUOTES, 'UTF-8') ?>" alt="ESTOY padel"><?php else: ?><?= marcaHtml() ?><?php endif; ?></span>
      <div class="wiz-pills"><?= $rolTop ?><a class="wiz-city" href="?elegir=1" title="Cambiar de ciudad"><svg width="13" height="13" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a7 7 0 0 0-7 7c0 5.2 7 13 7 13s7-7.8 7-13a7 7 0 0 0-7-7zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5z"/></svg><span><?= $ciudad ?></span></a></div>
    </div>
    <div class="wiz-hola" id="wizHola"><span class="wiz-k" id="wizK">Paso 1 de 2</span><h1 id="wizT">¿Qué querés hacer?</h1></div>
  </div>
  <div class="wiz-body">
    <div class="wiz-paso" id="wiz1">
      <button type="button" class="wiz-op" data-w="buscar"><span class="wo-i i-a"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg></span><span class="wo-t"><b>Buscar un partido</b><small>Partidos de clubes y jugadores libres</small></span><i aria-hidden="true">›</i></button>
      <button type="button" class="wiz-op" data-w="jugar"><span class="wo-i i-b"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></span><span class="wo-t"><b>Quiero jugar</b><small>Publicá que estás disponible</small></span><i aria-hidden="true">›</i></button>
      <a class="wiz-op" href="clubes.php"><span class="wo-i i-c"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 3v6c0 5-3.4 8.6-8 10-4.6-1.4-8-5-8-10V6z"/></svg></span><span class="wo-t"><b>Soy club</b><small>Me falta gente para un partido</small></span><i aria-hidden="true">›</i></a>
    </div>
    <div class="wiz-paso" id="wiz2" hidden>
      <button type="button" class="wiz-dia hoy" data-dia="hoy"><span class="wd-t">Hoy</span><span class="wd-f" id="wdHoy"></span><span class="wd-n"><?= $resTxt($resumen['hoy']) ?></span><i aria-hidden="true">›</i></button>
      <?php if (PERMITIR_MANANA): ?><button type="button" class="wiz-dia" data-dia="manana"><span class="wd-t">Mañana</span><span class="wd-f" id="wdMan"></span><span class="wd-n"><?= $resTxt($resumen['manana']) ?></span><i aria-hidden="true">›</i></button><?php endif; ?>
      <button type="button" class="wiz-back" id="wizBack">‹ Volver</button>
    </div>
    <button type="button" class="wiz-intro" id="wizIntro">¿Cómo funciona? Ver la intro</button>
  </div>
</div>
<script>
// Inicio: se muestra en cada visita nueva; dentro de la misma visita se vuelve directo al día elegido
(() => { let d = null; try { d = sessionStorage.getItem('pd_dia'); } catch {}
  const h = location.hash;
  if (h === '#inicio' || (!d && !/^#(hoy|manana|ptds|jugadores|jugar|ayuda|tus)$/.test(h))) { document.getElementById('wiz').hidden = false; document.documentElement.classList.add('wiz-on'); } })();
</script>
<div class="bar"><div class="wrap">
  <?php if (LOGO_URL !== ''): ?><div class="logo"><img class="logo-img" src="<?= htmlspecialchars(LOGO_URL, ENT_QUOTES, 'UTF-8') ?>" alt="ESTOY padel"></div><?php else: ?><div class="logo"><svg width="26" height="26" viewBox="0 0 42 42" aria-hidden="true"><defs><linearGradient id="lg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffc107"/><stop offset="1" stop-color="#ffb300"/></linearGradient></defs><circle cx="21" cy="21" r="19" fill="url(#lg)"/><path d="M7 13c8 4 8 12 0 16M35 13c-8 4-8 12 0 16" stroke="#fff" stroke-width="2.4" fill="none" stroke-linecap="round"/></svg><span class="brand">ESTOY <b>padel<sup>®</sup></b></span></div><?php endif; ?>
  <div class="bar-r"><?= $rolTop ?><a class="city-top" href="?elegir=1" title="Cambiar de ciudad"><svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a7 7 0 0 0-7 7c0 5.2 7 13 7 13s7-7.8 7-13a7 7 0 0 0-7-7zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5z"/></svg><span><?= $ciudad ?></span><svg class="chev" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></a><?php if (MOSTRAR_COMO_FUNC): ?><button class="how" id="howBtn" aria-label="¿Cómo funciona?"><span class="how-t">¿Cómo funciona?</span></button><?php endif; ?><button class="pub-top grad" id="pubTop">Quiero jugar</button></div>
</div></div>

<header>
  <div class="wrap">
    <?php if ((int) ($ciudadActual['demo'] ?? 0) === 1): ?><div class="demo-aviso" role="note"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/></svg><div><b>Ciudad de demostración</b>Los avisos son de ejemplo, no son jugadores reales. No sirven para reservar ni para jugar.</div></div><?php endif; ?>
    <section class="hero<?= $heroImg ? ' con-foto' : '' ?>">
      <?php /* La foto del hero ya no se muestra (estilo app): se usa recortada en el onboarding */ ?>
      <div class="hero-txt">
        <?php if ($dispHoy > 0): ?><span class="hero-pill"><i></i><?= $dispHoy ?> <?= $dispHoy === 1 ? 'jugador disponible' : 'jugadores disponibles' ?> hoy en <?= $ciudad ?></span><?php endif; ?>
        <h1><?= $titulo ?></h1>
        <p><?= $subtitulo ?></p>
        <div class="hero-cta">
          <button type="button" class="hero-btn grad" id="heroPub">Quiero jugar</button>
          <a class="hero-btn sec" href="#jugadores">Ver jugadores <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M6 13l6 6 6-6"/></svg></a>
        </div>
        <ul class="hero-ok"><li>Gratis</li><li>Sin registrarte</li><li>Tu WhatsApp nunca queda público</li></ul>
      </div>
    </section>
    <div class="seg days" role="group" aria-label="Día">
      <button data-d="hoy" aria-pressed="true">Hoy<small id="dHoy"></small></button>
      <button data-d="manana" aria-pressed="false">Mañana<small id="dMan"></small></button>
    </div>
    <h2 class="daytitle" id="dayTitle"></h2>
  </div>
</header>
<main class="wrap" aria-live="polite">
  <section class="ptds" id="ptds" aria-labelledby="ptdsT">
    <span class="ptds-tag"><svg width="13" height="13" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2l2.4 1.8 3-.2.9 2.9 2.5 1.7-1 2.8 1 2.8-2.5 1.7-.9 2.9-3-.2L12 22l-2.4-1.8-3 .2-.9-2.9L3.2 15.8l1-2.8-1-2.8 2.5-1.7.9-2.9 3 .2z"/></svg>Publicados por los clubes</span>
    <div class="ptds-h"><h2 class="jugs-t" id="ptdsT">Partidos que buscan jugador</h2><a href="clubes.php" title="Para clubes: publicá partidos a los que les falta gente">Me falta gente</a></div>
    <p class="ptds-sub">Los clubes de <?= $ciudad ?> publican acá los partidos y americanitos a los que les falta gente. Tocá uno y sumate.</p>
    <div class="chips" id="ptdClubs"></div>
    <div id="ptdList"></div>
  </section>
  <section id="jugadores" aria-labelledby="jugsT">
    <h2 class="jugs-t" id="jugsT">Jugadores disponibles</h2>
    <p class="jugs-sub">Jugadores que publicaron que están libres para sumarse a un partido.</p>
    <div class="horas">
      <p class="hlab">Horarios · <i class="hl-p" aria-hidden="true"></i> jugadores disponibles · tocá para filtrar</p>
      <div class="carr">
        <button class="arr prev" id="hPrev" aria-label="Horarios anteriores">‹</button>
        <div class="hours" id="hours" aria-label="Horarios"></div>
        <button class="arr next" id="hNext" aria-label="Horarios siguientes">›</button>
      </div>
    </div>
    <div class="chips" id="chipsTipo"></div>
    <div class="chips hidden" id="chips"></div>
    <p class="count" id="count"></p>
  </section>
  <div class="list" id="list"><div class="loadbox"><span class="loading loading-spinner loading-lg"></span></div></div>
</main>

<?php if ($hayLaterales): ?>
<aside class="rail rail-l" aria-label="Auspiciantes"><?php foreach ($bannersPorUbic['lateral_izq'] as $b) echo bannerHtml($b); ?></aside>
<aside class="rail rail-r" aria-label="Auspiciantes"><?php foreach ($bannersPorUbic['lateral_der'] as $b) echo bannerHtml($b); ?></aside>
<?php endif; ?>
<?php if ($hayBanners): ?>
<footer class="sponsors" aria-label="Auspiciantes">
  <div class="wrap">
    <p class="sp-lab">Auspician</p>
    <?php if ($bannersPorUbic['footer']): ?>
    <div class="sp-full"><?php foreach ($bannersPorUbic['footer'] as $b) echo bannerHtml($b); ?></div>
    <?php endif; ?>
    <?php if ($tiraLogos): ?>
    <div class="marq" style="--dur:<?= count($tiraLogos) * 3 ?>s">
      <div class="marq-t">
        <?php foreach ($tiraLogos as $i => $b) echo logoHtml($b, $i >= count($bannersPorUbic['logo'])); ?>
        <?php foreach ($tiraLogos as $b) echo logoHtml($b, true); ?>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($hayLaterales): $lats = array_merge($bannersPorUbic['lateral_izq'], $bannersPorUbic['lateral_der']); ?>
    <div class="latm" id="latm" aria-label="Auspiciantes">
      <div class="latm-t" id="latmT"><?php foreach ($lats as $b) echo lateralMovilHtml($b); ?></div>
      <?php if (count($lats) > 1): ?><div class="latm-dots" id="latmDots"><?php foreach ($lats as $i => $b): ?><button type="button" aria-label="Auspiciante <?= $i + 1 ?>"<?= $i === 0 ? ' class="on"' : '' ?>></button><?php endforeach; ?></div><?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</footer>
<?php endif; ?>

<?= tabbarHtml() ?><?= rolJugadorJs() ?>

<div class="sheet" id="sheet" role="dialog" aria-modal="true" aria-labelledby="stTitle">
  <div class="box" id="box"></div>
</div>

<dialog class="faq" id="dlgFaq" aria-labelledby="faqTitle">
  <div class="faq-head"><h2 id="faqTitle">¿Cómo funciona?</h2><button class="faq-x" id="faqX" aria-label="Cerrar">×</button></div>
  <div class="faq-body">
    <h3>Para jugadores</h3>
    <details open><summary>¿Qué es <?= marcaHtml() ?>?</summary>
      <p>Un tablero para completar partidos. Si estás libre para jugar, publicás tu disponibilidad. Si estás armando un partido y te falta uno o una pareja, mirás quién está disponible y le escribís por WhatsApp.</p></details>
    <details><summary>¿Cómo publico que estoy disponible?</summary>
      <p>Tocá "Quiero jugar" y completá 3 pasos: quién se suma (vos solo o con pareja, categoría y lado), cuándo (hoy o mañana y tus horarios) y cómo te contactan (WhatsApp, Instagram si querés, tipo de partido y un PIN de 4 números para borrar el aviso).</p></details>
    <details><summary>¿Cómo elijo los horarios?</summary>
      <p>Los horarios son de inicio de partido, cada 30 minutos de 07:00 a 21:30. Tocá el primer y el último horario en que podés empezar y se marca todo el rango. Cada partido dura 1:30 h, y en la tarjeta se muestra a qué hora terminaría.</p></details>
    <details><summary>¿Tengo que elegir club?</summary>
      <p>No. Se da por hecho que podés jugar en cualquier club. Lo coordinan por WhatsApp.</p></details>
    <details><summary>¿Cuánto dura mi aviso?</summary>
      <p>Se borra solo cuando termina el último partido posible. Por ejemplo, si estás disponible hasta las 21:30, el aviso desaparece a las 23:00.</p></details>
    <details><summary>¿Cómo doy de baja mi aviso?</summary>
      <p>Desde el mismo celular donde lo publicaste, tocá "Dar de baja" en tu tarjeta (dice "Tu aviso"). Desde otro celular, tocá "¿Es tuyo? Borralo con tu PIN" e ingresá el PIN de 4 números que elegiste al publicar. El PIN no se puede recuperar.</p></details>

    <details><summary>¿Qué es un Jugador de emergencias?</summary>
      <p>Es un suplente de último momento. Si te anotás, te llaman cuando a alguien le falla un jugador. A cambio pagás menos: el que te llama te paga el 50% de la cancha (la mitad de tu parte) o te invita.</p>
      <p>Tu compromiso es llegar en <?= EMERGENCIA_LLEGADA_MIN ?> minutos desde que te llaman, <?= EMERGENCIA_MAXIMO_MIN ?> como máximo, para salvar al menos un partido de <?= EMERGENCIA_JUEGO_MIN ?> minutos. Se activa en el paso 2, al elegir tus horarios, y es solo para quien se suma solo.</p></details>

    <h3>Para el que arma el partido</h3>
    <details><summary>Me falló un jugador, ¿qué hago?</summary>
      <p>Buscá las tarjetas que dicen "Jugador de emergencias", tocá ese texto y después "Llamar de emergencia". Elegís qué le ofrecés: "Yo te pago el 50% de la cancha" o "Yo invito". La oferta va en el mensaje y queda registrada, así que cumplila. El pago lo arreglan entre ustedes: <?= marcaHtml() ?> no cobra.</p></details>
    <details><summary>¿Qué son los "Partidos que buscan jugador"?</summary>
      <p>Son partidos y americanitos que publican los clubes cuando les falta gente: jugadores o parejas. Tocá uno, decí si te viene bien la hora (o proponé otra) y listo: el club ve tu nivel y te escribe por WhatsApp si te elige. Tu número solo lo ve el club.</p></details>
    <details><summary>Tengo un club, ¿cómo publico partidos?</summary>
      <p>Tocá "Acceso Club" (arriba, al lado de la ciudad) y entrá con el usuario y la contraseña de tu club (se los pedís al administrador de <?= marcaHtml() ?>, es gratis). Ponés día, hora y nivel, y te damos un link corto para pegar en tus grupos de WhatsApp. Ves la lista de los que se suman, con su nivel y un botón para escribirles, y también jugadores del tablero libres a esa hora.</p></details>
    <details><summary>¿Cómo encuentro jugadores?</summary>
      <p>Elegí Hoy o Mañana, tocá un horario del carrusel y usá los filtros: Caballeros, Damas o Mixto, 1 jugador o pareja, y categoría. Cuando encuentres a alguien, tocá "Contactar", poné tu nombre y celular, y se abre WhatsApp con un mensaje listo para enviar.</p></details>
    <details><summary>¿Por qué me piden nombre y celular para contactar?</summary>
      <p>Para cuidar a los jugadores: así nadie puede juntar números en masa. Tus datos quedan guardados en tu celular y la próxima vez ya aparecen completos. Hay un límite de jugadores contactados por día.</p></details>
    <details><summary>¿Qué significan Amistoso, Competitivo y Me adapto?</summary>
      <ul><li><b>Amistoso:</b> para pasarla bien, sin presión.</li><li><b>Competitivo:</b> partido en serio, a ganar.</li><li><b>Me adapto:</b> lo que necesite el que arma el partido.</li></ul></details>

    <h3>Normas de uso</h3>
    <details><summary>Reglas para publicar</summary>
      <ul>
        <li>Un aviso por número de WhatsApp por día.</li>
        <li>Un aviso cada 4 horas desde la misma conexión y desde el mismo celular.</li>
        <li>Publicá solo si de verdad estás disponible para jugar en esos horarios.</li>
        <li>Usá tu nombre real y un WhatsApp propio.</li>
        <li>Si ya conseguiste partido, da de baja tu aviso para no recibir mensajes.</li>
      </ul></details>
    <details><summary>Respeto y buena onda</summary>
      <ul>
        <li>Respondé los mensajes, aunque sea para decir que ya no estás disponible.</li>
        <li>Si confirmás un partido, cumplí. Si no podés ir, avisá con tiempo.</li>
        <li>No se permiten avisos falsos, publicidad ni mensajes ofensivos. Esos avisos se eliminan.</li>
      </ul></details>
    <details><summary>Privacidad</summary>
      <p>Tu WhatsApp no se muestra en la página. Solo se le da a quien toca "Contactar" y deja su nombre y celular, y queda registrado quién lo pidió. Cada persona puede contactar a un número limitado de jugadores por día. No pedimos usuario, email ni contraseña. Para evitar abusos se guarda un registro cifrado de la conexión y del dispositivo, que no permite identificarte y se borra a las 24 horas.</p></details>
  </div>
</dialog>

<dialog class="dlg-pub" id="dlgPub" aria-labelledby="pubOkT">
  <div class="pub-ok-ico" aria-hidden="true"><svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div>
  <h3 id="pubOkT">¡Listo! Tu aviso ya está publicado</h3>
  <p class="pub-ok-cuando" id="pubOkCuando"></p>
  <ul class="pub-ok-pasos">
    <li class="hidden" id="pubOkEm" style="background:#3a2413"><b>Sos Jugador de emergencias.</b> Tené el celular a mano: llegás en <?= EMERGENCIA_LLEGADA_MIN ?> minutos desde que te llaman, <?= EMERGENCIA_MAXIMO_MIN ?> como máximo. Si no podés, avisá enseguida.</li>
    <li><b>Te van a escribir por WhatsApp</b> los jugadores que quieran sumarse.</li>
    <li><b>Guardá tu PIN <span id="pubOkPin"></span></b>: lo necesitás para borrar el aviso.</li>
    <li><b>¿Conseguiste partido?</b> Borrá tu aviso para que no te sigan escribiendo.</li>
  </ul>
  <button type="button" class="pub-ok-btn grad" id="pubOkCerrar">Cerrar</button>
</dialog>

<dialog class="dlg" id="dlgBaja">
  <h3>Dar de baja</h3>
  <p>Ingresá el PIN de 4 números que elegiste al publicar.</p>
  <div class="pinw"><input class="txt pin" id="bajaPin" type="password" inputmode="numeric" pattern="[0-9]*" maxlength="4" placeholder="••••" autocomplete="off"><button type="button" class="ojo" aria-label="Mostrar PIN" aria-pressed="false"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/><path class="tacha" d="M4 4l16 16"/></svg></button></div>
  <p class="err hidden" id="bajaErr"></p>
  <div class="nav"><button id="bajaNo">Cancelar</button><button class="go" id="bajaOk" style="background:#ff3b30">Eliminar</button></div>
</dialog>

<!-- "Jugador · <nombre>": tus partidos (los que te sumaste desde este celular) y tus avisos -->
<dialog class="dlg" id="dlgTus" aria-labelledby="tusT">
  <h3 id="tusT">Tus partidos</h3>
  <p id="tusYo"></p>
  <div id="tusLista" class="tus"></div>
  <div class="nav" style="margin-top:16px"><button type="button" id="tusNo">Cerrar</button></div>
</dialog>

<!-- Explicación del ícono "Jugador de emergencias" de la tarjeta -->
<dialog class="dlg" id="dlgEm" aria-labelledby="emTitle">
  <h3 id="emTitle">Jugador de emergencias</h3>
  <p><span id="emNom"></span> también se anotó como suplente de último momento, por si te falla alguien.</p>
  <div class="emi" style="margin:0 0 16px">
    <h4>Llega rápido</h4>
    <div class="emi-m"><div><b><?= EMERGENCIA_LLEGADA_MIN ?> min</b>desde que llamás</div><div><b><?= EMERGENCIA_MAXIMO_MIN ?> min</b>como máximo</div></div>
    <p>Así se salva al menos un partido de <?= EMERGENCIA_JUEGO_MIN ?> minutos.</p><hr>
    <h4>A cambio, paga menos</h4>
    <p>Al llamar elegís: le pagás el 50% de la cancha (la mitad de su parte) o invitás vos.</p>
  </div>
  <p>¿No es urgente? Usá "Contactar": juega como en cualquier aviso y cada uno paga lo suyo.</p>
  <button type="button" class="wa em" id="emLlamar" style="width:100%"></button>
  <div class="nav" style="margin-top:10px"><button type="button" id="emNo">Cerrar</button></div>
</dialog>

<dialog class="dlg" id="dlgCto" aria-labelledby="ctoTitle">
  <div id="ctoForm">
    <h3 id="ctoTitle"><span id="ctoPre">Contactar a </span><span id="ctoNom"></span><span id="ctoPos"></span></h3>
    <div class="hidden" id="ctoEm">
      <p>Llega en <?= EMERGENCIA_LLEGADA_MIN ?> minutos desde que llamás, <?= EMERGENCIA_MAXIMO_MIN ?> como máximo. Elegí cómo se lo agradecés.</p>
      <div class="ofs" id="ofs" role="radiogroup" aria-label="Tu oferta">
        <button type="button" class="of" role="radio" data-of="mitad" aria-checked="true"><i></i><span><b><?= htmlspecialchars(OFERTAS_EMERGENCIA['mitad'], ENT_QUOTES, 'UTF-8') ?></b><small>Pone solo la mitad de su parte</small></span></button>
        <button type="button" class="of" role="radio" data-of="invito" aria-checked="false"><i></i><span><b><?= htmlspecialchars(OFERTAS_EMERGENCIA['invito'], ENT_QUOTES, 'UTF-8') ?></b><small>Juega gratis: vos pagás su parte</small></span></button>
      </div>
      <p class="nota">Tu oferta queda registrada y va en el mensaje. Si la ofrecés, cumplila.</p>
    </div>
    <p id="ctoIntro"></p>
    <label class="lab" for="ctoN">Nombre y apellido</label>
    <input class="txt" id="ctoN" maxlength="60" autocomplete="name" placeholder="Ej: Juan Pérez">
    <label class="lab" for="ctoC">Tu celular</label>
    <div class="telw" id="ctoCw"><b>+54 9</b><input class="txt" id="ctoC" type="tel" inputmode="tel" maxlength="20" autocomplete="tel-national" placeholder="351 123 4567"></div>
    <input id="ctoW" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px">
    <p class="nota">Queda registrado quién contacta a quién, para evitar que se junten números. Hay un límite de contactos por día.</p>
    <?php if ((int) ($ciudadActual['demo'] ?? 0) === 1): ?><p class="nota"><b>Estás en la demo:</b> no hace falta que pongas tus datos reales. Seguí para ver qué pasa después.</p><?php endif; ?>
    <p class="err hidden" id="ctoErr"></p>
    <div class="nav"><button id="ctoNo">Cancelar</button><button class="go" id="ctoOk">Ver WhatsApp</button></div>
  </div>
  <div id="ctoListo" class="hidden">
    <h3 id="ctoListoT">¡Listo!</h3>
    <p id="ctoListoP">Te dejamos un mensaje armado para <span id="ctoNom2"></span>.</p>
    <div id="ctoEmListo"></div>
    <a class="wa" id="ctoLink" target="_blank" rel="noopener noreferrer" style="min-height:54px;font-size:17px"><svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm5.3 14.1c-.2.6-1.3 1.2-1.8 1.2-.5.1-1 .2-3.3-.7-2.8-1.1-4.5-3.9-4.7-4.1-.1-.2-1.1-1.5-1.1-2.9s.7-2 1-2.3c.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .6.5l.8 2c.1.2.1.3 0 .5l-.4.5c-.1.2-.3.3-.1.6.2.3.8 1.3 1.7 2.1 1.2 1 2.1 1.3 2.4 1.5.3.1.5.1.6-.1l.8-1c.2-.3.4-.2.6-.1l1.9.9c.3.1.5.2.5.3.1.1.1.7-.1 1.4z"/></svg>Abrir WhatsApp</a>
    <a class="igl hidden" id="ctoIg" target="_blank" rel="noopener noreferrer"><span class="igb"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1.2" fill="currentColor" stroke="none"/></svg></span><span class="igt"><b>Ver su Instagram</b><small id="ctoIgU"></small></span><span class="igc" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3h7v7M21 3l-9 9M19 14v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h5"/></svg></span></a>
    <p class="ig-aviso hidden" id="ctoIgAviso"></p>
    <div class="nav"><button id="ctoFin">Cerrar</button></div>
  </div>
  <!-- Solo ciudad demo: explica qué pasa después de tocar "Contactar" -->
  <div id="ctoDemo" class="hidden">
    <span class="tag me">Demo</span>
    <h3 style="margin-top:12px">Así sigue en una ciudad real</h3>
    <p>Es un aviso de ejemplo: no se le escribió a nadie y tu contacto no quedó registrado.</p>
    <ol class="demo-pasos">
      <li><b>Se abre tu WhatsApp</b>Con este mensaje ya escrito. Lo podés cambiar antes de enviarlo.<span class="demo-msg" id="demoMsg"></span></li>
      <li><b><span class="demo-nom"></span> te responde por WhatsApp</b>El mensaje lo mandás vos, desde tu número. Si ya no está disponible, volvés al tablero y contactás a otro.</li>
      <li id="demoEm"><b>Llega en <?= EMERGENCIA_LLEGADA_MIN ?> minutos</b>Se comprometió al publicar: <?= EMERGENCIA_MAXIMO_MIN ?> como máximo, para salvar al menos <?= EMERGENCIA_JUEGO_MIN ?> minutos de partido. Vos cumplís con lo que ofreciste.</li>
      <li id="demoIg"><b>Podés ver su Instagram</b>Este jugador lo cargó. El link aparece junto al botón de WhatsApp.</li>
      <li><b>Arreglan el partido entre ustedes</b>Club, cancha, hora y pago. <?= marcaHtml() ?> no reserva canchas ni cobra.</li>
      <li><b>El aviso se baja</b>Si consiguió partido, lo borra el jugador. Si no, se borra solo cuando termina su último horario.</li>
    </ol>
    <p class="nota">En una ciudad real queda registrado quién contacta a quién, y puede haber un límite de jugadores por día. Así nadie junta números.</p>
    <a class="wa" href="?elegir=1">Elegir mi ciudad</a>
    <div class="nav"><button type="button" id="demoFin">Seguir viendo la demo</button></div>
  </div>
</dialog>

<!-- Hoja inferior de filtros (estilo app) -->
<div class="bs" id="bsFil" role="dialog" aria-modal="true" aria-labelledby="bsFilT" hidden>
  <div class="bs-fondo" data-cerrar></div>
  <div class="bs-panel" id="bsPanel">
    <div class="bs-asa" id="bsAsa" aria-hidden="true"><i></i></div>
    <div class="bs-head"><h3 id="bsFilT">Filtrar jugadores</h3><button type="button" class="bs-x" data-cerrar aria-label="Cerrar">×</button></div>
    <div class="bs-cuerpo">
      <p class="bs-lab">Tipo de partido</p><div class="bs-seg" id="bsTipo"></div>
      <div id="bsModW"><p class="bs-lab">Se suma</p><div class="bs-seg" id="bsMod"></div></div>
      <p class="bs-lab">Nivel</p><div class="bs-grid" id="bsLvl"></div>
    </div>
    <div class="bs-foot"><button type="button" class="bs-limpiar" id="bsLimpiar">Limpiar</button><button type="button" class="bs-ver" id="bsVer">Ver jugadores</button></div>
  </div>
</div>
<div class="aviso-msg" id="toast" role="status"></div>

<script>
{
const CONFIG = <?= $jsConfig ?>;
const HOURS = CONFIG.franjas;                       // ['07:00', ...]
const LV = CONFIG.categorias, SD = CONFIG.lados, TP = CONFIG.tipos, ES = CONFIG.estilos;
const fecha = dia => { const d = new Date(); if (dia === 'manana') d.setDate(d.getDate() + 1); return d; };
const fechaISO = dia => { const d = fecha(dia); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
const DIAS = ['domingo','lunes','martes','miércoles','jueves','viernes','sábado'];
const MESES = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];
const cap = t => t[0].toUpperCase() + t.slice(1);
const fLarga = dia => { const d = fecha(dia); return `${cap(DIAS[d.getDay()])} ${d.getDate()} de ${MESES[d.getMonth()]}`; };
const fCorta = dia => { const d = fecha(dia); return `${DIAS[d.getDay()].slice(0, 3)} ${d.getDate()}/${d.getMonth() + 1}`; };
const diaTxt = dia => dia === 'hoy' ? 'Hoy' : 'Mañana';
const SHORT_SIDE = {derecha:'Drive', reves:'Revés', indistinto:'Indistinto'};
const sideTxt = k => SHORT_SIDE[k] ?? SD[k] ?? k;

const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const ini = n => n.trim().split(/\s+/).map(w => w[0]).slice(0, 2).join('').toUpperCase();
const hh = f => f.slice(0, 2);
const nowH = () => new Date().getHours();
const ahora = () => { const d = new Date(); return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0'); };
const past = (dia, f) => dia === 'hoy' && f <= ahora();
const hasta = d => d.franja_hasta || d.franja;
const cubre = (d, h) => d.franja <= h && hasta(d) >= h;
const rango = (a, b) => a === b ? `${a} hs` : `${a} a ${b} hs`;
const DUR = '1:30 h';

// Jugador de emergencias
const EM = CONFIG.emergencia;
const RAYO = t => `<svg width="${t}" height="${t}" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M13.5 2 4 13.5h6.5L9 22l10-12.2h-6.6z"/></svg>`;
const INFO = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>';
const aMin = h => { const [a, b] = h.split(':').map(Number); return a * 60 + b; };
const aHora = m => String(Math.floor(m / 60) % 24).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
// Ya no salva un partido de 60 min ni en su último horario (la API valida lo mismo)
const emTarde = d => d.emergencia && d.dia === 'hoy' && aMin(ahora()) > aMin(hasta(d)) + CONFIG.duracion - EM.maximo - EM.juego;
// Es "ya": se juega hoy y su primer horario empieza dentro de los próximos minutos o ya empezó
const emYa = d => d.emergencia && d.dia === 'hoy' && aMin(ahora()) >= aMin(d.franja) - EM.maximo;

// Avisos propios: {id: pin} guardado en este navegador
const store = {
  get(){ try { return JSON.parse(localStorage.getItem('pd_mios') || '{}'); } catch { return {}; } },
  set(o){ try { localStorage.setItem('pd_mios', JSON.stringify(o)); } catch {} },
};

// ID al azar de este navegador (anti-spam). No identifica a la persona.
// Huella del navegador: datos que no cambian en modo incógnito (no identifica a la persona)
function huella(){
  try {
    let lienzo = '';
    try {
      const c = document.createElement('canvas'); c.width = 220; c.height = 40;
      const x = c.getContext('2d');
      x.textBaseline = 'top'; x.font = '16px Arial'; x.fillStyle = '#f60'; x.fillRect(100, 1, 62, 20);
      x.fillStyle = '#069'; x.fillText('Padel 🎾 ñ', 2, 15); x.fillStyle = 'rgba(102,204,0,.7)'; x.fillText('Padel 🎾 ñ', 4, 17);
      lienzo = c.toDataURL();
    } catch {}
    const p = [navigator.userAgent, navigator.language, (navigator.languages || []).join(','), Intl.DateTimeFormat().resolvedOptions().timeZone,
      screen.width + 'x' + screen.height + 'x' + screen.colorDepth, devicePixelRatio, navigator.hardwareConcurrency || '', navigator.maxTouchPoints || 0,
      navigator.platform || '', lienzo].join('|');
    const h = (str, seed) => { let a = 0xdeadbeef ^ seed, b = 0x41c6ce57 ^ seed;
      for (let i = 0; i < str.length; i++) { const k = str.charCodeAt(i); a = Math.imul(a ^ k, 2654435761); b = Math.imul(b ^ k, 1597334677); }
      a = Math.imul(a ^ (a >>> 16), 2246822507) ^ Math.imul(b ^ (b >>> 13), 3266489909);
      b = Math.imul(b ^ (b >>> 16), 2246822507) ^ Math.imul(a ^ (a >>> 13), 3266489909);
      return (b >>> 0).toString(16).padStart(8, '0') + (a >>> 0).toString(16).padStart(8, '0'); };
    return h(p, 1) + h(p, 7);
  } catch { return ''; }
}

function dispositivo(){
  try {
    let id = localStorage.getItem('pd_disp');
    if (!id) { id = (crypto.randomUUID ? crypto.randomUUID() : Date.now().toString(36) + Math.random().toString(36).slice(2)); localStorage.setItem('pd_disp', id); }
    return id;
  } catch { return ''; }
}

let data = [];
const st = {dia: 'hoy', h: null, m: null, lvl: null, tp: null, es: null};
if (location.hash === '#manana') st.dia = 'manana';
else { try { if (sessionStorage.getItem('pd_dia') === 'manana' && CONFIG.manana) st.dia = 'manana'; } catch {} }

async function cargar(){
  try {
    const r = await fetch('api.php?dia=' + st.dia + '&ciudad=' + encodeURIComponent(CONFIG.ciudad), {cache: 'no-store'});
    const j = await r.json();
    if (!j.ok) throw new Error(j.error);
    data = j.data;
  } catch (e) { data = []; toast('No se pudo cargar el tablero'); }
  render();
  cargarPartidos();
}

/* ---- Partidos que buscan jugador (por ciudad y por club) ---- */
let ptd = {partidos: [], clubes: []}, ptdClub = null;
async function cargarPartidos(){
  try {
    const r = await fetch('api.php?partidos=1&dia=' + st.dia + '&ciudad=' + encodeURIComponent(CONFIG.ciudad), {cache: 'no-store'});
    const j = await r.json();
    if (j.ok) ptd = j.data;
  } catch {}
  renderPartidos();
}
const VERI = '<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2l2.4 1.8 3-.2.9 2.9 2.5 1.7-1 2.8 1 2.8-2.5 1.7-.9 2.9-3-.2L12 22l-2.4-1.8-3 .2-.9-2.9L3.2 15.8l1-2.8-1-2.8 2.5-1.7.9-2.9 3 .2z"/><path d="M8.5 12.2l2.3 2.3 4.7-4.8" stroke="#111" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>';
const logoClub = p => /^uploads\/club-[a-f0-9]{16}\.(jpg|png|webp|gif)$/.test(p.club_logo || '')
  ? `<span class="clogo"><img src="${p.club_logo}" alt="Logo de ${esc(p.club)}" loading="lazy" width="54" height="54"></span>`
  : `<span class="clogo ini" aria-hidden="true">${esc(String(p.club).split(/\s+/).slice(0, 2).map(w => w[0] || '').join('').toUpperCase())}</span>`;
const tarjetaPartido = p => `<article class="card ptc">
    <div class="ptc-club">${logoClub(p)}<div><strong>${esc(p.club)}</strong><small>${VERI}Club verificado${p.cancha ? `<span> · ${esc(p.cancha)}</span>` : ''}</small></div></div>
    <div class="tags"><span class="tag ptf">${esc(p.faltan_txt)}</span><span class="tag nivel">${esc(p.categoria_txt)}</span><span class="tag tipo">${esc(p.tipo_txt)}</span></div>
    <div class="head"><div>
      <div class="date"><b>${diaTxt(p.dia)}</b> · ${esc(fCorta(p.dia))}${p.formato === 'americanito' ? ' · <span class="fmtx">Americanito</span>' : ''}</div>
      <div class="time">${esc(p.hora)}<small> hs</small></div>
      <div class="desde">Le ${p.faltan === 1 ? 'falta' : 'faltan'} ${esc(p.faltan_cuantos)} para completar el ${p.formato === 'americanito' ? 'americanito' : 'partido'}</div></div></div>
    ${p.sumados ? `<div class="ptc-s">Ya se ${p.sumados === 1 ? 'sumó 1 jugador' : 'sumaron ' + p.sumados + ' jugadores'}</div>` : ''}
    ${sumados.get()[p.id]
      ? `<div class="ptc-yo">${TILDE}Ya te sumaste${sumados.get()[p.id].hora ? ` · propusiste las ${esc(sumados.get()[p.id].hora)}` : ''}</div>
         <div class="actions"><a class="wa" href="${esc(p.link)}">Ver partido</a><button type="button" class="del" data-bajar="${p.id}">Bajarme</button></div>`
      : `<div class="actions"><a class="wa" href="${esc(p.link)}">Ver partido y sumarme</a></div>`}
  </article>`;
function renderPartidos(){
  const conPartidos = ptd.clubes.filter(c => c.partidos > 0);
  if (ptdClub && !conPartidos.some(c => c.slug === ptdClub)) ptdClub = null;
  $('ptdClubs').innerHTML = conPartidos.length > 1 ? `<button class="chip" data-club="" aria-pressed="${!ptdClub}">Todos los clubes</button>` + conPartidos.map(c => `<button class="chip" data-club="${esc(c.slug)}" aria-pressed="${ptdClub === c.slug}">${esc(c.nombre)} · ${c.partidos}</button>`).join('') : '';
  requestAnimationFrame(() => bordes($('ptdClubs')));
  const lista = ptd.partidos.filter(p => !ptdClub || p.club_slug === ptdClub);
  $('ptdList').innerHTML = lista.length
    ? `<div class="list">${lista.map(tarjetaPartido).join('')}</div>`
    : `<div class="ptds-vacio"><span><b>Todavía no hay partidos para ${st.dia === 'manana' ? 'mañana' : 'hoy'}.</b> Cuando un club publique uno al que le falta gente, te sumás desde acá.</span><a href="clubes.php"><i>Soy un club</i></a></div>`;
}
$('ptdClubs').addEventListener('click', e => { const b = e.target.closest('[data-club]'); if (b) { ptdClub = b.dataset.club || null; renderPartidos(); } });
$('ptdList').addEventListener('click', e => { const b = e.target.closest('[data-bajar]'); if (b) bajarme(+b.dataset.bajar); });

/* ---- Partidos a los que me sumé (desde este celular): {id: {token, hora, club, fecha, hp, link}} ---- */
const sumados = {
  get(){ try { return JSON.parse(localStorage.getItem('pd_sumados') || '{}') || {}; } catch { return {}; } },
  set(o){ try { localStorage.setItem('pd_sumados', JSON.stringify(o)); } catch {} },
};
const TILDE = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
// ¿Ya terminó? (fecha y hora del partido + lo que dura). Sin fecha guardada no se puede saber: se deja.
const terminado = s => !!(s.fecha && s.hp) && Date.now() > new Date(`${s.fecha}T${s.hp}:00`).getTime() + CONFIG.duracion * 60000;
async function bajarme(id){
  if (!confirm('¿Te bajás de este partido? El club deja de verte en la lista.')) return;
  const s = sumados.get();
  try {
    const r = await fetch('api.php', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({action: 'partido_unjoin', id, token: s[id]?.token || ''})});
    const j = await r.json();
    if (!j.ok) throw 0;
  } catch { toast('No pudimos bajarte. Probá de nuevo.'); return; }
  delete s[id]; sumados.set(s); toast('Te bajaste del partido');
  cargarPartidos(); if ($('dlgTus').open) pintarTus();
}

/* ---- "Jugador · <nombre>": Tus partidos ---- */
async function pintarTus(){
  const y = yo.get(), lista = $('tusLista');
  $('tusYo').textContent = y.n ? [y.n, LV[y.c1] ?? y.c1, sideTxt(y.s1 || '')].filter(Boolean).join(' · ') : 'Estás como jugador en este celular.';
  // Partidos: los guardados al sumarte. Los de antes (sin datos) se completan con los del tablero cargado.
  const s = sumados.get(); let cambio = false;
  for (const id in s) if (terminado(s[id])) { delete s[id]; cambio = true; }
  if (cambio) sumados.set(s);
  const ps = Object.entries(s).map(([id, v]) => {
    const p = ptd.partidos.find(x => x.id === +id);
    return v.club ? {id: +id, ...v} : p ? {id: +id, club: p.club, fecha: p.fecha, hp: p.hora, link: p.link, hora: v.hora} : null;
  }).filter(Boolean).sort((a, b) => (a.fecha + a.hp).localeCompare(b.fecha + b.hp));
  const cuando = f => f === fechaISO('hoy') ? 'Hoy' : f === fechaISO('manana') ? 'Mañana' : f.split('-').reverse().slice(0, 2).join('/');
  const filaP = p => `<div class="tus-f"><a class="tus-i" href="${esc(p.link)}" title="Ver el partido"><b>${esc(p.hp)}</b><span><strong>${esc(p.club)}</strong><small>${cuando(p.fecha)}${p.hora ? ` · propusiste las ${esc(p.hora)}` : ''} · Ver partido</small></span></a>
    <button type="button" class="tus-b baja" data-bajar="${p.id}">Bajarme</button></div>`;
  lista.innerHTML = `<h4>Te sumaste a</h4>${ps.length ? ps.map(filaP).join('') : '<p class="hint" style="margin:0 0 6px">Todavía a ninguno desde este celular. Los partidos de los clubes están en el tablero.</p>'}<div id="tusAv"></div>`;
  // Avisos propios ("Estoy disponible"): se buscan en hoy y mañana
  const mios = store.get();
  if (!Object.keys(mios).length) return;
  const dias = CONFIG.manana ? ['hoy', 'manana'] : ['hoy'], av = [];
  for (const d of dias) {
    try { const j = await (await fetch('api.php?dia=' + d + '&ciudad=' + encodeURIComponent(CONFIG.ciudad), {cache: 'no-store'})).json();
      if (j.ok) av.push(...j.data.filter(x => x.id in mios)); } catch {}
  }
  if (!av.length || !$('tusAv')) return;
  $('tusAv').innerHTML = `<h4>Tus avisos</h4>` + av.map(a => `<div class="tus-f"><button type="button" class="tus-i" data-veraviso="${a.dia}" title="Ver en el tablero"><b>${esc(a.franja)}</b><span><strong>Disponible</strong><small>${diaTxt(a.dia)}${a.franja !== hasta(a) ? ` · hasta las ${esc(hasta(a))}` : ''} · Ver</small></span></button>
    <button type="button" class="tus-b baja" data-delaviso="${a.id}">Dar de baja</button></div>`).join('');
}
function abrirTus(){ pintarTus(); $('dlgTus').showModal(); }
$('tusNo').onclick = () => $('dlgTus').close();
$('dlgTus').addEventListener('click', async e => {
  if (e.target.id === 'dlgTus') { $('dlgTus').close(); return; }
  const b = e.target.closest('[data-bajar]'); if (b) { bajarme(+b.dataset.bajar); return; }
  const v = e.target.closest('[data-veraviso]');
  if (v) { $('dlgTus').close(); if (v.dataset.veraviso !== st.dia) { st.dia = v.dataset.veraviso; document.querySelectorAll('.days button').forEach(x => x.setAttribute('aria-pressed', x.dataset.d === st.dia)); await cargar(); } irTab('jugadores'); return; }
  const d = e.target.closest('[data-delaviso]');
  if (d) {
    if (!confirm('¿Dar de baja tu aviso?')) return;
    try { await borrar(+d.dataset.delaviso, store.get()[d.dataset.delaviso]); toast('Tu aviso se dio de baja'); cargar(); pintarTus(); }
    catch (x) { toast(x.message); }
  }
});
// La etiqueta "Jugador · <nombre>" del encabezado abre Tus partidos sin recargar
document.addEventListener('click', e => { const a = e.target.closest('.rol-jug'); if (a) { e.preventDefault(); if (!wiz.hidden) { guardarDia(st.dia); cerrarInicio(); } abrirTus(); } });

function renderHours(){
  const lista = HOURS.filter(f => !past(st.dia, f));
  $('hours').parentElement.classList.toggle('vacia', !lista.length);
  if (!lista.length) { $('hours').innerHTML = '<p class="hint" style="margin:0">Hoy ya no quedan horarios. Mirá mañana.</p>'; return; }
  $('hours').innerHTML = lista.map(f => {
    const n = data.filter(d => cubre(d, f)).length, off = past(st.dia, f);
    const txt = n ? n + (n > 1 ? ' jugadores disponibles' : ' jugador disponible') : 'todavía nadie';
    return `<button class="h${off ? ' off' : ''}${n ? ' has' : ''}" data-h="${esc(f)}" aria-pressed="${st.h === f}" ${off ? 'disabled' : ''} aria-label="${esc(f)}, ${txt}" title="${esc(txt)}">
      <b>${esc(f)}</b>${n ? `<span class="hn"><i></i>${n > 99 ? '99+' : n}</span>` : ''}</button>`;
  }).join('');
}
// Filtros en dos pasos: primero Todos / Caballeros / Damas / Mixto; al tocar uno aparecen los demás
let masFiltros = false;
function renderTipos(){
  $('chipsTipo').innerHTML = [['', 'Todos'], ...Object.entries(TP)]
    .map(([k, v]) => `<button class="chip" data-v="${esc(k)}" aria-pressed="${(st.tp ?? '') === k}">${esc(v)}</button>`).join('');
}
// Segundo paso: botón "Filtros" (abre la hoja inferior) + los filtros activos, que se quitan con ×
const MOD = {solo: '1 jugador', pareja: 'Pareja'};
const ICO_FIL = '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/></svg>';
function renderChips(){
  const act = [st.m && ['m', MOD[st.m]], st.lvl && ['lvl', LV[st.lvl] ?? st.lvl]].filter(Boolean);
  $('chips').innerHTML = `<button type="button" class="chip fil" data-abrir="1" aria-haspopup="dialog">${ICO_FIL}Filtros${act.length ? `<b>${act.length}</b>` : ''}</button>`
    + act.map(([k, t]) => `<button type="button" class="chip act" data-quitar="${k}" aria-label="Quitar filtro ${esc(t)}">${esc(t)}<i aria-hidden="true">×</i></button>`).join('');
  $('chips').classList.toggle('hidden', !(masFiltros || st.m || st.lvl));
  if (!$('bsFil').hidden) renderHoja();
}
/* ---- Hoja inferior de filtros ---- */
const filtrados = () => data.filter(d => (!st.h || cubre(d, st.h)) && (!st.m || d.modalidad === st.m) && (!st.tp || d.tipo === st.tp) && (!st.es || d.estilo === st.es) && (!st.lvl || d.categoria1 === st.lvl || d.categoria2 === st.lvl));
const opcion = (g, v, t) => `<button type="button" data-g="${g}" data-v="${esc(v)}" aria-pressed="${(st[g] ?? '') === v}">${esc(t)}</button>`;
function renderHoja(){
  $('bsTipo').innerHTML = [['', 'Todos'], ...Object.entries(TP)].map(([k, v]) => opcion('tp', k, v)).join('');
  $('bsModW').hidden = !CONFIG.pareja;
  $('bsMod').innerHTML = [['', 'Cualquiera'], ...Object.entries(MOD)].map(([k, v]) => opcion('m', k, v)).join('');
  $('bsLvl').innerHTML = [['', 'Todos'], ...Object.entries(LV)].map(([k, v]) => opcion('lvl', k, v)).join('');
  const n = filtrados().length;
  $('bsVer').textContent = n ? `Ver ${n} ${n === 1 ? 'aviso' : 'avisos'}` : 'No hay avisos con estos filtros';
  $('bsLimpiar').disabled = !(st.tp || st.m || st.lvl);
}
const hoja = $('bsFil'), panel = $('bsPanel');
const abrirHoja = () => { renderHoja(); hoja.hidden = false; document.documentElement.classList.add('bs-on'); requestAnimationFrame(() => hoja.classList.add('abierta')); setTimeout(() => $('bsVer').focus({preventScroll: true}), 60); };
const cerrarHoja = () => { hoja.classList.remove('abierta'); document.documentElement.classList.remove('bs-on'); panel.style.transform = ''; setTimeout(() => { hoja.hidden = true; }, 240); };
hoja.addEventListener('click', e => {
  if (e.target.closest('[data-cerrar]')) return cerrarHoja();
  const b = e.target.closest('[data-g]'); if (!b) return;
  const g = b.dataset.g, v = b.dataset.v || null;
  st[g] = g === 'tp' ? v : (st[g] === v ? null : v);
  if (navigator.vibrate && navigator.userActivation && navigator.userActivation.isActive) navigator.vibrate(6);   // toque corto, como en las apps
  render();
});
hoja.addEventListener('keydown', e => { if (e.key === 'Escape') cerrarHoja(); });
$('bsVer').onclick = () => { cerrarHoja(); $('count').scrollIntoView({behavior: 'smooth', block: 'center'}); };
$('bsLimpiar').onclick = () => { st.tp = st.m = st.lvl = null; render(); };
// Deslizar el asa hacia abajo para cerrar, como en las apps
{ let y0 = null, dy = 0;
  const ini = e => { y0 = e.touches[0].clientY; dy = 0; panel.style.transition = 'none'; };
  const mov = e => { if (y0 === null) return; dy = Math.max(0, e.touches[0].clientY - y0); panel.style.transform = `translateY(${dy}px)`; };
  const fin = () => { if (y0 === null) return; panel.style.transition = ''; if (dy > 90) cerrarHoja(); else panel.style.transform = ''; y0 = null; };
  [$('bsAsa'), panel.querySelector('.bs-head')].forEach(el => { el.addEventListener('touchstart', ini, {passive: true}); el.addEventListener('touchmove', mov, {passive: true}); el.addEventListener('touchend', fin); }); }
const GR = ['#3a3014,#241e0c','#2e2e2e,#1c1c1c','#3d3518,#2a2410','#333333,#202020','#2b2b2b,#181818'];
const grad = n => `linear-gradient(135deg,${GR[[...n].reduce((a, c) => a + c.charCodeAt(0), 0) % GR.length]})`;
// Avatares ilustrados (hombre / mujer) con la paleta del sitio
const NO_FEM = ['luca','nicola','bautista','batista','joshua','elia','andrea_m'];
const esMujer = n => { const f = (n || '').trim().split(/\s+/)[0].toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); return f.endsWith('a') && !NO_FEM.includes(f); };
function generos(d){
  if (d.tipo === 'damas') return ['m', 'm'];
  if (d.tipo === 'caballeros') return ['h', 'h'];
  const g1 = esMujer(d.nombre1) ? 'm' : 'h';
  return [g1, d.nombre2 ? (esMujer(d.nombre2) ? 'm' : 'h') : (g1 === 'm' ? 'h' : 'm')];
}
const AV = {
  h: '<svg viewBox="0 0 40 40" aria-hidden="true"><defs><linearGradient id="avh" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#3d3518"/><stop offset="1" stop-color="#1a1810"/></linearGradient><clipPath id="avch"><circle cx="20" cy="20" r="20"/></clipPath></defs><g clip-path="url(#avch)"><rect width="40" height="40" fill="url(#avh)"/><path d="M6 41c1.2-7.6 6.8-11.6 14-11.6S32.8 33.4 34 41z" fill="#ffc107"/><path d="M15.6 33.2c1.2 1.6 2.6 2.4 4.4 2.4s3.2-.8 4.4-2.4" stroke="#1a1810" stroke-width="1.4" fill="none" stroke-linecap="round" opacity=".35"/><path d="M17 26.5h6v4.2a3 3 0 0 1-6 0z" fill="#e3ad83"/><ellipse cx="20" cy="19.5" rx="6.6" ry="7.3" fill="#f2c9a3"/><path d="M13.3 18.2c-.9-6.3 2.4-10 6.9-10 4.6 0 7.7 3.4 6.6 10-.5-1.9-1.4-3.2-2.6-3.9-3 .9-6.6.9-9.2-.2-1.1.9-1.6 2.3-1.7 4.1z" fill="#2b2117"/><path d="M13.2 15.4c4.4-1.2 9.2-1.2 13.6 0" stroke="#ffc107" stroke-width="1.8" stroke-linecap="round" fill="none"/></g></svg>',
  m: '<svg viewBox="0 0 40 40" aria-hidden="true"><defs><linearGradient id="avm" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#3d3518"/><stop offset="1" stop-color="#1a1810"/></linearGradient><clipPath id="avcm"><circle cx="20" cy="20" r="20"/></clipPath></defs><g clip-path="url(#avcm)"><rect width="40" height="40" fill="url(#avm)"/><path d="M26.4 12.6c4.4-.6 7 2.2 6.6 7.4-.3 4-2.4 6.9-5.2 7.8 1.4-3.6 1.3-8.2-1.4-11.6z" fill="#5a3b22"/><path d="M12.4 21.6c-1.4-7.6 2-12.6 7.8-12.6 5.6 0 8.8 4.4 7.6 12.4l-1.4-4.6z" fill="#5a3b22"/><path d="M6 41c1.2-7.6 6.8-11.6 14-11.6S32.8 33.4 34 41z" fill="#ffc107"/><path d="M15.6 33.2c1.2 1.6 2.6 2.4 4.4 2.4s3.2-.8 4.4-2.4" stroke="#1a1810" stroke-width="1.4" fill="none" stroke-linecap="round" opacity=".35"/><path d="M17 26.5h6v4.2a3 3 0 0 1-6 0z" fill="#e3ad83"/><ellipse cx="20" cy="19.5" rx="6.6" ry="7.3" fill="#f2c9a3"/><path d="M13.2 19.4c-.6-6.4 2.6-10.2 7.2-10.2 4.4 0 7.4 3.2 6.8 8.6-3.4-.2-6.8-1.6-8.8-4.2-1 2.6-2.8 4.6-5.2 5.8z" fill="#6b4729"/><path d="M13.2 15.4c4.4-1.2 9.2-1.2 13.6 0" stroke="#ffc107" stroke-width="1.8" stroke-linecap="round" fill="none"/></g></svg>'
};

function card(d){
  const mine = d.id in store.get();
  const gs = generos(d);
  const foto = typeof d.foto === 'string' && /^uploads\/fotos\/f-[a-f0-9]{32}\.(webp|jpg)$/.test(d.foto) ? d.foto : '';
  const ps = [{n: d.nombre1, c: d.categoria1, s: d.lado1, ig: !!d.tiene_ig, g: gs[0], foto}];
  if (d.modalidad === 'pareja' && d.nombre2) ps.push({n: d.nombre2, c: d.categoria2, s: d.lado2, g: gs[1]});
  const t = d.modalidad === 'solo' ? 'Se suma 1 jugador' : 'Se suma una pareja';
  return `<article class="card${mine ? ' mine' : ''}">${mine ? '<span class="mio">Tu aviso</span>' : ''}
    <div class="tags"><span class="tag ${d.modalidad === 'solo' ? 'solo' : 'pareja'}">${t}</span><span class="tag tipo">${esc(TP[d.tipo] ?? 'Mixto')}</span><span class="tag estilo">${esc(ES[d.estilo] ?? 'Me adapto')}</span></div>
    <div class="head"><div>
        <div class="date"><b>${diaTxt(d.dia)}</b> · ${esc(fCorta(d.dia))}</div>
        <div class="time${d.franja !== hasta(d) ? ' r' : ''}">${d.franja === hasta(d) ? esc(d.franja) : esc(d.franja) + '<small> – </small>' + esc(hasta(d))}<small> hs</small></div>
        <div class="desde">${d.franja === hasta(d) ? 'Horario disponible para jugar' : 'Horarios disponibles para jugar'}</div></div></div>
    <div class="players">${ps.map(p => `<div class="p">${p.foto ? `<div class="av av-foto"><img src="${p.foto}" alt="Foto de ${esc(p.n)}" loading="lazy" width="38" height="38"></div>` : `<div class="av av-ilu" title="${p.g === 'm' ? 'Jugadora' : 'Jugador'}">${AV[p.g]}</div>`}<div><strong>${esc(p.n)}</strong><small>${esc(sideTxt(p.s))}${p.ig ? `<button type="button" class="igmini" data-wa="${d.id}" title="Tiene Instagram: tocá para contactar y verlo" aria-label="Ver el Instagram de ${esc(p.n)}"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1.2" fill="currentColor" stroke="none"/></svg></button>` : ''}</small></div><span class="lvl">${esc(LV[p.c] ?? p.c)}</span></div>`).join('')}</div>
    ${d.emergencia ? `<button type="button" class="emx" data-emx="${d.id}" aria-haspopup="dialog">${RAYO(15)}Jugador de emergencias${INFO}</button>` : ''}
    <div class="actions">
      <button class="wa" data-wa="${d.id}">
        <svg width="19" height="19" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm5.3 14.1c-.2.6-1.3 1.2-1.8 1.2-.5.1-1 .2-3.3-.7-2.8-1.1-4.5-3.9-4.7-4.1-.1-.2-1.1-1.5-1.1-2.9s.7-2 1-2.3c.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .6.5l.8 2c.1.2.1.3 0 .5l-.4.5c-.1.2-.3.3-.1.6.2.3.8 1.3 1.7 2.1 1.2 1 2.1 1.3 2.4 1.5.3.1.5.1.6-.1l.8-1c.2-.3.4-.2.6-.1l1.9.9c.3.1.5.2.5.3.1.1.1.7-.1 1.4z"/></svg>
        Contactar</button>
      ${mine ? `<button class="del" data-del="${d.id}">Dar de baja</button>` : ''}
    </div>
    ${mine ? '' : `<div style="text-align:right;margin-top:-8px"><button class="more" data-pin="${d.id}">¿Es tuyo? Borralo con tu PIN</button></div>`}
  </article>`;
}
function renderList(){
  const L = filtrados().sort((a, b) => a.franja.localeCompare(b.franja));
  $('count').textContent = `${L.length} ${L.length === 1 ? 'aviso' : 'avisos'}${st.h ? ' disponibles a las ' + st.h + ' hs' : ''}`;
  const conFiltros = !!(st.h || st.m || st.tp || st.lvl);
  $('list').innerHTML = L.length ? L.map(card).join('')
    : `<div class="empty"><span class="empty-ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-4 3-6 6.5-6s5.9 2 6.5 6"/><path d="M17 8v6M14 11h6"/></svg></span>
        <h3>${conFiltros ? 'Nadie con estos filtros' : 'Todavía no hay jugadores'}</h3>
        <p>${conFiltros ? 'Probá con otro horario o nivel, o publicate vos: el que arma partido te escribe por WhatsApp.' : 'Publicá que estás disponible y el que arma partido te escribe por WhatsApp.'}</p>
        <div class="empty-acc">${conFiltros ? '<button type="button" class="empty-sec" data-empty="limpiar">Quitar filtros</button>' : ''}<button type="button" class="empty-go" data-empty="jugar">Quiero jugar</button></div></div>`;
}
function renderDates(){
  $('dHoy').textContent = fCorta('hoy'); $('dMan').textContent = fCorta('manana');
  $('dayTitle').innerHTML = `${diaTxt(st.dia)} <span>· ${esc(fLarga(st.dia))}</span>`;
}
// Filas deslizables: marcar de qué lado queda contenido para desvanecer solo ese borde
const bordes = f => { f.classList.toggle('ve-izq', f.scrollLeft > 4); f.classList.toggle('ve-der', f.scrollLeft + f.clientWidth < f.scrollWidth - 4); };
['chipsTipo', 'chips', 'ptdClubs'].forEach(id => $(id).addEventListener('scroll', () => bordes($(id)), {passive: true}));
addEventListener('resize', () => ['chipsTipo', 'chips', 'ptdClubs'].forEach(id => bordes($(id))));
function render(){ renderDates(); renderHours(); irAlPrimero(); renderTipos(); renderChips(); renderList(); ['chipsTipo', 'chips', 'ptdClubs'].forEach(id => bordes($(id))); }

document.querySelector('.days').addEventListener('click', e => {
  const b = e.target.closest('button'); if (!b) return;
  st.dia = b.dataset.d; st.h = null;
  try { sessionStorage.setItem('pd_dia', st.dia); } catch {}
  document.querySelectorAll('.days button').forEach(x => x.setAttribute('aria-pressed', x === b));
  cargar();
});
const hs = $('hours');
const flechas = () => { $('hPrev').disabled = hs.scrollLeft < 8; $('hNext').disabled = hs.scrollLeft + hs.clientWidth > hs.scrollWidth - 8; };
$('hPrev').onclick = () => hs.scrollBy({left: -hs.clientWidth * 0.8});
$('hNext').onclick = () => hs.scrollBy({left: hs.clientWidth * 0.8});
hs.addEventListener('scroll', flechas, {passive: true});
window.addEventListener('resize', flechas);
hs.addEventListener('keydown', e => { if (e.key === 'ArrowRight') $('hNext').click(); if (e.key === 'ArrowLeft') $('hPrev').click(); });
let autoScrollDia = null;
function irAlPrimero(){
  // Al cambiar de día, mover el carrusel al primer horario con avisos
  if (autoScrollDia === st.dia) return flechas();
  autoScrollDia = st.dia;
  const b = hs.querySelector('.h.has');
  hs.style.scrollBehavior = 'auto';
  hs.scrollLeft = b ? Math.max(0, b.offsetLeft - hs.offsetLeft - 40) : 0;
  hs.style.scrollBehavior = '';
  flechas();
}
$('hours').addEventListener('click', e => { const b = e.target.closest('.h'); if (!b || b.disabled) return; st.h = st.h === b.dataset.h ? null : b.dataset.h; render(); });
$('chipsTipo').addEventListener('click', e => {
  const b = e.target.closest('.chip'); if (!b) return;
  const v = b.dataset.v || null;
  masFiltros = st.tp === v ? !masFiltros : true;   // tocar el que ya está elegido abre o cierra los demás filtros
  st.tp = v; render();
  const sel = $('chipsTipo').querySelector('[aria-pressed=true]'), fila = $('chipsTipo');   // que el elegido quede a la vista
  if (sel) fila.scrollTo({left: sel.offsetLeft - fila.offsetLeft - (fila.clientWidth - sel.offsetWidth) / 2, behavior: 'smooth'});
});
$('chips').addEventListener('click', e => {
  const b = e.target.closest('.chip'); if (!b) return;
  if (b.dataset.abrir) return abrirHoja();
  if (b.dataset.quitar) { st[b.dataset.quitar] = null; render(); }
});

/* ---- Dar de baja ---- */
async function borrar(id, pin){
  const r = await fetch('api.php', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({action: 'delete', id, pin_baja: pin})});
  const j = await r.json();
  if (!j.ok) throw new Error(j.error ?? 'No se pudo dar de baja');
  const o = store.get(); delete o[id]; store.set(o);
}
let bajaId = null;
$('list').addEventListener('click', async e => {
  const em = e.target.closest('[data-empty]');
  if (em) { if (em.dataset.empty === 'jugar') openSheet(); else { st.h = st.m = st.tp = st.lvl = null; masFiltros = false; render(); } return; }
  const x = e.target.closest('[data-emx]');
  if (x) { verEmergencia(+x.dataset.emx); return; }
  const w = e.target.closest('[data-wa]');
  if (w) { contactar(+w.dataset.wa); return; }
  const d = e.target.closest('[data-del]');
  if (d) {
    try { await borrar(+d.dataset.del, store.get()[d.dataset.del]); toast('Tu aviso se dio de baja'); cargar(); }
    catch (err) { toast(err.message); }
    return;
  }
  const p = e.target.closest('[data-pin]');
  if (p) { bajaId = +p.dataset.pin; $('bajaPin').value = ''; $('bajaPin').type = 'password'; $('dlgBaja').querySelector('.ojo').setAttribute('aria-pressed', 'false'); $('bajaErr').classList.add('hidden'); $('dlgBaja').showModal(); pintarPin($('bajaPin')); }
});
$('bajaNo').onclick = () => $('dlgBaja').close();
if ($('howBtn')) $('howBtn').onclick = () => $('dlgFaq').showModal();
$('faqX').onclick = () => $('dlgFaq').close();
$('dlgFaq').addEventListener('click', e => { if (e.target.id === 'dlgFaq') $('dlgFaq').close(); });
$('bajaOk').onclick = async () => {
  const pin = $('bajaPin').value;
  if (!pin) { $('bajaErr').textContent = 'Ingresá tu PIN.'; $('bajaErr').classList.remove('hidden'); return; }
  try { await borrar(bajaId, pin); $('dlgBaja').close(); toast('Aviso eliminado'); cargar(); }
  catch (err) { $('bajaErr').textContent = err.message; $('bajaErr').classList.remove('hidden'); }
};

/* ---- Celular argentino: 549 + código de área + número (igual que celularAR() en PHP) ---- */
const MSG_CEL = 'Tu teléfono no corresponde a un celular de Argentina. Escribí el código de área y el número, sin 0 ni 15. Ej: 351 123 4567.';
function celAR(v){
  let d = String(v).replace(/\D/g, '');
  if (d.startsWith('00')) d = d.slice(2);
  if (d.startsWith('54')) { d = d.slice(2); if (d.startsWith('9')) d = d.slice(1); }
  if (d.startsWith('0')) d = d.slice(1);
  if (d.length === 12) for (const a of d.startsWith('11') ? [2] : [3, 4, 2]) if (d.slice(a, a + 2) === '15') { d = d.slice(0, a) + d.slice(a + 2); break; }
  return /^(11|[23]\d)\d{8}$/.test(d) ? '549' + d : null;
}
/* Usuario de Instagram: "@usuario", "usuario" o el link del perfil (igual que instagramUsuario() en PHP) */
function igOk(v){
  const u = v.trim().toLowerCase().replace(/^(https?:\/\/)?(www\.)?(instagram\.com|instagr\.am)\//, '').replace(/[/?].*$/, '').replace(/^@+/, '');
  return /^[a-z0-9._]{1,30}$/.test(u) && !u.startsWith('.') && !u.endsWith('.') && !u.includes('..');
}
/* ---- Contactar: el WhatsApp se pide al servidor con nombre y celular ---- */
const yo = {
  get(){ try { return JSON.parse(localStorage.getItem('pd_yo') || '{}'); } catch { return {}; } },
  set(o){ try { localStorage.setItem('pd_yo', JSON.stringify(o)); } catch {} window.pintarRolJug?.(); },   // repinta "Jugador · <nombre>"
};
let ctoAviso = null, ctoOferta = 'mitad', ctoEmergencia = false;   // ctoEmergencia: se llama de urgencia, con oferta
const pintarOferta = () => $('ofs').querySelectorAll('.of').forEach(b => b.setAttribute('aria-checked', b.dataset.of === ctoOferta));
$('ofs').addEventListener('click', e => { const b = e.target.closest('.of'); if (b) { ctoOferta = b.dataset.of; pintarOferta(); } });
// Explicación de Jugador de emergencias, desde el ícono de la tarjeta
let emAviso = null;
function verEmergencia(id){
  emAviso = data.find(x => x.id === id); if (!emAviso) return;
  const tarde = emTarde(emAviso);
  $('emNom').textContent = emAviso.nombre1.split(' ')[0];
  $('emLlamar').disabled = tarde;
  $('emLlamar').innerHTML = tarde ? `Ya no llega a jugar ${EM.juego} min` : RAYO(19) + 'Llamar de emergencia';
  $('dlgEm').showModal(); $('dlgEm').scrollTop = 0;
}
$('emNo').onclick = () => $('dlgEm').close();
$('emLlamar').onclick = () => { $('dlgEm').close(); contactar(emAviso.id, true); };
$('dlgEm').addEventListener('click', e => { if (e.target.id === 'dlgEm') $('dlgEm').close(); });
function contactar(id, em = false){
  ctoAviso = data.find(x => x.id === id); if (!ctoAviso) return;
  const y = yo.get();
  ctoEmergencia = em && !!ctoAviso.emergencia; em = ctoEmergencia;
  $('ctoPre').textContent = em ? '¿Qué le ofrecés a ' : 'Contactar a '; $('ctoPos').textContent = em ? '?' : '';
  $('ctoIntro').textContent = em ? 'Decinos quién sos. Va en tu mensaje.' : 'Para cuidar a los jugadores, decinos quién sos. Se lo contamos en tu mensaje.';
  $('ctoEm').classList.toggle('hidden', !em);
  ctoOferta = 'mitad'; pintarOferta();
  $('ctoNom').textContent = $('ctoNom2').textContent = ctoAviso.nombre1.split(' ')[0];
  $('ctoN').value = y.n ?? ''; $('ctoC').value = (y.c ?? '').replace(/^549/, ''); $('ctoCw').classList.remove('bad'); $('ctoW').value = '';
  $('ctoErr').classList.add('hidden');
  $('ctoForm').classList.remove('hidden'); $('ctoListo').classList.add('hidden'); $('ctoDemo').classList.add('hidden');
  $('ctoOk').disabled = false;
  $('dlgCto').showModal();
  if (!y.n) $('ctoN').focus();
}
$('ctoNo').onclick = $('ctoFin').onclick = $('demoFin').onclick = () => $('dlgCto').close();
$('ctoLink').onclick = () => setTimeout(() => $('dlgCto').close(), 300);
$('ctoOk').onclick = async () => {
  const d = ctoAviso, n = $('ctoN').value.trim().replace(/\s+/g, ' '), c = $('ctoC').value;
  const err = t => { $('ctoErr').textContent = t; $('ctoErr').classList.remove('hidden'); };
  if (n.length < 3 || !n.includes(' ')) return err('Escribí tu nombre y apellido.');
  if (!celAR(c)) { $('ctoCw').classList.add('bad'); return err(MSG_CEL); }
  $('ctoCw').classList.remove('bad');
  $('ctoOk').disabled = true;
  try {
    const r = await fetch('api.php', {method: 'POST', headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({action: 'contact', id: d.id, nombre: n, celular: c, website: $('ctoW').value, dispositivo: dispositivo(), ...(ctoEmergencia ? {oferta: ctoOferta} : {})})});
    const j = await r.json();
    if (!j.ok) return err(j.error ?? 'No se pudo contactar.');
    if (!j.data.demo) yo.set({...yo.get(), n, c: celAR(c).slice(3)});   // en la demo pueden ser datos inventados: no se recuerdan
    const horario = d.franja === hasta(d) ? `a las ${d.franja} hs` : `entre las ${d.franja} y las ${hasta(d)} hs`;
    const cuando = `${diaTxt(d.dia).toLowerCase()} ${fLarga(d.dia).toLowerCase()} ${horario}`;
    let texto = `👋 ¡Hola ${d.nombre1.split(' ')[0]}! Soy ${n}.\n🎾 Vi en *ESTOY padel®* que estás disponible:\n📅 ${cuando}\n\n¿Te sumás a un partido? 🙌`;
    $('ctoEmListo').innerHTML = '';
    if (ctoEmergencia) {
      // Las horas de llegada solo tienen sentido si lo necesitan ya
      const t = aMin(ahora()), ya = emYa(d), llega = aHora(t + EM.llegada), tope = aHora(t + EM.maximo);
      texto = `🚨 ¡Hola ${d.nombre1.split(' ')[0]}! Soy ${n}. Nos falló un jugador y vi en *ESTOY padel®* que sos Jugador de emergencias.\n📅 ${cuando}\n`
        + (ctoOferta === 'invito' ? '🎁 Si venís, yo invito la cancha.\n' : '💸 Si venís, te pago el 50% de la cancha (la mitad de tu parte).\n')
        + (ya ? `⏱️ Te llamo a las ${aHora(t)}: ¿llegás a las ${llega}, o como máximo a las ${tope}?` : '\n¿Te sumás? 🙌');
      $('ctoEmListo').innerHTML = `<div class="emo">Tu oferta<b>${esc(EM.ofertas[ctoOferta])}</b></div>`
        + (ya ? `<div class="emh"><div>Llamás<b>${aHora(t)}</b></div><div>Llega<b>${llega}</b></div><div>Máximo<b>${tope}</b></div></div>` : '');
    }
    const msg = encodeURIComponent(texto);
    if (j.data.demo) {
      $('demoMsg').textContent = texto;
      document.querySelectorAll('.demo-nom').forEach(x => { x.textContent = d.nombre1.split(' ')[0]; });
      $('demoIg').classList.toggle('hidden', !d.tiene_ig);
      $('demoEm').classList.toggle('hidden', !ctoEmergencia);
      $('ctoForm').classList.add('hidden'); $('ctoDemo').classList.remove('hidden');
      $('dlgCto').scrollTop = 0;
      return;
    }
    $('ctoListoT').textContent = '¡Listo!';
    $('ctoListoP').innerHTML = 'Te dejamos un mensaje armado para <span id="ctoNom2"></span>.'; $('ctoNom2').textContent = d.nombre1.split(' ')[0];
    $('ctoLink').classList.remove('hidden');
    const ig = j.data.instagram;
    $('ctoIg').classList.toggle('hidden', !ig);
    $('ctoIgAviso').classList.toggle('hidden', !ig);
    if (ig) {
      $('ctoIg').href = `https://instagram.com/${encodeURIComponent(ig)}`; $('ctoIgU').textContent = '@' + ig;
      $('ctoIg').setAttribute('aria-label', `Ver el Instagram de @${ig} (se abre en otra pestaña)`);
      $('ctoIgAviso').textContent = `Vas a salir del sitio para ver el Instagram de @${ig}. Se abre en otra pestaña.`;
    }
    $('ctoLink').href = `https://wa.me/${String(j.data.whatsapp).replace(/\D/g, '')}?text=${msg}`;
    $('ctoForm').classList.add('hidden'); $('ctoListo').classList.remove('hidden');
  } catch { err('No hay conexión. Probá de nuevo.'); }
  finally { $('ctoOk').disabled = false; }
};
$('dlgCto').addEventListener('click', e => { if (e.target.id === 'dlgCto') $('dlgCto').close(); });

/* ---- Publicar en 3 pasos ---- */
const f = {em: false, emOk: false, tp: null, es: null, m: 'solo', c1: '7ma', s1: 'derecha', n2: '', c2: '7ma', s2: 'derecha', dia: 'hoy', h: null, n1: '', wa: '', ig: '', foto: '', nota: '', pin: '', website: ''};
// Perfil recordado en este celular (sin base de datos): el formulario arranca con los datos de la última vez
const PERFIL_VACIO = {tp: null, es: null, c1: '7ma', s1: 'derecha', n1: '', wa: '', ig: '', foto: ''};
const FOTO_OK = /^data:image\/(webp|jpeg);base64,[A-Za-z0-9+/=]+$/;
const cargarPerfil = () => {
  const y = yo.get();
  if (typeof y.n === 'string') f.n1 = y.n;
  if (typeof y.c === 'string') f.wa = y.c;
  if (typeof y.ig === 'string') f.ig = y.ig;
  if (y.tp in TP) f.tp = y.tp;
  if (y.es in ES) f.es = y.es;
  if (y.c1 in LV) f.c1 = y.c1;
  if (y.s1 in SD) f.s1 = y.s1;
  if (typeof y.foto === 'string' && FOTO_OK.test(y.foto)) f.foto = y.foto;
};
cargarPerfil();
const hayPerfil = () => { const y = yo.get(); return !!(y.n || y.c || y.foto); };
// Recorta la foto al centro en un cuadrado de 256 px y la comprime (queda en ~20 KB)
async function achicarFoto(file){
  if (!file || !/^image\//.test(file.type)) throw new Error('Elegí una imagen.');
  const url = URL.createObjectURL(file);
  try {
    const img = await new Promise((ok, mal) => { const i = new Image(); i.onload = () => ok(i); i.onerror = () => mal(new Error('No pudimos abrir esa imagen. Probá con otra.')); i.src = url; });
    const lado = Math.min(img.naturalWidth, img.naturalHeight), T = 256;
    if (lado < 32) throw new Error('La foto es muy chica. Probá con otra.');
    const cv = document.createElement('canvas'); cv.width = cv.height = T;
    cv.getContext('2d').drawImage(img, (img.naturalWidth - lado) / 2, (img.naturalHeight - lado) / 2, lado, lado, 0, 0, T, T);
    let u = cv.toDataURL('image/webp', .8);
    if (!u.startsWith('data:image/webp')) u = cv.toDataURL('image/jpeg', .82);   // navegadores que no generan webp
    return u;
  } finally { URL.revokeObjectURL(url); }
}
const CAM = '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>';
let step = 0, sending = false, pinVer = false;
const TITLES = ['¿Quién se suma?', '¿Cuándo?', '¿Cómo te contactan?'];
const opt = (k, v, t, s) => `<button type="button" class="opt" data-f="${k}" data-v="${esc(v)}" aria-pressed="${f[k] === v}"><b>${t}</b>${s ? `<small>${s}</small>` : ''}</button>`;
const ch = (k, v, t) => `<button type="button" class="chip" data-f="${k}" data-v="${esc(v)}" aria-pressed="${f[k] === v}">${esc(t)}</button>`;
const inp = (id, lab, ph, extra = '') => `<label class="lab" for="${id}">${lab}</label><input class="txt" id="${id}" data-in="${id}" value="${esc(f[id])}" placeholder="${ph}" ${extra}>`;
function sheet(err = ''){
  let b = '';
  if (step === 0) {
    b = `<section class="campo"><p class="lab">Tipo de partido</p><div class="opts three">${Object.entries(TP).map(([k, v]) => opt('tp', k, v, '')).join('')}</div></section>
      ${CONFIG.pareja ? `<section class="campo"><p class="lab">¿Te sumás solo o con compa?</p><div class="opts">${opt('m', 'solo', 'Yo solo', '')}${opt('m', 'pareja', 'Con compa', '')}</div></section>` : ''}
      ${hayPerfil() ? `<p class="perf">Completamos con tus datos de la última vez.<button type="button" class="more" data-perfil="borrar">Borrar mis datos de este celular</button></p>` : ''}
      <section class="campo fotoc">
        <button type="button" class="fotob${f.foto ? ' con' : ''}" data-foto="elegir" aria-label="${f.foto ? 'Cambiar tu foto' : 'Agregar tu foto'}">${f.foto ? `<img src="${esc(f.foto)}" alt="">` : CAM}</button>
        <div><p class="lab" style="margin:0">Tu foto <span class="opcional">(opcional)</span></p>
        <p class="hint">Se ve en tu aviso y se borra cuando el aviso vence.</p>
        ${f.foto ? '<button type="button" class="more" data-foto="quitar" style="padding-left:0">Quitar foto</button>' : ''}</div>
        <input type="file" id="fotoIn" accept="image/*" hidden>
      </section>
      <section class="campo">${inp('n1', 'Tu nombre y apellido', 'Ej: Martín Gómez', 'maxlength="60" autocomplete="name"')}</section>
      <section class="campo"><p class="lab">Tu categoría</p><div class="row">${Object.entries(LV).map(([k, v]) => ch('c1', k, v)).join('')}</div></section>
      <section class="campo"><p class="lab">Tu lado</p><div class="row">${Object.keys(SD).map(k => ch('s1', k, sideTxt(k))).join('')}</div></section>
      ${f.m === 'pareja' ? `<section class="campo">${inp('n2', 'Nombre y apellido de tu compañero/a', 'Ej: Sofía Ruiz', 'maxlength="60"')}</section>
        <section class="campo"><p class="lab">Su categoría</p><div class="row">${Object.entries(LV).map(([k, v]) => ch('c2', k, v)).join('')}</div></section>
        <section class="campo"><p class="lab">Su lado</p><div class="row">${Object.keys(SD).map(k => ch('s2', k, sideTxt(k))).join('')}</div></section>` : ''}`;
  }
  if (step === 1) {
    const free = HOURS.filter(h => !past(f.dia, h));
    const sel = f.h ? `<div class="sum"><span>Podés empezar a jugar</span><b>${f.h === f.h2 ? 'A las ' + esc(f.h) + ' hs' : 'De ' + esc(f.h) + ' a ' + esc(f.h2) + ' hs'}</b></div>` : '';
    b = `<section class="campo"><p class="lab">Día</p><div class="opts">${opt('dia', 'hoy', 'Hoy', fLarga('hoy'))}${CONFIG.manana ? opt('dia', 'manana', 'Mañana', fLarga('manana')) : ''}</div></section>
      <section class="campo"><p class="lab">¿A qué hora podés empezar?</p>
      <p class="hint" style="margin-top:-4px">Tocá el primer y el último horario. Se marca todo el rango. Cada partido dura ${DUR}.</p>
      ${free.length ? `<div class="row">${free.map(h => {
        const end = h === f.h || h === f.h2, inR = f.h && h > f.h && h < f.h2;
        return `<button type="button" class="chip${end ? ' end' : inR ? ' in' : ''}" data-r="${esc(h)}" aria-pressed="${end || inR}">${esc(h)}</button>`;
      }).join('')}</div>${sel}` : `<p class="hint">Hoy ya no quedan horarios. Elegí mañana.</p>`}</section>
      ${f.m === 'solo' ? `<section class="campo">
        <button type="button" class="emt" role="switch" data-em="em" aria-checked="${f.em}"><span class="emt-i">${RAYO(22)}</span><span class="emt-t"><b>Anotarme como Jugador de emergencias</b><small>Si a alguien le falla un jugador a último momento, te llaman a vos.</small></span><span class="emt-s"><i></i></span></button>
        ${f.em ? `<div class="emi"><h4>Tu beneficio: pagás menos la cancha</h4><p>El que te llame elige: te paga el 50% de la cancha (la mitad de tu parte) o te invita.</p><hr>
          <h4>Tu compromiso: llegar rápido</h4><div class="emi-m"><div><b>${EM.llegada} min</b>desde que te llaman</div><div><b>${EM.maximo} min</b>máximo, sin excepción</div></div>
          <p>Así se salva al menos un partido de ${EM.juego} minutos. Calculá el viaje a los clubes y tené el bolso listo.</p><hr>
          <button type="button" class="emk" role="checkbox" data-em="emOk" aria-checked="${f.emOk}"><i><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></i>Me comprometo a llegar en ${EM.llegada} minutos, ${EM.maximo} como máximo</button></div>` : ''}
      </section>` : ''}`;
  }
  if (step === 2) {
    b = `<div class="sum"><span>${esc(TP[f.tp] ?? '')} · ${f.m === 'solo' ? 'Me sumo a un partido' : 'Nos sumamos los dos'}</span><b>${diaTxt(f.dia)}, ${esc(fLarga(f.dia))} · ${esc(rango(f.h, f.h2))}</b></div>
      <section class="campo"><label class="lab" for="wa">Tu WhatsApp</label>
      <div class="telw"><b>+54 9</b><input class="txt" id="wa" data-in="wa" value="${esc(f.wa)}" placeholder="351 123 4567" type="tel" inputmode="tel" maxlength="20" autocomplete="tel-national"></div></section>
      <section class="campo"><label class="lab" for="ig">Tu Instagram <span class="opcional">(opcional)</span></label>
      <div class="telw at"><b>@</b><input class="txt" id="ig" data-in="ig" value="${esc(f.ig)}" placeholder="tuusuario" maxlength="60" autocomplete="off" autocapitalize="none" spellcheck="false"></div>
      <p class="hint">Así el que arma el partido te conoce un poco más. Te contactan siempre por WhatsApp.</p></section>
      <section class="campo"><p class="lab">¿Qué partido buscás?</p><div class="opts">${Object.entries(ES).map(([k, v]) => opt('es', k, v, '')).join('')}</div></section>
      <section class="campo"><label class="lab" for="pin">PIN para borrar tu aviso</label><div class="pinw"><input class="txt pin" id="pin" data-in="pin" value="${esc(f.pin)}" placeholder="••••" type="${pinVer ? 'text' : 'password'}" inputmode="numeric" pattern="[0-9]*" maxlength="4" autocomplete="off"><button type="button" class="ojo" aria-label="${pinVer ? 'Ocultar PIN' : 'Mostrar PIN'}" aria-pressed="${pinVer}"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/><path class="tacha" d="M4 4l16 16"/></svg></button></div>
      <p class="hint">Si conseguís partido, borrá tu aviso para que no te sigan escribiendo. Desde este celular se borra con un toque; desde otro, te vamos a pedir este PIN de 4 números.</p></section>
      <input class="hp" tabindex="-1" autocomplete="off" aria-hidden="true" data-in="website">`;
  }
  $('box').innerHTML = `<div class="grab"></div><div class="steps">${[0, 1, 2].map(i => `<i class="${i <= step ? 'on' : ''}"></i>`).join('')}</div>
    <h2 id="stTitle">${TITLES[step]}</h2><p class="sub">Paso ${step + 1} de 3</p>${b}
    ${err ? `<p class="err">${esc(err)}</p>` : ''}
    <div class="nav"><button type="button" data-nav="back">${step ? 'Atrás' : 'Cancelar'}</button><button type="button" class="go" data-nav="next" ${sending ? 'disabled' : ''}>${step === 2 ? (sending ? 'Publicando…' : 'Publicar') : 'Seguir'}</button></div>`;
  $('box').querySelectorAll('input.pin').forEach(pintarPin);
}
const openSheet = () => { step = 0; f.h = f.h2 = null; sheet(); $('sheet').classList.add('open'); };
const closeSheet = () => $('sheet').classList.remove('open');
$('pubTop').onclick = openSheet; if ($('heroPub')) $('heroPub').onclick = openSheet;
// Laterales en celular: rotan solos cada 5 s (se pausan si la persona los toca)
(() => {
  const t = $('latmT'), dots = $('latmDots');
  if (!t || !dots) return;
  const items = [...t.children], bs = [...dots.children];
  let i = 0, pausa = false;
  const ir = n => { i = (n + items.length) % items.length; t.scrollTo({ left: items[i].offsetLeft, behavior: 'smooth' }); };
  bs.forEach((b, n) => b.onclick = () => { pausa = true; ir(n); });
  t.addEventListener('scroll', () => { const n = Math.round(t.scrollLeft / t.clientWidth); bs.forEach((b, k) => b.classList.toggle('on', k === n)); i = n; }, { passive: true });
  t.addEventListener('touchstart', () => { pausa = true; }, { passive: true });
  setInterval(() => { if (!pausa && matchMedia('(max-width:640px)').matches && !document.hidden) ir(i + 1); }, 5000);
})();
$('sheet').addEventListener('click', e => { if (e.target.id === 'sheet') closeSheet(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSheet(); });
$('box').addEventListener('change', async e => {
  if (e.target.id !== 'fotoIn' || !e.target.files[0]) return;
  try { f.foto = await achicarFoto(e.target.files[0]); sheet(); }
  catch (err) { sheet(err.message); }
});
$('box').addEventListener('input', e => { const k = e.target.dataset.in; if (k === 'pin') e.target.value = e.target.value.replace(/\D/g, '').slice(0, 4); if (k) f[k] = e.target.value; });
// Ojito: mostrar u ocultar el PIN
document.addEventListener('click', e => {
  const b = e.target.closest('.ojo'); if (!b) return;
  const i = b.parentElement.querySelector('input'), ver = i.type === 'password';
  i.type = ver ? 'text' : 'password';
  b.setAttribute('aria-pressed', ver); b.setAttribute('aria-label', ver ? 'Ocultar PIN' : 'Mostrar PIN');
  if (i.id === 'pin') pinVer = ver;
  pintarPin(i); i.focus();
});
$('bajaPin').addEventListener('input', e => { e.target.value = e.target.value.replace(/\D/g, '').slice(0, 4); });
// PIN en 4 casilleros: siempre se ven los 4 lugares, con punto (oculto) o número (con el ojito)
function pintarPin(i){
  const w = i && i.closest('.pinw'); if (!w) return;
  let s = w.querySelector('.pin-slots');
  if (!s) { s = document.createElement('div'); s.className = 'pin-slots'; s.setAttribute('aria-hidden', 'true'); s.innerHTML = '<i></i>'.repeat(4); w.insertBefore(s, w.querySelector('.ojo')); }
  const v = i.value, ver = i.type !== 'password', foco = document.activeElement === i;
  [...s.children].forEach((el, k) => {
    el.textContent = k < v.length ? (ver ? v[k] : '•') : '';
    el.classList.toggle('lleno', k < v.length);
    el.classList.toggle('on', foco && k === Math.min(v.length, 3));
  });
}
['input', 'focusin', 'focusout'].forEach(ev => document.addEventListener(ev, e => { if (e.target.matches && e.target.matches('input.pin')) pintarPin(e.target); }));
pintarPin($('bajaPin'));
$('box').addEventListener('click', async e => {
  const b = e.target.closest('button'); if (!b || b.classList.contains('ojo')) return; // el ojito lo maneja su propio listener
  if (b.dataset.foto === 'elegir') { $('fotoIn').click(); return; }
  if (b.dataset.foto === 'quitar') { f.foto = ''; sheet(); return; }
  if (b.dataset.perfil === 'borrar') {
    try { localStorage.removeItem('pd_yo'); } catch {}
    window.pintarRolJug?.();
    Object.assign(f, PERFIL_VACIO); sheet(); toast('Borramos tus datos de este celular'); return;
  }
  if (b.dataset.em) {
    const k = b.dataset.em; f[k] = !f[k]; if (!f.em) f.emOk = false;
    sheet(); $('box').querySelector(`[data-em="${k}"]`)?.focus({preventScroll: true}); return;
  }
  if (b.dataset.f) { f[b.dataset.f] = b.dataset.v; if (b.dataset.f === 'dia') f.h = f.h2 = null; sheet(); return; }
  if (b.dataset.r) {
    // Selección de rango: primer toque = desde, siguientes amplían; tocar un extremo lo achica
    const h = b.dataset.r, free = HOURS.filter(x => !past(f.dia, x));
    if (!f.h) { f.h = f.h2 = h; }
    else if (h < f.h) f.h = h;
    else if (h > f.h2) f.h2 = h;
    else if (h === f.h && h === f.h2) f.h = f.h2 = null;
    else if (h === f.h) f.h = free[free.indexOf(h) + 1];
    else if (h === f.h2) f.h2 = free[free.indexOf(h) - 1];
    else f.h = f.h2 = h;
    sheet(); return;
  }
  if (b.dataset.nav === 'back') { if (step) { step--; sheet(); } else closeSheet(); return; }
  if (step === 0) {
    if (!f.tp) return sheet('Elegí Caballeros, Damas o Mixto.');
    if (!f.n1.trim()) return sheet('Escribí tu nombre.');
    if (f.m === 'pareja' && !f.n2.trim()) return sheet('Escribí el nombre de tu compañero/a.');
  }
  if (step === 1 && !f.h) return sheet('Elegí al menos un horario.');
  if (step === 1 && f.m === 'solo' && f.em && !f.emOk) return sheet('Para ser Jugador de emergencias, aceptá el compromiso de llegada.');
  if (step < 2) { step++; sheet(); $('box').scrollTop = 0; return; }
  if (!f.es) return sheet('Elegí qué partido buscás.');
  if (!celAR(f.wa)) return sheet(MSG_CEL);
  if (f.ig.trim() && !igOk(f.ig)) return sheet('Revisá tu usuario de Instagram: solo letras, números, puntos y guiones bajos. Ej: @juanperez');
  if (!/^\d{4}$/.test(f.pin)) return sheet('El PIN tiene que ser de 4 números.');
  sending = true; sheet();
  const esEm = f.m === 'solo' && f.em;
  const payload = {action: 'create', emergencia: esEm, compromiso: esEm && f.emOk, ciudad: CONFIG.ciudad, website: f.website, modalidad: f.m, tipo: f.tp,
    nombre1: f.n1.trim(), categoria1: f.c1, lado1: f.s1,
    nombre2: f.m === 'pareja' ? f.n2.trim() : '', categoria2: f.m === 'pareja' ? f.c2 : '', lado2: f.m === 'pareja' ? f.s2 : '',
    dia: f.dia, franja_desde: f.h, franja_hasta: f.h2, whatsapp: f.wa, instagram: f.ig.trim(), estilo: f.es, pin_baja: f.pin, foto: f.foto || '', dispositivo: dispositivo(), huella: huella()};
  try {
    const r = await fetch('api.php', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(payload)});
    const j = await r.json();
    if (!j.ok) throw new Error(j.error ?? 'No se pudo publicar');
    const o = store.get(); o[j.data.id] = f.pin; store.set(o);
    // Se recuerda el perfil para la próxima vez (el PIN no: es de cada aviso)
    yo.set({...yo.get(), n: f.n1.trim(), c: celAR(f.wa).slice(3), tp: f.tp, c1: f.c1, s1: f.s1, es: f.es, ig: f.ig.trim(), foto: f.foto || ''});
    sending = false; closeSheet();
    st.dia = f.dia; st.h = null;
    document.querySelectorAll('.days button').forEach(x => x.setAttribute('aria-pressed', x.dataset.d === f.dia));
    const cuando = (f.dia === 'hoy' ? 'Hoy' : 'Mañana') + (f.h ? ' · ' + f.h + (f.h2 && f.h2 !== f.h ? ' a ' + f.h2 : '') + ' hs' : '');
    const pinPub = f.pin;
    Object.assign(f, {n2: '', h: null, h2: null, nota: '', pin: '', em: false, emOk: false});
    $('pubOkEm').classList.toggle('hidden', !esEm);
    $('pubOkCuando').textContent = cuando;
    $('pubOkPin').textContent = '(' + pinPub + ')';
    $('dlgPub').showModal();
    cargar();
  } catch (err) { sending = false; sheet(err.message); }
});

// La confirmación solo se cierra con el botón (Esc no la cierra)
$('dlgPub').addEventListener('cancel', e => e.preventDefault());
$('pubOkCerrar').onclick = () => $('dlgPub').close();

function toast(t){ const el = $('toast'); el.textContent = t; el.style.display = 'block'; clearTimeout(el._t); el._t = setTimeout(() => el.style.display = 'none', 2800); }

/* ---- Inicio tipo wizard: ¿Qué querés hacer? → ¿Cuándo? ---- */
const guardarDia = d => { try { sessionStorage.setItem('pd_dia', d); } catch {} };
const wiz = $('wiz');
const wizPaso = n => {
  $('wiz1').hidden = n !== 1; $('wiz2').hidden = n !== 2;
  $('wizK').textContent = `Paso ${n} de 2`;
  $('wizT').textContent = n === 1 ? '¿Qué querés hacer?' : '¿Cuándo querés jugar?';
  wiz.dataset.paso = n;
};
const abrirInicio = () => { wizPaso(1); wiz.hidden = false; document.documentElement.classList.add('wiz-on'); wiz.scrollTop = 0; };
const cerrarInicio = () => {
  document.documentElement.classList.remove('wiz-on');
  wiz.classList.add('sale'); setTimeout(() => { wiz.hidden = true; wiz.classList.remove('sale'); }, 220);
};
const elegirDia = d => {
  st.dia = d; st.h = null; guardarDia(d);
  document.querySelectorAll('.days button').forEach(x => x.setAttribute('aria-pressed', x.dataset.d === d));
  cerrarInicio(); window.scrollTo({top: 0}); cargar();
};
$('wdHoy').textContent = fLarga('hoy'); if ($('wdMan')) $('wdMan').textContent = fLarga('manana');
wiz.addEventListener('click', e => {
  const o = e.target.closest('[data-w]');
  if (o && o.dataset.w === 'buscar') { if (CONFIG.manana) wizPaso(2); else elegirDia('hoy'); return; }
  if (o && o.dataset.w === 'jugar') { guardarDia(st.dia); cerrarInicio(); openSheet(); return; }
  const d = e.target.closest('[data-dia]'); if (d) elegirDia(d.dataset.dia);
});
$('wizBack').onclick = () => wizPaso(1);
$('wizIntro').onclick = () => window.verIntro && window.verIntro();

/* ---- Barra de pestañas (estilo app) ---- */
const irTab = (t, suave = true) => {
  if (t === 'inicio') return abrirInicio();
  if (t === 'jugar') { if (wiz.hidden === false) cerrarInicio(); return openSheet(); }
  if (t === 'ayuda') { if ($('dlgFaq')) $('dlgFaq').showModal(); else if (window.verIntro) window.verIntro(); return; }
  const el = $(t); if (el) window.scrollTo({top: el.getBoundingClientRect().top + scrollY - 76, behavior: suave ? 'smooth' : 'auto'});
};
$('tabbar').addEventListener('click', e => {
  const b = e.target.closest('[data-tab]'); if (!b) return;
  e.preventDefault(); irTab(b.dataset.tab);
});
const marcarTab = () => {
  const act = $('jugadores').getBoundingClientRect().top < innerHeight * 0.6 ? 'jugadores' : 'ptds';
  document.querySelectorAll('#tabbar [data-tab]').forEach(b => b.classList.toggle('on', b.dataset.tab === act));
};
addEventListener('scroll', marcarTab, {passive: true}); marcarTab();
// Llegó desde otra página con una pestaña (#jugar, #ayuda, #ptds, #jugadores, #inicio) o desde "Jugador · <nombre>" (#tus)
{ const h = location.hash.slice(1);
  if (['jugar', 'ayuda', 'ptds', 'jugadores', 'inicio', 'tus'].includes(h)) {
    history.replaceState(null, '', location.pathname + location.search);
    if (h === 'tus') { guardarDia(st.dia); if (!wiz.hidden) cerrarInicio(); setTimeout(abrirTus, 700); }   // espera los partidos del tablero
    else if (h === 'jugar' || h === 'ayuda') irTab(h);
    else if (h !== 'inicio') { guardarDia(st.dia); setTimeout(() => irTab(h, false), 700); }
  } }

document.querySelectorAll('.days button').forEach(x => x.setAttribute('aria-pressed', x.dataset.d === st.dia));
cargar();
setInterval(cargar, 60000);
}
</script>
</body>
</html>
