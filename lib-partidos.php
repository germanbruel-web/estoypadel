<?php
declare(strict_types=1);

// ============================================================
//  lib-partidos.php — Partidos que buscan jugador
//  Un club publica un partido o un americanito al que le falta gente (jugadores o parejas).
//  Los jugadores se suman desde el link; el organizador elige y les escribe.
//  Lo usan api.php (acciones partido_*), partido.php y club.php.
// ============================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib-cuenta.php';

// Los partidos los publican solo los clubes, con uno de sus accesos (clubes.php). El administrador da los accesos.
const PARTIDOS_LIMITE_DIA_CLUB   = 40;  // partidos por día de un mismo club
const POSTULACIONES_MAX          = 30;  // jugadores que se pueden sumar a un mismo partido
const POSTULACIONES_LIMITE_IP    = 20;  // veces que una conexión se puede sumar por día
const SOLAPADOS_MAX              = 3;   // partidos que se pisan en los que un jugador puede estar esperando a la vez
/**
 * Estado de cada jugador sumado (postulaciones.estado):
 * pendiente (esperando al club) · confirmado / descartado (lo decide el club) ·
 * sin_lugar (el partido se completó) · liberado (lo confirmaron en otro partido a esa hora; liberado_por = esa postulación)
 */
const POST_ESTADOS = ['pendiente', 'confirmado', 'descartado', 'sin_lugar', 'liberado'];
/** Formatos y cuántos pueden faltar: un partido es de 4 (hasta 3 jugadores o 1 pareja); un americanito, hasta 16 o 4 parejas */
const FORMATOS     = ['partido' => 'Partido', 'americanito' => 'Americanito'];
const FALTAN_MAX   = ['partido' => ['jugador' => 3, 'pareja' => 1], 'americanito' => ['jugador' => 16, 'pareja' => 4]];
/** "Falta 1" · "Faltan 3" · "Falta 1 pareja" · "Faltan 2 parejas" (corto, para etiquetas) */
function faltanTxt(int $n, string $tipo): string
{
    return ($n === 1 ? 'Falta 1' : 'Faltan ' . $n) . ($tipo === 'pareja' ? ($n === 1 ? ' pareja' : ' parejas') : '');
}
/** "1 jugador" · "3 jugadores" · "1 pareja" · "2 parejas" */
function faltanCuantos(int $n, string $tipo): string
{
    return $n . ' ' . ($tipo === 'pareja' ? ($n === 1 ? 'pareja' : 'parejas') : ($n === 1 ? 'jugador' : 'jugadores'));
}
const DIAS_CORTOS = ['dom', 'lun', 'mar', 'mie', 'jue', 'vie', 'sab'];
const DIAS_LARGOS = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
const MESES       = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

/** La marca, siempre en negrita y con ® (marca registrada). MARCA es para textos sin formato (títulos, vista previa). */
const MARCA = 'ESTOY padel®';
function marcaHtml(): string { return '<b class="marca">ESTOY padel<sup>®</sup></b>'; }

/** Íconos del sitio (pestaña del navegador y pantalla de inicio del celular). Rutas relativas: sirven con <base>. */
function iconosHtml(): string
{
    return '<link rel="icon" href="favicon.ico" sizes="48x48">' . "
"
         . '<link rel="icon" href="favicon-32.png" type="image/png" sizes="32x32">' . "
"
         . '<link rel="icon" href="icon-192.png" type="image/png" sizes="192x192">' . "
"
         . '<link rel="apple-touch-icon" href="apple-touch-icon.png">' . "
";
}

/**
 * Etiquetas Open Graph (vista previa al compartir en WhatsApp, Facebook, etc.).
 * Imagen general: og-estoy.jpg (1200×630). Los partidos usan og-partido.png.
 */
function ogHtml(string $titulo, string $desc, string $url = '', string $imagen = 'og-estoy.jpg'): string
{
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $img = urlBase() . $imagen;
    return '<meta property="og:type" content="website">' . "
"
         . '<meta property="og:site_name" content="' . MARCA . '">' . "
"
         . '<meta property="og:locale" content="es_AR">' . "
"
         . '<meta property="og:title" content="' . $e($titulo) . '">' . "
"
         . '<meta property="og:description" content="' . $e($desc) . '">' . "
"
         . ($url !== '' ? '<meta property="og:url" content="' . $e($url) . '">' . "
" : '')
         . '<meta property="og:image" content="' . $e($img) . '">' . "
"
         . '<meta property="og:image:width" content="1200">' . "
"
         . '<meta property="og:image:height" content="630">' . "
"
         . '<meta property="og:image:alt" content="ESTOY padel">' . "
"
         . '<meta name="twitter:card" content="summary_large_image">' . "
"
         . '<meta name="twitter:image" content="' . $e($img) . '">' . "\n"
         . ($url !== '' ? '<link rel="canonical" href="' . $e($url) . '">' . "\n" : '')
         . datosEstructuradosHtml();
}

/** JSON-LD (schema.org) del sitio: le dice a buscadores y herramientas de IA qué es ESTOY padel */
function datosEstructuradosHtml(): string
{
    $base = urlBase();
    $datos = [
        '@context' => 'https://schema.org',
        '@graph'   => [
            [
                '@type'       => 'WebSite',
                '@id'         => $base . '#web',
                'url'         => $base,
                'name'        => MARCA,
                'inLanguage'  => 'es-AR',
                'description' => OG_DESC,
                'publisher'   => ['@id' => $base . '#org'],
            ],
            [
                '@type' => 'Organization',
                '@id'   => $base . '#org',
                'name'  => MARCA,
                'url'   => $base,
                'logo'  => $base . 'icon-192.png',
                'areaServed' => ['@type' => 'Country', 'name' => 'Argentina'],
            ],
        ],
    ];
    $json = json_encode($datos, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    return '<script type="application/ld+json">' . $json . '</script>' . "\n";
}
const OG_DESC = '¿Querés jugar hoy o mañana? ¿A tu club le falta gente? Publicás, te encuentran y te escriben por WhatsApp. Gratis y sin registrarte.';

/** Foto de fondo del bloque superior (la del hero que se sube en el panel), como variable CSS --foto */
function fotoHeaderCss(): string
{
    $f = defined('HERO_IMG') ? (string) HERO_IMG : '';
    if ($f === '' || !preg_match('#^(https?://)?[A-Za-z0-9/_.:-]+$#', $f)) return '';
    return '<style>:root{--foto:url("' . $f . '")}</style>';
}

/** Etiqueta de Google (GTM-5XLZ9KJW). Va justo después de <head>. Solo en estoypadel.com.ar: en local y en el túnel no se carga, así no ensucia las estadísticas. */
function etiquetaGoogle(): string
{
    $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($host !== 'estoypadel.com.ar' && !str_ends_with($host, '.estoypadel.com.ar')) return '';
    return <<<'HTML'
<script async src="https://www.googletagmanager.com/gtm.js?id=GTM-5XLZ9KJW"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
</script>

HTML;
}

/** Link absoluto de la carpeta del sitio (para la vista previa de WhatsApp y los links para compartir) */
function urlBase(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || str_contains((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https');
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    if (!preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host)) $host = 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/';
}

/** Carpeta del sitio relativa al dominio, para <base href> (las páginas se sirven también como /p/... y /club/...) */
function rutaBase(): string
{
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $dir . '/';
}

/** "6766-sab-2030-club-sur": el número manda, el resto es para que el link se entienda */
function partidoSlug(array $p): string
{
    $t   = strtotime($p['fecha_juego']);
    $dia = DIAS_CORTOS[(int) date('w', $t)];
    $club = slugCiudad((string) ($p['club_nombre'] ?? $p['club_texto'] ?? '')) ?: 'partido';
    return $p['id'] . '-' . $dia . '-' . str_replace(':', '', $p['hora']) . '-' . substr($club, 0, 30);
}

function partidoLink(array $p): string { return 'p/' . partidoSlug($p); }

/** "Sábado 5 de diciembre" */
function fechaLarga(string $fecha): string
{
    $t = strtotime($fecha);
    return DIAS_LARGOS[(int) date('w', $t)] . ' ' . (int) date('j', $t) . ' de ' . MESES[(int) date('n', $t) - 1];
}

/** hoy | manana | otro, según la fecha del partido */
function diaRelativo(string $fecha): string
{
    return match ($fecha) {
        date('Y-m-d') => 'hoy',
        date('Y-m-d', strtotime('+1 day')) => 'manana',
        default => 'otro',
    };
}

function horaFin(string $fecha, string $hora): string
{
    return (new DateTimeImmutable("$fecha $hora:00"))->modify('+' . DURACION_PARTIDO_MIN . ' minutes')->format('H:i');
}

/** SELECT común: partido + club + ciudad + cuántos se sumaron */
const PARTIDO_SELECT = "
    SELECT p.*, cl.nombre AS club_nombre, cl.slug AS club_slug, cl.logo AS club_logo,
           ci.slug AS ciudad_slug, ci.nombre AS ciudad_nombre, COALESCE(ci.demo, 0) AS ciudad_demo,
           (SELECT COUNT(*) FROM postulaciones po WHERE po.partido_id = p.id AND po.estado IN ('pendiente', 'confirmado')) AS sumados,
           (SELECT COUNT(*) FROM postulaciones po WHERE po.partido_id = p.id AND po.estado = 'confirmado') AS confirmados
    FROM partidos p
    LEFT JOIN clubes cl ON cl.id = p.club_id
    LEFT JOIN ciudades ci ON ci.id = p.ciudad_id";

function buscarPartido(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare(PARTIDO_SELECT . " WHERE p.id = :id AND p.expira_en >= :ahora");
    $q->execute([':id' => $id, ':ahora' => date('Y-m-d H:i:s')]);
    return $q->fetch() ?: null;
}

/** Datos que se pueden mostrar a cualquiera (nunca WhatsApp, PIN ni tokens) */
/** Logo de un club, solo si es un archivo subido desde el panel */
function logoClub(?string $logo): string
{
    return preg_match('#^uploads/club-[a-f0-9]{16}\.(jpg|png|webp|gif)$#', (string) $logo) && is_file(__DIR__ . '/' . $logo) ? (string) $logo : '';
}

/** Logo del club o, si no tiene, sus iniciales (para páginas PHP) */
function logoClubHtml(string $nombre, ?string $logo, string $clase = 'clogo'): string
{
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    if (($l = logoClub($logo)) !== '') return '<span class="' . $clase . '"><img src="' . $e($l) . '" alt="Logo de ' . $e($nombre) . '"></span>';
    $ini = mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($nombre)) ?: [], 0, 2))));
    return '<span class="' . $clase . ' ini" aria-hidden="true">' . $e($ini) . '</span>';
}

