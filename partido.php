<?php
declare(strict_types=1);
// ============================================================
//  partido.php — Partidos que buscan jugador
//  ?id=N (o /p/N-...)  → página del partido: "Preguntar si hay lugar" o, para quien lo armó, quiénes se sumaron
//  ?nuevo=1 → armar un partido: solo un club logueado (clubes.php). El administrador no arma partidos.
// ============================================================
require_once __DIR__ . '/lib-partidos.php';

$pdo  = getDB();
$e    = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$nuevo = isset($_GET['nuevo']);
$partido = null; $pub = null; $ciudad = null; $otros = [];
$clubFijo = null;
$ses = sesionGestion();
$rolTop = rolHtml($pdo);

$ciudadPorId = function (int $id) use ($pdo): ?array {
    $q = $pdo->prepare("SELECT id, slug, nombre, demo FROM ciudades WHERE id = :id AND activa = 1");
    $q->execute([':id' => $id]);
    return $q->fetch() ?: null;
};

if ($nuevo) {
    // Solo el club logueado, con un acceso válido (el administrador da los accesos, no publica)
    $clubFijo = accesoSesion($pdo);
    if ($clubFijo) $ciudad = $ciudadPorId((int) $clubFijo['ciudad_id']);
    if (!$clubFijo || !$ciudad) { header('Location: ' . ($ses['admin'] && !$clubFijo ? 'admin.php?tab=partidos' : 'clubes.php')); exit; }
    $quienAtiende = $clubFijo['responsable'] !== 'Principal' ? (string) $clubFijo['responsable'] : '';
    $titulo  = 'Armar un partido';
    $ogTitulo = 'Armar un partido — ' . $clubFijo['nombre'];
    $ogDesc   = 'Publicalo, compartí el link en tus grupos y elegí a quién sumar.';
    $ogUrl    = urlBase() . 'clubes.php';
} else {
    limpiarPartidosVencidos($pdo);
    $partido = buscarPartido($pdo, (int) ($_GET['id'] ?? 0));
    if ($partido) {
        $pub    = partidoPublico($partido);
        $ciudad = ['id' => (int) $partido['ciudad_id'], 'slug' => $partido['ciudad_slug'], 'nombre' => $partido['ciudad_nombre'], 'demo' => $partido['ciudad_demo']];
        $otros  = array_slice(array_values(array_filter(partidosAbiertos($pdo, (int) $partido['ciudad_id'], $partido['fecha_juego'], null, 4), fn($o) => $o['id'] !== $pub['id'])), 0, 3);
        $falta  = $pub['faltan_txt'];
        $titulo = ($pub['formato'] === 'americanito' ? 'Americanito · ' : '') . $falta . ' · ' . DIAS_LARGOS[(int) date('w', strtotime($pub['fecha']))] . ' ' . $pub['hora'] . ' · ' . $pub['club'];
        // Vista previa al compartir (WhatsApp, etc.): armada con los datos del partido y emojis. La imagen es fija (og-partido.png).
        // Día con nombre, no "hoy/mañana": WhatsApp guarda la vista previa y se puede leer al día siguiente.
        $cuandoOg = DIAS_LARGOS[(int) date('w', strtotime($pub['fecha']))] . ' ' . $pub['hora'] . ' hs';
        $lugarOg  = $pub['club'] . ($pub['cancha'] ? ' · ' . $pub['cancha'] : '');
        if ($pub['estado'] === 'completo') {
            $ogTitulo = '✅ Partido completo · ' . $cuandoOg . ' · ' . $pub['club'];
            $ogDesc   = 'Este ya se armó. 👉 Tocá para ver otros partidos que buscan jugadores en ' . $partido['ciudad_nombre'] . '.';
        } else {
            $ogTitulo = ($pub['formato'] === 'americanito' ? '🏆 Americanito · ' : '🎾 ')
                      . ($pub['faltan'] === 1 ? 'Falta ' : 'Faltan ') . $pub['faltan_cuantos'] . ' · ' . $cuandoOg;
            $tipoEmoji = ['caballeros' => '🧔', 'damas' => '👩', 'mixto' => '👫'][$pub['tipo']] ?? '👥';
            $ogDesc   = '📍 ' . $lugarOg . ' · 📊 ' . $pub['categoria_txt'] . ' · ' . $tipoEmoji . ' ' . $pub['tipo_txt']
                      . ($pub['sumados'] ? ' · 🙋 Ya se ' . ($pub['sumados'] === 1 ? 'sumó 1' : 'sumaron ' . $pub['sumados']) : '')
                      . ' · 👉 Tocá y sumate';
        }
        $ogUrl    = urlBase() . $pub['link'];
        $gestiona = gestionaPartido($partido);
    } else {
        http_response_code(404);
        $titulo = 'Partido no disponible';
        $ogTitulo = 'Este partido ya no está disponible';
        $ogDesc = 'Mirá otros partidos y jugadores en ' . MARCA . '.';
        $ogUrl = urlBase();
    }
}

