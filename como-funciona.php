<?php
declare(strict_types=1);
// ============================================================
//  como-funciona.php — Ayuda: cómo funciona ESTOY padel para jugadores y clubes.
//  Reemplaza la ventana "¿Cómo funciona?" que había en el tablero.
//  Los números (límites, horarios) salen de los ajustes del admin.
// ============================================================
require_once __DIR__ . '/lib-partidos.php';

$pdo    = getDB();
$rolTop = rolHtml($pdo);   // antes de mandar la página: lee la sesión de club o admin
$e      = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$esClub = clubSesionId() > 0;

// Ciudad recordada en este celular (la guarda el tablero)
$slug   = preg_replace('/[^a-z0-9-]/', '', (string) ($_COOKIE['pd_ciudad'] ?? ''));
$ciudad = null;
foreach (ciudadesActivas($pdo) as $c) {
    if ($c['slug'] === $slug) { $ciudad = $c; break; }
}
$tablero = 'index.php' . ($ciudad ? '?c=' . rawurlencode((string) $ciudad['slug']) : '');

$dias      = PERMITIR_MANANA ? 'hoy o mañana' : 'hoy';
$durTxt    = intdiv(DURACION_PARTIDO_MIN, 60) . ':' . str_pad((string) (DURACION_PARTIDO_MIN % 60), 2, '0', STR_PAD_LEFT) . ' h';
$titulo    = '¿Cómo funciona? — ' . MARCA;
$desc      = 'Cómo armar un partido de pádel para ' . $dias . ' sin grupos de WhatsApp: jugadores que avisan que están libres y clubes que completan sus partidos. Gratis.';

