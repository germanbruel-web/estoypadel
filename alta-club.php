<?php
declare(strict_types=1);
// ============================================================
//  alta-club.php — Formulario de alta para clubes que todavía no tienen usuario
//  Manda un email a ESTOY padel (correoAvisos(), con "Responder" al email del club) con los datos del club
//  y de quien lo pide. No guarda nada en la base. Límite por conexión (cuenta_intentos, tipo 'alta').
// ============================================================
require_once __DIR__ . '/lib-partidos.php';
require_once __DIR__ . '/lib-correo.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

const ALTA_LIM_HORA = [3, 60];      // pedidos por conexión
const ALTA_LIM_DIA  = [8, 1440];

$pdo = getDB();
$e   = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$csrf = cuentaCsrf();
$ciudades = array_values(array_filter(ciudadesActivas($pdo), fn($c) => (int) $c['demo'] !== 1));
$roles    = ['duenio' => 'Dueño/a', 'encargado' => 'Encargado/a', 'profe' => 'Profe', 'recepcion' => 'Recepción', 'otro' => 'Otro'];
$canchas  = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10 o más'];
$horarios = ['' => 'Cuando sea', 'manana' => 'A la mañana', 'tarde' => 'A la tarde', 'noche' => 'A la noche'];
$ciudadSlug = preg_replace('/[^a-z0-9-]/', '', (string) ($_COOKIE['pd_ciudad'] ?? ''));
$tablero = 'index.php' . ($ciudadSlug !== '' ? '?c=' . rawurlencode($ciudadSlug) : '');
$error = '';
$v = fn(string $k) => (string) ($_POST[$k] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ip = cuentaClaveIp();
    if (!cuentaCsrfOk($v('csrf_u'))) {
        $error = 'La página venció. Probá de nuevo.';
    } elseif ($v('website') !== '') {
        header('Location: ' . urlBase() . 'alta-club.php?ok=1');   // honeypot: hacemos como que salió
        exit;
    } elseif ($ip !== null && (cuentaIntentosLleno($pdo, $ip, 'alta', ALTA_LIM_HORA) || cuentaIntentosLleno($pdo, $ip, 'alta', ALTA_LIM_DIA))) {
        $error = 'Ya recibimos varios pedidos desde esta conexión. Probá más tarde.';
    } else {
        $club    = cuentaTexto($v('club'), 80);
        $ciu     = $v('ciudad');
        $ciuOtra = cuentaTexto($v('ciudad_otra'), 60);
        $ciudad  = null;
        foreach ($ciudades as $c) if ($c['slug'] === $ciu) $ciudad = $c['nombre'];
        if ($ciu === 'otra' && $ciuOtra !== '') $ciudad = $ciuOtra;
        $dir     = cuentaTexto($v('direccion'), 120);
        $cant    = in_array($v('canchas'), $canchas, true) ? $v('canchas') : '';
        $redes   = cuentaTexto($v('redes'), 100);
        $nombre  = cuentaTexto($v('nombre'), 60);
        $rol     = $roles[$v('rol')] ?? null;
        $wa      = celularAR($v('whatsapp'));
        $email   = cuentaEmail($v('email'));
        $horario = $horarios[$v('horario')] ?? 'Cuando sea';
        $nota    = cuentaTexto($v('nota'), 500);

        if (mb_strlen($club) < 3)            $error = 'Escribí el nombre del club.';
        elseif ($ciudad === null)            $error = $ciu === 'otra' ? 'Escribí en qué ciudad está el club.' : 'Elegí la ciudad del club.';
        elseif (!nombreValido($nombre))      $error = 'Escribí tu nombre y apellido.';
        elseif ($rol === null)               $error = 'Contanos qué sos en el club.';
        elseif ($wa === null)                $error = 'Revisá el WhatsApp: con código de área, sin 0 ni 15.';
        elseif ($email === null)             $error = 'Revisá el email.';
        else {
            if ($ip !== null) cuentaIntentosAnotar($pdo, $ip, 'alta');
            [$html, $texto] = correoDatos(
                'Alta de club: ' . $club,
                'Un club pidió usuario para publicar partidos. Tocá "Responder" para escribirle al email que dejó.',
                [
                    'Club' => $club, 'Ciudad' => $ciudad, 'Dirección' => $dir, 'Canchas' => $cant, 'Instagram / web' => $redes,
                    'Contacto' => $nombre . ' (' . $rol . ')', 'WhatsApp' => '+' . $wa . "\nhttps://wa.me/" . $wa, 'Email' => $email,
                    'Mejor horario' => $horario, 'Comentario' => $nota,
                ],
                'Pedido del ' . date('d/m/Y H:i') . ' (hora de Argentina) desde ' . urlBase() . 'alta-club.php'
            );
            if (enviarCorreo(correoAvisos(), 'Alta de club: ' . $club . ' (' . $ciudad . ')', $html, $texto, $email)) {
                header('Location: ' . urlBase() . 'alta-club.php?ok=1');
                exit;
            }
            $error = 'No pudimos mandar tus datos. Probá de nuevo en un rato.';
        }
    }
}
$ok = isset($_GET['ok']) && $error === '';
$ciuSel = $v('ciudad') !== '' ? $v('ciudad') : $ciudadSlug;
?>
<!DOCTYPE html>
<html lang="es">
<head>
<?= etiquetaGoogle() ?>
<meta charset="UTF-8">
<base href="<?= $e(rutaBase()) ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0e0e10">
<?= iconosHtml() ?><meta name="robots" content="noindex, nofollow">
<title>Alta de club — ESTOY padel®</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="partidos.css?v=13">
<link rel="stylesheet" href="app.css?v=25"><?= fotoHeaderCss() ?>
<style>
.okm{margin:0 0 14px;padding:12px 14px;border-radius:14px;background:#c6f4321a;border:1px solid #c6f43259;color:var(--ink);font-size:15px}
textarea.txt{min-height:96px;padding:14px 16px;resize:vertical}
.grupo{margin:4px 0 14px;font-size:13px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;color:var(--soft)}
.dos{display:grid;grid-template-columns:1fr 1fr;gap:0 12px}
</style>
</head>
<body class="pg">
<div class="bar"><div class="in">
  <a href="<?= $e($tablero) ?>" aria-label="Ir al tablero de ESTOY padel"><?php if (LOGO_URL !== ''): ?><img src="<?= $e(LOGO_URL) ?>" alt="ESTOY padel"><?php else: ?><b>ESTOY padel<sup>®</sup></b><?php endif; ?></a>
  <div><?= rolHtml($pdo) ?><?= menuBtnHtml() ?></div>
</div></div>
<main>
<?php if ($ok): ?>
  <section class="top">
    <span class="tag az">Para clubes</span>
    <h1 style="margin-top:10px">¡Listo! Recibimos tus datos</h1>
    <p class="sub">Te escribimos por WhatsApp o por email para darte el usuario y la contraseña del club. Es gratis.</p>
  </section>
  <a class="go" href="clubes.php">Volver a "Me falta gente"</a>
  <a class="sec" href="<?= $e($tablero) ?>" style="margin-top:10px">Ir al tablero</a>
<?php else: ?>
  <section class="top">
    <span class="tag az">Para clubes</span>
    <h1 style="margin-top:10px">Pedí el usuario de tu club</h1>
    <p class="sub">Completá estos datos y te contactamos para darte el usuario y la contraseña. Es gratis. Con el usuario publicás los partidos a los que les falta gente.</p>
  </section>
  <form class="box" method="post" action="alta-club.php" autocomplete="on" novalidate>
    <input type="hidden" name="csrf_u" value="<?= $e($csrf) ?>">
    <input type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px">
    <p class="grupo">El club</p>
    <div class="campo"><label class="lab" for="aC">Nombre del club</label><input class="txt" id="aC" name="club" maxlength="80" required autocomplete="organization" value="<?= $e($v('club')) ?>"></div>
    <div class="campo"><label class="lab" for="aCi">Ciudad</label><select class="txt" id="aCi" name="ciudad" required>
      <option value="">Elegí</option>
      <?php foreach ($ciudades as $c): ?><option value="<?= $e($c['slug']) ?>"<?= $ciuSel === $c['slug'] ? ' selected' : '' ?>><?= $e($c['nombre']) ?></option><?php endforeach; ?>
      <option value="otra"<?= $ciuSel === 'otra' ? ' selected' : '' ?>>Otra ciudad</option>
    </select></div>
    <div class="campo" id="aOtra"<?= $ciuSel === 'otra' ? '' : ' hidden' ?>><label class="lab" for="aCo">¿Qué ciudad?</label><input class="txt" id="aCo" name="ciudad_otra" maxlength="60" autocomplete="address-level2" value="<?= $e($v('ciudad_otra')) ?>">
      <p class="hint">Si todavía no estamos en tu ciudad, lo vemos juntos.</p></div>
    <div class="campo"><label class="lab" for="aD">Dirección <span class="hint">(opcional)</span></label><input class="txt" id="aD" name="direccion" maxlength="120" autocomplete="street-address" value="<?= $e($v('direccion')) ?>"></div>
    <div class="dos">
      <div class="campo"><label class="lab" for="aN">Canchas <span class="hint">(opcional)</span></label><select class="txt" id="aN" name="canchas"><option value="">—</option>
        <?php foreach ($canchas as $c): ?><option<?= $v('canchas') === $c ? ' selected' : '' ?>><?= $e($c) ?></option><?php endforeach; ?></select></div>
      <div class="campo"><label class="lab" for="aR">Instagram <span class="hint">(opcional)</span></label><input class="txt" id="aR" name="redes" maxlength="100" placeholder="@tuclub" autocapitalize="none" spellcheck="false" value="<?= $e($v('redes')) ?>"></div>
    </div>
    <p class="grupo">Quién lo pide</p>
    <div class="campo"><label class="lab" for="aP">Tu nombre y apellido</label><input class="txt" id="aP" name="nombre" maxlength="60" required autocomplete="name" value="<?= $e($v('nombre')) ?>"></div>
    <div class="campo"><label class="lab" for="aRo">¿Qué sos en el club?</label><select class="txt" id="aRo" name="rol" required><option value="">Elegí</option>
      <?php foreach ($roles as $k => $t): ?><option value="<?= $k ?>"<?= $v('rol') === $k ? ' selected' : '' ?>><?= $e($t) ?></option><?php endforeach; ?></select></div>
    <div class="campo"><label class="lab" for="aW">WhatsApp</label><input class="txt" id="aW" name="whatsapp" type="tel" inputmode="tel" maxlength="20" required autocomplete="tel-national" placeholder="Ej: 2983 123456" value="<?= $e($v('whatsapp')) ?>">
      <p class="hint">Con código de área, sin 0 ni 15.</p></div>
    <div class="campo"><label class="lab" for="aE">Email</label><input class="txt" id="aE" name="email" type="email" maxlength="190" required autocomplete="email" autocapitalize="none" spellcheck="false" value="<?= $e($v('email')) ?>"></div>
    <div class="campo"><label class="lab" for="aH">¿Cuándo te contactamos?</label><select class="txt" id="aH" name="horario">
      <?php foreach ($horarios as $k => $t): ?><option value="<?= $k ?>"<?= $v('horario') === $k ? ' selected' : '' ?>><?= $e($t) ?></option><?php endforeach; ?></select></div>
    <div class="campo"><label class="lab" for="aM">Comentario <span class="hint">(opcional)</span></label><textarea class="txt" id="aM" name="nota" maxlength="500" placeholder="Ej: armamos americanitos los viernes"><?= $e($v('nota')) ?></textarea></div>
    <?php if ($error): ?><p class="err" role="alert" style="margin:0 0 14px"><?= $e($error) ?></p><?php endif; ?>
    <button class="go">Mandar mis datos</button>
    <p class="hint" style="margin-top:12px">Usamos estos datos solo para contactarte por el alta del club.</p>
  </form>
  <a class="sec" href="clubes.php">Ya tengo usuario: entrar</a>
<?php endif; ?>
</main>
<?= tabbarHtml($tablero, 'ptds') ?><?= menuMovilHtml($pdo, $ciudadSlug !== '' ? (resolverCiudad($pdo, $ciudadSlug, false)['nombre'] ?? null) : null) ?><?= rolJugadorJs() ?>
<script>{const s=document.getElementById('aCi'),o=document.getElementById('aOtra');if(s&&o)s.addEventListener('change',()=>{o.hidden=s.value!=='otra';if(!o.hidden)document.getElementById('aCo').focus()})}</script>
</body>
</html>