$gestiona ??= false;
$cfg = json_encode([
    'modo'       => $nuevo ? 'nuevo' : 'ver',
    'faltanMax'  => FALTAN_MAX,
    'partido'    => $pub,
    'ciudad'     => $ciudad['slug'] ?? '',
    'demo'       => (int) ($ciudad['demo'] ?? 0) === 1,
    'clubFijo'   => $clubFijo ? ['nombre' => $clubFijo['nombre']] : null,
    'gestiona'   => $gestiona,                                    // el club que lo publicó, con su sesión
    'csrf'       => ($nuevo || $gestiona) ? $ses['csrf'] : '',
    'url'        => $pub ? urlBase() . $pub['link'] : '',
    'franjas'    => $franjas,
    'categorias' => $categorias,
    'lados'      => $lados,
    'tipos'      => $tipos,
    'manana'     => PERMITIR_MANANA,
    'duracion'   => DURACION_PARTIDO_MIN,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$tablero = 'index.php?c=' . rawurlencode($ciudad['slug'] ?? '');
$iconoVeri = '<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2l2.4 1.8 3-.2.9 2.9 2.5 1.7-1 2.8 1 2.8-2.5 1.7-.9 2.9-3-.2L12 22l-2.4-1.8-3 .2-.9-2.9L3.2 15.8l1-2.8-1-2.8 2.5-1.7.9-2.9 3 .2z"/><path d="M8.5 12.2l2.3 2.3 4.7-4.8" stroke="#111" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>';
if (CUENTAS_ACTIVAS) usuarioSesion();   // antes de mandar la página: renueva la sesión de la cuenta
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
<meta name="description" content="<?= $e($ogDesc) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="ESTOY padel®">
<meta property="og:title" content="<?= $e($ogTitulo) ?>">
<meta property="og:description" content="<?= $e($ogDesc) ?>">
<meta property="og:url" content="<?= $e($ogUrl) ?>">
<meta property="og:image" content="<?= $e(urlBase() . 'og-partido.png') ?>">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta name="twitter:card" content="summary_large_image">
<?php if ($nuevo): ?><meta name="robots" content="noindex, nofollow"><?php endif; ?>
<?php if (!$nuevo && !$partido): ?><meta name="robots" content="noindex"><?php endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="partidos.css?v=13">
<link rel="stylesheet" href="app.css?v=25"><?= fotoHeaderCss() ?>
</head>
<body class="pg">
<?= cuentaPerfilJs() ?>
<div class="bar"><div class="in">
  <a href="<?= $e($tablero) ?>" aria-label="Ir al tablero de ESTOY padel"><?php if (LOGO_URL !== ''): ?><img src="<?= $e(LOGO_URL) ?>" alt="ESTOY padel"><?php else: ?><b>ESTOY padel<sup>®</sup></b><?php endif; ?></a>
  <div><?= $rolTop ?><?php if ($ciudad): ?><a class="pill pill-city" href="<?= $e($tablero) ?>"><?= $e($ciudad['nombre']) ?></a><?php endif; ?><?= menuBtnHtml() ?></div>
</div></div>
<main>
<?php if ($ciudad && (int) $ciudad['demo'] === 1): ?>
  <div class="demo"><b>Ciudad de demostración.</b> Es para probar cómo funciona: no la uses para armar partidos de verdad.</div>
<?php endif; ?>

<?php if ($nuevo): ?>
  <!-- ================= Armar un partido ================= -->
  <section id="armar" class="top">
    <h1>Armar un partido</h1>
    <p class="sub">¿Le falta gente a un partido? Publicalo y compartí el link en tus grupos de WhatsApp.</p>
  </section>
  <form class="box" id="fNuevo" novalidate>
    <div class="campo"><p class="lab">¿Qué armás?</p><div class="opts" data-g="formato">
      <button type="button" class="opt" data-v="partido" aria-pressed="true"><b>Partido</b><small>4 jugadores</small></button>
      <button type="button" class="opt" data-v="americanito" aria-pressed="false"><b>Americanito</b><small>Hasta 16 jugadores</small></button>
    </div></div>
    <div class="campo"><p class="lab">¿Qué te falta?</p><div class="opts" data-g="ftipo">
      <button type="button" class="opt" data-v="jugador" aria-pressed="true"><b>Jugadores</b></button>
      <button type="button" class="opt" data-v="pareja" aria-pressed="false"><b>Parejas</b></button>
    </div>
      <div class="stepper" role="group" aria-label="Cuántos faltan">
        <button type="button" data-paso="-1" aria-label="Uno menos">−</button>
        <output id="nFaltan" aria-live="polite"><b>1</b>jugador</output>
        <button type="button" data-paso="1" aria-label="Uno más">+</button>
      </div>
      <p class="hint" id="nFaltanMax"></p></div>
    <div class="campo"><p class="lab">Club</p>
      <div class="club" style="margin:0"><?= $e($clubFijo['nombre']) ?> <span class="veri"><?= $iconoVeri ?>Club verificado</span></div>
      <p class="hint">Entraste como <b><?= $e($clubFijo['responsable']) ?></b> (<?= $e($clubFijo['usuario']) ?>).</p></div>
    <div class="campo"><label class="lab" for="nCancha">Cancha <span class="meta">(opcional)</span></label><input class="txt" id="nCancha" maxlength="30" placeholder="Ej: Cancha 2"></div>
    <div class="campo"><p class="lab">Día</p><div class="opts" data-g="dia">
      <button type="button" class="opt" data-v="hoy" aria-pressed="true"><b>Hoy</b><small id="fHoy"></small></button>
      <?php if (PERMITIR_MANANA): ?><button type="button" class="opt" data-v="manana" aria-pressed="false"><b>Mañana</b><small id="fMan"></small></button><?php endif; ?>
    </div></div>
    <div class="campo"><p class="lab">Hora</p><div class="row" id="nHoras"></div></div>
    <div class="campo"><p class="lab">Nivel</p><div class="row" data-g="categoria"><?php foreach ($categorias as $k => $v): ?><button type="button" class="chip" data-v="<?= $e($k) ?>" aria-pressed="false"><?= $e($v) ?></button><?php endforeach; ?></div></div>
    <div class="campo"><p class="lab">Tipo de partido</p><div class="row" data-g="tipo"><?php foreach ($tipos as $k => $v): ?><button type="button" class="chip" data-v="<?= $e($k) ?>" aria-pressed="false"><?= $e($v) ?></button><?php endforeach; ?></div></div>
    <div class="campo"><label class="lab" for="nOrg">Quién atiende <span class="meta">(opcional)</span></label><input class="txt" id="nOrg" maxlength="60" autocomplete="name" placeholder="Ej: Martín" value="<?= $e($quienAtiende ?? '') ?>">
      <p class="hint">Si lo dejás vacío, figura <?= ($quienAtiende ?? '') !== '' ? 'quien entró al panel' : 'el nombre del club' ?>.</p></div>
    <div class="campo"><label class="lab" for="nWa">WhatsApp del club</label><div class="telw"><b>+54 9</b><input id="nWa" type="tel" inputmode="tel" maxlength="20" autocomplete="tel-national" placeholder="351 123 4567"></div>
      <p class="hint">No se publica. Desde el partido les escribís a los que se suman.</p></div>
    <input class="hp" id="nWeb" tabindex="-1" autocomplete="off" aria-hidden="true">
    <p class="err hidden" id="nErr" role="alert"></p>
    <button type="submit" class="go" id="nOk">Publicar y crear el link</button>
  </form>

<?php elseif (!$partido): ?>
  <!-- ================= No existe o ya terminó ================= -->
  <section class="box top">
    <span class="tag gris">No disponible</span>
    <h1 style="margin-top:12px">Este partido ya no está</h1>
    <p class="sub">Puede que ya se haya jugado o que lo hayan dado de baja.</p>
  </section>
  <a class="go" href="<?= $e($tablero) ?>">Ver partidos y jugadores</a>

<?php else: ?>
  <!-- ================= El partido ================= -->
  <section class="box oro top" aria-labelledby="pHora">
    <div class="tags">
      <span class="tag <?= $pub['estado'] === 'completo' ? 'gris' : 'oro' ?>" id="pEstado"><?= $pub['estado'] === 'completo' ? 'Completo' : $e($pub['faltan_txt']) ?></span>
      <?php if ($pub['formato'] === 'americanito'): ?><span class="tag fmt">Americanito</span><?php endif; ?>
      <span class="tag vi"><?= $e($pub['categoria_txt']) ?></span><span class="tag az"><?= $e($pub['tipo_txt']) ?></span>
    </div>
    <div class="cuando"><b><?= $e($pub['dia'] === 'hoy' ? 'Hoy' : ($pub['dia'] === 'manana' ? 'Mañana' : '')) ?></b><?= $pub['dia'] !== 'otro' ? ' · ' : '' ?><?= $e($pub['fecha_txt']) ?></div>
    <div class="hora" id="pHora"><?= $e($pub['hora']) ?> <small>hs</small></div>
    <div class="club"><?= $pub['club_slug'] ? logoClubHtml($pub['club'], $pub['club_logo']) : '' ?><?php if ($pub['club_slug']): ?><a href="club/<?= $e($pub['club_slug']) ?>"><?= $e($pub['club']) ?></a><?php else: ?><?= $e($pub['club']) ?><?php endif; ?><?= $pub['cancha'] ? ' · ' . $e($pub['cancha']) : '' ?>
      <?php if ($pub['verificado']): ?><span class="veri"><?= $iconoVeri ?>Club verificado</span><?php endif; ?></div>
    <div class="quien"><span>Organiza: <b style="color:var(--ink)"><?= $e($pub['organizador']) ?></b></span><span id="pSumados"><?= $pub['sumados'] ? '· Ya se sumaron ' . $pub['sumados'] : '' ?></span></div>
  </section>

  <!-- Organizador: compartir y quiénes se sumaron (se completa con la API) -->
  <section id="panel" class="hidden" aria-live="polite"></section>

  <!-- Jugador: preguntar si hay lugar (se suma a la lista y espera que el club lo confirme) -->
  <?php if ($pub['estado'] === 'abierto'): ?>
  <form class="box hidden" id="fSumo" novalidate>
    <h2>Preguntar si hay lugar</h2>
    <div id="sPerfil" class="perfil hidden" style="margin-top:12px"></div>
    <div id="sDatos" style="margin-top:14px">
      <div class="campo"><label class="lab" for="sNom">Tu nombre y apellido</label><input class="txt" id="sNom" maxlength="60" autocomplete="name" placeholder="Ej: Laura Pérez"></div>
      <div class="campo"><p class="lab">Tu categoría</p><div class="row" data-g="categoria"><?php foreach ($categorias as $k => $v): ?><button type="button" class="chip" data-v="<?= $e($k) ?>" aria-pressed="false"><?= $e($v) ?></button><?php endforeach; ?></div></div>
      <div class="campo"><p class="lab">Tu lado</p><div class="row" data-g="lado"><?php foreach ($lados as $k => $v): ?><button type="button" class="chip" data-v="<?= $e($k) ?>" aria-pressed="false"><?= $e($v) ?></button><?php endforeach; ?></div></div>
      <div class="campo"><label class="lab" for="sWa">Tu WhatsApp</label><div class="telw"><b>+54 9</b><input id="sWa" type="tel" inputmode="tel" maxlength="20" autocomplete="tel-national" placeholder="351 123 4567"></div></div>
    </div>
    <?php // El partido ya está armado por el club: te sumás a esa hora, no se propone otra ?>
    <div style="display:flex;align-items:center;gap:12px;margin-top:4px;padding:12px 14px;border-radius:14px;background:#ffffff0d;box-shadow:inset 0 0 0 1px #ffffff12">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" style="flex:none;color:var(--limaV)"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
      <span>Partido de las <b><?= $e($pub['hora']) ?> hs</b> · <?= $e($pub['dia'] === 'hoy' ? 'Hoy · ' : ($pub['dia'] === 'manana' ? 'Mañana · ' : '')) ?><?= $e($pub['fecha_txt']) ?>
        <small style="display:block;color:var(--soft2);margin-top:2px">Si el club sigue buscando, esperá que te contacte por WhatsApp.</small></span>
    </div>
    <input class="hp" id="sWeb" tabindex="-1" autocomplete="off" aria-hidden="true">
    <p class="err hidden" id="sErr" role="alert"></p>
    <button type="submit" class="go" id="sOk" style="margin-top:20px">Me sumo a las <?= $e($pub['hora']) ?> y espero confirmación</button>
    <p class="hint" style="text-align:center">Tu WhatsApp solo lo ve el club.</p>
  </form>
  <?php endif; ?>

  <!-- Jugador: ya me sumé -->
  <section class="box hidden" id="yaSumado" aria-live="polite">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px">
      <div class="ok-ico" id="yaIco"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div>
      <span class="tag oro" id="yaTag">Esperando al club</span>
    </div>
    <h2 style="margin-top:14px" id="yaT">¡Listo!</h2>
    <p class="sub" id="yaP"><?= $e($pub['organizador']) ?> ya ve que te sumás. Si te elige, te confirma por WhatsApp.</p>
    <p class="hint hidden" id="yaSolap" style="margin-top:10px"></p>
    <div class="pasos" id="yaPasos">
      <div><span>1</span><span><b>El club elige</b>Ve a todos los que se sumaron, con su nivel.</span></div>
      <div><span>2</span><span><b>Te confirma por WhatsApp</b>Y acá vas a ver "Confirmado". Arreglan entre ustedes cómo se paga.</span></div>
      <div><span>3</span><span><b>Si se completa con otros</b>Acá vas a ver que no quedaste. Tu número no le llega a nadie más.</span></div>
    </div>
    <button type="button" class="sec" id="bajarme" style="margin-top:16px;color:#ff3b30">Bajarme de este partido</button>
    <p class="hint" id="bajarmeH" style="text-align:center;margin:8px 0 0">¿Ya no podés ir? Bajate así el club no cuenta con vos.</p>
  </section>

  <?php if ($pub['estado'] === 'completo'): ?>
  <section class="box hidden" id="completo">
    <h2>Este partido ya se armó</h2>
    <p class="sub">Si te habías sumado y no te escribieron, tu número no le llegó a nadie más.</p>
  </section>
  <?php endif; ?>

  <?php if ($otros): ?>
  <section aria-labelledby="otrosT">
    <h2 id="otrosT" style="font-size:18px;margin-bottom:10px">Otros partidos <?= $e($pub['dia'] === 'hoy' ? 'de hoy' : 'de ese día') ?></h2>
    <div class="lista" style="margin:0">
      <?php foreach ($otros as $o): ?><a class="mini" href="<?= $e($o['link']) ?>"><b><?= $e($o['hora']) ?></b><span><?= $e($o['club']) ?> · <?= $o['formato'] === 'americanito' ? 'Americanito · ' : '' ?><?= $e($o['faltan_txt']) ?> · <?= $e($o['categoria_txt']) ?></span><i>Ver</i></a><?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if (!$gestiona): ?><p style="text-align:center;margin:0" id="soyOrg"><a class="lnk" href="clubes.php?volver=<?= (int) $pub['id'] ?>">¿Sos el club? Entrá para ver quiénes se sumaron</a></p><?php endif; ?>
<?php endif; ?>

  <a class="sec" href="<?= $e($tablero) ?>">Ver más partidos y jugadores<?= $ciudad ? ' en ' . $e($ciudad['nombre']) : '' ?></a>
</main>
<div class="toast" id="toast" role="status"></div>
<?= tabbarHtml($tablero, 'ptds') ?><?= menuMovilHtml($pdo, $ciudad['nombre'] ?? null) ?><?= rolJugadorJs() ?>

<script>
{
const C = <?= $cfg ?>;
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
const guardado = k => ({ get(){ try { return JSON.parse(localStorage.getItem(k) || '{}'); } catch { return {}; } }, set(o){ try { localStorage.setItem(k, JSON.stringify(o)); } catch {} } });
const yo = guardado('pd_yo'), sumados = guardado('pd_sumados');
try { localStorage.removeItem('pd_partidos'); } catch {}   // ya no se usa: el panel es solo con la sesión del club
const toast = t => { const el = $('toast'); el.textContent = t; el.style.display = 'block'; clearTimeout(el._t); el._t = setTimeout(() => el.style.display = 'none', 2800); };
const post = async body => { const r = await fetch('api.php', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)}); return r.json(); };
const celOk = v => { let d = String(v).replace(/\D/g, ''); d = d.replace(/^00/, '').replace(/^549?/, '').replace(/^0/, ''); return /^(11|[23]\d)\d{8}$/.test(d) || d.length === 12; };
const ahora = () => { const d = new Date(); return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0'); };
const WA = '<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm5.3 14.1c-.2.6-1.3 1.2-1.8 1.2-.5.1-1 .2-3.3-.7-2.8-1.1-4.5-3.9-4.7-4.1-.1-.2-1.1-1.5-1.1-2.9s.7-2 1-2.3c.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .6.5l.8 2c.1.2.1.3 0 .5l-.4.5c-.1.2-.3.3-.1.6.2.3.8 1.3 1.7 2.1 1.2 1 2.1 1.3 2.4 1.5.3.1.5.1.6-.1l.8-1c.2-.3.4-.2.6-.1l1.9.9c.3.1.5.2.5.3.1.1.1.7-.1 1.4z"/></svg>';
const RELOJ = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>';
// Botones de opción: un grupo [data-g] con un solo elegido
const elegir = (grupo, v) => grupo.querySelectorAll('[data-v]').forEach(b => b.setAttribute('aria-pressed', b.dataset.v === v));
const elegido = grupo => grupo.querySelector('[aria-pressed=true]')?.dataset.v ?? '';
document.addEventListener('click', e => {
  const b = e.target.closest('[data-g] [data-v]'); if (!b) return;
  const g = b.closest('[data-g]'); elegir(g, b.dataset.v); g.dispatchEvent(new CustomEvent('cambio', {bubbles: true}));
});
const err = (id, t) => { $(id).textContent = t; $(id).classList.toggle('hidden', !t); };

/* ================= Armar un partido ================= */
if (C.modo === 'nuevo') {
  const f = $('fNuevo'), g = n => f.querySelector(`[data-g=${n}]`), club = guardado('pd_club');
  const fecha = n => { const d = new Date(); d.setDate(d.getDate() + n); return d.toLocaleDateString('es-AR', {weekday: 'long', day: 'numeric', month: 'long'}).replace(/^./, c => c.toUpperCase()); };
  $('fHoy').textContent = fecha(0); if ($('fMan')) $('fMan').textContent = fecha(1);
  // ¿Qué armás? y ¿Qué te falta?: de 1 al máximo del formato (partido: 3 jugadores o 1 pareja; americanito: 16 o 4)
  let faltan = 1;
  const pintarFaltan = () => {
    const fo = elegido(g('formato')), ti = elegido(g('ftipo')), max = C.faltanMax[fo][ti];
    faltan = Math.min(Math.max(faltan, 1), max);
    $('nFaltan').innerHTML = `<b>${faltan}</b>${ti === 'pareja' ? (faltan === 1 ? 'pareja' : 'parejas') : (faltan === 1 ? 'jugador' : 'jugadores')}`;
    f.querySelector('[data-paso="-1"]').disabled = faltan <= 1;
    f.querySelector('[data-paso="1"]').disabled = faltan >= max;
    $('nFaltanMax').textContent = `En un ${fo === 'americanito' ? 'americanito' : 'partido'}, hasta ${max} ${ti === 'pareja' ? (max === 1 ? 'pareja' : 'parejas') : 'jugadores'}.`;
  };
  f.querySelectorAll('[data-paso]').forEach(b => b.addEventListener('click', () => { faltan += +b.dataset.paso; pintarFaltan(); }));
  g('formato').addEventListener('cambio', pintarFaltan); g('ftipo').addEventListener('cambio', pintarFaltan); pintarFaltan();
  let hora = null;
  const horas = () => {
    const hoy = elegido(g('dia')) === 'hoy', libres = C.franjas.filter(h => !hoy || h > ahora());
    if (!libres.includes(hora)) hora = null;
    $('nHoras').innerHTML = libres.length ? libres.map(h => `<button type="button" class="chip h" data-h="${esc(h)}" aria-pressed="${h === hora}">${esc(h)}</button>`).join('') : '<p class="hint">Hoy ya no quedan horarios. Elegí mañana.</p>';
  };
  $('nHoras').addEventListener('click', e => { const b = e.target.closest('[data-h]'); if (b) { hora = b.dataset.h; horas(); } });
  g('dia').addEventListener('cambio', horas); horas();
  // Datos del club de la última vez (en este celular)
  const k = club.get();
  if (k.org && !$('nOrg').value) $('nOrg').value = k.org; if (k.wa) $('nWa').value = k.wa;
  f.addEventListener('submit', async e => {
    e.preventDefault(); err('nErr', '');
    if (!hora) return err('nErr', 'Elegí la hora del partido.');
    if (!elegido(g('categoria'))) return err('nErr', 'Elegí el nivel del partido.');
    if (!elegido(g('tipo'))) return err('nErr', 'Elegí Caballeros, Damas o Mixto.');
    const org = $('nOrg').value.trim().replace(/\s+/g, ' ');
    if (!celOk($('nWa').value)) return err('nErr', 'Revisá el WhatsApp: código de área y número, sin 0 ni 15. Ej: 351 123 4567.');
    $('nOk').disabled = true; $('nOk').textContent = 'Publicando…';
    try {
      const j = await post({action: 'partido_create', csrf: C.csrf, cancha: $('nCancha').value.trim(),
        dia: elegido(g('dia')), hora, formato: elegido(g('formato')), faltan_tipo: elegido(g('ftipo')), faltan, categoria: elegido(g('categoria')), tipo: elegido(g('tipo')),
        organizador: org, whatsapp: $('nWa').value, website: $('nWeb').value});
      if (!j.ok) throw new Error(j.error || 'No se pudo publicar.');
      club.set({org, wa: $('nWa').value.replace(/\D/g, '').replace(/^549/, '')});
      location.href = j.data.partido.link + '#nuevo';
    } catch (x) { err('nErr', x.message); $('nOk').disabled = false; $('nOk').textContent = 'Publicar y crear el link'; }
  });
}

/* ================= Página del partido ================= */
if (C.modo === 'ver' && C.partido) {
  const P = C.partido, id = P.id, falta = P.faltan_txt, que = P.formato === 'americanito' ? 'un americanito' : 'un partido';
  const cuandoTxt = `${P.fecha_txt.toLowerCase()} a las ${P.hora}`;
  const mostrar = (...ids) => ['panel', 'fSumo', 'yaSumado', 'completo'].forEach(x => $(x)?.classList.toggle('hidden', !ids.includes(x)));

  // ---- Jugador ----
  // Estado de mi anotación: [color del tag, tag, título, texto]
  const ESTADO_J = {
    pendiente:  ['oro', 'Esperando al club', '¡Listo!', `${P.organizador} ya ve que te sumás. Si te elige, te confirma por WhatsApp.`],
    confirmado: ['ok', 'Confirmado', '¡Estás confirmado!', `Te esperan a las ${P.hora} en ${P.club}${P.cancha ? ' · ' + P.cancha : ''}. Si al final no podés, bajate así el club busca a otro.`],
    descartado: ['gris', 'No quedaste', 'Esta vez no quedaste', 'El club eligió a otros jugadores. Tu número no le llegó a nadie más.'],
    sin_lugar:  ['gris', 'Completo', 'Esta vez no quedaste', 'El partido se completó con otros jugadores. Tu número no le llegó a nadie más.'],
    liberado:   ['gris', 'Confirmaste en otro', 'Te confirmaron en otro partido', 'Como te confirmaron en otro partido a la misma hora, te bajamos solo de este. Si ese se cae, volvés a esta lista.'],
  };
  const enJuego = e => e === 'pendiente' || e === 'confirmado';
  const pintarEstado = (e, solap = 0) => {
    const x = ESTADO_J[e] || ESTADO_J.pendiente;
    $('yaTag').className = 'tag ' + x[0]; $('yaTag').textContent = x[1];
    if (e !== 'pendiente' || !$('yaT').textContent.startsWith('¡Listo')) $('yaT').textContent = x[2];
    $('yaP').textContent = x[3];
    $('yaIco').classList.toggle('hidden', !enJuego(e));
    $('yaPasos').classList.toggle('hidden', e !== 'pendiente');
    $('yaSolap').textContent = solap > 0 && e === 'pendiente' ? `También estás anotado en ${solap === 1 ? 'otro partido' : solap + ' partidos más'} a esta hora. Si te confirman en uno, te bajamos solo de los otros.` : '';
    $('yaSolap').classList.toggle('hidden', !$('yaSolap').textContent);
    $('bajarme').textContent = enJuego(e) ? 'Bajarme de este partido' : 'Quitar de mis partidos';
    $('bajarmeH').classList.toggle('hidden', !enJuego(e));
  };
  // Pregunta al servidor cómo quedó (lo cambia el club); en la ciudad demo no hay nada guardado
  const consultarEstado = async () => {
    const s = sumados.get(), mio = s[id]; if (!mio || C.demo) return;
    try {
      const j = await post({action: 'partido_mis', mis: [{id, token: mio.token}]});
      const e = j.ok ? j.data.estados[id] : null; if (!e) return;
      if (e === 'no_esta') { delete s[id]; sumados.set(s); vistaJugador(); return; }
      s[id] = {...mio, estado: e}; sumados.set(s); pintarEstado(e, mio.solap || 0);
    } catch {}
  };
  const vistaJugador = () => {
    const mio = sumados.get()[id];
    if (mio) { mostrar('yaSumado'); pintarEstado(mio.estado || 'pendiente', mio.solap || 0); return; }
    if (P.estado !== 'abierto') { mostrar('completo'); return; }
    mostrar('fSumo'); armarSumo();
  };
  let editar = false;
  const armarSumo = () => {
    const f = $('fSumo'); if (!f) return;
    const y = yo.get(), g = n => f.querySelector(`[data-g=${n}]`);
    $('sNom').value ||= y.n || ''; $('sWa').value ||= y.c || '';
    if (!elegido(g('categoria')) && y.c1 in C.categorias) elegir(g('categoria'), y.c1);
    if (!elegido(g('lado')) && y.s1 in C.lados) elegir(g('lado'), y.s1);
    const completo = Boolean(y.n && y.c && y.c1 in C.categorias && y.s1 in C.lados);
    $('sPerfil').classList.toggle('hidden', !completo || editar); $('sDatos').classList.toggle('hidden', completo && !editar);
    if (completo) {
      const ini = y.n.split(' ').map(p => p[0]).join('').slice(0, 2).toUpperCase();
      const foto = /^data:image\/(webp|jpeg);base64,/.test(y.foto || '') ? `<img src="${y.foto}" alt="">` : esc(ini);
      $('sPerfil').innerHTML = `<span class="av">${foto}</span><span style="flex:1"><b style="display:block;font-weight:600;line-height:1.2">${esc(y.n)}</b><span class="meta">${esc(C.categorias[y.c1])} · ${esc(C.lados[y.s1])} · ${esc(y.c)}</span></span><button type="button" class="lnk" id="sCambiar">Cambiar</button>`;
      $('sCambiar').onclick = () => { editar = true; armarSumo(); $('sNom').focus(); };
    }
  };
  if ($('fSumo')) {
    const f = $('fSumo'), g = n => f.querySelector(`[data-g=${n}]`);
    f.addEventListener('submit', async e => {
      e.preventDefault(); err('sErr', '');
      const y = yo.get(), usaPerfil = !$('sPerfil').classList.contains('hidden');
      const nom = (usaPerfil ? y.n : $('sNom').value).trim().replace(/\s+/g, ' ');
      const cat = usaPerfil ? y.c1 : elegido(g('categoria')), lado = usaPerfil ? y.s1 : elegido(g('lado')), wa = usaPerfil ? y.c : $('sWa').value;
      if (nom.length < 3 || !nom.includes(' ')) return err('sErr', 'Escribí tu nombre y apellido.');
      if (!cat) return err('sErr', 'Elegí tu categoría.');
      if (!lado) return err('sErr', 'Elegí tu lado.');
      if (!celOk(wa)) return err('sErr', 'Revisá tu WhatsApp: código de área y número, sin 0 ni 15. Ej: 351 123 4567.');
      $('sOk').disabled = true;
      try {
        const j = await post({action: 'partido_join', id, nombre: nom, categoria: cat, lado, whatsapp: wa, website: $('sWeb').value});
        if (!j.ok) throw new Error(j.error || 'No pudimos sumarte.');
        // Se guarda también club, día, hora y link: así "Tus partidos" (etiqueta Jugador) lo lista desde el tablero
        const s = sumados.get(); s[id] = {token: j.data.token, hora: j.data.hora, club: P.club, fecha: P.fecha, hp: P.hora, link: P.link,
          estado: j.data.estado || 'pendiente', solap: j.data.solapados || 0}; sumados.set(s);
        if (!C.demo) { yo.set({...yo.get(), n: nom, c: String(wa).replace(/\D/g, '').replace(/^549/, ''), c1: cat, s1: lado}); window.pintarRolJug?.(); }
        $('yaT').textContent = `¡Listo, ${nom.split(' ')[0]}!`;
        vistaJugador(); $('yaSumado').scrollIntoView({block: 'center'});
      } catch (x) { err('sErr', x.message); }
      finally { $('sOk').disabled = false; }
    });
  }
  $('bajarme').onclick = async () => {
    const s = sumados.get(), t = s[id]?.token;
    // Si ya no estás en juego (no quedaste o te confirmaron en otro), solo se quita de este celular
    if (!enJuego(s[id]?.estado || 'pendiente')) { delete s[id]; sumados.set(s); vistaJugador(); return; }
    if (!confirm(s[id]?.estado === 'confirmado' ? '¿Te bajás? Ya te habían confirmado: el club va a buscar a otro.' : '¿Te bajás de este partido? El club deja de verte en la lista.')) return;
    try { const j = await post({action: 'partido_unjoin', id, token: t}); if (!j.ok) throw 0; }
    catch { toast('No pudimos bajarte. Probá de nuevo.'); return; }
    delete s[id]; sumados.set(s); toast('Te bajaste del partido'); vistaJugador();
  };

  // ---- Organizador ----
  let panelTimer = null;
  const credencial = () => ({csrf: C.csrf});
  const pedirPanel = async () => {
    const j = await post({action: 'partido_panel', id, ...credencial()});
    if (j.ok) pintarPanel(j.data);
    return j;
  };
  const mensajeGrupo = d => `${P.formato === 'americanito' ? '🏆' : '🎾'} *${falta}* para ${que} en *${d.partido.club}*\n📅 ${cuandoTxt.replace(/^./, c => c.toUpperCase())}\n📊 ${d.partido.categoria_txt} · ${d.partido.tipo_txt}\n\n👉 Sumate acá: ${C.url}`;
  const pintarPanel = d => {
    const p = d.partido, nuevo = location.hash === '#nuevo', completo = p.estado === 'completo';
    // "Soy Martín, de Club Sur" o "Soy de Club Sur"
    const org = d.organizador && d.organizador !== p.club ? `${d.organizador.split(' ')[0]}, de ${p.club}` : `de ${p.club}`;
    $('pEstado').textContent = completo ? 'Completo' : falta; $('pEstado').className = 'tag ' + (completo ? 'gris' : 'oro');
    $('pSumados').textContent = p.sumados ? '· Ya se sumaron ' + p.sumados : '';
    P.estado = p.estado;
    const nec = d.necesarios, conf = d.sumados.filter(s => s.estado === 'confirmado').length, esperan = d.sumados.filter(s => s.estado === 'pendiente').length;
    const lleno = conf >= nec;
    const queTxt = P.formato === 'americanito' ? 'americanito' : 'partido';
    const msgHola = s => `👋 ¡Hola ${s.nombre.split(' ')[0]}! Soy ${org}.\n🎾 Te sumaste en *ESTOY padel®* al ${queTxt} del ${cuandoTxt}.\n\nTe quería hacer una consulta:`;
    const msgOk = s => `✅ ¡Confirmado, ${s.nombre.split(' ')[0]}! Soy ${org}.\n🎾 Te esperamos el ${cuandoTxt} en *${p.club}*${p.cancha ? ' · ' + p.cancha : ''}.\n\nSi te surge algo, avisame por acá. 🙌`;
    const waUrl = (s, msg) => `https://wa.me/${String(s.whatsapp).replace(/\D/g, '')}?text=${encodeURIComponent(msg)}`;
    // Señales para elegir rápido: nivel comparado con el partido, si ya jugó antes y si está anotado en otros a esta hora
    const senas = s => {
      const n = s.nivel_dif, out = [];
      if (n !== null && n !== undefined) out.push(n === 0 ? '<span class="sena bien">Mismo nivel</span>' : `<span class="sena${Math.abs(n) >= 2 ? ' ojo' : ''}">${Math.abs(n)} ${Math.abs(n) === 1 ? 'nivel' : 'niveles'} ${n > 0 ? 'arriba' : 'abajo'}</span>`);
      out.push(s.jugados > 0 ? `<span class="sena bien">Ya jugó ${s.jugados} ${s.jugados === 1 ? 'vez' : 'veces'}</span>` : '<span class="sena">Primera vez</span>');
      if (s.otros > 0) out.push(`<span class="sena ojo">Anotado en ${s.otros} más a esta hora</span>`);
      return `<div class="senas">${out.join('')}</div>`;
    };
    const escribir = s => `<a class="lnk" href="${esc(waUrl(s, msgHola(s)))}" target="_blank" rel="noopener">Escribir</a>`;
    const acciones = s => ({
      pendiente:  `<button type="button" class="wa" data-ok="${s.id}"${lleno ? ' disabled' : ''}>${WA}Confirmar</button><button type="button" class="btn-no" data-no="${s.id}">No</button><span style="flex:1"></span>${escribir(s)}`,
      confirmado: `<span class="hr">✓ Confirmado</span>${escribir(s)}<button type="button" class="lnk" data-des="${s.id}">Deshacer</button>`,
      descartado: `<span class="hr mut">Le dijiste que no</span><button type="button" class="lnk" data-des="${s.id}">Deshacer</button>`,
      sin_lugar:  `<span class="hr mut">Sin lugar: el partido se completó</span>`,
      liberado:   `<span class="hr mut">Lo confirmaron en otro partido a esta hora</span>`,
    })[s.estado] || '';
    const fila = s => {
      const ini = s.nombre.split(' ').map(x => x[0]).join('').slice(0, 2).toUpperCase();
      const cl = s.estado === 'confirmado' ? ' conf' : (s.estado === 'pendiente' ? '' : ' off');
      return `<div class="pos${cl}"><div class="t"><span class="av" style="width:44px;height:44px">${esc(ini)}</span><div><strong>${esc(s.nombre)}</strong><small>${esc(s.lado)}</small></div><span class="lvl">${esc(s.categoria)}</span></div>
        ${s.estado === 'pendiente' ? senas(s) : ''}
        <div class="b">${acciones(s)}</div></div>`;
    };
    const sug = s => `<div class="b" style="display:flex;align-items:center;gap:10px;font-size:15px"><span style="flex:1"><b style="font-weight:600;color:var(--ink)">${esc(s.nombre)}</b> <span class="meta">· ${esc(s.categoria)} · ${esc(s.lado)} · ${esc(s.desde === s.hasta ? s.desde : s.desde + ' a ' + s.hasta)}</span></span><button type="button" class="lnk" data-sug="${s.id}" data-nom="${esc(s.nombre)}" style="color:var(--lima);font-weight:600">Contactar</button></div>`;
    $('panel').innerHTML = `
      <div class="box" style="display:flex;flex-direction:column;gap:12px">
        ${nuevo ? '<div class="ok-ico"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div><h1>Tu partido ya tiene link</h1>' : '<h2>Tu partido</h2>'}
        <p class="sub" style="margin:0">Mandalo a tus grupos. Los que se sumen aparecen acá y vos confirmás a los que te sirvan. Volvé a este link para ver la lista.</p>
        <div class="linkbox"><span>${esc(C.url.replace(/^https?:\/\//, ''))}</span><button type="button" id="copiar">Copiar</button></div>
        <a class="go wa-of" href="https://wa.me/?text=${encodeURIComponent(mensajeGrupo(d))}" target="_blank" rel="noopener">${WA}Compartir en WhatsApp</a>
      </div>
      <div class="box" style="margin-top:18px">
        <div class="cupo"><h2 style="margin:0">Confirmados</h2><b>${conf} de ${nec}</b><span>${esperan ? '· ' + esperan + ' esperando' : ''}</span></div>
        <p class="sub">${!d.sumados.length ? 'Todavía nadie se sumó. Compartí el link en tus grupos.'
          : lleno ? 'Ya tenés a todos. El partido quedó completo y a los demás les avisamos que no quedaron.'
          : `Tocá <b>Confirmar</b>: queda marcado y se abre WhatsApp con el mensaje listo. Al confirmar ${nec === 1 ? 'al que falta' : 'a los ' + nec}, el partido se cierra solo.`}</p>
        <div class="lista">${d.sumados.map(fila).join('')}</div></div>
      ${d.sugeridos.length ? `<div class="box tip" style="margin-top:18px"><h2 style="font-size:17px">También te pueden servir</h2><p class="sub" style="margin:2px 0 10px">Del tablero, libres a las ${esc(p.hora)}. No se sumaron todavía, pero podés contactarlos.</p><div style="display:flex;flex-direction:column;gap:4px">${d.sugeridos.map(sug).join('')}</div></div>` : ''}
      <div style="display:flex;flex-direction:column;gap:8px;margin-top:18px">
        <button type="button" class="sec" id="estadoBtn" style="${completo ? '' : 'background:#fff;color:#111'}">${completo ? 'Volver a abrirlo' : 'Ya está completo'}</button>
        <p class="hint" style="text-align:center;margin:0">${completo ? 'El link dice Completo. Nadie más se puede sumar.' : 'Cuando lo marques, el link avisa que está completo.'}</p>
        <button type="button" class="lnk" id="borrarBtn">Dar de baja el partido</button>
      </div>`;
    $('copiar').onclick = async () => { try { await navigator.clipboard.writeText(C.url); toast('Link copiado'); } catch { toast(C.url); } };
    $('estadoBtn').onclick = async () => {
      const j = await post({action: 'partido_estado', id, ...credencial(), estado: completo ? 'abierto' : 'completo'});
      if (!j.ok) return toast(j.error); P.estado = j.data.estado; pedirPanel();
    };
    $('borrarBtn').onclick = async () => {
      if (!confirm('¿Dar de baja el partido? Se borra junto con la lista de los que se sumaron.')) return;
      const j = await post({action: 'partido_delete', id, ...credencial()});
      if (!j.ok) return toast(j.error);
      location.href = 'clubes.php';
    };
    // Confirmar: la pestaña de WhatsApp se abre en el mismo toque (si no, el navegador la bloquea) y se completa
    // cuando el servidor lo confirma; si otro club lo confirmó antes, se cierra y avisamos.
    const decidir = async (b, postId, decision, url) => {
      const w = url ? window.open('about:blank', '_blank') : null;
      $('panel').querySelectorAll('.pos button').forEach(x => x.disabled = true);
      try {
        const j = await post({action: 'partido_confirmar', id, ...credencial(), post: postId, decision});
        if (!j.ok) { w?.close(); toast(j.error || 'No se pudo.'); pedirPanel(); return; }
        if (url) { if (w) { w.opener = null; w.location.href = url; } else location.href = url; }
        pintarPanel(j.data);
      } catch { w?.close(); toast('Sin conexión. Probá de nuevo.'); pedirPanel(); }
    };
    const porId = Object.fromEntries(d.sumados.map(s => [s.id, s]));
    $('panel').querySelectorAll('[data-ok]').forEach(b => b.onclick = () => { const s = porId[b.dataset.ok]; decidir(b, s.id, 'confirmado', waUrl(s, msgOk(s))); });
    $('panel').querySelectorAll('[data-no]').forEach(b => b.onclick = () => decidir(b, +b.dataset.no, 'descartado'));
    $('panel').querySelectorAll('[data-des]').forEach(b => b.onclick = () => decidir(b, +b.dataset.des, 'pendiente'));
    $('panel').querySelectorAll('[data-sug]').forEach(b => b.onclick = async () => {
      // Se usa el contacto común del tablero: queda registrado y respeta el límite diario
      const j = await post({action: 'contact', id: +b.dataset.sug, nombre: d.organizador && d.organizador !== p.club ? `${d.organizador} (${p.club})` : `${p.club} (club)`, celular: d.whatsapp});
      if (!j.ok) return toast(j.error);
      if (j.data.demo) return toast('Ciudad demo: es un aviso de ejemplo, no se envía nada.');
      const msg = `👋 ¡Hola ${b.dataset.nom.split(' ')[0]}! Soy ${org}.\n🎾 Vi en *ESTOY padel®* que estás disponible el ${cuandoTxt}.\n🙋 Me ${P.faltan === 1 ? 'falta' : 'faltan'} ${P.faltan_cuantos} para ${que} en *${p.club}*.\n\n¿Te sumás? 🙌`;
      window.open(`https://wa.me/${String(j.data.whatsapp).replace(/\D/g, '')}?text=${encodeURIComponent(msg)}`, '_blank', 'noopener');
    });
    mostrar('panel'); $('soyOrg')?.classList.add('hidden');
    clearInterval(panelTimer); panelTimer = setInterval(() => { if (!document.hidden) pedirPanel().catch(() => {}); }, 30000);
  };
  if (C.gestiona) {
    pedirPanel().then(j => { if (!j.ok) { vistaJugador(); consultarEstado(); } }).catch(vistaJugador);
  } else {
    vistaJugador(); consultarEstado();
    document.addEventListener('visibilitychange', () => { if (!document.hidden) consultarEstado(); });
  }
}
}
</script>
</body>
</html>