// Íconos de Lucide (lucide.dev, licencia ISC)
$ico = fn(string $p) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
$iDispo = $ico('<path d="m16 11 2 2 4-4"/><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>');
$iFalta = $ico('<path d="M2 21a8 8 0 0 1 13.292-6"/><circle cx="10" cy="8" r="5"/><path d="M19 16v6"/><path d="M22 19h-6"/>');
$iClub  = $ico('<circle cx="12" cy="12" r="10"/><path d="M2 12A10 10 0 0 0 12 2"/><path d="M22 12a10 10 0 0 0-10 10"/>');
$iOk    = $ico('<path d="M20 6 9 17l-5-5"/>');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<?= etiquetaGoogle() ?>
<meta charset="UTF-8">
<base href="<?= $e(rutaBase()) ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0e0e10">
<?= iconosHtml() ?><title><?= $e($titulo) ?></title>
<meta name="description" content="<?= $e($desc) ?>">
<link rel="canonical" href="<?= $e(urlBase() . 'como-funciona.php') ?>">
<?= ogHtml('¿Cómo funciona ' . MARCA . '?', $desc, urlBase() . 'como-funciona.php') ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="partidos.css?v=13">
<link rel="stylesheet" href="app.css?v=25"><?= fotoHeaderCss() ?>
<style>
main{padding-bottom:120px}
.cf-nav{display:flex;gap:8px;flex-wrap:wrap;margin-top:16px}
.cf-nav a{display:inline-flex;align-items:center;min-height:38px;padding:0 14px;border-radius:999px;background:#ffffff14;border:1px solid #ffffff24;color:#fff;font-size:14px;font-weight:600;text-decoration:none}
.cf-nav a:hover{border-color:var(--limaV);color:var(--limaV)}
.cf-tres{display:grid;gap:10px}
.cf-op{display:flex;align-items:center;gap:14px;padding:14px;border-radius:18px;background:#1f1f22;box-shadow:inset 0 0 0 1px var(--line)}
.cf-op b{display:block;font-size:16px}.cf-op small{display:block;color:var(--soft);font-size:14px;line-height:1.4}
.cf-i{flex:none;width:44px;height:44px;border-radius:14px;display:grid;place-items:center}
.cf-i svg{width:22px;height:22px}
.cf-i.a{background:#ffd23f1f;color:var(--amarillo)}.cf-i.b{background:#5ac8fa1f;color:#5ac8fa}.cf-i.c{background:#c6f4321f;color:var(--limaV)}
.cf-nota{margin:0;padding:12px 14px;border-radius:14px;background:#c6f43212;border:1px solid #c6f43233;color:var(--soft2);font-size:14px}
.cf-nota b{color:#fff}
.cf-sec{scroll-margin-top:76px;display:flex;flex-direction:column;gap:12px}
.cf-k{margin:0;font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--limaV)}
.cf-sec>h2{font-size:24px;letter-spacing:-.03em}
.cf-card{background:var(--solid);border-radius:22px;padding:18px;box-shadow:inset 0 0 0 1px var(--line)}
.cf-card h3{display:flex;align-items:center;gap:12px;margin:0 0 14px;font-size:18px;letter-spacing:-.02em}
.cf-card h3 .cf-i{width:38px;height:38px;border-radius:12px}.cf-card h3 .cf-i svg{width:20px;height:20px}
.cf-pasos{list-style:none;margin:0;padding:0;counter-reset:p;display:flex;flex-direction:column;gap:12px}
.cf-pasos li{counter-increment:p;position:relative;padding-left:42px;color:var(--soft2);font-size:15px;line-height:1.45;min-height:30px}
.cf-pasos li:before{content:counter(p);position:absolute;left:0;top:-2px;width:30px;height:30px;border-radius:50%;display:grid;place-items:center;background:#ffffff12;color:#fff;font-size:14px;font-weight:700}
.cf-pasos li b{color:#fff}
.cf-res{display:flex;gap:10px;align-items:flex-start;margin:16px 0 0;padding:12px 14px;border-radius:14px;background:#8ee04a14;color:var(--soft2);font-size:14px}
.cf-res svg{flex:none;width:18px;height:18px;margin-top:2px;color:var(--verde)}
.cf-res b{color:#fff}
.cf-tipos{display:grid;gap:8px;margin:0;padding:0;list-style:none}
.cf-tipos li{padding:12px 14px;border-radius:14px;background:#1f1f22;color:var(--soft2);font-size:15px}.cf-tipos b{color:#fff}
.cf-reglas{margin:0;padding-left:20px;color:var(--soft2);font-size:15px;display:flex;flex-direction:column;gap:8px}
.cf-faq details{border-bottom:1px solid var(--line)}
.cf-faq details:last-child{border-bottom:0}
.cf-faq summary{cursor:pointer;list-style:none;padding:14px 30px 14px 0;font-weight:600;font-size:16px;position:relative}
.cf-faq summary::-webkit-details-marker{display:none}
.cf-faq summary:after{content:"+";position:absolute;right:2px;top:11px;color:var(--ball);font-size:22px;font-weight:400}
.cf-faq details[open] summary:after{content:"–"}
.cf-faq p{margin:0 0 14px;color:var(--soft2);font-size:15px}
.cf-cta{display:flex;flex-direction:column;gap:10px}
.cf-cta .sec{margin:0}
</style>
</head>
<body class="pg">
<div class="bar"><div class="in">
  <a href="<?= $e($tablero) ?>" aria-label="Ir al tablero de ESTOY padel"><?php if (LOGO_URL !== ''): ?><img src="<?= $e(LOGO_URL) ?>" alt="ESTOY padel"><?php else: ?><b>ESTOY padel<sup>®</sup></b><?php endif; ?></a>
  <div><?= $rolTop ?><?php if ($ciudad): ?><a class="pill pill-city" href="<?= $e($tablero) ?>"><?= $e($ciudad['nombre']) ?></a><?php endif; ?><?= menuBtnHtml() ?></div>
</div></div>
<main>
  <section class="top">
    <span class="tag az">Ayuda</span>
    <h1 style="margin-top:10px">¿Cómo funciona?</h1>
    <p class="sub"><?= marcaHtml() ?> es un espacio para la comunidad padelera: para armar un partido para <?= $dias ?> sin perseguir a nadie en grupos de WhatsApp.</p>
    <nav class="cf-nav" aria-label="Secciones de la ayuda">
      <a href="como-funciona.php#jugadores">Jugadores</a><a href="como-funciona.php#clubes">Clubes</a><a href="como-funciona.php#reglas">Reglas</a><a href="como-funciona.php#preguntas">Preguntas</a>
    </nav>
  </section>

  <section class="cf-sec" aria-labelledby="t-resumen">
    <p class="cf-k">En 10 segundos</p>
    <h2 id="t-resumen">Tres formas de usarlo</h2>
    <div class="cf-tres">
      <div class="cf-op"><span class="cf-i a"><?= $iDispo ?></span><span><b>Estás libre para jugar</b><small>Publicás que estás disponible y te escriben.</small></span></div>
      <div class="cf-op"><span class="cf-i b"><?= $iFalta ?></span><span><b>Te falta uno</b><small>Mirás quién está libre a esa hora y le escribís.</small></span></div>
      <div class="cf-op"><span class="cf-i c"><?= $iClub ?></span><span><b>Sos un club</b><small>Publicás el partido y los jugadores se suman solos.</small></span></div>
    </div>
    <p class="cf-nota"><b>No es para reservar canchas:</b> es para completar partidos. Es gratis y los jugadores no necesitan cuenta ni contraseña.</p>
  </section>

  <section class="cf-sec" id="jugadores" aria-labelledby="t-jug">
    <p class="cf-k">Para jugadores</p>
    <h2 id="t-jug">Jugadores</h2>

    <div class="cf-card">
      <h3><span class="cf-i a"><?= $iDispo ?></span>Estoy disponible</h3>
      <ol class="cf-pasos">
        <li>Tocá <b>"Quiero jugar"</b> (la pelota verde de abajo).</li>
        <li>Contá <b>quién se suma</b>: vos solo<?= PERMITIR_PAREJA ? ' o con pareja' : '' ?>, tu categoría y de qué lado jugás.</li>
        <li>Elegí <b>cuándo</b>: <?= $dias ?>, y desde qué hora hasta qué hora podés empezar (de <?= $e(PRIMER_HORARIO) ?> a <?= $e(ULTIMO_HORARIO) ?>, cada 30 minutos).</li>
        <li>Dejá tu <b>WhatsApp</b> y un <b>PIN de 4 números</b> para poder borrar el aviso.</li>
      </ol>
      <p class="cf-res"><?= $iOk ?><span><b>Te escriben por WhatsApp</b> los que necesitan jugador. El aviso se borra solo cuando termina el último partido posible.</span></p>
    </div>

    <div class="cf-card">
      <h3><span class="cf-i b"><?= $iFalta ?></span>Me falta uno</h3>
      <ol class="cf-pasos">
        <li>Elegí <b><?= PERMITIR_MANANA ? 'Hoy o Mañana' : 'Hoy' ?></b> y el horario del partido.</li>
        <li>Filtrá: <b>Caballeros, Damas o Mixto</b>, 1 jugador o pareja, y categoría.</li>
        <li>Tocá <b>"Contactar"</b>, poné tu nombre y tu celular, y se abre WhatsApp con el mensaje listo.</li>
      </ol>
      <?php if (LIMITE_CONTACTOS > 0): ?>
      <p class="cf-res"><?= $iOk ?><span>Podés contactar hasta <b><?= LIMITE_CONTACTOS ?> jugadores distintos por día</b>. Escribirle dos veces al mismo cuenta una sola vez.</span></p>
      <?php endif; ?>
    </div>

    <div class="cf-card">
      <h3><span class="cf-i c"><?= $iClub ?></span>Sumarme a un partido de club</h3>
      <ol class="cf-pasos">
        <li>En <b>"Partidos que buscan jugadores"</b> tocá uno. Ya tiene día y hora fijos.</li>
        <li>En <b>"Preguntar si hay lugar"</b> completá tus datos y tocá <b>"Me sumo y espero confirmación"</b>. Tu número lo ve solo el club.</li>
        <li><b>Esperá la confirmación:</b> si el club te elige, te confirma por WhatsApp. Si el partido se completa con otros, lo ves en el partido: "Esta vez no quedaste".</li>
      </ol>
      <p class="cf-res"><?= $iOk ?><span>Podés esperar en hasta <b><?= SOLAPADOS_MAX ?> partidos a la misma hora</b>. Si te confirman en uno, te bajamos solos de los otros.</span></p>
    </div>
  </section>

  <section class="cf-sec" id="clubes" aria-labelledby="t-club">
    <p class="cf-k">Para clubes</p>
    <h2 id="t-club">Clubes</h2>
    <div class="cf-card">
      <h3><span class="cf-i c"><?= $iClub ?></span>Completá tus partidos</h3>
      <ol class="cf-pasos">
        <li><b>Pedí tu acceso.</b> Es gratis: te damos un usuario y una contraseña para tu club.</li>
        <li><b>Publicá el partido:</b> día, hora, nivel y cuántos jugadores faltan.</li>
        <li><b>Compartí el link</b> corto donde quieras. Los jugadores de tu ciudad también lo ven en <?= marcaHtml() ?>.</li>
        <li><b>Confirmá:</b> ves quién se sumó y su nivel. Tocás <b>"Confirmar"</b> y se abre WhatsApp con el mensaje listo.</li>
        <li><b>Listo:</b> cuando está completo, el partido se cierra solo. Los que estaban esperando ven que esta vez no quedaron.</li>
      </ol>
      <p class="cf-res"><?= $iOk ?><span><b>Sin grupos, sin cadenas, sin perseguir a nadie.</b> También ves jugadores del tablero que están libres a esa hora.</span></p>
    </div>
    <div class="cf-cta">
      <?php if ($esClub): ?>
        <a class="go" href="clubes.php">Ir al panel de mi club</a>
      <?php else: ?>
        <a class="go" href="clubes.php">Entrar o pedir mi acceso</a>
      <?php endif; ?>
    </div>
  </section>

  <section class="cf-sec" aria-labelledby="t-tipos">
    <p class="cf-k">Tipos de partido</p>
    <h2 id="t-tipos">¿Amistoso o competitivo?</h2>
    <ul class="cf-tipos">
      <li><b>Amistoso:</b> para pasarla bien, sin presión.</li>
      <li><b>Competitivo:</b> partido en serio, a ganar.</li>
      <li><b>Me adapto:</b> lo que necesite el que arma el partido.</li>
    </ul>
  </section>

  <section class="cf-sec" id="reglas" aria-labelledby="t-reglas">
    <p class="cf-k">Normas de uso</p>
    <h2 id="t-reglas">Reglas y buena onda</h2>
    <div class="cf-card">
      <h3>Para publicar</h3>
      <ul class="cf-reglas">
        <li>Un aviso por número de WhatsApp por día.</li>
        <?php if (LIMITE_HORAS_IP > 0): ?><li>Un aviso cada <?= LIMITE_HORAS_IP ?> horas desde el mismo celular y la misma conexión.</li><?php endif; ?>
        <li>Publicá solo si de verdad podés jugar en esos horarios.</li>
        <li>Usá tu nombre real y un WhatsApp propio.</li>
        <li>¿Ya conseguiste partido? Borrá tu aviso para que no te sigan escribiendo.</li>
      </ul>
    </div>
    <div class="cf-card">
      <h3>Respeto</h3>
      <ul class="cf-reglas">
        <li>Respondé los mensajes, aunque sea para decir que ya no podés.</li>
        <li>Si confirmás un partido, cumplí. Si no podés ir, avisá con tiempo.</li>
        <li>No se permiten avisos falsos, publicidad ni mensajes ofensivos: se borran.</li>
      </ul>
    </div>
  </section>

  <section class="cf-sec" id="preguntas" aria-labelledby="t-faq">
    <p class="cf-k">Preguntas</p>
    <h2 id="t-faq">Preguntas frecuentes</h2>
    <div class="cf-card cf-faq">
      <details><summary>¿Cuánto cuesta?</summary>
        <p>Nada. Es gratis para jugadores y para clubes. <?= marcaHtml() ?> no cobra ni intermedia pagos.</p></details>
      <details><summary>¿Tengo que elegir club?</summary>
        <p>No. Se da por hecho que podés jugar en cualquier club. Lo coordinan por WhatsApp.</p></details>
      <details><summary>¿Cuánto dura un partido?</summary>
        <p>Se calcula <?= $e($durTxt) ?>. Los horarios que elegís son de inicio de partido, y la tarjeta muestra a qué hora terminaría.</p></details>
      <details><summary>¿Cuánto dura mi aviso?</summary>
        <p>Se borra solo cuando termina el último partido posible. Por ejemplo, si podés empezar hasta las <?= $e(ULTIMO_HORARIO) ?>, el aviso desaparece a las <?= $e(date('H:i', strtotime(ULTIMO_HORARIO) + DURACION_PARTIDO_MIN * 60)) ?>.</p></details>
      <details><summary>¿Cómo borro mi aviso?</summary>
        <p>Desde el celular donde lo publicaste, tocá "Dar de baja" en tu tarjeta (dice "Tu aviso"). Desde otro celular, tocá "¿Es tuyo? Borralo con tu PIN" y poné el PIN de 4 números. El PIN no se puede recuperar.</p></details>
      <details><summary>¿Por qué me piden nombre y celular para contactar?</summary>
        <p>Para cuidar a los jugadores: así nadie puede juntar números para mandar spam. Tus datos quedan guardados en tu celular y la próxima vez ya aparecen completos.</p></details>
      <?php if (CUENTAS_ACTIVAS): ?><details><summary>¿Necesito una cuenta?</summary>
        <p>No. Podés publicarte y sumarte a partidos sin cuenta. La cuenta es opcional: guarda tu email, tu nombre, tu WhatsApp, tu categoría y tu lado, y los completa solos en cualquier celular donde entres. Podés entrar con contraseña o con un link que te llega al email, y borrar la cuenta cuando quieras desde "Mi cuenta". <a href="cuenta.php">Entrar o crear cuenta</a>.</p></details><?php endif; ?>
      <details><summary>¿Quién ve mi WhatsApp?</summary>
        <p>No se muestra en la página. Solo se le da a quien toca "Contactar" y deja su nombre y celular, y queda registrado quién lo pidió. En los partidos de club, tu número lo ve solo el club. Para evitar abusos se guarda un registro cifrado de la conexión y del dispositivo, que no permite identificarte y se borra a las 24 horas.</p></details>
    </div>
  </section>

  <div class="cf-cta">
    <?php if (!$esClub): ?><a class="go" href="<?= $e($tablero . '#jugar') ?>">Quiero jugar</a><?php endif; ?>
    <a class="sec" href="<?= $e($tablero . '#jugadores') ?>">Ver jugadores disponibles</a>
  </div>
</main>
<?= tabbarHtml($tablero, 'ayuda') ?><?= menuMovilHtml($pdo, $ciudad['nombre'] ?? null) ?><?= rolJugadorJs() ?>
</body>
</html>
