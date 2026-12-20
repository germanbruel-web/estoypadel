<?php
declare(strict_types=1);
// ============================================================
//  lib-cuenta.php — Cuentas opcionales de jugadores
//  Email verificado + contraseña opcional o link mágico. Lo usa cuenta.php; el menú y las páginas
//  leen la sesión con usuarioSesion() para completar los datos guardados en el celular (pd_yo).
//
//  Sesión propia en la cookie pd_cuenta (no la de PHP, que usan clubes y admin):
//  token al azar, HttpOnly, SameSite=Lax (así funciona al llegar desde un link de WhatsApp), 60 días renovables.
//  En la base solo va hash_hmac del token. Fechas en UTC.
// ============================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

const CUENTA_COOKIE      = 'pd_cuenta';
const CUENTA_COOKIE_CSRF = 'pd_cf';       // para los formularios antes de entrar (crear cuenta, entrar, pedir link)
const CUENTA_DIAS        = 60;            // duración de la sesión; se renueva con el uso
const CUENTA_PASS_MIN    = 8;
/** Vencimiento de cada link, en minutos */
const CUENTA_TOKEN_MIN   = ['verificar' => 1440, 'entrar' => 15, 'recuperar' => 60];
const CUENTA_SIN_VERIFICAR_DIAS = 7;      // cuentas que nunca verificaron el email: se borran
/** Límites: [cantidad, minutos] */
const CUENTA_LIM_PASS    = [5, 15];       // contraseñas mal por email
const CUENTA_LIM_IP      = [30, 60];      // intentos por conexión (entrar, crear, pedir links)
const CUENTA_LIM_MAIL    = [3, 60];       // emails a una misma dirección
const CUENTA_LIM_MAIL_IP = [20, 1440];    // emails pedidos desde una misma conexión

function cuentaAhora(string $mas = ''): string
{
    return gmdate('Y-m-d H:i:s', $mas === '' ? time() : (int) strtotime($mas));
}

function cuentaHmac(string $s): string { return hash_hmac('sha256', $s, IP_SALT); }