function partidoPublico(array $p): array
{
    global $categorias, $tipos;
    $club = $p['club_nombre'] ?? $p['club_texto'] ?? '';
    return [
        'id'         => (int) $p['id'],
        'link'       => partidoLink($p),
        'club'       => $club,
        'club_slug'  => $p['club_slug'] ?? null,
        'club_logo'  => logoClub($p['club_logo'] ?? null),
        'cancha'     => $p['cancha'] ?: null,
        'verificado' => (bool) $p['verificado'],
        'fecha'      => $p['fecha_juego'],
        'fecha_txt'  => fechaLarga($p['fecha_juego']),
        'dia'        => diaRelativo($p['fecha_juego']),
        'hora'       => $p['hora'],
        'fin'        => horaFin($p['fecha_juego'], $p['hora']),
        'formato'    => $p['formato'] ?? 'partido',
        'formato_txt'=> FORMATOS[$p['formato'] ?? 'partido'] ?? 'Partido',
        'faltan'     => (int) $p['faltan'],
        'faltan_tipo'=> $p['faltan_tipo'] ?? 'jugador',
        'faltan_txt' => faltanTxt((int) $p['faltan'], $p['faltan_tipo'] ?? 'jugador'),
        'faltan_cuantos' => faltanCuantos((int) $p['faltan'], $p['faltan_tipo'] ?? 'jugador'),
        'categoria'  => $p['categoria'],
        'categoria_txt' => $categorias[$p['categoria']] ?? $p['categoria'],
        'tipo'       => $p['tipo'],
        'tipo_txt'   => $tipos[$p['tipo']] ?? $p['tipo'],
        'estado'     => $p['estado'],
        'sumados'    => (int) $p['sumados'],          // esperando + confirmados
        'confirmados'=> (int) ($p['confirmados'] ?? 0),
        'organizador'=> $p['verificado'] ? $club : explode(' ', trim($p['organizador']))[0],
        'ciudad'     => $p['ciudad_slug'] ?? null,
    ];
}

/** Partidos abiertos de una ciudad (y opcionalmente de un club) para una fecha */
function partidosAbiertos(PDO $pdo, int $ciudadId, ?string $fecha = null, ?int $clubId = null, int $limite = 100): array
{
    $sql = PARTIDO_SELECT . " WHERE p.ciudad_id = :c AND p.estado = 'abierto' AND p.expira_en >= :ahora
             AND (p.fecha_juego > :hoy OR p.hora > :hora)";
    $par = [':c' => $ciudadId, ':ahora' => date('Y-m-d H:i:s'), ':hoy' => date('Y-m-d'), ':hora' => date('H:i')];
    if ($fecha !== null) { $sql .= " AND p.fecha_juego = :f"; $par[':f'] = $fecha; }
    if ($clubId !== null) { $sql .= " AND p.club_id = :cl"; $par[':cl'] = $clubId; }
    $sql .= " ORDER BY p.fecha_juego, p.hora, p.id LIMIT " . max(1, min(200, $limite));
    $q = $pdo->prepare($sql);
    $q->execute($par);
    return array_map('partidoPublico', $q->fetchAll());
}

/** Clubes activos de una ciudad */
function clubesDeCiudad(PDO $pdo, int $ciudadId): array
{
    $q = $pdo->prepare("SELECT id, slug, nombre, direccion FROM clubes WHERE ciudad_id = :c AND activo = 1 ORDER BY orden, nombre");
    $q->execute([':c' => $ciudadId]);
    return $q->fetchAll();
}

function clubPorSlug(PDO $pdo, string $slug): ?array
{
    $q = $pdo->prepare("SELECT cl.*, ci.slug AS ciudad_slug, ci.nombre AS ciudad_nombre, COALESCE(ci.demo, 0) AS ciudad_demo
                        FROM clubes cl JOIN ciudades ci ON ci.id = cl.ciudad_id
                        WHERE cl.slug = :s AND cl.activo = 1 AND ci.activa = 1");
    $q->execute([':s' => $slug]);
    return $q->fetch() ?: null;
}

/** Club activo por id */
function clubPorId(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare("SELECT * FROM clubes WHERE id = :id AND activo = 1");
    $q->execute([':id' => $id]);
    return $q->fetch() ?: null;
}

/**
 * Quién gestiona partidos en este navegador: el administrador (admin.php) o un club logueado (clubes.php).
 * Solo abre la sesión si el navegador ya trae la cookie, así los jugadores no reciben ninguna.
 */
function sesionGestion(): array
{
    static $leida = null;
    // Si la página ya abrió su propia sesión (admin.php, clubes.php) se lee en vivo; si no, se lee una sola vez
    $leer = fn() => ['admin' => !empty($_SESSION['admin']), 'club_id' => (int) ($_SESSION['club_id'] ?? 0),
                     'acceso_id' => (int) ($_SESSION['acceso_id'] ?? 0), 'pv' => (string) ($_SESSION['pv'] ?? ''),
                     'csrf' => (string) ($_SESSION['csrf'] ?? '')];
    if (session_status() === PHP_SESSION_ACTIVE) return $leer();
    if ($leida !== null) return $leida;
    if (isset($_COOKIE[session_name()]) && !headers_sent()) {
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])]);
        session_start(['read_and_close' => true]);
    }
    return $leida = $leer();
}

/** Huella de la contraseña de un acceso: si se cambia la contraseña, las sesiones abiertas con la anterior se cierran */
function huellaAcceso(string $passHash): string { return substr(hash('sha256', 'pv:' . $passHash), 0, 20); }

/**
 * El acceso de club con el que entró este navegador, ya validado: acceso activo, del mismo club, club y ciudad
 * activos y misma contraseña que cuando entró. Devuelve el acceso + datos del club, o null.
 */
