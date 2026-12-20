<?php
declare(strict_types=1);

// ============================================================
//  admin.php — Panel de administración de ESTOY padel
//  Ajustes, logo, banners de auspiciantes y moderación de avisos.
//  La primera vez que se abre pide crear la contraseña.
// ============================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib-partidos.php';

session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');   // el panel muestra contraseñas de los clubes: que el navegador no lo guarde

$pdo = getDB();
// Si en el servidor quedó un db.php anterior, igual se crea la columna que ata el límite de contactos a un acceso de club
if (!in_array('acceso_id', array_column($pdo->query("PRAGMA table_info(accesos_especiales)")->fetchAll(), 'name'), true)) {
    $pdo->exec("ALTER TABLE accesos_especiales ADD COLUMN acceso_id INTEGER");
}
const UPLOAD_DIR = __DIR__ . '/uploads';
const MAX_BYTES  = 1024 * 1024; // 1 MB por imagen

// ---- Helpers -----------------------------------------------
function h(?string $v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
/** Controles de ajuste de imagen (vista previa + encaje, posición, tamaño y fondo) */
function controlesImagen(array $b, string $ubic): string
{
    $fit = ($b['ajuste'] ?? 'contain') === 'cover' ? 'cover' : 'contain';
    $pos = in_array($b['posicion'] ?? '', ['left', 'center', 'right'], true) ? $b['posicion'] : 'center';
    $esc = max(40, min(200, (int) ($b['escala'] ?? 100)));
    $fon = in_array($b['fondo'] ?? '', ['oscuro', 'claro', 'ninguno'], true) ? $b['fondo'] : 'oscuro';
    $chips = function (string $name, array $ops, string $actual): string {
        $html = '<div class="aj-f" role="radiogroup">';
        foreach ($ops as $k => $v) {
            $html .= '<label><input type="radio" name="' . $name . '" value="' . $k . '"' . ($k === $actual ? ' checked' : '') . '>' . $v . '</label>';
        }
        return $html . '</div>';
    };
    $img = !empty($b['imagen']) ? '<img src="' . h($b['imagen']) . '" alt="">' : '<img alt="" hidden>';
    return '<div class="ajx">'
        . '<div class="pv-wrap"><span class="pv ' . h($ubic) . ' ' . $fon . '">' . $img . '<i class="pv-vacio">Vista previa</i></span><small class="pv-lab">Así se ve en el sitio</small></div>'
        . '<div class="aj-ctrls">'
        . '<div class="aj-g"><span>Encaje</span>' . $chips('ajuste', ['contain' => 'Ajustar', 'cover' => 'Llenar'], $fit) . '</div>'
        . '<div class="aj-g"><span>Posición</span>' . $chips('posicion', ['left' => '◧ Izq.', 'center' => '▣ Centro', 'right' => '◨ Der.'], $pos) . '</div>'
        . '<div class="aj-g"><span>Tamaño <output>' . $esc . '%</output></span><input type="range" name="escala" min="40" max="200" step="5" value="' . $esc . '"></div>'
        . '<div class="aj-g"><span>Fondo</span>' . $chips('fondo', ['oscuro' => 'Oscuro', 'claro' => 'Blanco', 'ninguno' => 'Sin fondo'], $fon) . '</div>'
        . '</div></div>';
}
/** Lee y valida los ajustes de imagen del formulario */
function leerAjustesImagen(): array
{
    return [
        ':e'  => max(40, min(200, (int) ($_POST['escala'] ?? 100))),
        ':f'  => in_array($_POST['fondo'] ?? '', ['oscuro', 'claro', 'ninguno'], true) ? $_POST['fondo'] : 'oscuro',
        ':aj' => ($_POST['ajuste'] ?? '') === 'cover' ? 'cover' : 'contain',
        ':po' => in_array($_POST['posicion'] ?? '', ['left', 'center', 'right'], true) ? $_POST['posicion'] : 'center',
    ];
}
/** Logo de la app en el panel: el subido en "Logo" o el original (pelotita + ESTOY padel) */
function marcaAdmin(PDO $pdo): string
{
    $logo = (string) ($pdo->query("SELECT valor FROM ajustes WHERE clave = 'logo'")->fetchColumn() ?: '');
    if ($logo !== '') {
        return '<img class="brand-img" src="' . h($logo) . '" alt="ESTOY padel">';
    }
    return '<span class="brand-txt"><svg width="28" height="28" viewBox="0 0 42 42" aria-hidden="true"><defs><linearGradient id="lg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffc107"/><stop offset="1" stop-color="#ffb300"/></linearGradient></defs><circle cx="21" cy="21" r="19" fill="url(#lg)"/><path d="M7 13c8 4 8 12 0 16M35 13c-8 4-8 12 0 16" stroke="#fff" stroke-width="2.4" fill="none" stroke-linecap="round"/></svg>ESTOY <b>padel<sup>®</sup></b></span>';
}

function leerAjuste(PDO $pdo, string $k, string $def = ''): string
{
    $q = $pdo->prepare("SELECT valor FROM ajustes WHERE clave = :k");
    $q->execute([':k' => $k]);
    $v = $q->fetchColumn();
    return ($v === false || $v === null || $v === '') ? $def : (string) $v;
}

function guardarAjuste(PDO $pdo, string $k, string $v): void
{
    $pdo->prepare("INSERT INTO ajustes (clave, valor) VALUES (:k, :v)
                   ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor")
        ->execute([':k' => $k, ':v' => $v]);
}

/** Contraseña fácil de dictar para un club: xxxx-xxxx-xxxx sin letras ni números que se confunden */
function passClub(): string
{
    $abc = 'abcdefghjkmnpqrstuvwxyz23456789';
    $p = '';
    for ($i = 0; $i < 12; $i++) $p .= ($i && $i % 4 === 0 ? '-' : '') . $abc[random_int(0, strlen($abc) - 1)];
    return $p;
}

/** Usuario de un acceso de club: minúsculas, números y guiones, 3 a 40 caracteres */
function usuarioAcceso(string $v): string
{
    $u = trim(preg_replace('/-+/', '-', preg_replace('/[^a-z0-9-]/', '', strtolower(trim($v)))), '-');
    if (strlen($u) < 3 || strlen($u) > 40) throw new RuntimeException('El usuario tiene que tener entre 3 y 40 letras, números o guiones (sin espacios ni acentos).');
    return $u;
}
function usuarioLibre(PDO $pdo, string $u, int $menosId = 0): bool
{
    $q = $pdo->prepare("SELECT COUNT(*) FROM club_accesos WHERE usuario = :u AND id <> :id");
    $q->execute([':u' => $u, ':id' => $menosId]);
    return !(int) $q->fetchColumn();
}
/** Contraseña escrita a mano (8 a 72 caracteres) o, si viene vacía y $generar, una nueva al azar */
function passAcceso(string $v, bool $generar): ?string
{
    $v = trim($v);
    if ($v === '') return $generar ? passClub() : null;
    if (strlen($v) < 8 || strlen($v) > 72) throw new RuntimeException('La contraseña tiene que tener entre 8 y 72 caracteres.');
    return $v;
}
function responsableAcceso(string $v): string
{
    $r = mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($v))), 0, 40);
    if ($r === '') throw new RuntimeException('Poné quién es el responsable de este acceso (ej: Martín, Turno tarde).');
    return $r;
}
/** Club del acceso, o error */
function accesoDeId(PDO $pdo, int $id): array
{
    $q = $pdo->prepare("SELECT a.*, cl.nombre AS club_nombre FROM club_accesos a JOIN clubes cl ON cl.id = a.club_id WHERE a.id = :id");
    $q->execute([':id' => $id]);
    return $q->fetch() ?: throw new RuntimeException('No se encontró ese acceso.');
}

/** Celular y límite de contactos de un acceso de club (opcionales). Valida antes de guardar nada: [celular|null, límite] */
function especialDeForm(PDO $pdo, int $accesoId): array
{
    $crudo = trim((string) ($_POST['celular'] ?? ''));
    if ($crudo === '') return [null, 0];
    $cel = celularAR($crudo) ?? throw new RuntimeException('Ese número no es un celular de Argentina. Ej: 351 123 4567.');
    $lim = trim((string) ($_POST['limite'] ?? '')) === '' ? 50 : (int) $_POST['limite'];
    if ($lim < 0 || $lim > 5000) throw new RuntimeException('Los contactos por día tienen que estar entre 0 y 5000.');
    $q = $pdo->prepare("SELECT e.acceso_id, a.responsable FROM accesos_especiales e LEFT JOIN club_accesos a ON a.id = e.acceso_id WHERE e.celular = :c");
    $q->execute([':c' => $cel]);
    $otro = $q->fetch();
    if ($otro && $otro['acceso_id'] !== null && (int) $otro['acceso_id'] !== $accesoId && $otro['responsable'] !== null) {
        throw new RuntimeException('Ese celular ya tiene su límite en el acceso de ' . $otro['responsable'] . '.');
    }
    return [$cel, $lim];
}
/** Guarda (o quita) el límite de contactos atado a un acceso. Si el celular ya estaba en "Otros accesos especiales", pasa a este acceso. */
function guardarEspecialAcceso(PDO $pdo, int $accesoId, string $nombre, ?string $cel, int $lim): void
{
    if ($cel === null) {
        $pdo->prepare("DELETE FROM accesos_especiales WHERE acceso_id = :a")->execute([':a' => $accesoId]);
        return;
    }
    $pdo->prepare("DELETE FROM accesos_especiales WHERE acceso_id = :a AND celular <> :c")->execute([':a' => $accesoId, ':c' => $cel]);
    $pdo->prepare("INSERT OR REPLACE INTO accesos_especiales (celular, nombre, limite, acceso_id) VALUES (:c, :n, :l, :a)")
        ->execute([':c' => $cel, ':n' => mb_substr($nombre, 0, 80), ':l' => $lim, ':a' => $accesoId]);
}
/** 5492983609980 → 298 360 9980 */
function celVista(string $c): string
{
    $d = strlen($c) === 13 && str_starts_with($c, '549') ? substr($c, 3) : $c;
    return strlen($d) === 10 ? substr($d, 0, 3) . ' ' . substr($d, 3, 3) . ' ' . substr($d, 6) : $c;
}

/** Filtro por ciudad arriba de una pestaña (control segmentado). $porCiudad = [ciudad_id => cantidad]. Solo si hay más de una ciudad. */
function filtroCiudadHtml(array $porCiudad, array $nombres): string
{
    if (count($porCiudad) < 2) return '';
    $h = '<div class="fciu" role="group" aria-label="Filtrar por ciudad"><button type="button" data-fciu="" aria-pressed="true">Todas<small>' . array_sum($porCiudad) . '</small></button>';
    foreach ($nombres as $id => $nom) {
        if (!isset($porCiudad[$id])) continue;
        $h .= '<button type="button" data-fciu="' . (int) $id . '" aria-pressed="false">' . h($nom) . '<small>' . (int) $porCiudad[$id] . '</small></button>';
    }
    return $h . '</div>';
}

function flash(string $msg, bool $error = false): void { $_SESSION['flash'] = [$msg, $error]; }

function volver(string $tab): never { header('Location: admin.php?tab=' . urlencode($tab)); exit; }

/** Guarda una imagen subida (jpg, png, webp, gif) con nombre al azar. Devuelve la ruta relativa. */
function subirImagen(array $file, string $prefijo): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('No llegó ninguna imagen.');
    }
    if ($file['size'] > MAX_BYTES) {
        throw new RuntimeException('La imagen pesa más de 1 MB. Achicala y probá de nuevo.');
    }
    $info = @getimagesize($file['tmp_name']);
    $exts = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
    if (!$info || !isset($exts[$info[2]])) {
        throw new RuntimeException('Formato no permitido. Usá JPG, PNG, WEBP o GIF.');
    }
    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0755, true);
    }
    $nombre = $prefijo . '-' . bin2hex(random_bytes(8)) . '.' . $exts[$info[2]];
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . '/' . $nombre)) {
        throw new RuntimeException('No se pudo guardar la imagen. Revisá los permisos de la carpeta uploads.');
    }
    return 'uploads/' . $nombre;
}

function borrarArchivo(string $ruta): void
{
    // Solo borra archivos dentro de uploads/
    if (preg_match('#^uploads/[a-z]+-[a-f0-9]{16}\.(jpg|png|webp|gif)$#', $ruta) && is_file(__DIR__ . '/' . $ruta)) {
        @unlink(__DIR__ . '/' . $ruta);
    }
}

function linkValido(string $url): string
{
    $url = trim($url);
    if ($url === '') return '';
    if (!preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
    return filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
}

// ---- Login -------------------------------------------------
$hashGuardado = leerAjuste($pdo, 'admin_pass');
$logueado     = !empty($_SESSION['admin']);
$accion       = $_POST['accion'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($accion, ['crear_pass', 'login'], true)) {
    $pass = (string) ($_POST['pass'] ?? '');
    if ($accion === 'crear_pass' && $hashGuardado === '') {
        if (strlen($pass) < 8) {
            flash('La contraseña tiene que tener al menos 8 caracteres.', true);
        } else {
            guardarAjuste($pdo, 'admin_pass', password_hash($pass, PASSWORD_DEFAULT));
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            flash('Contraseña creada. Guardala bien.');
        }
    } elseif ($accion === 'login' && $hashGuardado !== '') {
        if (password_verify($pass, $hashGuardado)) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
        } else {
            sleep(2); // frena intentos por fuerza bruta
            flash('Contraseña incorrecta.', true);
        }
    }
    header('Location: admin.php');
    exit;
}