/** Token para cookie o link: 43 caracteres [A-Za-z0-9_-] */
function cuentaTokenNuevo(): string { return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='); }

function cuentaTokenFormatoOk(string $t): bool { return (bool) preg_match('/^[A-Za-z0-9_-]{40,64}$/', $t); }

function cuentaHttps(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || str_contains((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https');
}

function cuentaCookie(string $nombre, string $valor, int $vence): void
{
    if (headers_sent()) return;
    setcookie($nombre, $valor, ['expires' => $vence, 'path' => rutaBase(), 'secure' => cuentaHttps(), 'httponly' => true, 'samesite' => 'Lax']);
    if ($vence > time()) $_COOKIE[$nombre] = $valor; else unset($_COOKIE[$nombre]);
}

/** Email en minúsculas y válido, o null */
function cuentaEmail(string $v): ?string
{
    $v = strtolower(trim($v));
    return (strlen($v) <= 190 && filter_var($v, FILTER_VALIDATE_EMAIL)) ? $v : null;
}

/** Texto limpio: UTF-8 válido (lo inválido se reemplaza), sin etiquetas, recortado */
function cuentaTexto(string $v, int $max): string { return mb_substr(trim(strip_tags(mb_scrub($v, 'UTF-8'))), 0, $max); }

// ---- Sesión ------------------------------------------------

/**
 * El jugador que entró en este navegador (email verificado y sesión vigente), o null.
 * Devuelve la fila de usuarios sin pass_hash, más 'tiene_pass' y 'sesion_id'.
 * Si se llama antes de mandar la página, renueva la sesión una vez por día.
 */
function usuarioSesion(): ?array
{
    static $leido = false, $u = null;
    if ($leido) return $u;
    $leido = true;
    $t = (string) ($_COOKIE[CUENTA_COOKIE] ?? '');
    if (!cuentaTokenFormatoOk($t)) return null;
    $pdo = getDB();
    $q = $pdo->prepare("SELECT u.*, s.id AS sesion_id, s.usado_en AS sesion_usada FROM usuario_sesiones s JOIN usuarios u ON u.id = s.usuario_id
                        WHERE s.token_hash = :t AND s.expira_en > :a AND u.email_ok_en IS NOT NULL");
    $q->execute([':t' => cuentaHmac('ses:' . $t), ':a' => cuentaAhora()]);
    $r = $q->fetch();
    if (!$r) {
        cuentaCookie(CUENTA_COOKIE, '', time() - 3600);
        return null;
    }
    if ($r['sesion_usada'] < cuentaAhora('-1 day') && !headers_sent()) {
        $pdo->prepare("UPDATE usuario_sesiones SET usado_en = :a, expira_en = :e WHERE id = :id")
            ->execute([':a' => cuentaAhora(), ':e' => cuentaAhora('+' . CUENTA_DIAS . ' days'), ':id' => $r['sesion_id']]);
        cuentaCookie(CUENTA_COOKIE, $t, time() + CUENTA_DIAS * 86400);
    }
    $r['tiene_pass'] = !empty($r['pass_hash']);
    unset($r['pass_hash'], $r['sesion_usada']);
    return $u = $r;
}

/** Abre una sesión nueva para el usuario (después de verificar el email, de la contraseña o de un link) */
function cuentaAbrirSesion(PDO $pdo, int $usuarioId): void
{
    $t = cuentaTokenNuevo();
    $pdo->prepare("INSERT INTO usuario_sesiones (usuario_id, token_hash, creado_en, usado_en, expira_en, agente) VALUES (:u, :t, :a, :a, :e, :g)")
        ->execute([':u' => $usuarioId, ':t' => cuentaHmac('ses:' . $t), ':a' => cuentaAhora(), ':e' => cuentaAhora('+' . CUENTA_DIAS . ' days'),
                   ':g' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160)]);
    $pdo->prepare("UPDATE usuarios SET ultimo_ingreso = :a WHERE id = :id")->execute([':a' => cuentaAhora(), ':id' => $usuarioId]);
    cuentaCookie(CUENTA_COOKIE, $t, time() + CUENTA_DIAS * 86400);
}

/** Cierra la sesión de este navegador o, con $todas, las de todos los dispositivos (salvo $menosId) */
function cuentaCerrarSesion(PDO $pdo, bool $todas = false, int $menosId = 0): void
{
    $t = (string) ($_COOKIE[CUENTA_COOKIE] ?? '');
    $u = usuarioSesion();
    if ($todas && $u) {
        $pdo->prepare("DELETE FROM usuario_sesiones WHERE usuario_id = :u AND id <> :m")->execute([':u' => $u['id'], ':m' => $menosId]);
        if ($menosId > 0) return;
    } elseif (cuentaTokenFormatoOk($t)) {
        $pdo->prepare("DELETE FROM usuario_sesiones WHERE token_hash = :t")->execute([':t' => cuentaHmac('ses:' . $t)]);
    }
    cuentaCookie(CUENTA_COOKIE, '', time() - 3600);
}

// ---- CSRF --------------------------------------------------
//  Con sesión: atado al token de la sesión. Sin sesión: a una cookie al azar (pd_cf) que se crea al mostrar el formulario.

function cuentaCsrf(): string
{
    $t = (string) ($_COOKIE[CUENTA_COOKIE] ?? '');
    if (usuarioSesion() && cuentaTokenFormatoOk($t)) return cuentaHmac('csrf:' . $t);
    $f = (string) ($_COOKIE[CUENTA_COOKIE_CSRF] ?? '');
    if (!cuentaTokenFormatoOk($f)) {
        $f = cuentaTokenNuevo();
        cuentaCookie(CUENTA_COOKIE_CSRF, $f, time() + 86400);
    }
    return cuentaHmac('csrf-anon:' . $f);
}

function cuentaCsrfOk(string $v): bool
{
    if ($v === '') return false;
    $t = (string) ($_COOKIE[CUENTA_COOKIE] ?? '');
    if (cuentaTokenFormatoOk($t) && hash_equals(cuentaHmac('csrf:' . $t), $v)) return true;
    $f = (string) ($_COOKIE[CUENTA_COOKIE_CSRF] ?? '');
    return cuentaTokenFormatoOk($f) && hash_equals(cuentaHmac('csrf-anon:' . $f), $v);
}

// ---- Límites -----------------------------------------------

function cuentaIntentosAnotar(PDO $pdo, string $clave, string $tipo): void
{
    $pdo->prepare("INSERT INTO cuenta_intentos (clave_hash, tipo, creado_en) VALUES (:c, :t, :a)")
        ->execute([':c' => cuentaHmac($clave), ':t' => $tipo, ':a' => cuentaAhora()]);
}

/** ¿Ya llegó al límite? $lim = [cantidad, minutos] */
function cuentaIntentosLleno(PDO $pdo, string $clave, string $tipo, array $lim): bool
{
    $q = $pdo->prepare("SELECT COUNT(*) FROM cuenta_intentos WHERE clave_hash = :c AND tipo = :t AND creado_en > :d");
    $q->execute([':c' => cuentaHmac($clave), ':t' => $tipo, ':d' => cuentaAhora('-' . $lim[1] . ' minutes')]);
    return (int) $q->fetchColumn() >= $lim[0];
}

/** Clave de la conexión para los límites; null en localhost (sin límite) */
function cuentaClaveIp(): ?string
{
    [$ipHash, $esLocal] = conexion();
    return $esLocal ? null : 'ip:' . $ipHash;
}

// ---- Links por email ---------------------------------------

/** Crea un link de un solo uso (verificar | entrar | recuperar). Anula los anteriores del mismo tipo sin usar. Devuelve el token. */
function cuentaLinkCrear(PDO $pdo, int $usuarioId, string $tipo): string
{
    $t = cuentaTokenNuevo();
    $pdo->prepare("UPDATE usuario_tokens SET usado_en = :a WHERE usuario_id = :u AND tipo = :t AND usado_en IS NULL")
        ->execute([':a' => cuentaAhora(), ':u' => $usuarioId, ':t' => $tipo]);
    $pdo->prepare("INSERT INTO usuario_tokens (usuario_id, tipo, token_hash, creado_en, expira_en) VALUES (:u, :t, :h, :a, :e)")
        ->execute([':u' => $usuarioId, ':t' => $tipo, ':h' => cuentaHmac('link:' . $t), ':a' => cuentaAhora(),
                   ':e' => cuentaAhora('+' . CUENTA_TOKEN_MIN[$tipo] . ' minutes')]);
    return $t;
}

/**
 * Busca un link. Devuelve ['estado' => ok | usado | vencido | no, 'token' => fila, 'usuario' => fila]
 * (usuario sin pass_hash, con 'tiene_pass').
 */
function cuentaLinkBuscar(PDO $pdo, string $t, string $tipo): array
{
    if (!cuentaTokenFormatoOk($t)) return ['estado' => 'no'];
    $q = $pdo->prepare("SELECT * FROM usuario_tokens WHERE token_hash = :h AND tipo = :t");
    $q->execute([':h' => cuentaHmac('link:' . $t), ':t' => $tipo]);
    $tok = $q->fetch();
    if (!$tok) return ['estado' => 'no'];
    $q = $pdo->prepare("SELECT * FROM usuarios WHERE id = :id");
    $q->execute([':id' => $tok['usuario_id']]);
    $u = $q->fetch();
    if (!$u) return ['estado' => 'no'];
    $u['tiene_pass'] = !empty($u['pass_hash']);
    unset($u['pass_hash']);
    $estado = $tok['usado_en'] !== null ? 'usado' : ($tok['expira_en'] <= cuentaAhora() ? 'vencido' : 'ok');
    return ['estado' => $estado, 'token' => $tok, 'usuario' => $u];
}

/** Marca el link como usado. Devuelve false si otro pedido lo usó recién (doble toque). */
function cuentaLinkUsar(PDO $pdo, int $tokenId): bool
{
    $q = $pdo->prepare("UPDATE usuario_tokens SET usado_en = :a WHERE id = :id AND usado_en IS NULL");
    $q->execute([':a' => cuentaAhora(), ':id' => $tokenId]);
    return $q->rowCount() === 1;
}

// ---- Usuarios ----------------------------------------------

function cuentaPorEmail(PDO $pdo, string $email): ?array
{
    $q = $pdo->prepare("SELECT * FROM usuarios WHERE email = :e");
    $q->execute([':e' => $email]);
    return $q->fetch() ?: null;
}

/** Borra la cuenta con sus sesiones y links */
function cuentaBorrar(PDO $pdo, int $usuarioId): void
{
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM usuario_sesiones WHERE usuario_id = :u")->execute([':u' => $usuarioId]);
    $pdo->prepare("DELETE FROM usuario_tokens WHERE usuario_id = :u")->execute([':u' => $usuarioId]);
    $pdo->prepare("DELETE FROM usuarios WHERE id = :u")->execute([':u' => $usuarioId]);
    $pdo->commit();
}

/** Limpieza: cuentas que nunca verificaron, sesiones y links vencidos, intentos viejos */
function cuentaLimpiar(PDO $pdo): void
{
    $viejas = $pdo->prepare("SELECT id FROM usuarios WHERE email_ok_en IS NULL AND creado_en < :d");
    $viejas->execute([':d' => cuentaAhora('-' . CUENTA_SIN_VERIFICAR_DIAS . ' days')]);
    foreach ($viejas->fetchAll(PDO::FETCH_COLUMN) as $id) cuentaBorrar($pdo, (int) $id);
    $a = cuentaAhora();
    $pdo->prepare("DELETE FROM usuario_sesiones WHERE expira_en < :a")->execute([':a' => $a]);
    $pdo->prepare("DELETE FROM usuario_tokens WHERE expira_en < :d")->execute([':d' => cuentaAhora('-2 days')]);
    $pdo->prepare("DELETE FROM cuenta_intentos WHERE creado_en < :d")->execute([':d' => cuentaAhora('-2 days')]);
}

// ---- Datos para las páginas --------------------------------

/** Datos de la cuenta con las claves de pd_yo: n (nombre), c (celular sin 549), c1 (categoría), s1 (lado). Solo los que tiene. */
function cuentaPerfilYo(array $u): array
{
    $y = ['n' => (string) ($u['nombre'] ?? ''), 'c' => preg_replace('/^549/', '', (string) ($u['whatsapp'] ?? '')),
          'c1' => (string) ($u['categoria'] ?? ''), 's1' => (string) ($u['lado'] ?? '')];
    return array_filter($y, fn($v) => $v !== '');
}

/**
 * Con sesión abierta, copia los datos de la cuenta a pd_yo (el perfil del celular que ya usan los formularios).
 * Pisa solo los datos que la cuenta tiene. Va antes de los scripts de la página; repetirlo no hace daño.
 */
function cuentaPerfilJs(): string
{
    if (!CUENTAS_ACTIVAS && !sesionGestion()['admin']) return '';
    $u = usuarioSesion();
    if (!$u) return '';
    $y = json_encode(cuentaPerfilYo($u), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    if ($y === false) return '';
    return "<script>try{const c=$y,y=JSON.parse(localStorage.getItem('pd_yo')||'{}')||{};localStorage.setItem('pd_yo',JSON.stringify({...y,...c}))}catch{}</script>";
}