function accesoSesion(PDO $pdo): ?array
{
    static $cache = [];
    $s = sesionGestion();
    if ($s['acceso_id'] <= 0 || $s['club_id'] <= 0 || $s['pv'] === '') return null;
    $k = $s['acceso_id'] . ':' . $s['club_id'] . ':' . $s['pv'];
    if (array_key_exists($k, $cache)) return $cache[$k];
    $q = $pdo->prepare("SELECT cl.*, a.id AS acceso_id, a.usuario, a.responsable, a.pass_hash AS acceso_hash,
                               ci.slug AS ciudad_slug, ci.nombre AS ciudad_nombre, COALESCE(ci.demo, 0) AS ciudad_demo
                        FROM club_accesos a JOIN clubes cl ON cl.id = a.club_id JOIN ciudades ci ON ci.id = cl.ciudad_id
                        WHERE a.id = :a AND a.club_id = :c AND a.activo = 1 AND cl.activo = 1 AND ci.activa = 1");
    $q->execute([':a' => $s['acceso_id'], ':c' => $s['club_id']]);
    $r = $q->fetch() ?: null;
    if ($r && !hash_equals(huellaAcceso((string) $r['acceso_hash']), $s['pv'])) $r = null;
    if ($r) unset($r['acceso_hash'], $r['pass_hash']);
    return $cache[$k] = $r;
}

/** Id del club logueado (0 si no hay un acceso válido) */
function clubSesionId(): int { $a = accesoSesion(getDB()); return $a ? (int) $a['id'] : 0; }

// ---- Contraseñas de los accesos, cifradas para que el administrador las pueda volver a ver
/** Llave AES de 32 bytes en data/accesos.key (la carpeta data no se sirve por HTTP). Se crea sola. */
function llaveAccesos(): ?string
{
    static $llave = null;
    if ($llave !== null) return $llave ?: null;
    $f = __DIR__ . '/data/accesos.key';
    if (is_file($f) && strlen($b = (string) file_get_contents($f)) === 32) return $llave = $b;
    if (!function_exists('random_bytes') || !is_dir(__DIR__ . '/data')) { $llave = ''; return null; }
    $b = random_bytes(32);
    if (@file_put_contents($f, $b, LOCK_EX) !== 32) { $llave = ''; return null; }
    @chmod($f, 0600);
    return $llave = $b;
}
function cifrarClave(string $pass): ?string
{
    $k = llaveAccesos();
    if ($k === null || !function_exists('openssl_encrypt')) return null;
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($pass, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag);
    return $ct === false ? null : base64_encode($iv . $tag . $ct);
}
function descifrarClave(?string $cifrada): ?string
{
    $k = llaveAccesos();
    if ($cifrada === null || $cifrada === '' || $k === null || !function_exists('openssl_decrypt')) return null;
    $b = base64_decode($cifrada, true);
    if ($b === false || strlen($b) < 29) return null;
    $r = openssl_decrypt(substr($b, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
    return $r === false ? null : $r;
}
function csrfOk(array $body): bool { $c = sesionGestion()['csrf']; return $c !== '' && hash_equals($c, (string) ($body['csrf'] ?? '')); }
/**
 * Barra de pestañas estilo app (tablero, partido, club y clubes).
 * $tablero: link al tablero de la ciudad ('' dentro del propio tablero); $activa: pestaña marcada.
 * Fuera del tablero, cada pestaña abre el tablero en esa sección (#inicio, #ptds, #jugar, #jugadores).
 * "Ayuda" va siempre a como-funciona.php.
 */
function tabbarHtml(string $tablero = '', string $activa = ''): string
{
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $ico = [
        'inicio'    => '<path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z" stroke-linejoin="round"/>',
        'ptds'      => '<circle cx="12" cy="12" r="10"/><path d="M2 12A10 10 0 0 0 12 2"/><path d="M22 12a10 10 0 0 0-10 10"/>',   // tennis-ball de Lucide (ISC)
        'jugadores' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-4 3-6 6.5-6s5.9 2 6.5 6"/><circle cx="17" cy="9" r="2.6"/><path d="M16.5 14c2.8 0 4.6 1.8 5 5"/>',
        'ayuda'     => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.3a2.6 2.6 0 0 1 5 .9c0 1.8-2.5 2.3-2.5 3.8M12 17.2h.01" stroke-linecap="round"/>',
    ];
    $tab = fn(string $k, string $t) => '<a href="' . $e($k === 'ayuda' ? 'como-funciona.php' : $tablero . '#' . $k) . '" data-tab="' . $k . '"' . ($activa === $k ? ' class="on" aria-current="page"' : '') . '>'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">' . $ico[$k] . '</svg><span class="tab-t">' . $t . '</span></a>';
    // En el celu: íconos solos (el texto queda para lectores de pantalla) y "Quiero jugar" como pelota de pádel verde lima.
    // Con sesión de club no va: un club no se publica como jugador.
    $esClub = clubSesionId() > 0;
    $jugar = $esClub ? ''
        : '<a href="' . $e($tablero . '#jugar') . '" data-tab="jugar" class="tab-cta" aria-label="Quiero jugar"><span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><b>Quiero jugar</b></span></a>';
    return '<nav class="tabbar' . ($esClub ? ' sin-cta' : '') . '" id="tabbar" aria-label="Secciones">' . $tab('inicio', 'Inicio') . $tab('ptds', 'Partidos')
        . $jugar . $tab('jugadores', 'Jugadores') . $tab('ayuda', 'Ayuda') . '</nav>';
}
/**
 * Indicador de rol para el encabezado, en texto (para saber rápido cómo estás navegando):
 * "Admin", "Club · <nombre>" y "Jugador · <nombre>". Si no hay ninguno, "Acceso Club".
 * El jugador no tiene cuenta: su etiqueta sale oculta y la completa rolJugadorJs() con los datos guardados en el celular.
 */
function rolHtml(PDO $pdo): string
{
    $s = sesionGestion(); $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); $h = '';
    if ($s['admin']) $h .= '<a class="rol rol-admin" href="admin.php" title="Estás como administrador. Ir al panel"><i></i><span>Admin</span></a>';
    if ($c = accesoSesion($pdo)) $h .= '<a class="rol rol-club" href="clubes.php" title="' . $e('Estás como club: ' . $c['nombre'] . '. Ir al panel del club') . '"><i></i><b>Club</b><span>· ' . $e($c['nombre']) . '</span></a>';
    $gestion = $h !== '';
    // Con cuenta abierta, la etiqueta de jugador lleva a "Mi cuenta"
    $cuenta = (CUENTAS_ACTIVAS || $s['admin']) && usuarioSesion();
    $h .= $cuenta
        ? '<a class="rol rol-jug" href="cuenta.php" title="Tu cuenta" data-cuenta hidden><i></i><b>Jugador</b><span data-n></span></a>'
        : '<a class="rol rol-jug" href="index.php#tus" title="Estás como jugador. Ver tus partidos" hidden><i></i><b>Jugador</b><span data-n></span></a>';
    if (!$gestion) $h .= '<a class="rol rol-acc" href="clubes.php" title="Para clubes: entrá para publicar partidos"><span>Acceso Club</span></a>';
    return $h;
}

/**
 * Completa "Jugador · <nombre>" (etiqueta del encabezado y fila del menú ☰) con el perfil guardado en este celular (pd_yo)
 * y oculta "Acceso Club". Se incluye una vez por página, después del encabezado y del menú. window.pintarRolJug() repinta.
 * En el menú ([data-full]) va el nombre completo; en la etiqueta, solo el primero.
 */
function rolJugadorJs(): string
{
    // Con cuenta abierta, primero se copian sus datos a pd_yo (cuentaPerfilJs)
    return cuentaPerfilJs() . "<script>window.pintarRolJug=()=>{let y={};try{y=JSON.parse(localStorage.getItem('pd_yo')||'{}')||{}}catch{}"
        . "const n=String(y.n||'').trim();document.querySelectorAll('.rol-jug').forEach(a=>{a.hidden=!n;"
        . "a.querySelector('[data-n]').textContent=n?'· '+(a.hasAttribute('data-full')?n:n.split(/\\s+/)[0]):'';"
        . "if(!a.hasAttribute('data-cuenta'))a.title=n?'Estás como jugador: '+n+'. Ver tus partidos':''});document.querySelectorAll('.rol-acc').forEach(a=>a.hidden=!!n);document.querySelectorAll('[data-olvidar]').forEach(a=>a.hidden=!n)};pintarRolJug();</script>";
}

/** Botón ☰ del encabezado (celular y escritorio; abre menuMovilHtml) */
function menuBtnHtml(): string
{
    return '<button type="button" class="menu-btn" data-menu aria-haspopup="dialog" aria-controls="menuMovil" aria-label="Abrir menú">'
        . '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>';
}

/**
 * Menú ☰ (celular y escritorio). En pantallas chicas reemplaza las etiquetas de rol y ciudad del encabezado, que no entran.
 * Muestra la ciudad completa (aunque sea larga), cómo estás navegando (Admin / Club / Jugador / Soy club), extras de la página
 * y "Salir": de admin, de club, de la cuenta o, para el jugador sin cuenta, borrar sus datos de este celular.
 * Se incluye una vez por página, antes de rolJugadorJs(). $extra: filas ya escapadas (<a class="mm-i">…</a>).
 * Lee la sesión que ya leyó rolHtml() al principio de la página (queda guardada), así que se puede llamar al final.
 */
function menuMovilHtml(PDO $pdo, ?string $ciudad, string $extra = ''): string
{
    $s = sesionGestion(); $c = accesoSesion($pdo); $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $fila = fn(string $cls, string $href, string $tit, string $sub, string $attr = '') =>
        '<a class="mm-i ' . $cls . '" href="' . $href . '"' . $attr . '><i></i><span class="mm-tx"><b>' . $tit . '</b><small>' . $sub . '</small></span></a>';
    $pin = '<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a7 7 0 0 0-7 7c0 5.2 7 13 7 13s7-7.8 7-13a7 7 0 0 0-7-7zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5z"/></svg>';
    $h = '<dialog class="mm" id="menuMovil" aria-label="Menú"><div class="mm-top"><span>Menú</span>'
        . '<button type="button" class="mm-x" data-menu-cerrar aria-label="Cerrar menú"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div>'
        . '<p class="mm-k">Tu ciudad</p>'
        . '<a class="mm-i mm-city" href="index.php?elegir=1">' . $pin . '<span class="mm-tx"><b>' . ($ciudad !== null && $ciudad !== '' ? $e($ciudad) : 'Elegí tu ciudad') . '</b></span><em>Cambiar</em></a>'
        . '<p class="mm-k">Estás como</p>';
    if ($s['admin']) $h .= $fila('rol-admin', 'admin.php', 'Admin', 'Ir al panel de administración');
    if ($c) $h .= $fila('rol-club', 'clubes.php', 'Club · ' . $e($c['nombre']), 'Ir al panel del club');
    $h .= $fila('rol-jug', 'index.php#tus', 'Jugador <span data-n></span>', 'Ver tus partidos', ' data-full hidden');
    // Sin sesión ni perfil de jugador: visitante (se oculta cuando aparece "Jugador")
    if (!$s['admin'] && !$c) $h .= $fila('rol-acc', 'index.php', 'Visitante', 'Ir al tablero. Cuando publiques o te sumes a un partido, figurás como jugador');
    // Cuenta del jugador (opcional). Con el interruptor apagado solo la ve el admin, para probar.
    $hayCuentas = CUENTAS_ACTIVAS || $s['admin'];
    $u = $hayCuentas ? usuarioSesion() : null;
    if ($hayCuentas && !$c) $h .= '<p class="mm-k">Tu cuenta</p>' . ($u
        ? $fila('mm-cuenta', 'cuenta.php', 'Mi cuenta', 'Tus datos, contraseña y sesión')
        : $fila('mm-cuenta', 'cuenta.php', 'Entrar o crear cuenta', 'Opcional: tus datos se completan solos en cualquier celular'));
    if (!$c) $h .= '<p class="mm-k">¿Sos un club?</p>' . $fila('mm-club', 'clubes.php', 'Entrar como club', 'Publicá partidos a los que les falta gente');
    $h .= '<p class="mm-k">Ayuda</p>' . $fila('mm-ayuda', 'como-funciona.php', '¿Cómo funciona?', 'Jugadores, clubes y preguntas frecuentes');
    $h .= $extra;
    // Salir: el de admin cierra toda la sesión (también la de club); el de club, solo la del club.
    // El jugador sin cuenta no tiene sesión: su "Salir" borra sus datos de este celular (pd_yo). Va oculto y lo muestra
    // pintarRolJug() cuando hay perfil guardado; si no hay ninguna otra sesión, el título "Tu sesión" se oculta con él.
    $hay = $s['admin'] || $c || $u;
    $h .= '<p class="mm-k"' . ($hay ? '' : ' data-olvidar hidden') . '>Tu sesión</p>';
    if ($s['admin'] || $c) $h .= $s['admin']
        ? $fila('mm-salir', 'admin.php?salir=1', 'Salir', $c ? 'Cerrar la sesión de admin y de club en este dispositivo' : 'Cerrar la sesión de admin en este dispositivo')
        : $fila('mm-salir', 'clubes.php?salir=1', 'Salir', 'Cerrar la sesión del club en este dispositivo');
    if ($u) $h .= $fila('mm-salir', 'cuenta.php?a=salir&amp;c=' . $e(cuentaCsrf()), 'Salir de mi cuenta', 'Cerrar tu cuenta de jugador en este celular');
    else $h .= $fila('mm-salir', 'index.php', $hay ? 'Salir como jugador' : 'Salir', 'Borrar tu nombre y tus datos de este celular', ' data-olvidar hidden');
    return $h . '</dialog>'
        . "<script>{const d=document.getElementById('menuMovil');document.querySelectorAll('[data-menu]').forEach(b=>b.addEventListener('click',()=>d.showModal()));"
        . "d.addEventListener('click',e=>{if(e.target===d||e.target.closest('[data-menu-cerrar]'))d.close()});"
        . "d.querySelector('a[data-olvidar]')?.addEventListener('click',e=>{e.preventDefault();"
        . "if(!confirm('¿Salir? Se borran tu nombre y tus datos de este celular.'))return;"
        . "try{localStorage.removeItem('pd_yo')}catch{}location.href=e.currentTarget.href})}</script>";
}

/**
 * ¿Esta sesión es la del armador? Solo el club que publicó el partido, con su sesión abierta, ve a los que se
 * sumaron y les escribe. Ni el administrador ni el celular desde el que se publicó (si el club salió) lo ven.
 */
function gestionaPartido(array $p): bool { $c = clubSesionId(); return $c > 0 && $c === (int) $p['club_id']; }
function hashToken(string $t): string { return hash('sha256', IP_SALT . 'tok:' . $t); }

/** Bloqueados desde el panel (por celular, conexión o dispositivo) */
function estaBloqueado(PDO $pdo, string $cel, string $ipHash, bool $esLocal, array $dispHashes): bool
{
    $sql = "SELECT COUNT(*) FROM bloqueos WHERE (tipo = 'cel' AND valor = ?) OR (tipo = 'ip' AND valor = ?)";
    $par = [$cel, $esLocal ? '-' : $ipHash];
    if ($dispHashes) {
        $sql .= " OR (tipo = 'disp' AND valor IN (" . implode(',', array_fill(0, count($dispHashes), '?')) . "))";
        array_push($par, ...$dispHashes);
    }
    $q = $pdo->prepare($sql);
    $q->execute($par);
    return (int) $q->fetchColumn() > 0;
}

function conexion(): array
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return [hash('sha256', IP_SALT . $ip), in_array($ip, ['127.0.0.1', '::1'], true)];
}

/** Borra los partidos que ya terminaron (las postulaciones se van con ellos) */
function limpiarPartidosVencidos(PDO $pdo): void
{
    $ahora = date('Y-m-d H:i:s');
    $pdo->prepare("DELETE FROM postulaciones WHERE partido_id IN (SELECT id FROM partidos WHERE expira_en < :a)")->execute([':a' => $ahora]);
    $pdo->prepare("DELETE FROM partidos WHERE expira_en < :a")->execute([':a' => $ahora]);
}

function nombreValido(string $n): bool { return mb_strlen($n) >= 3 && str_contains($n, ' '); }

// ============================================================
//  Confirmación de jugadores (estado de cada postulación)
// ============================================================
function minutosDelDia(string $h): int { $p = explode(':', $h); return (int) $p[0] * 60 + (int) ($p[1] ?? 0); }

/** Personas que hacen falta para cerrar el partido: una pareja son dos */
function necesarios(array $p): int { return (int) $p['faltan'] * (($p['faltan_tipo'] ?? 'jugador') === 'pareja' ? 2 : 1); }

/** Huella del WhatsApp para el historial (no se guarda el número) */
function huellaWa(string $wa): string { return hash('sha256', IP_SALT . 'wa:' . $wa); }

/**
 * Otras anotaciones del mismo WhatsApp en partidos que se pisan con este:
 * mismo día, no vencidos, y que empiezan a menos de DURACION_PARTIDO_MIN de diferencia.
 */
function solapadas(PDO $pdo, string $wa, string $fecha, string $hora, int $excluirPartido, array $estados = ['pendiente', 'confirmado']): array
{
    $in = implode(',', array_fill(0, count($estados), '?'));
    $q = $pdo->prepare("SELECT po.id, po.estado, po.partido_id, pa.hora FROM postulaciones po JOIN partidos pa ON pa.id = po.partido_id
                        WHERE po.whatsapp = ? AND pa.fecha_juego = ? AND pa.id <> ? AND pa.expira_en >= ? AND po.estado IN ($in)");
    $q->execute([$wa, $fecha, $excluirPartido, date('Y-m-d H:i:s'), ...$estados]);
    $base = minutosDelDia($hora);
    return array_values(array_filter($q->fetchAll(), fn($r) => abs(minutosDelDia($r['hora']) - $base) < DURACION_PARTIDO_MIN));
}

function contarConfirmados(PDO $pdo, int $partidoId): int
{
    $q = $pdo->prepare("SELECT COUNT(*) FROM postulaciones WHERE partido_id = :p AND estado = 'confirmado'");
    $q->execute([':p' => $partidoId]);
    return (int) $q->fetchColumn();
}

/**
 * Deshace lo que trajo una confirmación: a los partidos de los que se lo bajó solo, vuelve como pendiente
 * (si siguen abiertos y no empezaron); en los demás queda sin lugar. Y sale del historial.
 */
function soltarConfirmado(PDO $pdo, int $postId): void
{
    $a = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE postulaciones SET estado = 'pendiente', liberado_por = NULL, estado_en = :a
                   WHERE liberado_por = :id AND estado = 'liberado'
                     AND partido_id IN (SELECT id FROM partidos WHERE estado = 'abierto' AND expira_en >= :a AND (fecha_juego || ' ' || hora || ':00') > :a)")
        ->execute([':id' => $postId, ':a' => $a]);
    $pdo->prepare("UPDATE postulaciones SET estado = 'sin_lugar', liberado_por = NULL, estado_en = :a WHERE liberado_por = :id AND estado = 'liberado'")
        ->execute([':id' => $postId, ':a' => $a]);
    $pdo->prepare("DELETE FROM confirmaciones WHERE post_id = :id")->execute([':id' => $postId]);
}

/**
 * Después de cambiar confirmados: si se llegó a los que faltaban, el partido se cierra solo y los que esperaban
 * quedan sin lugar; si se bajó de esa cantidad (deshacer o un confirmado que se bajó), se vuelve a abrir.
 * Si el club lo cerró a mano con menos confirmados, no se reabre por un "No".
 */
function ajustarCupo(PDO $pdo, array $p, int $antes): void
{
    $despues = contarConfirmados($pdo, (int) $p['id']);
    $nec = necesarios($p);
    $q = $pdo->prepare("SELECT estado FROM partidos WHERE id = :id");
    $q->execute([':id' => $p['id']]);
    $estado = (string) $q->fetchColumn();
    $a = date('Y-m-d H:i:s');
    if ($despues >= $nec && $antes < $nec && $estado === 'abierto') {
        $pdo->prepare("UPDATE partidos SET estado = 'completo' WHERE id = :id")->execute([':id' => $p['id']]);
        $pdo->prepare("UPDATE postulaciones SET estado = 'sin_lugar', estado_en = :a WHERE partido_id = :id AND estado = 'pendiente'")->execute([':id' => $p['id'], ':a' => $a]);
    } elseif ($despues < $nec && $antes >= $nec && $estado === 'completo') {
        $pdo->prepare("UPDATE partidos SET estado = 'abierto' WHERE id = :id")->execute([':id' => $p['id']]);
        $pdo->prepare("UPDATE postulaciones SET estado = 'pendiente', estado_en = :a WHERE partido_id = :id AND estado = 'sin_lugar'")->execute([':id' => $p['id'], ':a' => $a]);
    }
}

// ============================================================
//  GET api.php?partidos=1&ciudad=..&dia=hoy|manana[&club=slug]
// ============================================================
function partidosListar(): never
{
    $pdo = getDB();
    $ciudad = resolverCiudad($pdo, (string) ($_GET['ciudad'] ?? ''));
    if (!$ciudad) json_err('Elegí una ciudad.');
    $dia = (string) ($_GET['dia'] ?? 'hoy');
    $fecha = $dia === 'manana' ? date('Y-m-d', strtotime('+1 day')) : date('Y-m-d');
    $clubes = clubesDeCiudad($pdo, (int) $ciudad['id']);
    $clubId = null;
    if (($s = (string) ($_GET['club'] ?? '')) !== '') {
        foreach ($clubes as $c) if ($c['slug'] === $s) $clubId = (int) $c['id'];
        if ($clubId === null) json_ok(['partidos' => [], 'clubes' => []]);
    }
    $todos = partidosAbiertos($pdo, (int) $ciudad['id'], $fecha);
    $porClub = array_count_values(array_filter(array_column($todos, 'club_slug')));
    json_ok([
        'partidos' => $clubId === null ? $todos : array_values(array_filter($todos, fn($p) => $p['club_slug'] === $s)),
        'clubes'   => array_map(fn($c) => ['slug' => $c['slug'], 'nombre' => $c['nombre'], 'partidos' => $porClub[$c['slug']] ?? 0], $clubes),
    ]);
}

// ============================================================
//  POST action=partido_create — Armar un partido
// ============================================================
function partidoCrear(array $body): never
{
    global $categorias, $tipos, $franjas;
    if (!empty($body['website'])) json_err('Spam detectado.', 422);
    $pdo = getDB();

    // ---- Solo clubes logueados (clubes.php), con un acceso válido. El administrador no publica partidos.
    $club = accesoSesion($pdo);
    if (!$club) json_err('Los partidos los publican los clubes. Entrá con el usuario de tu club en "Me falta gente".', 403);
    if (!csrfOk($body)) json_err('Tu sesión venció. Volvé a entrar.', 403);
    $clubId = (int) $club['id'];
    $ciudadId = (int) $club['ciudad_id'];
    $clubTexto = null; $verificado = true;
    $cancha = sanitizeText((string) ($body['cancha'] ?? ''), 30);

    // ---- Día y hora
    $dia = (string) ($body['dia'] ?? '');
    if (!in_array($dia, ['hoy', 'manana'], true)) json_err('Elegí si es hoy o mañana.');
    if ($dia === 'manana' && !PERMITIR_MANANA) json_err('Por ahora solo se puede publicar para hoy.');
    $hora = (string) ($body['hora'] ?? '');
    if (!in_array($hora, $franjas, true)) json_err('Elegí la hora del partido.');
    $fecha = $dia === 'manana' ? date('Y-m-d', strtotime('+1 day')) : date('Y-m-d');
    if ($dia === 'hoy' && $hora <= date('H:i')) json_err('Esa hora ya pasó. Elegí otra.');

    // ---- El partido
    $formato = (string) ($body['formato'] ?? 'partido');
    if (!isset(FORMATOS[$formato])) json_err('Elegí si es un partido o un americanito.');
    $faltanTipo = (string) ($body['faltan_tipo'] ?? 'jugador');
    if (!isset(FALTAN_MAX[$formato][$faltanTipo])) json_err('Elegí si te faltan jugadores o parejas.');
    $faltan = (int) ($body['faltan'] ?? 0);
    $max = FALTAN_MAX[$formato][$faltanTipo];
    if ($faltan < 1 || $faltan > $max) json_err('En un ' . strtolower(FORMATOS[$formato]) . ' pueden faltar de 1 a ' . faltanCuantos($max, $faltanTipo) . '.');
    $categoria = (string) ($body['categoria'] ?? '');
    if (!array_key_exists($categoria, $categorias)) json_err('Elegí el nivel del partido.');
    $tipo = (string) ($body['tipo'] ?? '');
    if (!array_key_exists($tipo, $tipos)) json_err('Elegí Caballeros, Damas o Mixto.');

    // ---- Quién lo arma
    $organizador = sanitizeText((string) ($body['organizador'] ?? ''), 60);
    if ($organizador === '') $organizador = $club['responsable'] !== 'Principal' ? (string) $club['responsable'] : (string) $club['nombre'];
    $wa = celularAR((string) ($body['whatsapp'] ?? ''));
    if ($wa === null) json_err('Tu teléfono no corresponde a un celular de Argentina. Escribí el código de área y el número, sin 0 ni 15. Ej: 351 123 4567.');

    // ---- Límites anti-spam y bloqueos
    [$ipHash, $esLocal] = conexion();
    if (estaBloqueado($pdo, $wa, $ipHash, $esLocal, dispositivoHashes($body))) {
        json_err('No pudimos publicar tu partido. Si creés que es un error, escribile al administrador.', 403);
    }
    $q = $pdo->prepare("SELECT COUNT(*) FROM partidos WHERE club_id = :c AND fecha_juego = :f");
    $q->execute([':c' => $clubId, ':f' => $fecha]);
    if ((int) $q->fetchColumn() >= PARTIDOS_LIMITE_DIA_CLUB) json_err('El club llegó al límite de ' . PARTIDOS_LIMITE_DIA_CLUB . ' partidos para ese día.', 429);

    // ---- Guardar
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO partidos (ciudad_id, club_id, club_texto, cancha, verificado, fecha_juego, hora, formato, faltan_tipo, faltan, categoria, tipo,
                       organizador, whatsapp, pin_hash, token_hash, ip_hash, creado_en, expira_en, acceso_id)
                   VALUES (:ci, :cl, :ct, :ca, :v, :f, :h, :fo, :ft, :fa, :cat, :t, :o, :w, :p, :tk, :ip, :cr, :ex, :ac)")
        ->execute([
            ':ci' => $ciudadId, ':cl' => $clubId, ':ct' => $clubTexto, ':ca' => $cancha !== '' ? $cancha : null, ':v' => $verificado ? 1 : 0,
            ':f' => $fecha, ':h' => $hora, ':fo' => $formato, ':ft' => $faltanTipo, ':fa' => $faltan, ':cat' => $categoria, ':t' => $tipo,
            ':o' => $organizador, ':w' => $wa, ':p' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), ':tk' => hashToken($token),
            ':ip' => $ipHash, ':cr' => date('Y-m-d H:i:s'),
            ':ex' => (new DateTimeImmutable("$fecha $hora:00"))->modify('+' . DURACION_PARTIDO_MIN . ' minutes')->format('Y-m-d H:i:s'),
            ':ac' => (int) $club['acceso_id'],
        ]);
    $p = buscarPartido($pdo, (int) $pdo->lastInsertId());
    $pub = partidoPublico($p);
    json_ok(['partido' => $pub, 'url' => urlBase() . $pub['link']]);
}

// ============================================================
//  POST action=partido_join — Me sumo
// ============================================================
function partidoSumarme(array $body): never
{
    global $categorias, $lados;
    if (!empty($body['website'])) json_err('Spam detectado.', 422);
    $pdo = getDB();
    $p = buscarPartido($pdo, (int) ($body['id'] ?? 0));
    if (!$p) json_err('Este partido ya no está disponible.', 404);
    if ($p['estado'] !== 'abierto') json_err('Este partido ya está completo.', 409);
    if (new DateTimeImmutable() >= new DateTimeImmutable("{$p['fecha_juego']} {$p['hora']}:00")) json_err('Este partido ya empezó.', 409);

    $nombre = sanitizeText((string) ($body['nombre'] ?? ''), 60);
    if (!nombreValido($nombre)) json_err('Escribí tu nombre y apellido.');
    $categoria = (string) ($body['categoria'] ?? '');
    if (!array_key_exists($categoria, $categorias)) json_err('Elegí tu categoría.');
    $lado = (string) ($body['lado'] ?? '');
    if (!array_key_exists($lado, $lados)) json_err('Elegí tu lado.');
    $wa = celularAR((string) ($body['whatsapp'] ?? ''));
    if ($wa === null) json_err('Tu teléfono no corresponde a un celular de Argentina. Escribí el código de área y el número, sin 0 ni 15. Ej: 351 123 4567.');
    if ($wa === $p['whatsapp']) json_err('Este partido lo armaste vos.');
    // El partido ya está armado a una hora fija: quien se suma va a esa hora. No se acepta proponer otra
    // (se ignora cualquier "hora" que llegue, también desde páginas viejas en caché).
    $hora = null;

    // Ciudad demo: se simula que te sumaste, sin guardar tu nombre ni tu WhatsApp
    if ((int) ($p['ciudad_demo'] ?? 0) === 1) json_ok(['token' => bin2hex(random_bytes(16)), 'hora' => $hora, 'demo' => true]);

    [$ipHash, $esLocal] = conexion();
    if (estaBloqueado($pdo, $wa, $ipHash, $esLocal, dispositivoHashes($body))) {
        json_err('No pudimos sumarte. Si creés que es un error, escribile al administrador.', 403);
    }
    $ya = $pdo->prepare("SELECT id, estado FROM postulaciones WHERE partido_id = :p AND whatsapp = :w");
    $ya->execute([':p' => $p['id'], ':w' => $wa]);
    $fila = $ya->fetch() ?: null;
    $existe = $fila ? (int) $fila['id'] : 0;
    // Si el club ya dijo que no, se respeta
    if ($fila && $fila['estado'] === 'descartado') json_err('El club ya eligió a otros jugadores para este partido. Probá con otro.', 409);
    $estado = $fila && $fila['estado'] === 'confirmado' ? 'confirmado' : 'pendiente';

    // Misma hora: hasta SOLAPADOS_MAX anotaciones esperando; si ya te confirmaron en otro, no.
    // Cuando un club te confirma, te bajamos solo de los otros (ver partidoConfirmar).
    $otras = solapadas($pdo, $wa, $p['fecha_juego'], $p['hora'], (int) $p['id']);
    $esperando = count(array_filter($otras, fn($o) => $o['estado'] === 'pendiente'));
    if ($estado !== 'confirmado') {
        if (array_filter($otras, fn($o) => $o['estado'] === 'confirmado')) json_err('Ya estás confirmado en otro partido a esa hora.', 409);
        if ($esperando >= SOLAPADOS_MAX) json_err('Ya estás anotado en ' . SOLAPADOS_MAX . ' partidos a esta hora. Bajate de alguno para sumarte a este.', 409);
    }
    if (!$existe) {
        if ((int) $p['sumados'] >= POSTULACIONES_MAX) json_err('Ya se sumaron muchos jugadores a este partido.', 409);
        if (!$esLocal) {
            $q = $pdo->prepare("SELECT COUNT(*) FROM postulaciones WHERE ip_hash = :i AND creado_en > :desde");
            $q->execute([':i' => $ipHash, ':desde' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
            if ((int) $q->fetchColumn() >= POSTULACIONES_LIMITE_IP) json_err('Te sumaste a muchos partidos hoy. Probá mañana.', 429);
        }
    }

    $token = bin2hex(random_bytes(16));
    if ($existe) {
        // Ya se había sumado (quizás desde otro celular): se actualizan sus datos
        // (si había quedado sin lugar o liberado y el partido sigue abierto, vuelve a esperar)
        $pdo->prepare("UPDATE postulaciones SET nombre = :n, categoria = :c, lado = :l, hora_propuesta = :h, token_hash = :t,
                              estado = :e, liberado_por = CASE WHEN :e = 'pendiente' THEN NULL ELSE liberado_por END,
                              estado_en = CASE WHEN estado <> :e THEN :a ELSE estado_en END WHERE id = :id")
            ->execute([':n' => $nombre, ':c' => $categoria, ':l' => $lado, ':h' => $hora, ':t' => hashToken($token), ':e' => $estado,
                       ':a' => date('Y-m-d H:i:s'), ':id' => $existe]);
    } else {
        $pdo->prepare("INSERT INTO postulaciones (partido_id, nombre, categoria, lado, whatsapp, hora_propuesta, token_hash, ip_hash, creado_en)
                       VALUES (:p, :n, :c, :l, :w, :h, :t, :i, :cr)")
            ->execute([':p' => $p['id'], ':n' => $nombre, ':c' => $categoria, ':l' => $lado, ':w' => $wa, ':h' => $hora,
                       ':t' => hashToken($token), ':i' => $ipHash, ':cr' => date('Y-m-d H:i:s')]);
    }
    // solapados: en cuántos otros partidos que se pisan está esperando (para avisarle que lo bajamos solo)
    json_ok(['token' => $token, 'hora' => $hora, 'estado' => $estado, 'solapados' => $esperando]);
}

// ============================================================
//  Ciudades demo: clubes copiados y partidos de ejemplo
//  Los partidos demo usan WhatsApp 549000000xxxx (igual que los avisos de ejemplo).
// ============================================================
/**
 * Copia los clubes de una ciudad a otra (pensado para llenar una ciudad demo).
 * Copia nombre, dirección, orden y logo (como archivo nuevo: borrar la copia no toca el logo original).
 * No copia usuario ni contraseña. Saltea los que ya existen con el mismo nombre. Devuelve cuántos copió.
 */
function copiarClubes(PDO $pdo, int $origen, int $destino): int
{
    $q = $pdo->prepare("SELECT nombre, direccion, orden, logo, slug FROM clubes WHERE ciudad_id = :c ORDER BY orden, nombre");
    $q->execute([':c' => $origen]);
    $ya = $pdo->prepare("SELECT 1 FROM clubes WHERE ciudad_id = :c AND nombre = :n");
    $libre = $pdo->prepare("SELECT 1 FROM clubes WHERE slug = :s");
    $ins = $pdo->prepare("INSERT INTO clubes (ciudad_id, slug, nombre, direccion, orden, logo) VALUES (:c, :s, :n, :d, :o, :l)");
    $n = 0;
    foreach ($q->fetchAll() as $k) {
        $ya->execute([':c' => $destino, ':n' => $k['nombre']]);
        if ($ya->fetchColumn()) continue;
        $slug = $k['slug'] . '-demo';
        for ($i = 2; ; $i++) { $libre->execute([':s' => $slug]); if (!$libre->fetchColumn()) break; $slug = $k['slug'] . '-demo-' . $i; }
        $logo = null;
        if (logoClub($k['logo']) !== null) {
            $ext = pathinfo((string) $k['logo'], PATHINFO_EXTENSION);
            $nuevo = 'uploads/club-' . bin2hex(random_bytes(8)) . '.' . $ext;
            if (@copy(__DIR__ . '/' . $k['logo'], __DIR__ . '/' . $nuevo)) $logo = $nuevo;
        }
        $ins->execute([':c' => $destino, ':s' => $slug, ':n' => $k['nombre'], ':d' => $k['direccion'], ':o' => (int) $k['orden'], ':l' => $logo]);
        $n++;
    }
    return $n;
}

/** Borra los partidos de ejemplo de una ciudad (y quiénes se sumaron). Devuelve cuántos borró. */
function vaciarPartidosDemo(PDO $pdo, int $ciudadId): int
{
    $pdo->prepare("DELETE FROM postulaciones WHERE partido_id IN (SELECT id FROM partidos WHERE ciudad_id = :c AND whatsapp LIKE '549000000%')")->execute([':c' => $ciudadId]);
    $q = $pdo->prepare("DELETE FROM partidos WHERE ciudad_id = :c AND whatsapp LIKE '549000000%'");
    $q->execute([':c' => $ciudadId]);
    return $q->rowCount();
}

/**
 * Llena cada club activo de una ciudad demo con partidos de ejemplo para hoy y mañana,
 * con algunos jugadores inventados ya sumados. Reemplaza los partidos de ejemplo anteriores.
 * Devuelve ['hoy' => n, 'manana' => n, 'clubes' => n].
 */
function rellenarPartidosDemo(PDO $pdo, int $ciudadId, array $franjas): array
{
    global $categorias, $tipos, $lados;
    vaciarPartidosDemo($pdo, $ciudadId);
    $q = $pdo->prepare("SELECT id, nombre FROM clubes WHERE ciudad_id = :c AND activo = 1");
    $q->execute([':c' => $ciudadId]);
    $clubes = $q->fetchAll();
    $pick  = fn(array $a) => $a[random_int(0, count($a) - 1)];
    $atienden = [null, null, 'Martín', 'Caro', 'Lucas', 'Vale', 'Nico', 'Sofi'];
    $nombres  = ['Diego Pereyra', 'Nico Álvarez', 'Pablo Ríos', 'Rodrigo Paz', 'Gonzalo Vera', 'Bruno Silva', 'Matías Suárez',
                 'Lucía Fernández', 'Sofía Ruiz', 'Ana López', 'Julieta Herrera', 'Camila Núñez', 'Paula Domínguez', 'Belén Castro'];
    $cats = array_keys($categorias); $tps = array_keys($tipos); $lds = array_keys($lados);
    $limite = date('H:i', strtotime('+30 minutes'));
    $dias = ['hoy' => [date('Y-m-d'), array_values(array_filter($franjas, fn($f) => $f > $limite))],
             'manana' => [date('Y-m-d', strtotime('+1 day')), $franjas]];
    if (!PERMITIR_MANANA) unset($dias['manana']);
    $insP = $pdo->prepare("INSERT INTO partidos (ciudad_id, club_id, cancha, verificado, fecha_juego, hora, faltan, categoria, tipo, estado,
                               organizador, whatsapp, pin_hash, token_hash, ip_hash, creado_en, expira_en)
                           VALUES (:ci, :cl, :ca, 1, :f, :h, :fa, :cat, :t, :e, :o, :w, :p, :tk, 'demo', :cr, :ex)");
    $insS = $pdo->prepare("INSERT INTO postulaciones (partido_id, nombre, categoria, lado, whatsapp, hora_propuesta, token_hash, ip_hash, creado_en)
                           VALUES (:p, :n, :c, :l, :w, :h, :t, 'demo', :cr)");
    $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    $num  = random_int(1, 5000); $creados = ['hoy' => 0, 'manana' => 0, 'clubes' => count($clubes)];
    $pdo->beginTransaction();
    foreach ($clubes as $k) {
        foreach ($dias as $dia => [$fecha, $horas]) {
            // Más partidos a la tarde/noche, como en la vida real
            $tarde = array_values(array_filter($horas, fn($h) => $h >= '17:00')) ?: $horas;
            if (!$horas) continue;
            $cant = min(count($horas), $dia === 'hoy' ? random_int(1, 2) : random_int(2, 3));
            $usadas = [];
            for ($i = 0; $i < $cant; $i++) {
                $lista = random_int(0, 9) < 7 ? $tarde : $horas;
                $h = $pick($lista); $vueltas = 0;
                while (in_array($h, $usadas, true) && $vueltas++ < 20) $h = $pick($horas);
                if (in_array($h, $usadas, true)) continue;
                $usadas[] = $h;
                $org = $pick($atienden);
                $insP->execute([
                    ':ci' => $ciudadId, ':cl' => $k['id'], ':ca' => random_int(0, 3) ? 'Cancha ' . random_int(1, 4) : null,
                    ':f' => $fecha, ':h' => $h, ':fa' => random_int(0, 9) < 6 ? 1 : 2, ':cat' => $pick($cats), ':t' => $pick($tps),
                    ':e' => random_int(1, 7) === 1 ? 'completo' : 'abierto', ':o' => $org ?? $k['nombre'],
                    ':w' => sprintf('549000000%04d', $num++ % 10000), ':p' => $hash, ':tk' => hashToken(bin2hex(random_bytes(16))),
                    ':cr' => date('Y-m-d H:i:s'),
                    ':ex' => (new DateTimeImmutable("$fecha $h:00"))->modify('+' . DURACION_PARTIDO_MIN . ' minutes')->format('Y-m-d H:i:s'),
                ]);
                $pid = (int) $pdo->lastInsertId();
                $ya = [];
                for ($s = random_int(0, 3); $s > 0; $s--) {
                    do { $nom = $pick($nombres); } while (in_array($nom, $ya, true));
                    $ya[] = $nom;
                    $insS->execute([':p' => $pid, ':n' => $nom, ':c' => $pick($cats), ':l' => $pick($lds),
                                    ':w' => sprintf('549000000%04d', $num++ % 10000), ':h' => null,
                                    ':t' => hashToken(bin2hex(random_bytes(16))), ':cr' => date('Y-m-d H:i:s')]);
                }
                $creados[$dia]++;
            }
        }
    }
    $pdo->commit();
    return $creados;
}

// ============================================================
//  POST action=partido_unjoin — Bajarme
// ============================================================
function partidoBajarme(array $body): never
{
    $pdo = getDB();
    $t = preg_replace('/[^a-f0-9]/', '', (string) ($body['token'] ?? ''));
    $q = $pdo->prepare("SELECT id, estado, partido_id FROM postulaciones WHERE partido_id = :p AND token_hash = :t");
    $q->execute([':p' => (int) ($body['id'] ?? 0), ':t' => hashToken($t)]);
    $s = $q->fetch();
    if (!$s) json_ok(['bajado' => false]);
    $pdo->beginTransaction();
    $antes = contarConfirmados($pdo, (int) $s['partido_id']);
    if ($s['estado'] === 'confirmado') soltarConfirmado($pdo, (int) $s['id']);
    $pdo->prepare("DELETE FROM postulaciones WHERE id = :id")->execute([':id' => $s['id']]);
    // Si era uno de los confirmados y el partido se había cerrado, se vuelve a abrir
    $p = $pdo->prepare("SELECT * FROM partidos WHERE id = :id");
    $p->execute([':id' => $s['partido_id']]);
    if ($pa = $p->fetch()) ajustarCupo($pdo, $pa, $antes);
    $pdo->commit();
    json_ok(['bajado' => true]);
}

// ============================================================
//  POST action=partido_mis — Estado de mis anotaciones (jugador)
//  Recibe hasta 20 {id, token} guardados en el celular. Solo devuelve el estado de cada uno.
// ============================================================
function partidoMis(array $body): never
{
    $pdo = getDB();
    $items = array_slice(is_array($body['mis'] ?? null) ? $body['mis'] : [], 0, 20);
    $q = $pdo->prepare("SELECT po.estado FROM postulaciones po JOIN partidos pa ON pa.id = po.partido_id
                        WHERE po.partido_id = :p AND po.token_hash = :t AND pa.expira_en >= :a");
    $out = [];
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $id = (int) ($it['id'] ?? 0);
        $t = preg_replace('/[^a-f0-9]/', '', (string) ($it['token'] ?? ''));
        if ($id <= 0 || $t === '') continue;
        $q->execute([':p' => $id, ':t' => hashToken($t), ':a' => date('Y-m-d H:i:s')]);
        $e = $q->fetchColumn();
        $out[(string) $id] = in_array($e, POST_ESTADOS, true) ? $e : 'no_esta';
    }
    json_ok(['estados' => (object) $out]);
}

/** Solo el club que publicó el partido, con su sesión abierta (ver gestionaPartido) */
function autorizarPartido(PDO $pdo, array $body): array
{
    $id = (int) ($body['id'] ?? 0);
    $q = $pdo->prepare("SELECT * FROM partidos WHERE id = :id AND expira_en >= :a");
    $q->execute([':id' => $id, ':a' => date('Y-m-d H:i:s')]);
    $p = $q->fetch();
    if (!$p) json_err('Este partido ya no está disponible.', 404);
    if (gestionaPartido($p) && csrfOk($body)) return [$p, null];
    json_err('Esto lo ve solo el club que publicó el partido. Entrá con el usuario del club.', 403);
}

// ============================================================
//  POST action=partido_panel — Quiénes se sumaron (solo el organizador)
// ============================================================
function partidoPanel(array $body): never
{
    $pdo = getDB();
    [$p, $nuevo] = autorizarPartido($pdo, $body);
    json_ok(datosPanel($pdo, $p) + ['token' => $nuevo]);
}

/**
 * Lo que ve el club en su partido: quiénes se sumaron, con su estado y señales para elegir rápido
 * (nivel comparado con el partido, cuántas veces ya lo confirmaron y en cuántos otros partidos a esa hora está anotado),
 * y jugadores del tablero libres a esa hora.
 */
function datosPanel(PDO $pdo, array $p): array
{
    global $lados, $categorias;
    $pub = partidoPublico(buscarPartido($pdo, (int) $p['id']));
    $orden = array_flip(array_keys($categorias));
    $nivelP = $orden[$p['categoria']] ?? null;

    $q = $pdo->prepare("SELECT id, nombre, categoria, lado, whatsapp, hora_propuesta, estado, creado_en FROM postulaciones WHERE partido_id = :p ORDER BY creado_en");
    $q->execute([':p' => $p['id']]);
    $hist = $pdo->prepare("SELECT COUNT(*) FROM confirmaciones WHERE wa_hash = :w AND post_id <> :id");
    $sumados = [];
    foreach ($q->fetchAll() as $s) {
        $dif = $nivelP !== null && isset($orden[$s['categoria']]) ? $orden[$s['categoria']] - $nivelP : null;
        $hist->execute([':w' => huellaWa($s['whatsapp']), ':id' => $s['id']]);
        $sumados[] = [
            'id' => (int) $s['id'], 'nombre' => $s['nombre'], 'categoria' => $categorias[$s['categoria']] ?? $s['categoria'],
            'lado' => $lados[$s['lado']] ?? $s['lado'], 'whatsapp' => $s['whatsapp'], 'hora' => $s['hora_propuesta'],
            'estado' => in_array($s['estado'], POST_ESTADOS, true) ? $s['estado'] : 'pendiente',
            'nivel_dif' => $dif,                       // 0 = su nivel; +1 = uno arriba; -2 = dos abajo
            'jugados' => (int) $hist->fetchColumn(),   // veces que ya lo confirmaron (cualquier club)
            // en cuántos otros partidos a esta hora está esperando (solo el número, nunca dónde)
            'otros' => $s['estado'] === 'pendiente' ? count(solapadas($pdo, $s['whatsapp'], $p['fecha_juego'], $p['hora'], (int) $p['id'], ['pendiente'])) : 0,
        ];
    }
    // Confirmados primero; después los que esperan, los de nivel más parecido antes; al final los que ya no están en juego
    $peso = ['confirmado' => 0, 'pendiente' => 1, 'descartado' => 2, 'sin_lugar' => 2, 'liberado' => 3];
    usort($sumados, fn($a, $b) => [$peso[$a['estado']], $a['estado'] === 'pendiente' ? abs($a['nivel_dif'] ?? 9) : 0]
                               <=> [$peso[$b['estado']], $b['estado'] === 'pendiente' ? abs($b['nivel_dif'] ?? 9) : 0]);

    // Jugadores del tablero libres a esa hora en la ciudad (los de su nivel primero). Sin WhatsApp:
    // se contactan con el flujo común de "Contactar", que queda registrado y con límite.
    $q = $pdo->prepare("SELECT id, nombre1, categoria1, lado1, franja, COALESCE(franja_hasta, franja) AS hasta
                        FROM disponibilidades
                        WHERE ciudad_id = :c AND fecha_juego = :f AND franja <= :h AND COALESCE(franja_hasta, franja) >= :h
                          AND expira_en >= :a AND modalidad = 'solo'
                          AND whatsapp <> :w AND whatsapp NOT IN (SELECT whatsapp FROM postulaciones WHERE partido_id = :p)
                        ORDER BY (categoria1 = :cat) DESC, creado_en LIMIT 5");
    $q->execute([':c' => $p['ciudad_id'], ':f' => $p['fecha_juego'], ':h' => $p['hora'], ':a' => date('Y-m-d H:i:s'), ':p' => $p['id'], ':w' => $p['whatsapp'], ':cat' => $p['categoria']]);
    $sugeridos = array_map(fn($d) => [
        'id' => (int) $d['id'], 'nombre' => $d['nombre1'], 'categoria' => $categorias[$d['categoria1']] ?? $d['categoria1'],
        'lado' => $lados[$d['lado1']] ?? $d['lado1'], 'desde' => $d['franja'], 'hasta' => $d['hasta'],
    ], $q->fetchAll());

    return ['partido' => $pub, 'sumados' => $sumados, 'sugeridos' => $sugeridos, 'necesarios' => necesarios($p),
            'organizador' => $p['organizador'], 'whatsapp' => substr($p['whatsapp'], 3)];
}

// ============================================================
//  POST action=partido_confirmar — El club confirma, descarta o deshace (solo el club del partido)
//  {id, post, decision: confirmado|descartado|pendiente}
// ============================================================
function partidoConfirmar(array $body): never
{
    $pdo = getDB();
    [$p, $nuevo] = autorizarPartido($pdo, $body);
    $decision = (string) ($body['decision'] ?? '');
    if (!in_array($decision, ['confirmado', 'descartado', 'pendiente'], true)) json_err('Decisión inválida.');
    $q = $pdo->prepare("SELECT * FROM postulaciones WHERE id = :id AND partido_id = :p");
    $q->execute([':id' => (int) ($body['post'] ?? 0), ':p' => $p['id']]);
    $s = $q->fetch();
    if (!$s) json_err('Ese jugador ya no está en la lista: se bajó.', 404);
    if ($s['estado'] === $decision) json_ok(datosPanel($pdo, $p) + ['token' => $nuevo]);

    $a = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    $antes = contarConfirmados($pdo, (int) $p['id']);
    if ($decision === 'confirmado') {
        if ($antes >= necesarios($p)) {
            $pdo->rollBack();
            json_err('Ya confirmaste a todos los que faltaban. Deshacé uno para cambiarlo.', 409);
        }
        // Dos clubes a la vez: el primero que confirma se lo queda
        if (solapadas($pdo, $s['whatsapp'], $p['fecha_juego'], $p['hora'], (int) $p['id'], ['confirmado'])) {
            $pdo->rollBack();
            json_err('Lo confirmó otro club para esa hora. Elegí a otro.', 409);
        }
        $pdo->prepare("UPDATE postulaciones SET estado = 'confirmado', liberado_por = NULL, estado_en = :a WHERE id = :id")->execute([':a' => $a, ':id' => $s['id']]);
        // Lo bajamos solo de los otros partidos que se pisan
        $libera = $pdo->prepare("UPDATE postulaciones SET estado = 'liberado', liberado_por = :por, estado_en = :a WHERE id = :id AND estado = 'pendiente'");
        foreach (solapadas($pdo, $s['whatsapp'], $p['fecha_juego'], $p['hora'], (int) $p['id'], ['pendiente']) as $o) {
            $libera->execute([':por' => $s['id'], ':a' => $a, ':id' => $o['id']]);
        }
        $pdo->prepare("INSERT INTO confirmaciones (post_id, wa_hash, club_id, creado_en) VALUES (:id, :w, :c, :a)")
            ->execute([':id' => $s['id'], ':w' => huellaWa($s['whatsapp']), ':c' => $p['club_id'], ':a' => $a]);
    } else {
        if ($s['estado'] === 'confirmado') soltarConfirmado($pdo, (int) $s['id']);
        $pdo->prepare("UPDATE postulaciones SET estado = :e, liberado_por = NULL, estado_en = :a WHERE id = :id")->execute([':e' => $decision, ':a' => $a, ':id' => $s['id']]);
    }
    ajustarCupo($pdo, $p, $antes);
    $pdo->commit();
    json_ok(datosPanel($pdo, $p) + ['token' => $nuevo]);
}

// ============================================================
//  POST action=partido_estado — Completo / volver a abrir
// ============================================================
function partidoEstado(array $body): never
{
    $pdo = getDB();
    [$p, $nuevo] = autorizarPartido($pdo, $body);
    $estado = (string) ($body['estado'] ?? '');
    if (!in_array($estado, ['abierto', 'completo'], true)) json_err('Estado inválido.');
    $pdo->beginTransaction();
    $pdo->prepare("UPDATE partidos SET estado = :e WHERE id = :id")->execute([':e' => $estado, ':id' => $p['id']]);
    // Al cerrarlo, los que esperaban quedan sin lugar; al reabrirlo, vuelven a esperar
    [$de, $a] = $estado === 'completo' ? ['pendiente', 'sin_lugar'] : ['sin_lugar', 'pendiente'];
    $pdo->prepare("UPDATE postulaciones SET estado = :a, estado_en = :t WHERE partido_id = :id AND estado = :de")
        ->execute([':a' => $a, ':t' => date('Y-m-d H:i:s'), ':id' => $p['id'], ':de' => $de]);
    $pdo->commit();
    json_ok(['estado' => $estado, 'token' => $nuevo]);
}

// ============================================================
//  POST action=partido_delete — Dar de baja el partido
// ============================================================
function partidoBorrar(array $body): never
{
    $pdo = getDB();
    [$p] = autorizarPartido($pdo, $body);
    $pdo->beginTransaction();
    // A los confirmados acá, se les devuelven los otros partidos de los que los habíamos bajado
    $q = $pdo->prepare("SELECT id FROM postulaciones WHERE partido_id = :id AND estado = 'confirmado'");
    $q->execute([':id' => $p['id']]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $postId) soltarConfirmado($pdo, (int) $postId);
    $pdo->prepare("DELETE FROM postulaciones WHERE partido_id = :id")->execute([':id' => $p['id']]);
    $pdo->prepare("DELETE FROM partidos WHERE id = :id")->execute([':id' => $p['id']]);
    $pdo->commit();
    json_ok(['borrado' => (int) $p['id']]);
}