if (isset($_GET['salir'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];

// ---- Acciones (solo logueado) ------------------------------
if ($logueado && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        flash('La sesión venció. Probá de nuevo.', true);
        volver('ajustes');
    }
    // "Ver" contraseña de un acceso: responde JSON (se pide recién al tocar, así no queda en el HTML de la página)
    if ($accion === 'acceso_ver') {
        header('Content-Type: application/json; charset=utf-8');
        $q = $pdo->prepare("SELECT pass_cifrada FROM club_accesos WHERE id = :id");
        $q->execute([':id' => (int) ($_POST['id'] ?? 0)]);
        $clave = descifrarClave(($c = $q->fetchColumn()) === false ? null : $c);
        echo json_encode($clave === null ? ['ok' => false, 'error' => 'Esta contraseña no se puede ver (es de antes). Poné una nueva desde Editar.'] : ['ok' => true, 'pass' => $clave], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        switch ($accion) {
            case 'ajustes':
                $hora = fn($v) => preg_match('/^([01]\d|2[0-3]):(00|30)$/', (string) $v) ? (string) $v : null;
                $primer = $hora($_POST['primer_horario'] ?? '');
                $ultimo = $hora($_POST['ultimo_horario'] ?? '');
                if (!$primer || !$ultimo || $primer >= $ultimo) {
                    throw new RuntimeException('Revisá los horarios: tienen que ser en punto o y media, y el primero antes que el último.');
                }
                $duracion = (int) ($_POST['duracion'] ?? 90);
                $limite   = (int) ($_POST['limite_horas'] ?? 4);
                if ($duracion < 30 || $duracion > 240) throw new RuntimeException('La duración tiene que estar entre 30 y 240 minutos.');
                if ($limite < 0 || $limite > 24) throw new RuntimeException('El límite tiene que estar entre 0 y 24 horas.');
                $limC  = (int) ($_POST['limite_contactos'] ?? 10);
                if ($limC < 0 || $limC > 500) throw new RuntimeException('El límite de contactos tiene que estar entre 0 y 500.');
                guardarAjuste($pdo, 'titulo', mb_substr(trim(strip_tags((string) ($_POST['titulo'] ?? ''))), 0, 80));
                guardarAjuste($pdo, 'subtitulo', mb_substr(trim(strip_tags((string) ($_POST['subtitulo'] ?? ''))), 0, 160));
                guardarAjuste($pdo, 'primer_horario', $primer);
                guardarAjuste($pdo, 'ultimo_horario', $ultimo);
                guardarAjuste($pdo, 'duracion', (string) $duracion);
                guardarAjuste($pdo, 'limite_horas', (string) $limite);
                guardarAjuste($pdo, 'limite_contactos', (string) $limC);
                foreach (['permitir_pareja', 'permitir_manana', 'mostrar_como_funciona', 'cuentas_activas'] as $k) {
                    guardarAjuste($pdo, $k, isset($_POST[$k]) ? '1' : '0');
                }
                flash('Ajustes guardados.');
                volver('ajustes');

            case 'logo':
                $nuevo = subirImagen($_FILES['logo'] ?? [], 'logo');
                borrarArchivo(leerAjuste($pdo, 'logo'));
                guardarAjuste($pdo, 'logo', $nuevo);
                flash('Logo actualizado.');
                volver('logo');

            case 'hero':
                $nuevo = subirImagen($_FILES['hero'] ?? [], 'hero');
                borrarArchivo(leerAjuste($pdo, 'hero'));
                guardarAjuste($pdo, 'hero', $nuevo);
                flash('Foto del hero actualizada.');
                volver('logo');

            case 'hero_quitar':
                borrarArchivo(leerAjuste($pdo, 'hero'));
                guardarAjuste($pdo, 'hero', '');
                flash('Se quitó la foto del hero.');
                volver('logo');

            case 'logo_quitar':
                borrarArchivo(leerAjuste($pdo, 'logo'));
                guardarAjuste($pdo, 'logo', '');
                flash('Se volvió al logo original.');
                volver('logo');

            case 'banner_nuevo':
                $ubic = (string) ($_POST['ubicacion'] ?? '');
                if (!in_array($ubic, ['lateral_izq', 'lateral_der', 'footer', 'logo'], true)) throw new RuntimeException('Elegí dónde va el banner.');
                $nombre = mb_substr(trim(strip_tags((string) ($_POST['nombre'] ?? ''))), 0, 60);
                if ($nombre === '') throw new RuntimeException('Poné el nombre del auspiciante.');
                $ciuB = (int) ($_POST['ciudad_id'] ?? 0);
                if ($ciuB > 0) {
                    $q = $pdo->prepare("SELECT COUNT(*) FROM ciudades WHERE id = :id");
                    $q->execute([':id' => $ciuB]);
                    if (!(int) $q->fetchColumn()) throw new RuntimeException('Esa ciudad no existe.');
                }
                $img = subirImagen($_FILES['imagen'] ?? [], 'banner');
                $mov = null;
                if (in_array($ubic, ['lateral_izq', 'lateral_der', 'footer'], true) && ($_FILES['imagen_movil']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $mov = subirImagen($_FILES['imagen_movil'], 'bannermovil');
                }
                $pdo->prepare("INSERT INTO banners (nombre, imagen, imagen_movil, link, ubicacion, orden, ciudad_id, escala, fondo, ajuste, posicion) VALUES (:n, :i, :m, :l, :u, :o, :c, :e, :f, :aj, :po)")
                    ->execute([':n' => $nombre, ':i' => $img, ':m' => $mov, ':l' => linkValido((string) ($_POST['link'] ?? '')), ':u' => $ubic, ':o' => (int) ($_POST['orden'] ?? 0), ':c' => $ciuB > 0 ? $ciuB : null] + leerAjustesImagen());
                flash('Banner agregado.');
                volver('banners');

            case 'banners_todos':
                $on = ajuste('banners_on', '1') === '1' ? '0' : '1';
                guardarAjuste($pdo, 'banners_on', $on);
                flash($on === '1' ? 'Banners y logos encendidos en el sitio.' : 'Banners y logos apagados: no se muestra ninguno en el sitio.');
                volver('banners');

            case 'banner_estado':
                $pdo->prepare("UPDATE banners SET activo = 1 - activo WHERE id = :id")->execute([':id' => (int) ($_POST['id'] ?? 0)]);
                volver('banners');

            case 'banner_ajuste':
                $pdo->prepare("UPDATE banners SET escala = :e, fondo = :f, ajuste = :aj, posicion = :po WHERE id = :id")->execute(leerAjustesImagen() + [':id' => (int) ($_POST['id'] ?? 0)]);
                flash('Ajuste guardado.');
                volver('banners');

            case 'banner_editar':
                $id = (int) ($_POST['id'] ?? 0);
                $q = $pdo->prepare("SELECT imagen, imagen_movil FROM banners WHERE id = :id");
                $q->execute([':id' => $id]);
                $fila = $q->fetch();
                if (!$fila) throw new RuntimeException('No se encontró ese banner.');
                $imgVieja = $fila['imagen'];
                $mov = $fila['imagen_movil'];
                $ubic = (string) ($_POST['ubicacion'] ?? '');
                if (!in_array($ubic, ['lateral_izq', 'lateral_der', 'footer', 'logo'], true)) throw new RuntimeException('Elegí dónde va el banner.');
                $nombre = mb_substr(trim(strip_tags((string) ($_POST['nombre'] ?? ''))), 0, 60);
                if ($nombre === '') throw new RuntimeException('Poné el nombre del auspiciante.');
                $ciuB = (int) ($_POST['ciudad_id'] ?? 0);
                if ($ciuB > 0) {
                    $q = $pdo->prepare("SELECT COUNT(*) FROM ciudades WHERE id = :id");
                    $q->execute([':id' => $ciuB]);
                    if (!(int) $q->fetchColumn()) throw new RuntimeException('Esa ciudad no existe.');
                }
                $img = (string) $imgVieja;
                if (($_FILES['imagen']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $img = subirImagen($_FILES['imagen'], 'banner');
                    borrarArchivo((string) $imgVieja);
                }
                if (!in_array($ubic, ['lateral_izq', 'lateral_der', 'footer'], true) || isset($_POST['quitar_movil'])) {
                    if ($mov) borrarArchivo((string) $mov);
                    $mov = null;
                }
                if (in_array($ubic, ['lateral_izq', 'lateral_der', 'footer'], true) && ($_FILES['imagen_movil']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $nuevoMov = subirImagen($_FILES['imagen_movil'], 'bannermovil');
                    if ($mov) borrarArchivo((string) $mov);
                    $mov = $nuevoMov;
                }
                $pdo->prepare("UPDATE banners SET imagen_movil = :m, nombre = :n, imagen = :i, link = :l, ubicacion = :u, orden = :o, ciudad_id = :c, escala = :e, fondo = :f, ajuste = :aj, posicion = :po WHERE id = :id")
                    ->execute([':n' => $nombre, ':i' => $img, ':l' => linkValido((string) ($_POST['link'] ?? '')), ':u' => $ubic, ':o' => (int) ($_POST['orden'] ?? 0), ':c' => $ciuB > 0 ? $ciuB : null, ':id' => $id, ':m' => $mov] + leerAjustesImagen());
                flash('Cambios guardados: ' . $nombre . '.');
                volver('banners');

            case 'banner_borrar':
                $q = $pdo->prepare("SELECT imagen, imagen_movil FROM banners WHERE id = :id");
                $q->execute([':id' => (int) ($_POST['id'] ?? 0)]);
                if ($fila = $q->fetch()) { borrarArchivo((string) $fila['imagen']); if ($fila['imagen_movil']) borrarArchivo((string) $fila['imagen_movil']); }
                $pdo->prepare("DELETE FROM banners WHERE id = :id")->execute([':id' => (int) ($_POST['id'] ?? 0)]);
                flash('Banner eliminado.');
                volver('banners');

            // ---- Clubes y partidos ----
            case 'club_nuevo':
                $nom = mb_substr(trim(strip_tags((string) ($_POST['nombre'] ?? ''))), 0, 60);
                $dir = mb_substr(trim(strip_tags((string) ($_POST['direccion'] ?? ''))), 0, 100);
                $cid = (int) ($_POST['ciudad_id'] ?? 0);
                $q = $pdo->prepare("SELECT slug FROM ciudades WHERE id = :id");
                $q->execute([':id' => $cid]);
                $slugCiu = $q->fetchColumn();
                if ($nom === '' || $slugCiu === false) throw new RuntimeException('Poné el nombre del club y elegí la ciudad.');
                $base = slugCiudad($nom);
                if ($base === '') throw new RuntimeException('El nombre del club tiene que tener letras o números.');
                // Si el nombre ya existe en otra ciudad: club-sur-cordoba, club-sur-cordoba-2…
                $existe = $pdo->prepare("SELECT COUNT(*) FROM clubes WHERE slug = :s");
                $slug = $base;
                for ($i = 1; ; $i++) {
                    $existe->execute([':s' => $slug]);
                    if (!(int) $existe->fetchColumn()) break;
                    $slug = $base . '-' . $slugCiu . ($i > 1 ? '-' . $i : '');
                }
                $pass = passClub();
                $usu = $slug;
                for ($i = 2; !usuarioLibre($pdo, $usu); $i++) $usu = $slug . '-' . $i;
                $logo = ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? null : subirImagen($_FILES['logo'], 'club');
                $pdo->beginTransaction();
                $pdo->prepare("INSERT INTO clubes (ciudad_id, slug, nombre, direccion, logo, orden) VALUES (:c, :s, :n, :d, :l, :o)")
                    ->execute([':c' => $cid, ':s' => $slug, ':n' => $nom, ':d' => $dir ?: null, ':l' => $logo, ':o' => (int) ($_POST['orden'] ?? 0)]);
                $nuevoId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO club_accesos (club_id, usuario, responsable, pass_hash, pass_cifrada) VALUES (:c, :u, 'Principal', :h, :x)")
                    ->execute([':c' => $nuevoId, ':u' => $usu, ':h' => password_hash($pass, PASSWORD_DEFAULT), ':x' => cifrarClave($pass)]);
                $_SESSION['club_pass'] = [$nuevoId, (int) $pdo->lastInsertId(), $pass];
                $pdo->commit();
                flash('Club agregado: ' . $nom . '. Ya tiene su acceso "Principal". Podés sumar más accesos (uno por responsable) desde Editar.');
                volver('clubes');

            case 'club_editar':
                $nom = mb_substr(trim(strip_tags((string) ($_POST['nombre'] ?? ''))), 0, 60);
                $dir = mb_substr(trim(strip_tags((string) ($_POST['direccion'] ?? ''))), 0, 100);
                if ($nom === '') throw new RuntimeException('El nombre no puede quedar vacío.');
                $id = (int) ($_POST['id'] ?? 0);
                $q = $pdo->prepare("SELECT logo FROM clubes WHERE id = :id");
                $q->execute([':id' => $id]);
                $logoViejo = (string) $q->fetchColumn();
                $logo = $logoViejo ?: null;
                if (($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) $logo = subirImagen($_FILES['logo'], 'club');
                elseif (!empty($_POST['logo_quitar'])) $logo = null;
                $pdo->prepare("UPDATE clubes SET nombre = :n, direccion = :d, orden = :o, logo = :l WHERE id = :id")
                    ->execute([':n' => $nom, ':d' => $dir ?: null, ':o' => (int) ($_POST['orden'] ?? 0), ':l' => $logo, ':id' => $id]);
                if ($logoViejo && $logoViejo !== $logo) borrarArchivo($logoViejo);
                flash('Club guardado.');
                volver('clubes');

            // ---- Accesos de un club (uno por responsable). Se ven y se cambian desde "Editar".
            case 'acceso_nuevo':
                $cid = (int) ($_POST['id'] ?? 0);
                $q = $pdo->prepare("SELECT nombre FROM clubes WHERE id = :id");
                $q->execute([':id' => $cid]);
                $nomClub = $q->fetchColumn();
                if ($nomClub === false) throw new RuntimeException('No se encontró el club.');
                $resp = responsableAcceso((string) ($_POST['responsable'] ?? ''));
                $usu  = usuarioAcceso((string) ($_POST['usuario'] ?? ''));
                if (!usuarioLibre($pdo, $usu)) throw new RuntimeException('El usuario "' . $usu . '" ya lo usa otro acceso. Elegí otro.');
                $pass = passAcceso((string) ($_POST['pass'] ?? ''), true);
                [$cel, $lim] = especialDeForm($pdo, 0);
                $pdo->beginTransaction();
                $pdo->prepare("INSERT INTO club_accesos (club_id, usuario, responsable, pass_hash, pass_cifrada) VALUES (:c, :u, :r, :h, :x)")
                    ->execute([':c' => $cid, ':u' => $usu, ':r' => $resp, ':h' => password_hash($pass, PASSWORD_DEFAULT), ':x' => cifrarClave($pass)]);
                $nuevoAcc = (int) $pdo->lastInsertId();
                guardarEspecialAcceso($pdo, $nuevoAcc, $resp . ' · ' . $nomClub, $cel, $lim);
                $pdo->commit();
                $_SESSION['club_pass'] = [$cid, $nuevoAcc, $pass];
                flash('Acceso creado para ' . $resp . '.');
                volver('clubes');

            case 'acceso_editar':
                $a = accesoDeId($pdo, (int) ($_POST['id'] ?? 0));
                $resp = responsableAcceso((string) ($_POST['responsable'] ?? ''));
                $usu  = usuarioAcceso((string) ($_POST['usuario'] ?? ''));
                if (!usuarioLibre($pdo, $usu, (int) $a['id'])) throw new RuntimeException('El usuario "' . $usu . '" ya lo usa otro acceso. Elegí otro.');
                $pass = passAcceso((string) ($_POST['pass'] ?? ''), false);
                [$cel, $lim] = especialDeForm($pdo, (int) $a['id']);
                $pdo->beginTransaction();
                guardarEspecialAcceso($pdo, (int) $a['id'], $resp . ' · ' . $a['club_nombre'], $cel, $lim);
                if ($pass !== null) {
                    $pdo->prepare("UPDATE club_accesos SET responsable = :r, usuario = :u, pass_hash = :h, pass_cifrada = :x WHERE id = :id")
                        ->execute([':r' => $resp, ':u' => $usu, ':h' => password_hash($pass, PASSWORD_DEFAULT), ':x' => cifrarClave($pass), ':id' => (int) $a['id']]);
                    $_SESSION['club_pass'] = [(int) $a['club_id'], (int) $a['id'], $pass];
                } else {
                    $pdo->prepare("UPDATE club_accesos SET responsable = :r, usuario = :u WHERE id = :id")
                        ->execute([':r' => $resp, ':u' => $usu, ':id' => (int) $a['id']]);
                }
                $pdo->commit();
                flash('Acceso guardado' . ($pass !== null ? ': contraseña nueva. Quien entró con la anterior tiene que volver a entrar.' : '.'));
                volver('clubes');

            case 'acceso_estado':
                $a = accesoDeId($pdo, (int) ($_POST['id'] ?? 0));
                $pdo->prepare("UPDATE club_accesos SET activo = 1 - activo WHERE id = :id")->execute([':id' => (int) $a['id']]);
                flash($a['activo'] ? 'Acceso de ' . $a['responsable'] . ' pausado: ya no puede entrar.' : 'Acceso de ' . $a['responsable'] . ' activo otra vez.');
                volver('clubes');

            case 'acceso_borrar':
                $a = accesoDeId($pdo, (int) ($_POST['id'] ?? 0));
                $pdo->prepare("DELETE FROM accesos_especiales WHERE acceso_id = :id")->execute([':id' => (int) $a['id']]);
                $pdo->prepare("DELETE FROM club_accesos WHERE id = :id")->execute([':id' => (int) $a['id']]);
                flash('Acceso de ' . $a['responsable'] . ' eliminado. Sus partidos siguen publicados.');
                volver('clubes');

            case 'club_estado':
                $pdo->prepare("UPDATE clubes SET activo = 1 - activo WHERE id = :id")->execute([':id' => (int) ($_POST['id'] ?? 0)]);
                flash('Listo.');
                volver('clubes');

            case 'club_borrar':
                $id = (int) ($_POST['id'] ?? 0);
                $q = $pdo->prepare("SELECT logo FROM clubes WHERE id = :id");
                $q->execute([':id' => $id]);
                $logoViejo = (string) $q->fetchColumn();
                $pdo->beginTransaction();
                $d = $pdo->prepare("DELETE FROM partidos WHERE club_id = :id"); $d->execute([':id' => $id]); $nPa = $d->rowCount();
                $pdo->prepare("DELETE FROM accesos_especiales WHERE acceso_id IN (SELECT id FROM club_accesos WHERE club_id = :id)")->execute([':id' => $id]);
                $pdo->prepare("DELETE FROM club_accesos WHERE club_id = :id")->execute([':id' => $id]);
                $pdo->prepare("DELETE FROM clubes WHERE id = :id")->execute([':id' => $id]);
                $pdo->commit();
                if ($logoViejo) borrarArchivo($logoViejo);
                flash('Club eliminado' . ($nPa ? ', con ' . $nPa . ' partido' . ($nPa > 1 ? 's' : '') : '') . '.');
                volver('clubes');

            case 'partido_borrar':
                $pdo->prepare("DELETE FROM partidos WHERE id = :id")->execute([':id' => (int) ($_POST['id'] ?? 0)]);
                flash('Partido eliminado.');
                volver('partidos');

            case 'aviso_borrar':
                $pdo->prepare("DELETE FROM disponibilidades WHERE id = :id")->execute([':id' => (int) ($_POST['id'] ?? 0)]);
                flash('Aviso eliminado.');
                volver('avisos');

            case 'ciudad_nueva':
                $nom = mb_substr(trim(strip_tags((string) ($_POST['nombre'] ?? ''))), 0, 60);
                $slug = slugCiudad((string) ($_POST['slug'] ?? '') ?: $nom);
                if ($nom === '' || $slug === '') throw new RuntimeException('Poné el nombre de la ciudad.');
                if (in_array($slug, ['admin', 'api', 'data', 'uploads', 'seed', 'index', 'elegir-ciudad', 'p', 'club', 'partido'], true)) throw new RuntimeException('Ese link está reservado. Probá con otro.');
                $q = $pdo->prepare("SELECT COUNT(*) FROM ciudades WHERE slug = :s");
                $q->execute([':s' => $slug]);
                if ((int) $q->fetchColumn()) throw new RuntimeException('Ya hay una ciudad con el link "' . $slug . '".');
                $pdo->prepare("INSERT INTO ciudades (slug, nombre, orden) VALUES (:s, :n, :o)")->execute([':s' => $slug, ':n' => $nom, ':o' => (int) ($_POST['orden'] ?? 0)]);
                flash('Ciudad agregada: ' . $nom . '.');
                volver('ciudades');

            case 'ciudad_editar':
                $id  = (int) ($_POST['id'] ?? 0);
                $nom = mb_substr(trim(strip_tags((string) ($_POST['nombre'] ?? ''))), 0, 60);
                if ($nom === '') throw new RuntimeException('El nombre no puede quedar vacío.');
                $slug = slugCiudad((string) ($_POST['slug'] ?? ''));
                if ($slug === '') throw new RuntimeException('El link no puede quedar vacío.');
                if (in_array($slug, ['admin', 'api', 'data', 'uploads', 'seed', 'index', 'elegir-ciudad', 'p', 'club', 'partido'], true)) throw new RuntimeException('Ese link está reservado. Probá con otro.');
                $q = $pdo->prepare("SELECT COUNT(*) FROM ciudades WHERE slug = :s AND id <> :id");
                $q->execute([':s' => $slug, ':id' => $id]);
                if ((int) $q->fetchColumn()) throw new RuntimeException('Ya hay otra ciudad con el link "' . $slug . '".');
                $pdo->prepare("UPDATE ciudades SET nombre = :n, slug = :s, orden = :o WHERE id = :id")->execute([':n' => $nom, ':s' => $slug, ':o' => (int) ($_POST['orden'] ?? 0), ':id' => $id]);
                flash('Ciudad guardada.');
                volver('ciudades');

            case 'ciudad_estado':
                $id = (int) ($_POST['id'] ?? 0);
                $act = (int) $pdo->query("SELECT COUNT(*) FROM ciudades WHERE activa = 1")->fetchColumn();
                $q = $pdo->prepare("SELECT activa FROM ciudades WHERE id = :id");
                $q->execute([':id' => $id]);
                $esta = $q->fetchColumn();
                if ($esta === false) throw new RuntimeException('No se encontró la ciudad.');
                if ((int) $esta === 1 && $act <= 1) throw new RuntimeException('Tiene que quedar al menos una ciudad activa.');
                $pdo->prepare("UPDATE ciudades SET activa = 1 - activa WHERE id = :id")->execute([':id' => $id]);
                flash((int) $esta === 1 ? 'Ciudad pausada: ya no aparece en el sitio.' : 'Ciudad activada.');
                volver('ciudades');

            case 'ciudad_demo':
                $pdo->prepare("UPDATE ciudades SET demo = 1 - demo WHERE id = :id")->execute([':id' => (int) ($_POST['id'] ?? 0)]);
                flash('Listo.');
                volver('ciudades');

            case 'ciudad_rellenar':
            case 'ciudad_vaciar':
            case 'ciudad_copiar_clubes':
                $id = (int) ($_POST['id'] ?? 0);
                $q = $pdo->prepare("SELECT demo FROM ciudades WHERE id = :id");
                $q->execute([':id' => $id]);
                if ((int) $q->fetchColumn() !== 1) throw new RuntimeException('Solo se pueden rellenar ciudades demo.');
                if ($accion === 'ciudad_copiar_clubes') {
                    $origen = (int) ($_POST['origen'] ?? 0);
                    if ($origen <= 0 || $origen === $id) throw new RuntimeException('Elegí de qué ciudad copiar los clubes.');
                    global $franjas;
                    $n = copiarClubes($pdo, $origen, $id);
                    $r = rellenarPartidosDemo($pdo, $id, $franjas);
                    flash(($n ? "Listo: se copiaron {$n} " . ($n === 1 ? 'club' : 'clubes') : 'Esos clubes ya estaban copiados') . ". Partidos de ejemplo: {$r['hoy']} para hoy y {$r['manana']} para mañana.");
                } elseif ($accion === 'ciudad_vaciar') {
                    $pdo->prepare("DELETE FROM disponibilidades WHERE ciudad_id = :c AND whatsapp LIKE '549000000%'")->execute([':c' => $id]);
                    $np = vaciarPartidosDemo($pdo, $id);
                    flash('Avisos y partidos de ejemplo borrados' . ($np ? " ({$np} partidos)" : '') . '.');
                } else {
                    global $franjas;
                    $r = rellenarDemo($pdo, $id, $franjas);
                    $rp = rellenarPartidosDemo($pdo, $id, $franjas);
                    flash('Listo: ' . $r['hoy'] . ' avisos para hoy y ' . $r['manana'] . ' para mañana.'
                        . ($rp['clubes'] ? " Partidos de ejemplo: {$rp['hoy']} para hoy y {$rp['manana']} para mañana en {$rp['clubes']} " . ($rp['clubes'] === 1 ? 'club' : 'clubes') . '.' : ' Esta ciudad no tiene clubes: copiá los de otra ciudad para tener partidos de ejemplo.')
                        . ($r['hoy'] === 0 ? ' (Para hoy ya no quedan horarios.)' : ''));
                }
                volver('ciudades');

            case 'ciudad_borrar':
                $id = (int) ($_POST['id'] ?? 0);
                if ((int) $pdo->query("SELECT COUNT(*) FROM ciudades")->fetchColumn() <= 1) throw new RuntimeException('No se puede borrar la única ciudad.');
                $q = $pdo->prepare("SELECT nombre FROM ciudades WHERE id = :id");
                $q->execute([':id' => $id]);
                $nomC = $q->fetchColumn();
                if ($nomC === false) throw new RuntimeException('No se encontró la ciudad.');
                // Imágenes de sus banners (se borran del disco después de confirmar la base)
                $q = $pdo->prepare("SELECT imagen, imagen_movil FROM banners WHERE ciudad_id = :id");
                $q->execute([':id' => $id]);
                $imgs = [];
                foreach ($q as $r) { $imgs[] = $r['imagen']; if ($r['imagen_movil']) $imgs[] = $r['imagen_movil']; }
                $pdo->beginTransaction();
                $d = $pdo->prepare("DELETE FROM disponibilidades WHERE ciudad_id = :id"); $d->execute([':id' => $id]); $nAv = $d->rowCount();
                $d = $pdo->prepare("DELETE FROM banners WHERE ciudad_id = :id"); $d->execute([':id' => $id]); $nBa = $d->rowCount();
                $pdo->prepare("DELETE FROM estadisticas_ciudad WHERE ciudad_id = :id")->execute([':id' => $id]);
                $pdo->prepare("DELETE FROM partidos WHERE ciudad_id = :id")->execute([':id' => $id]);
                $pdo->prepare("DELETE FROM club_accesos WHERE club_id IN (SELECT id FROM clubes WHERE ciudad_id = :id)")->execute([':id' => $id]);
                $pdo->prepare("DELETE FROM clubes WHERE ciudad_id = :id")->execute([':id' => $id]);
                $pdo->prepare("DELETE FROM ciudades WHERE id = :id")->execute([':id' => $id]);
                $pdo->commit();
                foreach ($imgs as $img) borrarArchivo((string) $img);
                flash('Ciudad eliminada: ' . $nomC . '. Se borraron ' . $nAv . ' avisos y ' . $nBa . ' banners.');
                volver('ciudades');

            case 'contacto_bloquear':
                $q = $pdo->prepare("SELECT celular, nombre, ip_hash, disp_hash FROM contactos WHERE id = :id");
                $q->execute([':id' => (int) ($_POST['id'] ?? 0)]);
                if (!$c = $q->fetch()) throw new RuntimeException('No se encontró ese contacto.');
                $ins = $pdo->prepare("INSERT OR IGNORE INTO bloqueos (tipo, valor, motivo) VALUES (:t, :v, :m)");
                $motivo = 'Bloqueado desde el registro: ' . $c['nombre'] . ' (' . $c['celular'] . ')';
                $ins->execute([':t' => 'cel', ':v' => $c['celular'], ':m' => $motivo]);
                $ins->execute([':t' => 'ip', ':v' => $c['ip_hash'], ':m' => $motivo]);
                if ($c['disp_hash']) $ins->execute([':t' => 'disp', ':v' => $c['disp_hash'], ':m' => $motivo]);
                $pdo->prepare("DELETE FROM accesos_especiales WHERE celular = :c")->execute([':c' => $c['celular']]);
                flash('Bloqueado: ' . $c['nombre'] . '. No va a poder pedir más contactos desde ese celular, conexión ni dispositivo.');
                volver('contactos');

            case 'especial_guardar':
                $cel = celularAR((string) ($_POST['celular'] ?? '')) ?? '';
                $nom = mb_substr(trim(strip_tags((string) ($_POST['nombre'] ?? ''))), 0, 80);
                $lim = (int) ($_POST['limite'] ?? 0);
                if ($nom === '') throw new RuntimeException('Poné nombre y apellido.');
                if ($cel === '') throw new RuntimeException('Ese número no es un celular de Argentina. Ej: 351 123 4567.');
                if ($lim < 0 || $lim > 5000) throw new RuntimeException('Los contactos por día tienen que estar entre 0 y 5000.');
                $q = $pdo->prepare("SELECT a.responsable, cl.nombre FROM accesos_especiales e JOIN club_accesos a ON a.id = e.acceso_id JOIN clubes cl ON cl.id = a.club_id WHERE e.celular = :c");
                $q->execute([':c' => $cel]);
                if ($ya = $q->fetch()) throw new RuntimeException('Ese celular es del acceso de ' . $ya['responsable'] . ' (' . $ya['nombre'] . '): cambiá su límite desde ese club.');
                $pdo->prepare("INSERT OR REPLACE INTO accesos_especiales (celular, nombre, limite) VALUES (:c, :n, :l)")->execute([':c' => $cel, ':n' => $nom, ':l' => $lim]);
                flash($nom . ': ' . ($lim ? $lim . ' contactos por día.' : 'contactos sin límite.'));
                volver('clubes');

            case 'especial_quitar':
                $pdo->prepare("DELETE FROM accesos_especiales WHERE celular = :c")->execute([':c' => (string) ($_POST['celular'] ?? '')]);
                flash('Acceso especial quitado.');
                volver('clubes');

            case 'bloqueo_quitar':
                $pdo->prepare("DELETE FROM bloqueos WHERE motivo = :m")->execute([':m' => (string) ($_POST['motivo'] ?? '')]);
                flash('Bloqueo quitado.');
                volver('contactos');

            case 'cuenta_borrar':
                cuentaBorrar($pdo, (int) ($_POST['id'] ?? 0));
                flash('Cuenta borrada, con sus sesiones y links.');
                volver('cuentas');

            case 'pass_cambiar':
                $nueva = (string) ($_POST['nueva'] ?? '');
                if (!password_verify((string) ($_POST['actual'] ?? ''), $hashGuardado)) throw new RuntimeException('La contraseña actual no es correcta.');
                if (strlen($nueva) < 8) throw new RuntimeException('La nueva contraseña tiene que tener al menos 8 caracteres.');
                guardarAjuste($pdo, 'admin_pass', password_hash($nueva, PASSWORD_DEFAULT));
                flash('Contraseña cambiada.');
                volver('ajustes');
        }
    } catch (RuntimeException $e) {
        flash($e->getMessage(), true);
        volver((string) ($_POST['tab'] ?? 'ajustes'));
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$tab = in_array($_GET['tab'] ?? '', ['visitas', 'contactos', 'ciudades', 'ajustes', 'logo', 'banners', 'avisos', 'clubes', 'partidos', 'cuentas'], true) ? $_GET['tab'] : 'visitas';
$todasCiudades = $logueado ? array_column($pdo->query("SELECT id, nombre FROM ciudades ORDER BY orden, nombre")->fetchAll(), 'nombre', 'id') : [];
// Link base del sitio, para mostrar los links de cada ciudad
$baseUrl = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
         . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
$ubicaciones = ['logo' => 'Logo del carrusel (footer)', 'footer' => 'Banner entero del footer', 'lateral_izq' => 'Lateral izquierdo', 'lateral_der' => 'Lateral derecho'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<?= etiquetaGoogle() ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Panel — ESTOY padel®</title>
<?= iconosHtml() ?><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{--bg:#111;--card:#1c1c1c;--ink:#fff;--soft:#a3a3a3;--line:#ffffff14;--fill:#ffffff12;--gold:#ffc107;--g1:#ffd447;--g2:#ffb300;--on:#1a1400;--red:#ff5c5c}
*{box-sizing:border-box;min-width:0}
[hidden]{display:none!important}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 Inter,system-ui,sans-serif}
a{color:var(--gold)}
.wrap{max-width:1400px;margin:0 auto;padding:24px 20px 60px}
.top{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:22px}
.brand{font-weight:800;font-size:20px}.brand b{color:var(--gold)}
.brand small{display:block;font-weight:500;font-size:13px;color:var(--soft)}
.brand-img{display:block;height:50px;width:auto;max-width:260px;object-fit:contain}
.brand-txt{display:flex;align-items:center;gap:8px}
nav{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:22px}
nav a{padding:9px 16px;border-radius:999px;background:var(--fill);color:var(--ink);text-decoration:none;font-weight:500}
nav a.on{background:linear-gradient(135deg,var(--g1),var(--g2));color:var(--on);font-weight:600}
.box{background:var(--card);border-radius:20px;padding:22px;box-shadow:inset 0 0 0 1px var(--line);margin-bottom:18px}
.box h2{margin:0 0 4px;font-size:20px}.box p.sub{margin:0 0 18px;color:var(--soft)}
label{display:block;font-weight:600;font-size:14px;margin:14px 0 6px}
input[type=text],input[type=password],input[type=number],input[type=url],select{width:100%;background:#0d0d0d;border:1px solid var(--line);border-radius:12px;color:var(--ink);font:inherit;padding:11px 13px;min-height:44px}
input[type=file]{color:var(--soft)}
.row{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:0 16px}
.check{display:flex;gap:10px;align-items:center;font-weight:500;margin:10px 0}
.check input{width:20px;height:20px;accent-color:var(--gold)}
.hint{color:var(--soft);font-size:13px;margin:4px 0 0}
.btn{border:0;border-radius:12px;padding:11px 20px;font:inherit;font-weight:600;cursor:pointer;min-height:44px;background:linear-gradient(135deg,var(--g1),var(--g2));color:var(--on);box-shadow:inset 0 1px 0 #ffffff66}
.btn.sec{background:var(--fill);color:var(--ink);box-shadow:none}
.btn.del{background:#ff5c5c1f;color:var(--red);box-shadow:none}
.btn.sm{padding:7px 12px;min-height:36px;font-size:13px}
.flash{padding:12px 16px;border-radius:12px;margin-bottom:18px;font-weight:500;background:#ffc1071f;color:var(--gold)}
.flash.err{background:#ff5c5c1f;color:var(--red)}
table{width:100%;border-collapse:collapse}
th,td{text-align:left;padding:10px 8px;border-bottom:1px solid var(--line);vertical-align:middle}
th{font-size:12px;color:var(--soft);font-weight:600}
.thumb{width:120px;height:60px;object-fit:contain;background:#0d0d0d;border-radius:8px}
.tag{display:inline-block;font-size:12px;font-weight:600;padding:3px 9px;border-radius:999px;background:var(--fill)}
.tag.on{background:#ffc10726;color:var(--gold)}
.master{display:flex;align-items:center;justify-content:space-between;gap:16px;border:2px solid #ff3b3055}
.master.on{border-color:#ffc10766}
.sw{flex:none;width:64px;height:36px;border-radius:999px;border:0;background:#3a3a3a;position:relative;cursor:pointer;transition:background .2s}
.sw span{position:absolute;top:4px;left:4px;width:28px;height:28px;border-radius:50%;background:#fff;transition:left .2s;box-shadow:0 2px 6px #0006}
.master.on .sw{background:var(--gold)}
.master.on .sw span{left:32px}
.acts{display:flex;gap:6px;flex-wrap:wrap}
.btn svg{vertical-align:-3px}
.btn.sm{display:inline-flex;align-items:center;gap:6px}
.cc{padding:20px 22px}
.cc.off{opacity:.7}
.klogo{width:44px;height:44px;border-radius:12px;overflow:hidden;display:grid;place-items:center;flex:none;background:#c6f43222;color:#c6f432;font-weight:700;font-size:15px}
.klogo img{width:100%;height:100%;object-fit:contain;background:#fff}
.cc-top{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;align-items:flex-start}
.cc-nom{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.cc-nom h3{margin:0 6px 0 0;font-size:22px}
.tag.demo{background:#ff8a1a26;color:#ffb36b;display:inline-flex;align-items:center;gap:4px}
.cc-num{display:flex;gap:22px;text-align:right}
.cc-num b{display:block;font-size:22px;line-height:1.1}
.cc-num small{color:var(--soft);font-size:12px}
.cc-link{display:flex;align-items:center;gap:10px;margin:14px 0 0;padding:8px 8px 8px 14px;background:#0d0d0d;border:1px solid var(--line);border-radius:12px}
.cc-link a{flex:1;min-width:0;display:flex;align-items:center;gap:8px;color:var(--soft);text-decoration:none;font-size:14px}
.cc-link a span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.cc-link a:hover{color:var(--gold)}
.cc-demo{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;margin-top:14px;padding:14px 16px;border-radius:14px;background:#ff8a1a14;border:1px dashed #ff8a1a66}
.cc-demo p{margin:0;flex:1;min-width:220px}
.cc-demo b{display:block}
.cc-demo span{color:var(--soft);font-size:13px}
.cc-acc{display:flex;gap:8px;flex-wrap:wrap;margin-top:16px;padding-top:14px;border-top:1px solid var(--line)}
.cc-acc form{margin:0}
.cc-del{margin-left:auto!important}
.cc-edit{display:none;margin-top:14px;padding:16px;border-radius:14px;background:#0d0d0d}
.cc.editando .cc-edit{display:block}
.mono{font-family:ui-monospace,Consolas,monospace;letter-spacing:.03em}
.gen{display:flex;gap:6px}.gen input{flex:1;min-width:0}
.cc-edit+.cc-edit{margin-top:10px}
.cc-edit input[type=file]{max-width:100%;min-width:0}
.login{max-width:380px;margin:12vh auto}
.logo-prev{display:flex;align-items:center;gap:14px;padding:16px;background:#0d0d0d;border-radius:14px;margin-bottom:12px}
.logo-prev img{max-height:48px;max-width:220px}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}
.kpi{background:#0d0d0d;border-radius:14px;padding:14px 16px;box-shadow:inset 0 0 0 1px var(--line)}
.kpi span{display:block;font-size:13px;color:var(--soft)}
.kpi b{display:block;font-size:30px;letter-spacing:-.02em;color:var(--gold);font-variant-numeric:tabular-nums}
.kpi small{color:var(--soft);font-size:12px}
.bars{display:flex;align-items:flex-end;gap:4px;height:160px;padding-top:8px}
.bar{flex:1;height:100%;display:flex;align-items:flex-end;background:#ffffff08;border-radius:4px}
.bar i{display:block;width:100%;background:linear-gradient(180deg,var(--g1),var(--g2));border-radius:4px}
.bar:hover i{filter:brightness(1.2)}
.bars-x{display:flex;justify-content:space-between;color:var(--soft);font-size:12px;margin-top:6px}
.tiles{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:6px}
.tile{position:relative;display:flex;flex-direction:column;align-items:center;gap:6px;margin:0;padding:14px 8px 12px;border-radius:14px;background:#0d0d0d;box-shadow:inset 0 0 0 1px var(--line);cursor:pointer;text-align:center;transition:box-shadow .15s}
.tile input{position:absolute;opacity:0;pointer-events:none}
.tile b{font-size:14px}.tile small{font-size:12px;color:var(--soft);font-weight:500}
.tile:hover{box-shadow:inset 0 0 0 1px #ffc10766}
.tile:has(input:checked){box-shadow:inset 0 0 0 2px var(--gold);background:#ffc1070f}
.tile:has(input:focus-visible){outline:3px solid #ffc10780;outline-offset:2px}
.opc{font-weight:500;color:var(--soft)}
.drop{display:flex;align-items:center;justify-content:center;margin:0;min-height:64px;border:1.5px dashed #ffffff33;border-radius:14px;color:var(--soft);font-weight:500;cursor:pointer;position:relative}
.drop:hover{border-color:var(--gold)}
.drop b{color:var(--gold)}
.drop input{position:absolute;inset:0;opacity:0;cursor:pointer}
tr.ajuste td{padding-top:0}
tr.editar{display:none}
.movil-box{display:grid;gap:10px;margin-top:14px;padding:14px 16px;border-radius:14px;border:1px dashed #ffc10766;background:#ffc1070a}
.movil-box[hidden]{display:none}
.btn.ico{width:40px;height:40px;min-height:40px;padding:0;justify-content:center}
.btn.ico svg{width:18px;height:18px}
.btn.ico.on{background:#ffc10726;color:var(--gold)}
#bcFiltro{display:flex;gap:6px;flex-wrap:wrap}
#bcFiltro button{border:1px solid var(--line);background:var(--fill);color:var(--ink);border-radius:999px;padding:7px 13px;font:inherit;font-size:13px;font-weight:600;cursor:pointer;min-height:36px}
#bcFiltro button small{color:var(--soft);margin-left:4px}
#bcFiltro button.on{background:#ffc10726;border-color:#ffc10777;color:var(--gold)}
tr.editar.abierto{display:table-row}
.edbox{background:#0d0d0d;border:1px solid #ffc10755;border-radius:14px;padding:16px 18px;margin:4px 0 8px}
/* Filtro por ciudad: control segmentado, distinto de las pestañas */
.fciu{display:flex;gap:2px;width:max-content;max-width:100%;overflow-x:auto;scrollbar-width:none;margin:0 0 22px;padding:4px;border-radius:14px;background:var(--fill)}
.fciu::-webkit-scrollbar{display:none}
.fciu button{flex:none;border:0;background:none;color:var(--soft);font:inherit;font-size:15px;font-weight:600;padding:8px 16px;border-radius:10px;min-height:38px;cursor:pointer;white-space:nowrap}
.fciu button small{margin-left:7px;font-size:13px;font-weight:500;opacity:.75}
.fciu button:hover{color:#fff}
.fciu button[aria-pressed=true]{background:#3a3a3d;color:#fff;box-shadow:0 1px 4px #0006}
/* ---- Clubes: estilo lista (Apple), letras grandes, misma interfaz en mobile y desktop */
.ang{max-width:980px}
.sec-h{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:4px 2px 4px}
.sec-h h2{display:flex;align-items:baseline;gap:8px;margin:0;font-size:28px;font-weight:700;letter-spacing:-.02em}
.sec-h h2 small{font-size:17px;font-weight:500;color:var(--soft)}
.sec-s{margin:0 2px 16px;color:var(--soft);font-size:16px}
.ib{display:inline-grid;place-items:center;width:40px;height:40px;border:0;border-radius:50%;background:transparent;color:var(--soft);cursor:pointer;padding:0;flex:none;transition:background .15s,color .15s}
.ib svg{width:20px;height:20px}
.ib:hover,.ib:focus-visible{background:var(--fill);color:#fff}
.ib.ok,.ib.ok:hover{color:#8ee04a}
.ib.rojo:hover{color:var(--red)}
.lk{display:inline-flex;align-items:center;gap:6px;border:0;background:none;color:var(--gold);font:inherit;font-size:16px;font-weight:600;cursor:pointer;padding:8px 2px;min-height:40px}
.lk svg{width:18px;height:18px}
.lk.rojo{color:var(--red)}
.cl{padding:0;overflow:visible}
.cl.off .cl-h>:not(.cl-r),.cl.off .ac-l{opacity:.55}
.cl-h{display:flex;align-items:center;gap:16px;padding:20px 22px}
.cl-h .klogo{width:56px;height:56px;border-radius:14px;font-size:18px}
.cl-t{flex:1}
.cl-t h3{margin:0;font-size:22px;font-weight:700;letter-spacing:-.01em;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.st{font-size:13px;font-weight:600;color:var(--soft);background:var(--fill);padding:3px 10px;border-radius:999px;letter-spacing:0}
.st.on{color:#8ee04a;background:#8ee04a1a}
.cl-m{margin:4px 0 0;color:var(--soft);font-size:15px;display:flex;flex-wrap:wrap;align-items:center}
.cl-m>span+span:before{content:"·";margin:0 8px;opacity:.6}
.cl-pg{display:inline-flex;align-items:center}
.cl-pg a{color:var(--soft);text-decoration:none}.cl-pg a:hover{color:var(--gold)}
.cl-pg .ib{width:30px;height:30px}.cl-pg .ib svg{width:16px;height:16px}
.cl-r{display:flex;align-items:center;gap:6px}
.cl-n{color:var(--soft);font-size:15px;margin-right:8px;white-space:nowrap}.cl-n b{color:#fff;font-size:17px}
.mn{position:relative}
.mn summary{list-style:none}.mn summary::-webkit-details-marker{display:none}
.mn-p{position:absolute;right:0;top:46px;z-index:5;min-width:210px;background:#2a2a2d;border-radius:14px;padding:6px;box-shadow:0 14px 40px #000b,inset 0 0 0 1px var(--line)}
.mn-p form{margin:0}
.mn-p button{display:block;width:100%;text-align:left;border:0;background:none;color:#fff;font:inherit;font-size:16px;padding:12px 14px;border-radius:10px;cursor:pointer}
.mn-p button:hover{background:var(--fill)}.mn-p button.rojo{color:var(--red)}
.cl-ok{display:flex;flex-wrap:wrap;align-items:center;gap:6px 18px;margin:0 22px 16px;padding:14px 16px;border-radius:14px;background:#8ee04a14;color:#d4f7bd;font-size:16px}
.cl-ok>b{color:#8ee04a}.cl-ok .btn{margin-left:auto}
.cl-datos,.cl-nuevo{margin:0 22px 18px;padding:18px;border-radius:16px;background:#0d0d0d}
.cl-nuevo{margin:0 0 18px;background:var(--card)}
.fl{display:flex;flex-wrap:wrap;gap:12px 14px;align-items:flex-end}
.fl label{margin:0;flex:1 1 180px;font-size:14px;color:var(--soft);font-weight:600}
.fl label input,.fl label select,.fl .gen{margin-top:6px;font-size:16px}
.fl .gen input{margin-top:0}
.fl label.corto{flex:0 0 96px}
.fl-logo{display:flex;align-items:center;gap:10px;font-size:14px;color:var(--soft);font-weight:600;min-height:44px}
.fl .file{flex:0 0 auto;position:relative;overflow:hidden;color:#fff;font-size:14px}
.file input{position:absolute;inset:0;opacity:0;cursor:pointer}
.fl .chk{display:flex;align-items:center;gap:6px;flex:0 0 auto;margin:0;color:#fff;font-weight:500}
.chk input{margin:0;width:18px;height:18px;accent-color:var(--gold)}
.fl-acc{display:flex;align-items:center;gap:8px;margin-top:16px}
.fl-acc small{flex:1;color:var(--soft);font-size:14px}
.fl-bt{display:flex;gap:8px;margin-left:auto}
.ac-l{border-top:1px solid var(--line);padding-bottom:6px}
.ac-h{display:flex;align-items:center;gap:8px;padding:12px 22px 2px}
.ac-h b{font-size:13px;text-transform:uppercase;letter-spacing:.07em;color:var(--soft);font-weight:600}
.ac-h small{color:var(--soft);font-size:13px}
.ac-h .lk{margin-left:auto}
.ac{margin-left:22px}
.ac+.ac{border-top:1px solid var(--line)}
.ac-v{display:flex;align-items:center;gap:14px;padding:12px 14px 12px 0;min-height:68px}
.ac-av{width:40px;height:40px;border-radius:50%;background:#ffc1071c;color:var(--gold);display:grid;place-items:center;font-weight:700;font-size:17px;flex:none}
.ac-q{flex:1 1 160px;display:flex;flex-direction:column;line-height:1.3}
.ac-q b{font-size:17px;font-weight:600;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.ac-q .mono{color:var(--soft);font-size:14px}
.ac-lim{color:#e3b341;font-size:13px;margin-top:1px}
.ac-p{display:flex;align-items:center}
.ac-p>b{font-size:16px;color:#fff;min-width:118px;font-weight:500}
.ac-no{color:#ffb38a;font-size:14px}
.ac-u{color:var(--soft);font-size:14px;min-width:104px;text-align:right}
.ac.off .ac-v>:not(.ib){opacity:.55}
.ac-e{padding:14px 22px 16px 0}
.ac-x{display:flex;gap:18px;margin-top:8px}.ac-x form{margin:0}
.ac-nuevo{padding:16px 22px 16px 0}
.ac-vacio{margin:0;padding:8px 22px 14px;color:#ffb38a;font-size:16px}
.lst{padding:4px 0}
.lst .ac-nuevo+.ac{border-top:1px solid var(--line)}
.es-lim{display:flex;align-items:center;gap:8px;margin:0}
.es-lim input{width:84px;min-height:40px;padding:8px 10px;text-align:right;font-size:16px}
.es-lim span{color:var(--soft);font-size:14px;min-width:66px}
@media (max-width:640px){
  .sec-h h2{font-size:22px}
  .sec-h .btn{white-space:nowrap;flex:none}
  .cl-h{flex-wrap:wrap;padding:18px 18px 14px;gap:14px}
  .cl-h .klogo{width:52px;height:52px}
  .cl-t{flex:1 1 calc(100% - 70px)}
  .cl-r{width:100%}
  .cl-m>.cl-pg{flex-basis:100%}.cl-m>.cl-pg:before{display:none}
  .cl-n{margin-right:auto}
  .cl-ok,.cl-datos{margin-left:18px;margin-right:18px}
  .ac-h{padding:12px 18px 2px}.ac{margin-left:18px}.ac-vacio{padding:8px 18px 14px}
  .ac-v{flex-wrap:wrap;gap:4px 12px}
  .ac-q{flex:1 1 calc(100% - 110px)}
  .ac-p{order:5;margin-left:52px}
  .ac-p>b{min-width:0;margin-right:4px}
  .ac-u{order:6;min-width:0;margin-left:auto;font-size:13px}
  .sm-no{display:none}
  .ac-e,.ac-nuevo{padding-right:18px}
  .fl label,.fl label.corto{flex:1 1 100%}
  .fl label.cel{flex:1 1 0}.fl label.cel+label.corto{flex:0 0 96px}
  .fl-bt{width:100%}.fl-bt .btn{flex:1}
  .fl-acc{flex-wrap:wrap}.fl-acc small{flex:1 1 100%}
  .es-lim{order:5;margin-left:52px}
}
.edbox h3{margin:0 0 10px;font-size:16px}
.aj{display:flex;align-items:flex-end;gap:14px;flex-wrap:wrap;padding:12px;border-radius:12px;background:#0d0d0d}
.ajx{display:flex;gap:18px;flex-wrap:wrap;align-items:flex-start;flex:1}
.pv-wrap{display:flex;flex-direction:column;align-items:center;gap:6px}
.pv{position:relative;display:block;overflow:hidden;border-radius:12px;box-shadow:inset 0 0 0 1px var(--line);background:#ffffff0a}
.pv.logo{width:150px;height:80px}.pv.footer{width:300px;height:50px}.pv.lateral_izq,.pv.lateral_der{width:64px;height:240px}
.pv.claro{background:#fff}.pv.ninguno{background:repeating-conic-gradient(#ffffff0d 0 25%,transparent 0 50%) 0 0/14px 14px}
.pv img{display:block;width:100%;height:100%}
.pv.logo img{padding:10px 14px}
.pv img[hidden]{display:none}
.pv-vacio{position:absolute;inset:0;display:grid;place-items:center;font-style:normal;font-size:12px;color:var(--soft)}
.pv img:not([hidden]) + .pv-vacio{display:none}
.pv-lab{font-size:11px;color:var(--soft)}
.aj-ctrls{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 18px;flex:1;min-width:260px}
.aj-g{display:flex;flex-direction:column;gap:6px}
.aj-g>span{font-size:12px;font-weight:600;color:var(--soft)}
.aj-g output{color:var(--gold);font-weight:700;margin-left:4px}
.aj-g input[type=range]{accent-color:var(--gold);width:100%}
.aj-f{display:flex;gap:6px;flex-wrap:wrap}
.aj-f label{margin:0;padding:6px 11px;border-radius:999px;background:var(--fill);font-size:13px;font-weight:500;cursor:pointer}
.aj-f label:has(input:checked){background:#ffc10726;color:var(--gold)}
.aj-f input{display:none}
@media(max-width:640px){.aj-ctrls{grid-template-columns:1fr}}
@media(max-width:640px){.tiles{grid-template-columns:repeat(2,1fr)}}
@media(max-width:640px){.hide-sm{display:none}.thumb{width:80px;height:40px}}
</style>
</head>
<body>
<div class="wrap">
<?php if ($flash): ?><div class="flash<?= $flash[1] ? ' err' : '' ?>"><?= h($flash[0]) ?></div><?php endif; ?>

<?php if (!$logueado): ?>
  <div class="box login">
    <div class="brand"><?= marcaAdmin($pdo) ?><small>Panel de administración</small></div>
    <?php if ($hashGuardado === ''): ?>
      <p class="sub" style="margin-top:14px">Primera vez: creá la contraseña del panel. Mínimo 8 caracteres.</p>
      <form method="post"><input type="hidden" name="accion" value="crear_pass">
        <label for="p">Nueva contraseña</label><input type="password" id="p" name="pass" required minlength="8" autocomplete="new-password">
        <p style="margin-top:16px"><button class="btn">Crear contraseña</button></p></form>
    <?php else: ?>
      <form method="post" style="margin-top:14px"><input type="hidden" name="accion" value="login">
        <label for="p">Contraseña</label><input type="password" id="p" name="pass" required autocomplete="current-password" autofocus>
        <p style="margin-top:16px"><button class="btn">Entrar</button></p></form>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="top">
    <div class="brand"><?= marcaAdmin($pdo) ?><small>Panel de administración</small></div>
    <div class="acts"><a class="btn sec sm" href="index.php" target="_blank" style="text-decoration:none">Ver sitio</a><a class="btn sec sm" href="?salir=1" style="text-decoration:none">Salir</a></div>
  </div>
  <nav>
    <?php foreach (['visitas' => 'Visitas', 'contactos' => 'Contactos', 'ciudades' => 'Ciudades', 'ajustes' => 'Ajustes', 'logo' => 'Logo', 'banners' => 'Banners', 'avisos' => 'Avisos', 'clubes' => 'Clubes', 'partidos' => 'Partidos', 'cuentas' => 'Cuentas'] as $k => $v): ?>
      <a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= $v ?></a>
    <?php endforeach; ?>
  </nav>

  <?php if ($tab === 'ajustes'): ?>
    <form method="post" class="box">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="ajustes"><input type="hidden" name="tab" value="ajustes">
      <h2>Ajustes generales</h2><p class="sub">Se aplican en el sitio apenas guardás.</p>
      <p class="hint" style="margin-top:0">Las ciudades se manejan en la pestaña <a href="?tab=ciudades">Ciudades</a>.</p>
      <label for="titulo">Título de la portada</label>
      <input type="text" id="titulo" name="titulo" maxlength="80" value="<?= h(leerAjuste($pdo, 'titulo', '¿Te falta uno?')) ?>">
      <label for="subtitulo">Subtítulo</label>
      <input type="text" id="subtitulo" name="subtitulo" maxlength="160" value="<?= h(leerAjuste($pdo, 'subtitulo', 'Jugadores disponibles para sumarse a tu partido en {ciudad}.')) ?>">
      <p class="hint">Escribí {ciudad} donde quieras que aparezca el nombre de la ciudad que está mirando el jugador.</p>

      <h2 style="margin-top:26px">Horarios y partidos</h2>
      <div class="row">
        <div><label for="ph">Primer horario</label><input type="text" id="ph" name="primer_horario" placeholder="07:00" value="<?= h(leerAjuste($pdo, 'primer_horario', '07:00')) ?>"></div>
        <div><label for="uh">Último horario</label><input type="text" id="uh" name="ultimo_horario" placeholder="21:30" value="<?= h(leerAjuste($pdo, 'ultimo_horario', '21:30')) ?>"></div>
        <div><label for="du">Duración del partido (min)</label><input type="number" id="du" name="duracion" min="30" max="240" step="15" value="<?= h(leerAjuste($pdo, 'duracion', '90')) ?>"></div>
      </div>
      <p class="hint">Los horarios van cada 30 minutos: en punto o y media (por ejemplo 08:00 o 21:30).</p>

      <h2 style="margin-top:26px">Opciones de la app</h2>
      <?php foreach ([
          'permitir_pareja'       => 'Permitir publicar en pareja',
          'permitir_manana'       => 'Permitir publicar para mañana',
          'mostrar_como_funciona' => 'Mostrar el link "¿Cómo funciona?"',
      ] as $k => $txt): ?>
        <label class="check"><input type="checkbox" name="<?= $k ?>" <?= leerAjuste($pdo, $k, '1') === '1' ? 'checked' : '' ?>> <?= h($txt) ?></label>
      <?php endforeach; ?>
      <label class="check"><input type="checkbox" name="cuentas_activas" <?= leerAjuste($pdo, 'cuentas_activas', '0') === '1' ? 'checked' : '' ?>> Cuentas de jugadores (registro con email)</label>
      <p class="hint" style="margin-top:0">Apagado: no aparece en el menú y /cuenta solo lo podés usar vos, para probar. Antes de prenderlo, el correo tiene que estar configurado en el servidor (data/correo.php).</p>
      <label for="li">Límite anti-spam: 1 aviso por IP y por celular cada (horas)</label>
      <input type="number" id="li" name="limite_horas" min="0" max="24" value="<?= h(leerAjuste($pdo, 'limite_horas', '4')) ?>" style="max-width:160px">
      <p class="hint">0 = sin límite. El límite de 1 aviso por WhatsApp por día se mantiene siempre.</p>

      <h2 style="margin-top:26px">Contactos</h2>
      <div class="row">
        <div><label for="lc">Jugadores que puede contactar una persona por día</label><input type="number" id="lc" name="limite_contactos" min="0" max="500" value="<?= h(leerAjuste($pdo, 'limite_contactos', '10')) ?>"></div>
      </div>
      <p class="hint">0 = sin límite. Se cuenta por celular y por dispositivo. Por conexión se permite el triple, porque las redes móviles a veces comparten IP.</p>
      <p style="margin-top:20px"><button class="btn">Guardar ajustes</button></p>
    </form>

    <form method="post" class="box">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="pass_cambiar"><input type="hidden" name="tab" value="ajustes">
      <h2>Cambiar contraseña</h2>
      <div class="row">
        <div><label for="pa">Contraseña actual</label><input type="password" id="pa" name="actual" required autocomplete="current-password"></div>
        <div><label for="pn">Nueva contraseña</label><input type="password" id="pn" name="nueva" required minlength="8" autocomplete="new-password"></div>
      </div>
      <p style="margin-top:16px"><button class="btn sec">Cambiar contraseña</button></p>
    </form>

  <?php elseif ($tab === 'logo'): $logo = leerAjuste($pdo, 'logo'); ?>
    <div class="box">
      <h2>Logo</h2><p class="sub">Reemplaza al logo de la barra superior. Ideal: PNG con fondo transparente, unos 200 × 50 px.</p>
      <div class="logo-prev">
        <?php if ($logo): ?><img src="<?= h($logo) ?>" alt="Logo actual"><?php else: ?><span class="brand">ESTOY <b>padel<sup>®</sup></b></span><span class="hint">(logo original)</span><?php endif; ?>
      </div>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="logo"><input type="hidden" name="tab" value="logo">
        <label for="lf">Subir nuevo logo (JPG, PNG, WEBP o GIF, hasta 1 MB)</label>
        <input type="file" id="lf" name="logo" accept="image/png,image/jpeg,image/webp,image/gif" required>
        <p style="margin-top:16px"><button class="btn">Subir logo</button></p>
      </form>
      <?php if ($logo): ?>
        <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="logo_quitar"><input type="hidden" name="tab" value="logo">
          <button class="btn del sm">Volver al logo original</button></form>
      <?php endif; ?>
    </div>
    <?php $hero = leerAjuste($pdo, 'hero'); ?>
    <div class="box">
      <h2>Foto del hero (portada en computadora)</h2><p class="sub">La foto grande detrás de "¿Te falta uno?". Se muestra siempre en blanco y negro. Ideal: horizontal, 1800 × 1000 px o más, con la acción hacia la derecha. Hasta 1 MB.</p>
      <?php if ($hero): ?><img src="<?= h($hero) ?>" alt="Foto actual del hero" style="display:block;width:100%;max-width:560px;aspect-ratio:16/9;object-fit:cover;border-radius:14px;filter:grayscale(1) contrast(1.18);margin:6px 0 14px"><?php else: ?><p class="hint" style="margin:0 0 12px">Todavía no hay foto: el hero se muestra con fondo oscuro.</p><?php endif; ?>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="hero"><input type="hidden" name="tab" value="logo">
        <input type="file" name="hero" accept="image/png,image/jpeg,image/webp" required>
        <p style="margin-top:14px"><button class="btn"><?= $hero ? 'Cambiar foto' : 'Subir foto' ?></button></p>
      </form>
      <?php if ($hero): ?><form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="hero_quitar"><input type="hidden" name="tab" value="logo"><button class="btn del sm">Quitar foto</button></form><?php endif; ?>
    </div>

  <?php elseif ($tab === 'banners'): $banners = $pdo->query("SELECT * FROM banners ORDER BY ubicacion, orden, id")->fetchAll(); ?>
    <?php $bOn = ajuste('banners_on', '1') === '1'; ?>
    <form method="post" class="box master<?= $bOn ? ' on' : '' ?>"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="banners_todos"><input type="hidden" name="tab" value="banners">
      <div><h2>Auspiciantes en el sitio</h2><p class="sub" style="margin:0"><?= $bOn ? 'Encendido: se muestran los banners y logos activos.' : 'Apagado: no se muestra ningún banner ni logo. Tu configuración queda guardada.' ?></p></div>
      <button class="sw" role="switch" aria-checked="<?= $bOn ? 'true' : 'false' ?>" aria-label="Mostrar auspiciantes"><span></span></button>
    </form>
    <form method="post" enctype="multipart/form-data" class="box">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="banner_nuevo"><input type="hidden" name="tab" value="banners">
      <h2>Nuevo auspiciante</h2>
      <p class="sub">1. Elegí dónde va &nbsp;·&nbsp; 2. Subí la imagen</p>
      <div class="tiles" role="radiogroup" aria-label="Dónde va"><label class="tile"><input type="radio" name="ubicacion" value="logo" checked><svg viewBox="0 0 64 48" width="64" height="48" aria-hidden="true"><rect x="1" y="1" width="62" height="46" rx="5" fill="#0d0d0d" stroke="#ffffff26"/><rect x="8" y="6" width="48" height="4" rx="2" fill="#ffffff1f"/><rect x="16" y="14" width="32" height="12" rx="2" fill="#ffffff14"/><rect x="6" y="38" width="8" height="5" rx="1.5" fill="#ffc107"/><rect x="17" y="38" width="8" height="5" rx="1.5" fill="#ffc107"/><rect x="28" y="38" width="8" height="5" rx="1.5" fill="#ffc107"/><rect x="39" y="38" width="8" height="5" rx="1.5" fill="#ffc107"/><rect x="50" y="38" width="8" height="5" rx="1.5" fill="#ffc107"/></svg><b>Logo carrusel</b><small>300 × 150 · PNG sin fondo</small></label><label class="tile"><input type="radio" name="ubicacion" value="footer"><svg viewBox="0 0 64 48" width="64" height="48" aria-hidden="true"><rect x="1" y="1" width="62" height="46" rx="5" fill="#0d0d0d" stroke="#ffffff26"/><rect x="8" y="6" width="48" height="4" rx="2" fill="#ffffff1f"/><rect x="16" y="14" width="32" height="12" rx="2" fill="#ffffff14"/><rect x="8" y="30" width="48" height="7" rx="2" fill="#ffc107"/></svg><b>Banner footer</b><small>1200 × 200</small></label><label class="tile"><input type="radio" name="ubicacion" value="lateral_izq"><svg viewBox="0 0 64 48" width="64" height="48" aria-hidden="true"><rect x="1" y="1" width="62" height="46" rx="5" fill="#0d0d0d" stroke="#ffffff26"/><rect x="8" y="6" width="48" height="4" rx="2" fill="#ffffff1f"/><rect x="16" y="14" width="32" height="12" rx="2" fill="#ffffff14"/><rect x="3" y="12" width="7" height="30" rx="2" fill="#ffc107"/></svg><b>Lateral izquierdo</b><small>160 × 600</small></label><label class="tile"><input type="radio" name="ubicacion" value="lateral_der"><svg viewBox="0 0 64 48" width="64" height="48" aria-hidden="true"><rect x="1" y="1" width="62" height="46" rx="5" fill="#0d0d0d" stroke="#ffffff26"/><rect x="8" y="6" width="48" height="4" rx="2" fill="#ffffff1f"/><rect x="16" y="14" width="32" height="12" rx="2" fill="#ffffff14"/><rect x="54" y="12" width="7" height="30" rx="2" fill="#ffc107"/></svg><b>Lateral derecho</b><small>160 × 600</small></label></div>
      <div class="row">
        <div><label for="bn">Auspiciante</label><input type="text" id="bn" name="nombre" maxlength="60" required placeholder="Ej: Club Norte"></div>
        <div><label for="bl">Link <span class="opc">(opcional)</span></label><input type="url" id="bl" name="link" placeholder="https://..." maxlength="300"></div>
      </div>
      <div class="row">
        <div><label for="bc">Ciudad</label><select id="bc" name="ciudad_id"><option value="0">Todas las ciudades</option><?php foreach ($todasCiudades as $cid => $cn): ?><option value="<?= (int) $cid ?>"><?= h($cn) ?></option><?php endforeach; ?></select></div>
        <div><label for="bo">Orden <span class="opc">(1 = primero)</span></label><input type="number" id="bo" name="orden" value="0"></div>
      </div>
      <label for="bi">Imagen</label>
      <label class="drop" for="bi"><input type="file" id="bi" name="imagen" accept="image/png,image/jpeg,image/webp,image/gif" required><span id="biTxt"><b>Elegí la imagen</b> · hasta 1 MB</span></label>
      <div id="movilBox" class="movil-box" hidden>
        <div><b>📱 Versión para celular y tablet</b> <span class="hint">(opcional) · horizontal 800 × 400</span>
        <p class="hint" style="margin:4px 0 0">En celular conviene una pieza más alta, con menos texto y el botón más grande. <b>Banner footer:</b> se usa en celulares en vez del 1200 × 200. <b>Laterales:</b> van debajo del carrusel, 2 por fila en tablet y uno rotando a todo el ancho en celular. Si no subís esta versión, se muestra la de computadora achicada.</p></div>
        <label class="drop"><input type="file" name="imagen_movil" accept="image/png,image/jpeg,image/webp,image/gif" onchange="if(this.files[0])this.nextElementSibling.textContent='Versión celular: '+this.files[0].name"><span><b>Elegí la versión horizontal</b> · hasta 1 MB</span></label>
      </div>
      <div id="nuevoAj" style="margin-top:14px"><?= controlesImagen([], 'logo') ?></div>
      <p style="margin-top:16px"><button class="btn">Agregar</button></p>
    </form>
    <div class="box">
      <h2><span id="bcTit">Cargados</span> <span id="bcN" class="tag on"></span></h2>
<?php $cu = array_count_values(array_column($banners, 'ubicacion')); ?>
      <div class="chips" id="bcFiltro" role="tablist" style="margin:4px 0 12px">
        <button type="button" data-f="todos">Todos <small><?= count($banners) ?></small></button>
        <button type="button" data-f="logo">Logos carrusel <small><?= $cu['logo'] ?? 0 ?></small></button>
        <button type="button" data-f="footer">Banner footer <small><?= $cu['footer'] ?? 0 ?></small></button>
        <button type="button" data-f="lateral_izq">Lateral izq. <small><?= $cu['lateral_izq'] ?? 0 ?></small></button>
        <button type="button" data-f="lateral_der">Lateral der. <small><?= $cu['lateral_der'] ?? 0 ?></small></button>
      </div>
      <p class="sub" id="bcVacio" hidden>Todavía no cargaste ninguno de este tipo.</p>
      <?php if (!$banners): ?><p class="sub">Todavía no hay banners.</p><?php else: ?>
      <table id="bcTabla">
        <tr><th>Imagen</th><th>Auspiciante</th><th class="hide-sm">Ubicación</th><th class="hide-sm">Ciudad</th><th>Estado</th><th></th></tr>
        <?php foreach ($banners as $b): ?>
          <tbody data-u="<?= h($b['ubicacion']) ?>">
          <tr>
            <td><img class="thumb" src="<?= h($b['imagen']) ?>" alt=""></td>
            <td><strong><?= h($b['nombre']) ?></strong><?php if (in_array($b['ubicacion'], ['lateral_izq', 'lateral_der', 'footer'], true)): ?> <span class="tag<?= !empty($b['imagen_movil']) ? ' on' : '' ?>" title="Versión para celular y tablet"><?= !empty($b['imagen_movil']) ? '📱 con versión celular' : '📱 sin versión celular' ?></span><?php endif; ?><?php if ($b['link']): ?><br><a class="hint" href="<?= h($b['link']) ?>" target="_blank" rel="noopener"><?= h(mb_strimwidth($b['link'], 0, 40, '…')) ?></a><?php endif; ?></td>
            <td class="hide-sm"><?= h($ubicaciones[$b['ubicacion']] ?? $b['ubicacion']) ?> · <?= (int) $b['orden'] ?></td>
            <td class="hide-sm"><?= $b['ciudad_id'] ? h($todasCiudades[$b['ciudad_id']] ?? '—') : 'Todas' ?></td>
            <td><span class="tag<?= $b['activo'] ? ' on' : '' ?>"><?= $b['activo'] ? 'Activo' : 'Pausado' ?></span></td>
            <td><div class="acts">
              <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="banner_estado"><input type="hidden" name="tab" value="banners"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>"><button class="btn sec sm ico" title="<?= $b['activo'] ? 'Pausar' : 'Activar' ?>" aria-label="<?= $b['activo'] ? 'Pausar' : 'Activar' ?>"><?= $b['activo'] ? '<svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="6" y="5" width="4" height="14" rx="1"/><rect x="14" y="5" width="4" height="14" rx="1"/></svg>' : '<svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 4.5v15a1 1 0 0 0 1.5.86l12-7.5a1 1 0 0 0 0-1.72l-12-7.5A1 1 0 0 0 7 4.5z"/></svg>' ?></button></form>
              <button type="button" class="btn sec sm ico" title="Modificar" aria-label="Modificar" onclick="document.getElementById('ed<?= (int) $b['id'] ?>').classList.toggle('abierto');this.classList.toggle('on')"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg></button>
              <form method="post" onsubmit="return confirm('¿Eliminar este banner?')"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="banner_borrar"><input type="hidden" name="tab" value="banners"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>"><button class="btn del sm ico" title="Eliminar" aria-label="Eliminar"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1L5 6M10 11v6M14 11v6"/></svg></button></form>
            </div></td>
          </tr>
          <tr class="editar" id="ed<?= (int) $b['id'] ?>"><td colspan="6">
            <form method="post" enctype="multipart/form-data" class="edbox"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="tab" value="banners"><input type="hidden" name="accion" value="banner_editar"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
              <h3>Modificar «<?= h($b['nombre']) ?>»</h3>
              <div class="row">
                <div><label>Auspiciante</label><input type="text" name="nombre" value="<?= h($b['nombre']) ?>" maxlength="60" required></div>
                <div><label>Link (opcional)</label><input type="url" name="link" value="<?= h((string) $b['link']) ?>" placeholder="https://…"></div>
              </div>
              <div class="row">
                <div><label>Dónde va</label><select name="ubicacion"><?php foreach ($ubicaciones as $uk => $un): ?><option value="<?= h($uk) ?>"<?= $uk === $b['ubicacion'] ? ' selected' : '' ?>><?= h($un) ?></option><?php endforeach; ?></select></div>
                <div><label>Ciudad</label><select name="ciudad_id"><option value="0">Todas las ciudades</option><?php foreach ($todasCiudades as $cid => $cn): ?><option value="<?= (int) $cid ?>"<?= (int) $b['ciudad_id'] === (int) $cid ? ' selected' : '' ?>><?= h($cn) ?></option><?php endforeach; ?></select></div>
                <div><label>Orden</label><input type="number" name="orden" value="<?= (int) $b['orden'] ?>"></div>
              </div>
              <label>Cambiar imagen (opcional)</label>
              <label class="drop"><input type="file" name="imagen" accept="image/png,image/jpeg,image/webp,image/gif" onchange="if(this.files[0]){this.nextElementSibling.textContent='Nueva imagen: '+this.files[0].name;const im=this.form.querySelector('.pv img');if(im){im.src=URL.createObjectURL(this.files[0]);im.hidden=false;}}"><span><b>Elegí otra imagen</b> · si no elegís, queda la actual</span></label>
              <div class="movil-box movil-ed"<?= in_array($b['ubicacion'], ['lateral_izq', 'lateral_der', 'footer'], true) ? '' : ' hidden' ?>>
                <div><b>📱 Versión para celular y tablet</b> <span class="hint">horizontal 800 × 400</span></div>
                <?php if (!empty($b['imagen_movil'])): ?><div style="display:flex;align-items:center;gap:12px"><img src="<?= h($b['imagen_movil']) ?>" alt="" style="width:160px;aspect-ratio:2/1;object-fit:cover;border-radius:10px"><label style="display:flex;gap:6px;align-items:center;margin:0;font-weight:500"><input type="checkbox" name="quitar_movil" value="1"> Quitar versión celular</label></div><?php endif; ?>
                <label class="drop"><input type="file" name="imagen_movil" accept="image/png,image/jpeg,image/webp,image/gif" onchange="if(this.files[0])this.nextElementSibling.textContent='Versión celular: '+this.files[0].name"><span><b><?= empty($b['imagen_movil']) ? 'Subir versión horizontal' : 'Cambiar versión horizontal' ?></b> · opcional</span></label>
              </div>
              <label style="margin-top:16px">Cómo se ve la imagen</label>
              <?= controlesImagen($b, $b['ubicacion']) ?>
              <p style="margin-top:14px;display:flex;gap:8px"><button class="btn sm">Guardar cambios</button><button type="button" class="btn sec sm" onclick="this.closest('tr').classList.remove('abierto')">Cancelar</button></p>
            </form>
          </td></tr>
          </tbody>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </div>

  <?php elseif ($tab === 'visitas'):
      // Filtro por ciudad: 0 = todas (totales generales)
      $vc = (int) ($_GET['ciudad'] ?? 0);
      if (!isset($todasCiudades[$vc])) $vc = 0;
      $tabla = $vc ? 'estadisticas_ciudad' : 'estadisticas';
      $cond  = $vc ? " AND ciudad_id = {$vc}" : '';
      $suma = function (string $desde) use ($pdo, $tabla, $cond): array {
          $q = $pdo->prepare("SELECT COALESCE(SUM(vistas),0) v, COALESCE(SUM(unicos),0) u, COALESCE(SUM(avisos),0) a, COALESCE(SUM(contactos),0) c FROM {$tabla} WHERE fecha >= :d{$cond}");
          $q->execute([':d' => $desde]);
          return $q->fetch();
      };
      $periodos = [
          'Hoy'            => $suma(date('Y-m-d')),
          'Últimos 7 días' => $suma(date('Y-m-d', strtotime('-6 days'))),
          'Últimos 30 días'=> $suma(date('Y-m-d', strtotime('-29 days'))),
          'Desde el inicio'=> $suma('0000-00-00'),
      ];
      // Últimos 30 días, completando los días sin visitas con 0
      $q = $pdo->prepare("SELECT fecha, vistas, unicos, avisos, contactos FROM {$tabla} WHERE fecha >= :d{$cond}");
      $q->execute([':d' => date('Y-m-d', strtotime('-29 days'))]);
      $porDia = [];
      foreach ($q as $r) $porDia[$r['fecha']] = $r;
      $dias = [];
      for ($i = 29; $i >= 0; $i--) {
          $f = date('Y-m-d', strtotime("-{$i} days"));
          $dias[] = ['fecha' => $f, 'vistas' => (int) ($porDia[$f]['vistas'] ?? 0), 'unicos' => (int) ($porDia[$f]['unicos'] ?? 0), 'avisos' => (int) ($porDia[$f]['avisos'] ?? 0), 'contactos' => (int) ($porDia[$f]['contactos'] ?? 0)];
      }
      $maxU = max(1, max(array_column($dias, 'unicos')));
      $meses = $pdo->query("SELECT substr(fecha,1,7) mes, SUM(vistas) v, SUM(unicos) u, SUM(avisos) a, SUM(contactos) c FROM {$tabla} WHERE 1=1{$cond} GROUP BY mes ORDER BY mes DESC")->fetchAll();
      $nombresMes = ['01'=>'Enero','02'=>'Febrero','03'=>'Marzo','04'=>'Abril','05'=>'Mayo','06'=>'Junio','07'=>'Julio','08'=>'Agosto','09'=>'Septiembre','10'=>'Octubre','11'=>'Noviembre','12'=>'Diciembre']; ?>
    <div class="box">
      <?php if (count($todasCiudades) > 1): ?>
      <form method="get" style="float:right;margin:0"><input type="hidden" name="tab" value="visitas">
        <select name="ciudad" onchange="this.form.submit()" style="margin:0" aria-label="Ciudad"><option value="0">Todas las ciudades</option><?php foreach ($todasCiudades as $cid => $cn): ?><option value="<?= (int) $cid ?>" <?= $vc === (int) $cid ? 'selected' : '' ?>><?= h($cn) ?></option><?php endforeach; ?></select></form>
      <?php endif; ?>
      <h2>Visitas<?= $vc ? ' · ' . h($todasCiudades[$vc]) : '' ?></h2><p class="sub">Visitantes únicos = personas distintas por día. Páginas vistas = cada vez que se abre el sitio. No cuenta bots.</p>
      <div class="kpis">
        <?php foreach ($periodos as $nom => $p): ?>
          <div class="kpi"><span><?= h($nom) ?></span><b><?= number_format((int) $p['u'], 0, ',', '.') ?></b><small>únicos · <?= number_format((int) $p['v'], 0, ',', '.') ?> vistas · <?= (int) $p['a'] ?> avisos · <?= (int) $p['c'] ?> contactos</small></div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="box">
      <h2>Últimos 30 días</h2><p class="sub">Visitantes únicos por día. Pasá el mouse por una barra para ver el detalle.</p>
      <div class="bars">
        <?php foreach ($dias as $d): $alto = round($d['unicos'] / $maxU * 100); ?>
          <div class="bar" title="<?= h(date('d/m', strtotime($d['fecha']))) ?>: <?= $d['unicos'] ?> únicos, <?= $d['vistas'] ?> vistas, <?= $d['avisos'] ?> avisos, <?= $d['contactos'] ?> contactos">
            <i style="height:<?= max($d['unicos'] ? 3 : 0, $alto) ?>%"></i>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="bars-x"><span><?= h(date('d/m', strtotime($dias[0]['fecha']))) ?></span><span>Hoy</span></div>
    </div>
    <div class="box">
      <h2>Histórico por mes</h2>
      <?php if (!$meses): ?><p class="sub">Todavía no hay visitas registradas.</p><?php else: ?>
      <table>
        <tr><th>Mes</th><th style="text-align:right">Únicos</th><th style="text-align:right">Vistas</th><th style="text-align:right">Avisos</th><th style="text-align:right">Contactos</th></tr>
        <?php foreach ($meses as $m): ?>
          <tr><td><?= h(($nombresMes[substr($m['mes'], 5, 2)] ?? '') . ' ' . substr($m['mes'], 0, 4)) ?></td>
              <td style="text-align:right"><?= number_format((int) $m['u'], 0, ',', '.') ?></td>
              <td style="text-align:right"><?= number_format((int) $m['v'], 0, ',', '.') ?></td>
              <td style="text-align:right"><?= (int) $m['a'] ?></td>
              <td style="text-align:right"><?= (int) $m['c'] ?></td></tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </div>

  <?php elseif ($tab === 'ciudades'):
      $lista = $pdo->query("SELECT c.*, (SELECT COUNT(*) FROM disponibilidades d WHERE d.ciudad_id = c.id) avisos, (SELECT COUNT(*) FROM banners b WHERE b.ciudad_id = c.id) nban,
                                   (SELECT COALESCE(SUM(unicos),0) FROM estadisticas_ciudad e WHERE e.ciudad_id = c.id AND e.fecha >= '" . date('Y-m-d', strtotime('-29 days')) . "') u30
                            FROM ciudades c ORDER BY c.orden, c.nombre")->fetchAll(); ?>
    <form method="post" class="box"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="ciudad_nueva"><input type="hidden" name="tab" value="ciudades">
      <h2>Nueva ciudad</h2>
      <p class="sub">Cada ciudad tiene sus propios avisos y su propio link para compartir. La primera vez, el jugador elige su ciudad en "¿Dónde jugás?" y queda recordada.</p>
      <div class="row">
        <div><label for="nc">Nombre</label><input type="text" id="nc" name="nombre" maxlength="60" required placeholder="Ej: Villa Carlos Paz"></div>
        <div><label for="ns">Link (opcional)</label><input type="text" id="ns" name="slug" maxlength="50" placeholder="Se arma solo: villa-carlos-paz"></div>
        <div><label for="no">Orden</label><input type="number" id="no" name="orden" value="0"></div>
      </div>
      <p style="margin-top:16px"><button class="btn">Agregar ciudad</button></p>
    </form>
    <?php
      $ico = [
        'pausa'  => '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="6" y="5" width="4" height="14" rx="1"/><rect x="14" y="5" width="4" height="14" rx="1"/></svg>',
        'play'   => '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 4.5v15a1 1 0 0 0 1.5.86l12-7.5a1 1 0 0 0 0-1.72l-12-7.5A1 1 0 0 0 7 4.5z"/></svg>',
        'flask'  => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 3h6M10 3v6L4.5 18.5A1.7 1.7 0 0 0 6 21h12a1.7 1.7 0 0 0 1.5-2.5L14 9V3"/><path d="M7 15h10"/></svg>',
        'check'  => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>',
        'magia'  => '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2l1.8 5.2L19 9l-5.2 1.8L12 16l-1.8-5.2L5 9l5.2-1.8zM19 14l.9 2.1L22 17l-2.1.9L19 20l-.9-2.1L16 17l2.1-.9zM5 15l.7 1.6L7.3 17l-1.6.7L5 19.3l-.7-1.6L2.7 17l1.6-.4z"/></svg>',
        'escoba' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M6 6l1 14a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1l1-14"/></svg>',
        'lapiz'  => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>',
        'tacho'  => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1L5 6M10 11v6M14 11v6"/></svg>',
        'copiar' => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1"/></svg>',
        'abrir'  => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3h7v7M21 3l-9 9M19 14v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h5"/></svg>',
      ];
      $oculto = fn(string $accion, int $id) => '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="accion" value="' . $accion . '"><input type="hidden" name="tab" value="ciudades"><input type="hidden" name="id" value="' . $id . '">';
    ?>
    <h2 style="margin:6px 2px 12px">Ciudades (<?= count($lista) ?>)</h2>
    <?php foreach ($lista as $c): $link = $baseUrl . '?c=' . $c['slug']; $id = (int) $c['id']; ?>
    <div class="box cc<?= $c['activa'] ? '' : ' off' ?>">
      <div class="cc-top">
        <div class="cc-nom">
          <h3><?= h($c['nombre']) ?></h3>
          <span class="tag<?= $c['activa'] ? ' on' : '' ?>"><?= $c['activa'] ? '● Activa' : 'Pausada' ?></span>
          <?php if ($c['demo']): ?><span class="tag demo"><?= $ico['flask'] ?> Demo</span><?php endif; ?>
        </div>
        <div class="cc-num"><div><b><?= (int) $c['avisos'] ?></b><small>avisos</small></div><div><b><?= (int) $c['u30'] ?></b><small>visitantes 30 días</small></div></div>
      </div>
      <div class="cc-link"><a href="<?= h($link) ?>" target="_blank" rel="noopener" title="Abrir"><?= $ico['abrir'] ?> <span><?= h($link) ?></span></a><button type="button" class="btn sec sm" data-link="<?= h($link) ?>" onclick="navigator.clipboard.writeText(this.dataset.link);this.lastChild.textContent=' Copiado'"><?= $ico['copiar'] ?><span> Copiar link</span></button></div>

      <?php if ($c['demo']): ?>
      <div class="cc-demo">
        <p><b>Avisos y partidos de ejemplo</b><span>Llená la ciudad con jugadores inventados y partidos de sus clubes que buscan gente, para hoy y mañana. Sumarse a un partido demo no guarda ningún dato.</span></p>
        <div class="acts">
          <form method="post" onsubmit="return confirm('¿Rellenar con avisos y partidos al azar? Se reemplazan los de ejemplo que haya.')"><?= $oculto('ciudad_rellenar', $id) ?><button class="btn sm"><?= $ico['magia'] ?> Rellenar avisos y partidos</button></form>
          <form method="post" onsubmit="return confirm('¿Borrar los avisos y partidos de ejemplo de esta ciudad?')"><?= $oculto('ciudad_vaciar', $id) ?><button class="btn sec sm"><?= $ico['escoba'] ?> Vaciar</button></form>
        </div>
        <?php $otras = array_filter($lista, fn($o) => (int) $o['id'] !== $id && !$o['demo']); if ($otras): ?>
        <form method="post" class="acts" style="flex-basis:100%;align-items:center" onsubmit="return confirm('¿Copiar los clubes de esa ciudad a esta ciudad demo? Se copian nombre, dirección y logo (sin usuario ni contraseña) y se arman partidos de ejemplo.')"><?= $oculto('ciudad_copiar_clubes', $id) ?>
          <label style="margin:0;font-weight:600;font-size:14px">Copiar clubes de</label>
          <select name="origen" style="width:auto;min-width:160px"><?php foreach ($otras as $o): ?><option value="<?= (int) $o['id'] ?>"><?= h($o['nombre']) ?></option><?php endforeach; ?></select>
          <button class="btn sec sm">Copiar clubes</button></form>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <div class="cc-acc">
        <form method="post"><?= $oculto('ciudad_estado', $id) ?><button class="btn sec sm" title="<?= $c['activa'] ? 'La ciudad deja de aparecer en el sitio. No se borra nada.' : 'La ciudad vuelve a aparecer en el sitio.' ?>"><?= $c['activa'] ? $ico['pausa'] . ' Pausar' : $ico['play'] . ' Activar' ?></button></form>
        <form method="post"><?= $oculto('ciudad_demo', $id) ?><button class="btn sec sm" title="<?= $c['demo'] ? 'Pasa a ser una ciudad real: el contacto abre WhatsApp.' : 'Demo: avisos de ejemplo, el contacto no abre WhatsApp.' ?>"><?= $c['demo'] ? $ico['check'] . ' Pasar a real' : $ico['flask'] . ' Pasar a demo' ?></button></form>
        <button type="button" class="btn sec sm" onclick="this.closest('.cc').classList.toggle('editando')"><?= $ico['lapiz'] ?> Editar</button>
        <form method="post" class="cc-del" data-msg="<?= h('¿Eliminar ' . $c['nombre'] . '?' . "\n\n" . 'Se borran también ' . (int) $c['avisos'] . ' avisos, ' . (int) $c['nban'] . ' banners propios y sus estadísticas de visitas.' . "\n\n" . 'No se puede deshacer.') ?>" onsubmit="return confirm(this.dataset.msg)"><?= $oculto('ciudad_borrar', $id) ?><button class="btn del sm"><?= $ico['tacho'] ?> Eliminar</button></form>
      </div>

      <form method="post" class="cc-edit"><?= $oculto('ciudad_editar', $id) ?>
        <div class="row">
          <div><label>Nombre</label><input type="text" name="nombre" value="<?= h($c['nombre']) ?>" maxlength="60"></div>
          <div><label>Link (?c=…)</label><input type="text" name="slug" value="<?= h($c['slug']) ?>" maxlength="50"></div>
          <div><label>Orden en la lista</label><input type="number" name="orden" value="<?= (int) $c['orden'] ?>"></div>
        </div>
        <p class="hint">Si cambiás el link, los que ya compartiste dejan de funcionar.</p>
        <p style="margin-top:12px"><button class="btn sm">Guardar cambios</button></p>
      </form>
    </div>
    <?php endforeach; ?>
    <div class="box" style="padding:14px 22px"><p class="hint" style="margin:0">
<b>Pausar</b> saca la ciudad del sitio sin borrar nada. <b>Demo</b> muestra avisos de ejemplo y el contacto no abre WhatsApp. <b>Eliminar</b> borra la ciudad con sus avisos, banners propios y estadísticas (los banners de "Todas las ciudades" no se tocan).</p>
    </div>

  <?php elseif ($tab === 'contactos'):
      $hoyC = date('Y-m-d');
      $q = $pdo->prepare("SELECT COUNT(*) total, COUNT(DISTINCT celular) personas FROM contactos WHERE fecha = :f");
      $q->execute([':f' => $hoyC]);
      $kHoy = $q->fetch();
      $celBloq = array_flip($pdo->query("SELECT valor FROM bloqueos WHERE tipo = 'cel'")->fetchAll(PDO::FETCH_COLUMN));
      $q = $pdo->prepare("SELECT celular, MAX(nombre) nombre, COUNT(DISTINCT aviso_id) n, MAX(id) ult FROM contactos WHERE fecha = :f GROUP BY celular ORDER BY n DESC LIMIT 10");
      $q->execute([':f' => $hoyC]);
      $top = $q->fetchAll();
      $log = $pdo->query("SELECT * FROM contactos ORDER BY id DESC LIMIT 200")->fetchAll();
      $bloqueos = $pdo->query("SELECT motivo, MIN(creado_en) creado_en, COUNT(*) n FROM bloqueos GROUP BY motivo ORDER BY creado_en DESC")->fetchAll();
      $limC = (int) leerAjuste($pdo, 'limite_contactos', '10');
      $especiales = $pdo->query("SELECT celular, nombre, limite FROM accesos_especiales ORDER BY nombre")->fetchAll();
      $celEsp = array_column($especiales, 'limite', 'celular');
      $etiqueta = function (string $cel) use ($celBloq, $celEsp): string {
          if (isset($celBloq[$cel])) return ' <span class="tag" style="background:#ff3b3022;color:#ff6b60">Bloqueado</span>';
          if (isset($celEsp[$cel])) return ' <span class="tag on">Acceso especial</span>';
          return '';
      };
      $acciones = function (array $c) use ($csrf, $celBloq): string {
          if (isset($celBloq[$c['celular']])) return '';
          $html = '<div style="display:flex;gap:6px;justify-content:flex-end;flex-wrap:wrap">';
          $html .= '<form method="post" onsubmit="return confirm(\'¿Bloquear a esta persona? No va a poder pedir más contactos.\')"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="accion" value="contacto_bloquear"><input type="hidden" name="tab" value="contactos"><input type="hidden" name="id" value="' . (int) ($c['ult'] ?? $c['id']) . '"><button class="btn del sm">Bloquear</button></form>';
          return $html . '</div>';
      }; ?>
    <div class="box">
      <h2>Contactos</h2><p class="sub">Cada vez que alguien pide el WhatsApp de un jugador queda registrado acá. Se guardan 90 días.</p>
      <div class="kpis">
        <div class="kpi"><span>Contactos hoy</span><b><?= (int) $kHoy['total'] ?></b><small>a jugadores distintos</small></div>
        <div class="kpi"><span>Personas que contactaron hoy</span><b><?= (int) $kHoy['personas'] ?></b><small>límite: <?= $limC ?: 'sin límite' ?> por día</small></div>
        <div class="kpi"><span>Bloqueados</span><b><?= count($bloqueos) ?></b><small>personas</small></div>
      </div>
    </div>
    <div class="box">
      <h2>Quién más contactó hoy</h2><p class="sub">Si alguien llega al límite todos los días o contacta a jugadores que no conoce, puede estar juntando números: bloquealo.</p>
      <?php if (!$top): ?><p class="sub">Hoy todavía nadie pidió contactos.</p><?php else: ?>
      <table>
        <tr><th>Persona</th><th class="hide-sm">Celular</th><th style="text-align:right">Jugadores</th><th></th></tr>
        <?php foreach ($top as $t): ?>
          <tr><td><?= h($t['nombre']) ?><?= $etiqueta($t['celular']) ?></td><td class="hide-sm"><?= h($t['celular']) ?></td>
              <td style="text-align:right"><b><?= (int) $t['n'] ?></b><?= $limC && $t['n'] >= $limC ? ' <span class="tag" style="background:#ff3b3022;color:#ff6b60">Llegó al límite</span>' : '' ?></td>
              <td><?= $acciones($t) ?></td></tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </div>
    <div class="box">
      <h2>Registro de actividad</h2><p class="sub">Últimos 200 contactos. "Conexión" y "Dispositivo" son códigos cifrados: si se repiten en nombres distintos, es la misma persona.</p>
      <?php if (!$log): ?><p class="sub">Todavía no hay contactos.</p><?php else: ?>
      <table>
        <tr><th>Cuándo</th><th>Quién</th><th>Contactó a</th><th class="hide-sm">Conexión</th><th class="hide-sm">Dispositivo</th><th></th></tr>
        <?php foreach ($log as $c): ?>
          <tr><td><?= h(date('d/m H:i', strtotime($c['creado_en']))) ?></td>
              <td><?= h($c['nombre']) ?><?= $etiqueta($c['celular']) ?><br><small style="color:#8e8e93"><?= h($c['celular']) ?></small></td>
              <td><?= h($c['aviso_nombre']) ?></td>
              <td class="hide-sm"><code><?= h(substr($c['ip_hash'], 0, 6)) ?></code></td>
              <td class="hide-sm"><code><?= h($c['disp_hash'] ? substr($c['disp_hash'], 0, 6) : '—') ?></code></td>
              <td><?= $acciones($c) ?></td></tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </div>
    <div class="box">
      <h2>Bloqueados</h2>
      <?php if (!$bloqueos): ?><p class="sub">No hay nadie bloqueado.</p><?php else: ?>
      <table>
        <?php foreach ($bloqueos as $bq): ?>
          <tr><td><?= h(preg_replace('/^Bloqueado desde el registro: /', '', (string) $bq['motivo'])) ?></td><td class="hide-sm"><?= h(date('d/m/Y', strtotime($bq['creado_en']))) ?></td>
              <td><form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="bloqueo_quitar"><input type="hidden" name="tab" value="contactos"><input type="hidden" name="motivo" value="<?= h((string) $bq['motivo']) ?>"><button class="btn sec sm">Desbloquear</button></form></td></tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </div>

  <?php elseif ($tab === 'clubes'):
      $clubes = $pdo->query("SELECT cl.*, ci.nombre AS ciudad_nombre, (SELECT COUNT(*) FROM partidos p WHERE p.club_id = cl.id) npart
                             FROM clubes cl JOIN ciudades ci ON ci.id = cl.ciudad_id ORDER BY ci.orden, ci.nombre, cl.orden, cl.nombre")->fetchAll();
      $passNueva = $_SESSION['club_pass'] ?? null;   // [club_id, acceso_id, contraseña] recién creada o cambiada
      unset($_SESSION['club_pass']);
      $accesosPorClub = [];
      foreach ($pdo->query("SELECT a.id, a.club_id, a.usuario, a.responsable, a.activo, a.ultimo_ingreso, a.pass_cifrada IS NOT NULL AND a.pass_cifrada <> '' AS se_ve,
                                   e.celular AS esp_cel, e.limite AS esp_lim
                            FROM club_accesos a LEFT JOIN accesos_especiales e ON e.acceso_id = a.id ORDER BY a.club_id, a.id") as $a) $accesosPorClub[(int) $a['club_id']][] = $a;
      // Los que no son de un acceso de club (organizadores sueltos)
      $especiales = $pdo->query("SELECT celular, nombre, limite FROM accesos_especiales
                                 WHERE acceso_id IS NULL OR acceso_id NOT IN (SELECT id FROM club_accesos) ORDER BY nombre")->fetchAll();
      $limTxt = fn($l) => (int) $l ? (int) $l . ' contactos por día' : 'contactos sin límite';
      $cuando = fn(?string $t) => $t ? date('d/m H:i', strtotime($t)) : 'nunca';
      $ocultoP = fn(string $accion, int $id) => '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="accion" value="' . $accion . '"><input type="hidden" name="tab" value="clubes"><input type="hidden" name="id" value="' . $id . '">';
      $ocultoE = fn(string $accion) => '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="accion" value="' . $accion . '"><input type="hidden" name="tab" value="clubes">'; ?>
  <div class="ang">
    <?= filtroCiudadHtml(array_count_values(array_map('intval', array_column($clubes, 'ciudad_id'))), $todasCiudades) ?>
    <div class="sec-h"><h2>Clubes <small class="fcnt"><?= count($clubes) ?></small></h2>
      <button type="button" class="btn sm" data-abre="clNuevo" aria-expanded="false">+ Nuevo club</button></div>
    <p class="sec-s">Cada club tiene su página y sus accesos para publicar partidos en <a href="<?= h($baseUrl) ?>clubes.php" target="_blank" rel="noopener">clubes.php</a>.</p>

    <form method="post" class="box cl-nuevo" id="clNuevo" enctype="multipart/form-data"<?= $clubes ? ' hidden' : '' ?>><?= $ocultoE('club_nuevo') ?>
      <div class="fl">
        <label>Nombre<input type="text" name="nombre" maxlength="60" required placeholder="Ej: Club Sur Padel"></label>
        <label>Ciudad<select name="ciudad_id"><?php foreach ($todasCiudades as $cid => $cn): ?><option value="<?= (int) $cid ?>"><?= h($cn) ?></option><?php endforeach; ?></select></label>
        <label>Dirección<input type="text" name="direccion" maxlength="100" placeholder="Opcional"></label>
        <label class="corto">Orden<input type="number" name="orden" value="0"></label>
        <div class="fl-logo"><span>Logo</span><label class="btn sec sm file"><input type="file" name="logo" accept="image/png,image/jpeg,image/webp,image/gif"><b>Subir</b></label></div>
      </div>
      <div class="fl-acc"><small>Se crea con un acceso "Principal" y su contraseña.</small><?php if ($clubes): ?><button type="button" class="btn sec sm" data-cierra="clNuevo">Cancelar</button><?php endif; ?><button class="btn sm">Agregar club</button></div>
    </form>
    <?php if (!$clubes): ?><p class="sec-s">Todavía no hay clubes. Sin clubes no se pueden publicar partidos.</p><?php endif; ?>

    <?php
      $ico = [
        'ver'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>',
        'copiar'=> '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/></svg>',
        'lapiz' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M14 6l4 4"/></svg>',
        'mas'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>',
        'puntos'=> '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>',
      ];
      $copiarIco = fn(string $txt, string $titulo) => '<button type="button" class="ib" title="' . h($titulo) . '" aria-label="' . h($titulo) . '" data-copiar-txt="' . h($txt) . '">' . $ico['copiar'] . '</button>';
    ?>
    <?php foreach ($clubes as $k): $kid = (int) $k['id']; $pag = $baseUrl . 'club/' . $k['slug']; $accs = $accesosPorClub[$kid] ?? []; ?>
    <article class="box cl<?= $k['activo'] ? '' : ' off' ?>" id="club-<?= $kid ?>" data-ciudad="<?= (int) $k['ciudad_id'] ?>">
      <header class="cl-h">
        <?= logoClubHtml($k['nombre'], $k['logo'], 'klogo') ?>
        <div class="cl-t">
          <h3><?= h($k['nombre']) ?> <span class="st<?= $k['activo'] ? ' on' : '' ?>"><?= $k['activo'] ? 'Activo' : 'Pausado' ?></span></h3>
          <p class="cl-m"><span><?= h($k['ciudad_nombre']) ?></span><?php if ($k['direccion']): ?><span><?= h($k['direccion']) ?></span><?php endif; ?>
            <span class="cl-pg"><a href="<?= h($pag) ?>" target="_blank" rel="noopener">club/<?= h($k['slug']) ?></a><?= $copiarIco($pag, 'Copiar link de la página') ?></span></p>
        </div>
        <div class="cl-r">
          <span class="cl-n"><b><?= (int) $k['npart'] ?></b> <?= (int) $k['npart'] === 1 ? 'partido' : 'partidos' ?></span>
          <button type="button" class="btn sec sm" data-abre="cd<?= $kid ?>" aria-expanded="false">Editar club</button>
          <details class="mn"><summary class="ib" title="Más opciones" aria-label="Más opciones del club"><?= $ico['puntos'] ?></summary>
            <div class="mn-p">
              <form method="post"><?= $ocultoP('club_estado', $kid) ?><button><?= $k['activo'] ? 'Pausar club' : 'Activar club' ?></button></form>
              <form method="post" data-msg="<?= h('¿Eliminar ' . $k['nombre'] . '?' . ((int) $k['npart'] ? "\n\nSe borran también sus " . (int) $k['npart'] . ' partidos vigentes.' : '') . "\n\nNo se puede deshacer.") ?>" onsubmit="return confirm(this.dataset.msg)"><?= $ocultoP('club_borrar', $kid) ?><button class="rojo">Eliminar club</button></form>
            </div></details>
        </div>
      </header>

      <?php if ($passNueva && $passNueva[0] === $kid):
          $usuN = ''; foreach ($accs as $a) if ((int) $a['id'] === $passNueva[1]) $usuN = $a['usuario'];
          $acceso = "🔐 Acceso de {$k['nombre']} a *ESTOY padel®*\n🌐 Entrá en: {$baseUrl}clubes.php\n👤 Usuario: {$usuN}\n🔑 Contraseña: {$passNueva[2]}"; ?>
      <div class="cl-ok" role="status"><b>Acceso listo</b>
        <span>Usuario: <b class="mono"><?= h($usuN) ?></b></span><span>Contraseña: <b class="mono"><?= h($passNueva[2]) ?></b></span>
        <button type="button" class="btn sm" data-copiar-txt="<?= h($acceso) ?>">Copiar acceso</button></div>
      <?php endif; ?>

      <form method="post" class="cl-datos" id="cd<?= $kid ?>" enctype="multipart/form-data" hidden><?= $ocultoP('club_editar', $kid) ?>
        <div class="fl"><label>Nombre<input type="text" name="nombre" value="<?= h($k['nombre']) ?>" maxlength="60" required></label>
          <label>Dirección<input type="text" name="direccion" value="<?= h($k['direccion']) ?>" maxlength="100"></label>
          <label class="corto">Orden<input type="number" name="orden" value="<?= (int) $k['orden'] ?>"></label>
          <div class="fl-logo"><span>Logo</span><label class="btn sec sm file"><input type="file" name="logo" accept="image/png,image/jpeg,image/webp,image/gif"><b><?= $k['logo'] ? 'Cambiar' : 'Subir' ?></b></label>
            <?php if ($k['logo']): ?><label class="chk"><input type="checkbox" name="logo_quitar" value="1"> Quitar</label><?php endif; ?></div></div>
        <div class="fl-acc"><small>El link de la página no cambia.</small><button type="button" class="btn sec sm" data-cierra="cd<?= $kid ?>">Cancelar</button><button class="btn sm">Guardar</button></div>
      </form>

      <section class="ac-l" aria-label="Accesos de <?= h($k['nombre']) ?>">
        <div class="ac-h"><b>Accesos</b><small><?= count($accs) ?></small>
          <button type="button" class="lk" data-abre="an<?= $kid ?>"><?= $ico['mas'] ?>Agregar acceso</button></div>
        <?php if (!$accs): ?><p class="ac-vacio">Todavía sin acceso: el club no puede entrar.</p><?php endif; ?>
        <?php foreach ($accs as $a): $aid = (int) $a['id']; $txtAcc = "🔐 Acceso de {$k['nombre']} a *ESTOY padel®*\n🌐 Entrá en: {$baseUrl}clubes.php\n👤 Usuario: {$a['usuario']}\n🔑 Contraseña: "; ?>
        <div class="ac<?= $a['activo'] ? '' : ' off' ?>">
          <div class="ac-v" id="av<?= $aid ?>">
            <span class="ac-av" aria-hidden="true"><?= h(mb_strtoupper(mb_substr($a['responsable'], 0, 1))) ?></span>
            <span class="ac-q"><b><?= h($a['responsable']) ?><?= $a['activo'] ? '' : ' <span class="st">Pausado</span>' ?></b><span class="mono"><?= h($a['usuario']) ?></span>
              <?php if ($a['esp_cel']): ?><span class="ac-lim"><?= h(celVista($a['esp_cel'])) ?> · <?= $limTxt($a['esp_lim']) ?></span><?php endif; ?></span>
            <span class="ac-p"><?php if ($a['se_ve']): ?><b class="mono" id="ap<?= $aid ?>" data-oculta="1">••••••••</b>
              <button type="button" class="ib" data-ver="<?= $aid ?>" title="Ver contraseña" aria-label="Ver contraseña"><?= $ico['ver'] ?></button>
              <button type="button" class="ib" data-copiar-acc="<?= $aid ?>" data-txt="<?= h($txtAcc) ?>" title="Copiar acceso para WhatsApp" aria-label="Copiar acceso"><?= $ico['copiar'] ?></button>
              <?php else: ?><small class="ac-no" title="Es de antes y no se puede ver. Poné una nueva con el lápiz.">Clave anterior<span class="sm-no"> · no se puede ver</span></small><?php endif; ?></span>
            <small class="ac-u"><?= $a['ultimo_ingreso'] ? 'Entró ' . h($cuando($a['ultimo_ingreso'])) : 'Nunca entró' ?></small>
            <button type="button" class="ib" data-abre="ae<?= $aid ?>" data-oculta-fila="av<?= $aid ?>" title="Editar acceso" aria-label="Editar acceso de <?= h($a['responsable']) ?>"><?= $ico['lapiz'] ?></button>
          </div>
          <div class="ac-e" id="ae<?= $aid ?>" hidden>
            <form method="post" class="fl"><?= $ocultoP('acceso_editar', $aid) ?>
              <label>Responsable<input type="text" name="responsable" value="<?= h($a['responsable']) ?>" maxlength="40" required></label>
              <label>Usuario<input type="text" name="usuario" value="<?= h($a['usuario']) ?>" maxlength="40" required autocapitalize="none" spellcheck="false" pattern="[a-z0-9\-]{3,40}"></label>
              <label>Contraseña nueva<span class="gen"><input type="text" name="pass" maxlength="72" minlength="8" autocomplete="new-password" spellcheck="false" placeholder="Vacía = no cambia"><button type="button" class="btn sec sm" data-generar>Generar</button></span></label>
              <label class="cel">Celular<input type="text" name="celular" inputmode="tel" maxlength="20" value="<?= h($a['esp_cel'] ? celVista($a['esp_cel']) : '') ?>" placeholder="Opcional: 351 123 4567"></label>
              <label class="corto">Por día<input type="number" name="limite" min="0" max="5000" value="<?= $a['esp_cel'] ? (int) $a['esp_lim'] : 50 ?>" title="Contactos por día. 0 = sin límite"></label>
              <span class="fl-bt"><button type="button" class="btn sec sm" data-cierra="ae<?= $aid ?>" data-muestra-fila="av<?= $aid ?>">Cancelar</button><button class="btn sm">Guardar</button></span>
            </form>
            <div class="ac-x">
              <form method="post"><?= $ocultoP('acceso_estado', $aid) ?><button class="lk"><?= $a['activo'] ? 'Pausar acceso' : 'Activar acceso' ?></button></form>
              <form method="post" data-msg="<?= h('¿Eliminar el acceso de ' . $a['responsable'] . ' (' . $a['usuario'] . ')?' . "\n\nYa no va a poder entrar. Los partidos que publicó siguen.") ?>" onsubmit="return confirm(this.dataset.msg)"><?= $ocultoP('acceso_borrar', $aid) ?><button class="lk rojo">Eliminar acceso</button></form>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
        <div class="ac ac-nuevo" id="an<?= $kid ?>" hidden>
          <form method="post" class="fl" data-base="<?= h($k['slug']) ?>"><?= $ocultoP('acceso_nuevo', $kid) ?>
            <label>Responsable<input type="text" name="responsable" maxlength="40" required placeholder="Ej: Martín"></label>
            <label>Usuario<input type="text" name="usuario" maxlength="40" required autocapitalize="none" spellcheck="false" pattern="[a-z0-9\-]{3,40}" placeholder="<?= h($k['slug']) ?>-martin"></label>
            <label>Contraseña<span class="gen"><input type="text" name="pass" maxlength="72" minlength="8" autocomplete="new-password" spellcheck="false" placeholder="Vacía = se genera"><button type="button" class="btn sec sm" data-generar>Generar</button></span></label>
            <label class="cel">Celular<input type="text" name="celular" inputmode="tel" maxlength="20" placeholder="Opcional: 351 123 4567"></label>
            <label class="corto">Por día<input type="number" name="limite" min="0" max="5000" value="50" title="Contactos por día. 0 = sin límite"></label>
            <span class="fl-bt"><button type="button" class="btn sec sm" data-cierra="an<?= $kid ?>">Cancelar</button><button class="btn sm">Crear</button></span>
          </form>
        </div>
      </section>
    </article>
    <?php endforeach; ?>


    <div class="sec-h" style="margin-top:34px"><h2>Otros accesos especiales <small><?= count($especiales) ?></small></h2>
      <button type="button" class="btn sec sm" data-abre="esNuevo" aria-expanded="false">+ Agregar</button></div>
    <p class="sec-s">Organizadores que no son de un club, con su propio límite de contactos por día. Los de los clubes se cargan en cada acceso, con su celular.</p>
    <section class="box cl lst">
      <?php if (!$especiales): ?><p class="ac-vacio" style="color:var(--soft)">Nadie por ahora.</p><?php endif; ?>
      <div class="ac ac-nuevo" id="esNuevo" hidden>
        <form method="post" class="fl"><?= $ocultoE('especial_guardar') ?>
          <label>Nombre y apellido<input type="text" name="nombre" maxlength="80" required placeholder="Ej: Juan Pérez (Club Norte)"></label>
          <label>Celular<input type="text" name="celular" inputmode="tel" required placeholder="351 123 4567"></label>
          <label class="corto">Por día<input type="number" name="limite" min="0" max="5000" value="50"></label>
          <span class="fl-bt"><button type="button" class="btn sec sm" data-cierra="esNuevo">Cancelar</button><button class="btn sm">Dar acceso</button></span>
        </form>
      </div>
      <?php foreach ($especiales as $es): ?>
      <div class="ac">
        <div class="ac-v">
          <span class="ac-av" aria-hidden="true"><?= h(mb_strtoupper(mb_substr($es['nombre'], 0, 1))) ?></span>
          <span class="ac-q"><b><?= h($es['nombre']) ?></b><span class="mono"><?= h(celVista($es['celular'])) ?></span></span>
          <form method="post" class="es-lim"><?= $ocultoE('especial_guardar') ?><input type="hidden" name="nombre" value="<?= h($es['nombre']) ?>"><input type="hidden" name="celular" value="<?= h($es['celular']) ?>">
            <input type="number" name="limite" min="0" max="5000" value="<?= (int) $es['limite'] ?>" aria-label="Contactos por día de <?= h($es['nombre']) ?>"><span><?= (int) $es['limite'] ? 'por día' : 'sin límite' ?></span><button class="btn sm" hidden>Guardar</button></form>
          <form method="post" onsubmit="return confirm('¿Quitar el acceso especial de ' + this.dataset.n + '?')" data-n="<?= h($es['nombre']) ?>"><?= $ocultoE('especial_quitar') ?><input type="hidden" name="celular" value="<?= h($es['celular']) ?>">
            <button class="ib rojo" title="Quitar acceso especial" aria-label="Quitar acceso especial de <?= h($es['nombre']) ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></form>
        </div>
      </div>
      <?php endforeach; ?>
    </section>
  </div>

  <?php elseif ($tab === 'partidos'):
      limpiarPartidosVencidos($pdo);
      $partidos = $pdo->query(PARTIDO_SELECT . " ORDER BY p.fecha_juego, p.hora")->fetchAll();
      $ocultoP = fn(string $accion, int $id) => '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="accion" value="' . $accion . '"><input type="hidden" name="tab" value="partidos"><input type="hidden" name="id" value="' . $id . '">'; ?>
    <?= filtroCiudadHtml(array_count_values(array_map('intval', array_column($partidos, 'ciudad_id'))), $todasCiudades) ?>
    <div class="box">
      <h2>Partidos vigentes (<span class="fcnt"><?= count($partidos) ?></span>)</h2>
      <p class="sub">Partidos que buscan jugadores. Se borran solos cuando pasa el día. Eliminá los falsos o que no cumplan las normas.</p>
      <?php if ($partidos): ?>
      <table>
        <tr><?php if (count($todasCiudades) > 1): ?><th>Ciudad</th><?php endif; ?><th>Día</th><th>Hora</th><th>Club</th><th>Arma</th><th>Sumados</th><th class="hide-sm">WhatsApp</th><th></th></tr>
        <?php foreach ($partidos as $p): ?>
          <tr data-ciudad="<?= (int) $p['ciudad_id'] ?>">
            <?php if (count($todasCiudades) > 1): ?><td><?= h($p['ciudad_nombre'] ?? '—') ?></td><?php endif; ?>
            <td><?= h(date('d/m', strtotime($p['fecha_juego']))) ?></td>
            <td><a href="<?= h($baseUrl . partidoLink($p)) ?>" target="_blank" rel="noopener"><?= h($p['hora']) ?></a></td>
            <td><?= h($p['club_nombre'] ?? $p['club_texto'] ?? '—') ?><?= (int) $p['verificado'] ? ' <span class="tag" style="background:#e3b3411f;color:#e3b341">Verificado</span>' : '' ?></td>
            <td><?= h($p['organizador']) ?> <span class="tag"><?= ($p['formato'] ?? 'partido') === 'americanito' ? 'Americanito · ' : '' ?><?= h(faltanTxt((int) $p['faltan'], $p['faltan_tipo'] ?? 'jugador')) ?></span><?= $p['estado'] === 'completo' ? ' <span class="tag" style="background:#8ee04a26;color:#8ee04a">Completo</span>' : '' ?></td>
            <td><?= (int) $p['sumados'] ?></td>
            <td class="hide-sm"><?= h($p['whatsapp']) ?></td>
            <td><form method="post" onsubmit="return confirm('¿Eliminar este partido?')"><?= $ocultoP('partido_borrar', (int) $p['id']) ?><button class="btn del sm">Eliminar</button></form></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </div>

  <?php elseif ($tab === 'avisos'):
      $pdo->prepare("DELETE FROM disponibilidades WHERE expira_en < :a")->execute([':a' => date('Y-m-d H:i:s')]);
      $avisos = $pdo->query("SELECT id, modalidad, nombre1, nombre2, categoria1, fecha_juego, franja, COALESCE(franja_hasta, franja) AS hasta, whatsapp, instagram, foto, creado_en, ciudad_id FROM disponibilidades ORDER BY ciudad_id, fecha_juego, franja")->fetchAll(); ?>
    <div class="box">
      <h2>Avisos publicados (<?= count($avisos) ?>)</h2>
      <p class="sub">Eliminá los avisos falsos o que no cumplan las normas.</p>
      <?php if (!$avisos): ?><p class="sub">No hay avisos vigentes.</p><?php else: ?>
      <table>
        <tr><?php if (count($todasCiudades) > 1): ?><th>Ciudad</th><?php endif; ?><th>Día</th><th>Horario</th><th>Jugador/es</th><th class="hide-sm">WhatsApp</th><th></th></tr>
        <?php foreach ($avisos as $a): ?>
          <tr>
            <?php if (count($todasCiudades) > 1): ?><td><?= h($todasCiudades[$a['ciudad_id']] ?? '—') ?></td><?php endif; ?>
            <td><?= h(date('d/m', strtotime($a['fecha_juego']))) ?></td>
            <td><?= h($a['franja']) ?><?= $a['hasta'] !== $a['franja'] ? '–' . h($a['hasta']) : '' ?></td>
            <td><?php if ($a['foto'] && preg_match('/^f-[a-f0-9]{32}\.(webp|jpg)$/', $a['foto'])): ?><a href="uploads/fotos/<?= h($a['foto']) ?>" target="_blank" rel="noopener" title="Ver foto"><img src="uploads/fotos/<?= h($a['foto']) ?>" alt="Foto" width="28" height="28" style="border-radius:50%;object-fit:cover;vertical-align:middle;margin-right:6px"></a><?php endif; ?><?= h($a['nombre1']) ?><?= $a['nombre2'] ? ' y ' . h($a['nombre2']) : '' ?> <span class="tag"><?= h($a['categoria1']) ?></span></td>
            <td class="hide-sm"><?= h($a['whatsapp']) ?><?php if ($a['instagram']): ?><br><a class="hint" href="https://instagram.com/<?= h(rawurlencode($a['instagram'])) ?>" target="_blank" rel="noopener">@<?= h($a['instagram']) ?></a><?php endif; ?></td>
            <td><form method="post" onsubmit="return confirm('¿Eliminar este aviso?')"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="aviso_borrar"><input type="hidden" name="tab" value="avisos"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button class="btn del sm">Eliminar</button></form></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </div>

  <?php elseif ($tab === 'cuentas'):
      cuentaLimpiar($pdo);
      $totCuentas = (int) $pdo->query("SELECT COUNT(*) FROM usuarios")->fetchColumn();
      $totVerif   = (int) $pdo->query("SELECT COUNT(*) FROM usuarios WHERE email_ok_en IS NOT NULL")->fetchColumn();
      $buscar = mb_substr(strtolower(trim((string) ($_GET['q'] ?? ''))), 0, 190);
      if ($buscar !== '') {
          $qc = $pdo->prepare("SELECT * FROM usuarios WHERE email LIKE :q ESCAPE '\\' ORDER BY id DESC LIMIT 100");
          $qc->execute([':q' => '%' . addcslashes($buscar, '%_\\') . '%']);
      } else {
          $qc = $pdo->query("SELECT * FROM usuarios ORDER BY id DESC LIMIT 50");
      }
      $cuentas = $qc->fetchAll();
      $fechaAr = fn(?string $f) => $f ? date('d/m/Y H:i', strtotime($f . ' UTC')) : '—'; ?>
    <div class="box">
      <h2>Cuentas de jugadores</h2>
      <p class="sub"><?= $totCuentas ?> en total · <?= $totVerif ?> con el email confirmado. <?= CUENTAS_ACTIVAS ? 'El registro está abierto.' : 'El registro está apagado (se prende en Ajustes): solo vos podés usar <a href="cuenta.php" target="_blank">/cuenta</a> para probar.' ?></p>
      <form method="get" class="row" style="align-items:flex-end">
        <input type="hidden" name="tab" value="cuentas">
        <div><label for="qc">Buscar por email</label><input type="search" id="qc" name="q" value="<?= h($buscar) ?>" maxlength="190"></div>
        <div style="flex:0"><button class="btn sec">Buscar</button></div>
      </form>
      <?php if (!$cuentas): ?><p class="sub" style="margin-top:14px"><?= $buscar !== '' ? 'No hay cuentas con ese email.' : 'Todavía no hay cuentas.' ?></p><?php else: ?>
      <table style="margin-top:14px">
        <tr><th>Email</th><th>Nombre</th><th class="hide-sm">Creada</th><th class="hide-sm">Último ingreso</th><th></th></tr>
        <?php foreach ($cuentas as $uc): ?>
          <tr>
            <td style="overflow-wrap:anywhere"><?= h($uc['email']) ?><?= $uc['email_ok_en'] ? '' : ' <span class="tag">Sin confirmar</span>' ?></td>
            <td><?= h($uc['nombre'] ?? '—') ?><?= $uc['categoria'] ? ' <span class="tag">' . h($uc['categoria']) . '</span>' : '' ?></td>
            <td class="hide-sm"><?= h($fechaAr($uc['creado_en'])) ?></td>
            <td class="hide-sm"><?= h($fechaAr($uc['ultimo_ingreso'])) ?></td>
            <td><form method="post" onsubmit="return confirm('¿Borrar esta cuenta? No se puede deshacer.')"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="accion" value="cuenta_borrar"><input type="hidden" name="tab" value="cuentas"><input type="hidden" name="id" value="<?= (int) $uc['id'] ?>"><button class="btn del sm">Borrar</button></form></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>
</div>
<script>
// ---- Clubes: abrir/cerrar en línea, Ver / Copiar acceso (la contraseña se pide al tocar), Generar y usuario sugerido
(() => {
  const csrf = <?= json_encode($csrf) ?>;
  const pedir = async id => {
    const fd = new FormData(); fd.append('csrf', csrf); fd.append('accion', 'acceso_ver'); fd.append('id', id);
    const r = await fetch('admin.php', {method: 'POST', body: fd, credentials: 'same-origin'});
    const j = await r.json().catch(() => ({ok: false, error: 'La sesión venció. Recargá la página.'}));
    if (!j.ok) throw new Error(j.error);
    return j.pass;
  };
  const avisar = (btn, txt) => {   // confirma una copia sin borrar el ícono
    const t = btn.title; btn.classList.add('ok'); btn.title = txt;
    if (btn.classList.contains('btn')) { const o = btn.textContent; btn.textContent = txt; setTimeout(() => { btn.textContent = o; }, 1800); }
    setTimeout(() => { btn.classList.remove('ok'); btn.title = t; }, 1800);
  };
  const mostrar = (id, si) => { const el = document.getElementById(id); if (el) el.hidden = !si; return el; };
  document.addEventListener('click', async e => {
    const abre = e.target.closest('[data-abre]'), cierra = e.target.closest('[data-cierra]');
    if (abre) {
      const el = document.getElementById(abre.dataset.abre), abrir = el.hidden;
      el.hidden = !abrir; abre.setAttribute('aria-expanded', abrir);
      if (abre.dataset.ocultaFila) mostrar(abre.dataset.ocultaFila, false);
      if (abrir) el.querySelector('input:not([type=hidden]),select')?.focus();
    }
    if (cierra) {
      const el = mostrar(cierra.dataset.cierra, false); el.querySelector('form')?.reset(); if (el.tagName === 'FORM') el.reset();
      if (cierra.dataset.muestraFila) mostrar(cierra.dataset.muestraFila, true);
      document.querySelector('[data-abre="' + cierra.dataset.cierra + '"]')?.setAttribute('aria-expanded', 'false');
    }
    document.querySelectorAll('details.mn[open]').forEach(d => { if (!d.contains(e.target)) d.open = false; });
    const ver = e.target.closest('[data-ver]'), cop = e.target.closest('[data-copiar-acc]'), txt = e.target.closest('[data-copiar-txt]'), gen = e.target.closest('[data-generar]');
    try {
      if (ver) {
        const el = document.getElementById('ap' + ver.dataset.ver), oculta = el.dataset.oculta === '1';
        el.textContent = oculta ? await pedir(ver.dataset.ver) : '••••••••';
        el.dataset.oculta = oculta ? '0' : '1'; ver.classList.toggle('ok', oculta);
        ver.title = oculta ? 'Ocultar contraseña' : 'Ver contraseña'; ver.setAttribute('aria-label', ver.title);
      }
      if (cop) { await navigator.clipboard.writeText(cop.dataset.txt + await pedir(cop.dataset.copiarAcc)); avisar(cop, 'Copiado'); }
      if (txt) { await navigator.clipboard.writeText(txt.dataset.copiarTxt); avisar(txt, 'Copiado'); }
    } catch (x) { alert(x.message); }
    if (gen) {
      const abc = 'abcdefghjkmnpqrstuvwxyz23456789', n = new Uint32Array(12); crypto.getRandomValues(n);
      gen.previousElementSibling.value = [...n].map((v, i) => (i && i % 4 === 0 ? '-' : '') + abc[v % abc.length]).join('');
    }
  });
  const slug = t => t.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
  document.querySelectorAll('form[data-base]').forEach(f => {
    const r = f.querySelector('[name=responsable]'), u = f.querySelector('[name=usuario]');
    u.addEventListener('input', () => { u.dataset.tocado = '1'; });
    r.addEventListener('input', () => { if (!u.dataset.tocado) u.value = slug(f.dataset.base + '-' + r.value).slice(0, 40); });
  });
  document.querySelectorAll('.es-lim').forEach(f => {   // el límite se guarda con un botón que aparece solo si cambió
    const i = f.querySelector('[name=limite]'), b = f.querySelector('button'), o = i.value;
    i.addEventListener('input', () => { b.hidden = i.value === o; i.nextElementSibling.textContent = +i.value ? 'por día' : 'sin límite'; });
  });
  document.querySelectorAll('.file input').forEach(i => i.addEventListener('change', () => { i.nextElementSibling.textContent = i.files[0] ? i.files[0].name.slice(0, 18) : 'Subir'; }));
})();
// ---- Filtro por ciudad (Clubes y Partidos). Se recuerda en este navegador.
(() => {
  const f = document.querySelector('.fciu'); if (!f) return;
  const aplicar = id => {
    if (!f.querySelector('[data-fciu="' + id + '"]')) id = '';
    f.querySelectorAll('[data-fciu]').forEach(b => b.setAttribute('aria-pressed', b.dataset.fciu === id));
    document.querySelectorAll('[data-ciudad]').forEach(el => { el.hidden = id !== '' && el.dataset.ciudad !== id; });
    document.querySelectorAll('.fcnt').forEach(c => { c.textContent = document.querySelectorAll('[data-ciudad]:not([hidden])').length; });
    const sel = document.querySelector('#clNuevo [name=ciudad_id]'); if (sel && id) sel.value = id;   // el club nuevo va a la ciudad filtrada
    try { localStorage.setItem('adm_ciudad', id); } catch {}
  };
  f.addEventListener('click', e => { const b = e.target.closest('[data-fciu]'); if (b) aplicar(b.dataset.fciu); });
  let guardada = ''; try { guardada = localStorage.getItem('adm_ciudad') || ''; } catch {}
  aplicar(guardada);
})();
// Vista previa en vivo: encaje, posición, tamaño y fondo
function pintar(box){
  const pv = box.querySelector('.pv'), img = pv.querySelector('img'), v = n => (box.querySelector('[name=' + n + ']:checked') || box.querySelector('[name=' + n + ']')).value;
  const pos = v('posicion'), esc = box.querySelector('[name=escala]').value;
  img.style.objectFit = v('ajuste'); img.style.objectPosition = pos + ' center';
  img.style.transformOrigin = pos + ' center'; img.style.transform = 'scale(' + esc / 100 + ')';
  box.querySelector('output').textContent = esc + '%';
  pv.className = 'pv ' + (pv.dataset.u || pv.classList[1]) + ' ' + v('fondo');
}
document.querySelectorAll('.ajx').forEach(box => {
  box.querySelector('.pv').dataset.u = box.querySelector('.pv').classList[1];
  box.addEventListener('input', () => pintar(box)); box.addEventListener('change', () => pintar(box)); pintar(box);
});
// Modificar: al cambiar "Dónde va" la vista previa toma esa forma
document.querySelectorAll('.edbox select[name=ubicacion]').forEach(sel => sel.addEventListener('change', () => {
  const box = sel.form.querySelector('.ajx'); if (!box) return;
  box.querySelector('.pv').dataset.u = sel.value; pintar(box);
  const mb = sel.form.querySelector('.movil-ed'); if (mb) mb.hidden = !(sel.value.startsWith('lateral') || sel.value === 'footer');
}));
// Formulario nuevo: la vista previa toma la forma del lugar elegido y muestra la imagen elegida
const nuevo = document.getElementById('nuevoAj');
if (nuevo) {
  const box = nuevo.querySelector('.ajx'), pv = box.querySelector('.pv');
  // La lista de abajo muestra solo los del tipo elegido arriba
  const titulos = {logo: 'Logos del carrusel cargados', footer: 'Banners de footer cargados', lateral_izq: 'Laterales izquierdos cargados', lateral_der: 'Laterales derechos cargados'};
  const filtrar = u => {
    let n = 0;
    document.querySelectorAll('#bcTabla tbody[data-u]').forEach(tb => { const ok = u === 'todos' || tb.dataset.u === u; tb.hidden = !ok; if (ok) n++; });
    document.querySelectorAll('#bcFiltro button').forEach(b => b.classList.toggle('on', b.dataset.f === u));
    document.getElementById('bcTit').textContent = titulos[u] || 'Todos los cargados';
    document.getElementById('bcN').textContent = n;
    document.getElementById('bcVacio').hidden = n > 0;
    const t = document.getElementById('bcTabla'); if (t) t.hidden = n === 0;
    if (titulos[u]) try { localStorage.setItem('pd_adm_ubic', u); } catch (e) {}
  };
  const movilBox = document.getElementById('movilBox');
  const conMovil = u => u.startsWith('lateral') || u === 'footer';
  const verMovil = u => { if (movilBox) movilBox.hidden = !conMovil(u); };
  document.querySelectorAll('.tiles input[name=ubicacion]').forEach(r => r.addEventListener('change', () => { pv.dataset.u = r.value; pintar(box); filtrar(r.value); verMovil(r.value); }));
  document.querySelectorAll('#bcFiltro button').forEach(b => b.addEventListener('click', () => filtrar(b.dataset.f)));
  let guardada = null; try { guardada = localStorage.getItem('pd_adm_ubic'); } catch (e) {}
  const inicial = document.querySelector('.tiles input[name=ubicacion][value="' + (titulos[guardada] ? guardada : 'logo') + '"]');
  if (inicial) { inicial.checked = true; pv.dataset.u = inicial.value; pintar(box); filtrar(inicial.value); verMovil(inicial.value); }
  document.getElementById('bi').addEventListener('change', e => {
    const f = e.target.files[0], img = pv.querySelector('img');
    if (f) { img.src = URL.createObjectURL(f); img.hidden = false; } else { img.hidden = true; }
  });
}
const bi = document.getElementById('bi');
if (bi) bi.addEventListener('change', () => { const f = bi.files[0]; document.getElementById('biTxt').innerHTML = f ? '<b>' + f.name.replace(/[<>&"]/g, '') + '</b> · ' + Math.round(f.size / 1024) + ' KB' : '<b>Elegí la imagen</b> · hasta 1 MB'; });
</script>
</body>
</html>
