<?php
declare(strict_types=1);
// ============================================================
//  cuenta.php — Cuenta opcional del jugador (ver lib-cuenta.php)
//  Vistas (?a=): '' entrar o Mi cuenta · crear · link (pedir link mágico) · olvide
//  Links del email (.htaccess): /cuenta/v/<t> verificar · /cuenta/e/<t> entrar · /cuenta/r/<t> contraseña nueva
//  Los links solo muestran un botón: la acción pasa al tocarlo (POST), así los antivirus del correo no los gastan.
//  Con el interruptor "cuentas_activas" apagado, solo la puede usar el admin (para probar).
// ============================================================
require_once __DIR__ . '/lib-partidos.php';
require_once __DIR__ . '/lib-correo.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');          // los links traen el token en la dirección
header('Cache-Control: no-store');

$pdo = getDB();
$e   = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$disponible = CUENTAS_ACTIVAS || sesionGestion()['admin'];
$a = (string) ($_GET['a'] ?? $_POST['a'] ?? '');
if (!in_array($a, ['', 'crear', 'link', 'olvide', 'v', 'e', 'r', 'salir'], true)) $a = '';
$t = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$ir = function (string $q = ''): never { header('Location: ' . urlBase() . 'cuenta.php' . $q); exit; };
$error = '';

// ---- Emails ------------------------------------------------
$mandar = function (string $tipo, array $usr, bool $yaTenia = false) use ($pdo): bool {
    $tok = cuentaLinkCrear($pdo, (int) $usr['id'], $tipo);
    $txt = [
        'verificar' => ['Confirmá tu email', 'Tocá el botón para confirmar tu email y terminar de crear tu cuenta en ESTOY padel.',
                        'Confirmar mi email', 'v', 'El link vence en 24 horas. Si no pediste crear una cuenta, ignorá este email.'],
        'entrar'    => [$yaTenia ? 'Ya tenés una cuenta' : 'Tu link para entrar',
                        $yaTenia ? 'Alguien (seguramente vos) quiso crear una cuenta con este email, pero ya tenés una. Entrá con este botón.'
                                 : 'Tocá el botón para entrar a tu cuenta de ESTOY padel. Sirve una sola vez.',
                        'Entrar a ESTOY padel', 'e', 'El link vence en 15 minutos y sirve una sola vez. Si no lo pediste, ignorá este email: nadie puede entrar sin él.'],
        'recuperar' => ['Elegí una contraseña nueva', 'Tocá el botón para poner una contraseña nueva en tu cuenta de ESTOY padel.',
                        'Poner contraseña nueva', 'r', 'El link vence en 1 hora. Si no lo pediste, ignorá este email: tu contraseña no cambia.'],
    ][$tipo];
    [$html, $texto] = correoPlantilla($txt[0], $txt[1], $txt[2], urlBase() . 'cuenta/' . $txt[3] . '/' . $tok, $txt[4]);
    return enviarCorreo((string) $usr['email'], $txt[0] . ' · ESTOY padel', $html, $texto);
};

if (!$disponible) {
    http_response_code(404);
} elseif ($a === 'salir' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // Desde el menú ☰: link con el csrf
    if (cuentaCsrfOk((string) ($_GET['c'] ?? ''))) cuentaCerrarSesion($pdo);
    $ir('?ok=salio');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $hacer = (string) ($_POST['hacer'] ?? '');
    $u = usuarioSesion();
    cuentaLimpiar($pdo);
    if (!cuentaCsrfOk((string) ($_POST['csrf_u'] ?? ''))) {
        $error = 'La página venció. Probá de nuevo.';
    } elseif (!empty($_POST['website'])) {
        $ir('?ok=enviado');   // honeypot: hacemos como que salió
    } elseif (in_array($hacer, ['entrar', 'crear', 'link', 'olvide', 'v', 'e', 'r'], true)) {
        // ---- Sin sesión: entrar, crear, pedir links, usar links ----
        $ip = cuentaClaveIp();
        if ($ip !== null && cuentaIntentosLleno($pdo, $ip, 'ip', CUENTA_LIM_IP)) {
            $error = 'Demasiados intentos desde esta conexión. Probá de nuevo en un rato.';
        } else {
            if ($ip !== null) cuentaIntentosAnotar($pdo, $ip, 'ip');
            $email = cuentaEmail((string) ($_POST['email'] ?? ''));

            if ($hacer === 'entrar') {
                $pass = (string) ($_POST['pass'] ?? '');
                if ($email === null) $error = 'Revisá el email.';
                elseif (cuentaIntentosLleno($pdo, 'pass:' . $email, 'pass_mal', CUENTA_LIM_PASS)) {
                    $error = 'Demasiados intentos con este email. Esperá 15 minutos o pedí un link para entrar.';
                } else {
                    $row = cuentaPorEmail($pdo, $email);
                    $hash = $row && $row['email_ok_en'] !== null ? (string) $row['pass_hash'] : '';
                    // Sin cuenta o sin contraseña también se calcula un hash, así la demora no delata nada
                    $ok = password_verify($pass, $hash !== '' ? $hash : '$2y$10$AlMqjkBQqke.Wi.Ytk0UueX7MSVekuDsxIq.Fg2rx0C6U8qvJUYiq') && $hash !== '';
                    if ($ok) {
                        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
                            $pdo->prepare("UPDATE usuarios SET pass_hash = :h WHERE id = :id")->execute([':h' => password_hash($pass, PASSWORD_DEFAULT), ':id' => $row['id']]);
                        }
                        cuentaAbrirSesion($pdo, (int) $row['id']);
                        $ir('?ok=bienvenida');
                    }
                    cuentaIntentosAnotar($pdo, 'pass:' . $email, 'pass_mal');
                    sleep(1);
                    $error = 'Email o contraseña incorrectos. Si no tenés contraseña, pedí un link para entrar.';
                }

            } elseif (in_array($hacer, ['crear', 'link', 'olvide'], true)) {
                if ($email === null) {
                    $error = 'Revisá el email.';
                } elseif (cuentaIntentosLleno($pdo, 'mail:' . $email, 'mail', CUENTA_LIM_MAIL)
                          || ($ip !== null && cuentaIntentosLleno($pdo, $ip, 'mail_ip', CUENTA_LIM_MAIL_IP))) {
                    $error = 'Ya mandamos varios emails. Esperá un rato y revisá también la carpeta de spam.';
                } else {
                    cuentaIntentosAnotar($pdo, 'mail:' . $email, 'mail');
                    if ($ip !== null) cuentaIntentosAnotar($pdo, $ip, 'mail_ip');
                    $row = cuentaPorEmail($pdo, $email);
                    if (!$row && $hacer === 'crear') {
                        $pdo->prepare("INSERT INTO usuarios (email, creado_en) VALUES (:e, :a)")->execute([':e' => $email, ':a' => cuentaAhora()]);
                        $row = cuentaPorEmail($pdo, $email);
                    }
                    $salio = true;
                    if ($row) {
                        // Sin verificar: siempre el link para confirmar. Verificada: entrar, o contraseña nueva.
                        $salio = $row['email_ok_en'] === null ? $mandar('verificar', $row)
                               : $mandar($hacer === 'olvide' ? 'recuperar' : 'entrar', $row, $hacer === 'crear');
                    }
                    // La respuesta es la misma haya o no cuenta con ese email
                    if ($salio) $ir('?ok=enviado');
                    $error = 'No pudimos mandar el email. Probá de nuevo en un rato.';
                }

            } else {
                // ---- Usar un link: v (confirmar email), e (entrar), r (contraseña nueva) ----
                $tipo = ['v' => 'verificar', 'e' => 'entrar', 'r' => 'recuperar'][$hacer];
                $l = cuentaLinkBuscar($pdo, $t, $tipo);
                $nombre = cuentaTexto((string) ($_POST['nombre'] ?? ''), 60);
                $pass = (string) ($_POST['pass'] ?? '');
                if ($l['estado'] !== 'ok') {
                    $a = $hacer;   // vuelve a la vista del link, que explica qué pasó
                } elseif ($hacer === 'v' && mb_strlen($nombre) < 2) {
                    $error = 'Escribí tu nombre.';
                } elseif (($hacer === 'r' || $pass !== '') && strlen($pass) < CUENTA_PASS_MIN) {
                    $error = 'La contraseña tiene que tener al menos ' . CUENTA_PASS_MIN . ' caracteres.';
                } elseif (!cuentaLinkUsar($pdo, (int) $l['token']['id'])) {
                    $a = $hacer;
                } else {
                    $uid = (int) $l['usuario']['id'];
                    // Usar cualquier link prueba que el email es suyo
                    $pdo->prepare("UPDATE usuarios SET email_ok_en = COALESCE(email_ok_en, :a) WHERE id = :id")->execute([':a' => cuentaAhora(), ':id' => $uid]);
                    if ($hacer === 'v') {
                        $pdo->prepare("UPDATE usuarios SET nombre = :n WHERE id = :id")->execute([':n' => $nombre, ':id' => $uid]);
                    }
                    if ($pass !== '') {
                        $pdo->prepare("UPDATE usuarios SET pass_hash = :h WHERE id = :id")->execute([':h' => password_hash($pass, PASSWORD_DEFAULT), ':id' => $uid]);
                        // Contraseña nueva: se cierran las sesiones abiertas en otros dispositivos
                        $pdo->prepare("DELETE FROM usuario_sesiones WHERE usuario_id = :u")->execute([':u' => $uid]);
                    }
                    cuentaAbrirSesion($pdo, $uid);
                    $ir($hacer === 'r' ? '?ok=pass' : '?ok=bienvenida');
                }
            }
        }

    } elseif (!$u) {
        $error = 'Tu sesión se cerró. Entrá de nuevo.';

    } elseif ($hacer === 'guardar') {
        global $categorias, $lados;
        $nombre = cuentaTexto((string) ($_POST['nombre'] ?? ''), 60);
        $waTxt  = trim((string) ($_POST['whatsapp'] ?? ''));
        $wa     = $waTxt === '' ? null : celularAR($waTxt);
        $cat    = (string) ($_POST['categoria'] ?? '');
        $lado   = (string) ($_POST['lado'] ?? '');
        if (mb_strlen($nombre) < 2) $error = 'Escribí tu nombre.';
        elseif ($waTxt !== '' && $wa === null) $error = 'El WhatsApp tiene que ser un celular de Argentina, con código de área y sin 0 ni 15. Ej: 351 123 4567.';
        elseif ($cat !== '' && !array_key_exists($cat, $categorias)) $error = 'Elegí una categoría de la lista.';
        elseif ($lado !== '' && !array_key_exists($lado, $lados)) $error = 'Elegí un lado de la lista.';
        else {
            $slug = preg_replace('/[^a-z0-9-]/', '', (string) ($_COOKIE['pd_ciudad'] ?? ''));
            $ciudad = $slug !== '' ? resolverCiudad($pdo, $slug, false) : null;
            $pdo->prepare("UPDATE usuarios SET nombre = :n, whatsapp = :w, wa_hash = :h, categoria = :c, lado = :l, ciudad_id = COALESCE(:ci, ciudad_id) WHERE id = :id")
                ->execute([':n' => $nombre, ':w' => $wa, ':h' => $wa ? huellaWa($wa) : null, ':c' => $cat ?: null, ':l' => $lado ?: null,
                           ':ci' => $ciudad ? (int) $ciudad['id'] : null, ':id' => $u['id']]);
            $ir('?ok=guardado');
        }

    } elseif ($hacer === 'pass') {
        $q = $pdo->prepare("SELECT pass_hash FROM usuarios WHERE id = :id");
        $q->execute([':id' => $u['id']]);
        $hash = (string) $q->fetchColumn();
        $nueva = (string) ($_POST['nueva'] ?? '');
        if ($hash !== '' && !password_verify((string) ($_POST['actual'] ?? ''), $hash)) {
            sleep(1);
            $error = 'La contraseña actual no es correcta.';
        } elseif (strlen($nueva) < CUENTA_PASS_MIN) {
            $error = 'La contraseña nueva tiene que tener al menos ' . CUENTA_PASS_MIN . ' caracteres.';
        } else {
            $pdo->prepare("UPDATE usuarios SET pass_hash = :h WHERE id = :id")->execute([':h' => password_hash($nueva, PASSWORD_DEFAULT), ':id' => $u['id']]);
            cuentaCerrarSesion($pdo, true, (int) $u['sesion_id']);
            $ir('?ok=pass');
        }

    } elseif ($hacer === 'salir') {
        cuentaCerrarSesion($pdo);
        $ir('?ok=salio');

    } elseif ($hacer === 'salir_todas') {
        cuentaCerrarSesion($pdo, true, (int) $u['sesion_id']);
        $ir('?ok=todas');

    } elseif ($hacer === 'borrar') {
        if (empty($_POST['seguro'])) {
            $error = 'Para borrar la cuenta, marcá la casilla de confirmación.';
        } else {
            cuentaBorrar($pdo, (int) $u['id']);
            cuentaCookie(CUENTA_COOKIE, '', time() - 3600);
            $ir('?ok=borrada');
        }
    }
}

$u = $disponible ? usuarioSesion() : null;
if ($u && in_array($a, ['crear', 'link', 'olvide'], true)) $a = '';
// Un link del email: estado para mostrar (ok | usado | vencido | no)
$link = $disponible && in_array($a, ['v', 'e', 'r'], true) ? cuentaLinkBuscar($pdo, $t, ['v' => 'verificar', 'e' => 'entrar', 'r' => 'recuperar'][$a]) : null;
$csrf = $disponible ? cuentaCsrf() : '';
$avisos = [
    'enviado'    => 'Listo. Si el email está bien escrito, en unos minutos te llega un link. Revisá también la carpeta de spam.',
    'bienvenida' => 'Listo, entraste a tu cuenta.',
    'guardado'   => 'Datos guardados.',
    'pass'       => 'Contraseña guardada. Cerramos la sesión en tus otros dispositivos.',
    'todas'      => 'Cerramos la sesión en tus otros dispositivos.',
    'salio'      => 'Cerraste la sesión.',
    'borrada'    => 'Borramos tu cuenta y todos sus datos.',
];
$aviso = $error === '' ? ($avisos[(string) ($_GET['ok'] ?? '')] ?? '') : '';
$ciudadSlug = preg_replace('/[^a-z0-9-]/', '', (string) ($_COOKIE['pd_ciudad'] ?? ''));
$tablero = 'index.php' . ($ciudadSlug !== '' ? '?c=' . rawurlencode($ciudadSlug) : '');
$oculto = '<input type="hidden" name="csrf_u" value="' . $e($csrf) . '"><input type="hidden" name="a" value="' . $e($a) . '">';
$trampa = '<input type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px">';
$titulos = ['' => $u ? 'Mi cuenta' : 'Entrar', 'crear' => 'Crear cuenta', 'link' => 'Entrar con un link', 'olvide' => 'Olvidé mi contraseña',
            'v' => 'Confirmá tu cuenta', 'e' => 'Entrar', 'r' => 'Contraseña nueva', 'salir' => 'Mi cuenta'];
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
<title><?= $e($titulos[$a] ?? 'Mi cuenta') ?> — ESTOY padel®</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="partidos.css?v=13">
<link rel="stylesheet" href="app.css?v=25"><?= fotoHeaderCss() ?>
<style>
.okm{margin:0 0 14px;padding:12px 14px;border-radius:14px;background:#c6f4321a;border:1px solid #c6f43259;color:var(--ink);font-size:15px}
.cta-row{display:flex;flex-wrap:wrap;gap:6px 16px;margin-top:14px}
.cta-row a{color:var(--soft2);font-size:15px}
.dato{display:flex;justify-content:space-between;gap:12px;font-size:15px;color:var(--soft2);margin:0 0 4px}
.dato b{color:var(--ink);font-weight:600;overflow-wrap:anywhere;text-align:right}
.chk{display:flex;gap:10px;align-items:flex-start;font-size:15px;color:var(--soft2);margin:6px 0 14px}
.chk input{width:20px;height:20px;margin-top:2px;flex:none}
.del{background:#ff3b301f;color:#ff8a80;border:1px solid #ff3b3059}
</style>
</head>
<body class="pg">
<div class="bar"><div class="in">
  <a href="<?= $e($tablero) ?>" aria-label="Ir al tablero de ESTOY padel"><?php if (LOGO_URL !== ''): ?><img src="<?= $e(LOGO_URL) ?>" alt="ESTOY padel"><?php else: ?><b>ESTOY padel<sup>®</sup></b><?php endif; ?></a>
  <div><?= rolHtml($pdo) ?><?= menuBtnHtml() ?></div>
</div></div>
<main>
<?php if (!$disponible): ?>
  <section class="top"><h1>No disponible</h1><p class="sub">Las cuentas de jugador todavía no están abiertas. Podés seguir usando ESTOY padel sin cuenta.</p></section>
  <a class="go" href="<?= $e($tablero) ?>">Ir al tablero</a>

<?php elseif ($link !== null): ?>
  <?php if ($link['estado'] !== 'ok'): ?>
    <section class="top">
      <h1><?= $link['estado'] === 'vencido' ? 'Este link venció' : ($link['estado'] === 'usado' ? 'Este link ya se usó' : 'Este link no sirve') ?></h1>
      <p class="sub"><?php if ($a === 'v' && $link['estado'] === 'usado' && !empty($link['usuario']['email_ok_en'])): ?>Tu email ya está confirmado. Entrá con tu contraseña o pedí un link nuevo.<?php else: ?>Los links sirven una sola vez y vencen al rato. Pedí uno nuevo.<?php endif; ?></p>
    </section>
    <?php if ($u): ?><a class="go" href="cuenta.php">Ir a mi cuenta</a><?php else: ?>
    <a class="go" href="cuenta.php?a=<?= $a === 'r' ? 'olvide' : 'link' ?>">Pedir un link nuevo</a>
    <a class="sec" href="cuenta.php" style="margin-top:10px">Entrar con contraseña</a><?php endif; ?>
  <?php else: $lu = $link['usuario']; ?>
    <section class="top">
      <span class="tag az">Tu cuenta</span>
      <h1 style="margin-top:10px"><?= $e($titulos[$a]) ?></h1>
      <p class="sub"><?= $a === 'v' ? 'Último paso: decinos tu nombre. La contraseña es opcional: sin ella, entrás siempre con un link al email.'
          : ($a === 'e' ? 'Tocá el botón para entrar.' : 'Elegí una contraseña nueva. Se cierra la sesión en tus otros dispositivos.') ?></p>
      <p class="meta" style="margin:8px 0 0">Cuenta: <b><?= $e($lu['email']) ?></b></p>
    </section>
    <form class="box" method="post" action="cuenta.php" autocomplete="on">
      <?= $oculto ?><input type="hidden" name="hacer" value="<?= $e($a) ?>"><input type="hidden" name="t" value="<?= $e($t) ?>">
      <input type="hidden" name="email" value="<?= $e($lu['email']) ?>" autocomplete="username">
      <?php if ($a === 'v'): ?>
        <div class="campo"><label class="lab" for="cN">Tu nombre y apellido</label><input class="txt" id="cN" name="nombre" maxlength="60" required autocomplete="name" value="<?= $e($_POST['nombre'] ?? '') ?>"></div>
      <?php endif; ?>
      <?php if ($a !== 'e'): ?>
        <div class="campo"><label class="lab" for="cP"><?= $a === 'v' ? 'Contraseña (opcional)' : 'Contraseña nueva' ?></label><input class="txt" id="cP" name="pass" type="password" minlength="<?= CUENTA_PASS_MIN ?>" autocomplete="new-password"<?= $a === 'r' ? ' required' : '' ?>>
          <p class="hint">Al menos <?= CUENTA_PASS_MIN ?> caracteres.</p></div>
      <?php endif; ?>
      <?php if ($error): ?><p class="err" role="alert" style="margin:0 0 14px"><?= $e($error) ?></p><?php endif; ?>
      <button class="go"><?= $a === 'v' ? 'Crear mi cuenta' : ($a === 'e' ? 'Entrar' : 'Guardar contraseña') ?></button>
    </form>
  <?php endif; ?>

<?php elseif ($u): global $categorias, $lados; ?>
  <section class="top">
    <span class="tag az">Tu cuenta</span>
    <h1 style="margin-top:10px">Hola, <?= $e(explode(' ', trim((string) $u['nombre']))[0] ?: 'jugador') ?></h1>
    <p class="sub">Tus datos quedan guardados y se completan solos en cualquier celular donde entres.</p>
    <p class="meta" style="margin:8px 0 0">Entraste con <b><?= $e($u['email']) ?></b></p>
  </section>
  <?php if ($aviso): ?><p class="okm" role="status"><?= $e($aviso) ?></p><?php endif; ?>
  <?php if ($error): ?><p class="err" role="alert" style="margin:0 0 14px"><?= $e($error) ?></p><?php endif; ?>

  <form class="box" method="post" action="cuenta.php" id="fDatos">
    <?= $oculto ?><input type="hidden" name="hacer" value="guardar">
    <h2 style="font-size:18px;margin:0 0 12px">Tus datos</h2>
    <div class="campo"><label class="lab" for="dN">Nombre y apellido</label><input class="txt" id="dN" name="nombre" maxlength="60" required autocomplete="name" value="<?= $e($u['nombre']) ?>"></div>
    <div class="campo"><label class="lab" for="dW">WhatsApp</label><input class="txt" id="dW" name="whatsapp" inputmode="tel" autocomplete="tel-national" placeholder="351 123 4567" value="<?= $e(preg_replace('/^549/', '', (string) $u['whatsapp'])) ?>">
      <p class="hint">Con código de área, sin 0 ni 15. Es para que te contacten cuando te anotás.</p></div>
    <div class="campo"><label class="lab" for="dC">Categoría</label><select class="txt" id="dC" name="categoria"><option value="">Sin elegir</option>
      <?php foreach ($categorias as $k => $v): ?><option value="<?= $e($k) ?>"<?= $u['categoria'] === $k ? ' selected' : '' ?>><?= $e($v) ?></option><?php endforeach; ?></select></div>
    <div class="campo"><label class="lab" for="dL">Lado</label><select class="txt" id="dL" name="lado"><option value="">Sin elegir</option>
      <?php foreach ($lados as $k => $v): ?><option value="<?= $e($k) ?>"<?= $u['lado'] === $k ? ' selected' : '' ?>><?= $e($v) ?></option><?php endforeach; ?></select></div>
    <button type="button" class="sec" id="usarCel" hidden style="margin-bottom:10px">Usar los datos de este celular</button>
    <button class="go">Guardar datos</button>
  </form>

  <form class="box" method="post" action="cuenta.php">
    <?= $oculto ?><input type="hidden" name="hacer" value="pass">
    <h2 style="font-size:18px;margin:0 0 12px"><?= $u['tiene_pass'] ? 'Cambiar contraseña' : 'Poner una contraseña' ?></h2>
    <input type="hidden" name="email" value="<?= $e($u['email']) ?>" autocomplete="username">
    <?php if ($u['tiene_pass']): ?><div class="campo"><label class="lab" for="pA">Contraseña actual</label><input class="txt" id="pA" name="actual" type="password" required autocomplete="current-password"></div>
    <?php else: ?><p class="hint" style="margin:0 0 12px">Hoy entrás con un link al email. Con una contraseña podés entrar sin esperar el email.</p><?php endif; ?>
    <div class="campo"><label class="lab" for="pN">Contraseña nueva</label><input class="txt" id="pN" name="nueva" type="password" required minlength="<?= CUENTA_PASS_MIN ?>" autocomplete="new-password"><p class="hint">Al menos <?= CUENTA_PASS_MIN ?> caracteres.</p></div>
    <button class="sec">Guardar contraseña</button>
  </form>

  <section class="box">
    <h2 style="font-size:18px;margin:0 0 12px">Sesión</h2>
    <form method="post" action="cuenta.php" style="margin:0 0 10px"><?= $oculto ?><input type="hidden" name="hacer" value="salir"><button class="sec">Cerrar sesión en este celular</button></form>
    <form method="post" action="cuenta.php"><?= $oculto ?><input type="hidden" name="hacer" value="salir_todas"><button class="sec">Cerrar sesión en los otros dispositivos</button></form>
  </section>

  <form class="box" method="post" action="cuenta.php" onsubmit="return confirm('¿Borrar tu cuenta? No se puede deshacer.')">
    <?= $oculto ?><input type="hidden" name="hacer" value="borrar">
    <h2 style="font-size:18px;margin:0 0 8px">Borrar mi cuenta</h2>
    <p class="hint" style="margin:0 0 10px">Se borran tu email, tu contraseña y tus datos. Los avisos y partidos que ya publicaste siguen hasta que vencen.</p>
    <label class="chk"><input type="checkbox" name="seguro" value="1"> Entiendo que no se puede deshacer</label>
    <button class="sec del">Borrar mi cuenta</button>
  </form>
  <a class="sec" href="<?= $e($tablero) ?>">Volver al tablero</a>

<?php else: ?>
  <section class="top">
    <span class="tag az">Opcional</span>
    <h1 style="margin-top:10px"><?= $e($titulos[$a]) ?></h1>
    <p class="sub"><?= [
        ''       => 'Con una cuenta, tus datos se completan solos en cualquier celular. Para jugar no hace falta.',
        'crear'  => 'Poné tu email y te mandamos un link para confirmarlo. La cuenta es gratis y opcional.',
        'link'   => 'Te mandamos un link al email. Lo tocás y entrás, sin contraseña.',
        'olvide' => 'Te mandamos un link al email para que pongas una contraseña nueva.',
    ][$a] ?? '' ?></p>
  </section>
  <?php if ($aviso): ?><p class="okm" role="status"><?= $e($aviso) ?></p><?php endif; ?>
  <form class="box" method="post" action="cuenta.php" autocomplete="on">
    <?= $oculto ?><?= $trampa ?><input type="hidden" name="hacer" value="<?= $a === '' ? 'entrar' : $e($a) ?>">
    <div class="campo"><label class="lab" for="cE">Email</label><input class="txt" id="cE" name="email" type="email" required maxlength="190" autocomplete="<?= $a === 'crear' ? 'email' : 'username' ?>" autocapitalize="none" spellcheck="false" value="<?= $e($_POST['email'] ?? '') ?>"></div>
    <?php if ($a === ''): ?>
      <div class="campo"><label class="lab" for="cP">Contraseña</label><input class="txt" id="cP" name="pass" type="password" required autocomplete="current-password"></div>
    <?php endif; ?>
    <?php if ($error): ?><p class="err" role="alert" style="margin:0 0 14px"><?= $e($error) ?></p><?php endif; ?>
    <button class="go"><?= ['' => 'Entrar', 'crear' => 'Mandarme el link', 'link' => 'Mandarme el link', 'olvide' => 'Mandarme el link'][$a] ?? 'Seguir' ?></button>
    <div class="cta-row">
      <?php if ($a !== ''): ?><a href="cuenta.php">Entrar con contraseña</a><?php endif; ?>
      <?php if ($a !== 'link'): ?><a href="cuenta.php?a=link">Entrar con un link al email</a><?php endif; ?>
      <?php if ($a === ''): ?><a href="cuenta.php?a=olvide">Olvidé mi contraseña</a><?php endif; ?>
    </div>
  </form>
  <?php if ($a !== 'crear'): ?><a class="sec" href="cuenta.php?a=crear">Crear una cuenta</a><?php endif; ?>
  <p class="hint" style="margin-top:14px">Guardamos tu email, tu nombre y los datos que cargues. Podés borrar la cuenta cuando quieras desde "Mi cuenta".</p>
<?php endif; ?>
</main>
<?= tabbarHtml($tablero, '') ?><?= menuMovilHtml($pdo, $ciudadSlug !== '' ? (resolverCiudad($pdo, $ciudadSlug, false)['nombre'] ?? null) : null) ?><?= rolJugadorJs() ?>
<?php if ($u): ?>
<script>
{
  // "Usar los datos de este celular": trae el perfil guardado en pd_yo al formulario (después hay que tocar Guardar)
  let y = {};
  try { y = JSON.parse(localStorage.getItem('pd_yo') || '{}') || {}; } catch {}
  const b = document.getElementById('usarCel');
  const f = {dN: y.n, dW: y.c, dC: y.c1, dL: y.s1};
  const hay = Object.entries(f).some(([id, v]) => v && String(v) !== document.getElementById(id).value);
  b.hidden = !hay;
  b.addEventListener('click', () => {
    for (const [id, v] of Object.entries(f)) {
      const el = document.getElementById(id);
      if (!v) continue;
      if (el.tagName === 'SELECT' && ![...el.options].some(o => o.value === v)) continue;
      el.value = String(v);
    }
    b.hidden = true;
  });
}
</script>
<?php endif; ?>
</body>
</html>
