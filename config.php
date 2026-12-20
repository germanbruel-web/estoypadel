<?php
declare(strict_types=1);

// ============================================================
//  config.php — Parámetros globales de Padel Disponible
//  Editar este archivo para personalizar sin tocar lógica.
// ============================================================

// ------------------------------------------------------------
//  IP REAL DETRÁS DE CLOUDFLARE TUNNEL
//  Con el túnel, todas las visitas llegan como 127.0.0.1. Si la
//  conexión viene del propio equipo y trae la IP que puso
//  Cloudflare, usamos esa (límites anti-spam y seed.php la necesitan).
// ------------------------------------------------------------
if (in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])
    && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
    $_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_CF_CONNECTING_IP'];
}

// ------------------------------------------------------------
//  AJUSTES DEL PANEL (admin.php)
//  Los valores guardados en el panel pisan los de este archivo.
//  Lo de acá abajo queda como valor por defecto.
// ------------------------------------------------------------
$AJUSTES = [];
try {
    $archivoDb = __DIR__ . '/data/padel.sqlite';
    if (is_file($archivoDb)) {
        $pdoAj = new PDO('sqlite:' . $archivoDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $existe = $pdoAj->query("SELECT name FROM sqlite_master WHERE type='table' AND name='ajustes'")->fetchColumn();
        if ($existe) {
            foreach ($pdoAj->query("SELECT clave, valor FROM ajustes") as $fila) {
                $AJUSTES[$fila['clave']] = $fila['valor'];
            }
        }
        $pdoAj = null;
    }
} catch (Throwable $e) {
    $AJUSTES = [];
}

/** Devuelve un ajuste del panel o el valor por defecto */
function ajuste(string $clave, string $porDefecto = ''): string
{
    global $AJUSTES;
    return (isset($AJUSTES[$clave]) && $AJUSTES[$clave] !== '') ? (string) $AJUSTES[$clave] : $porDefecto;
}

/** Ciudad que se muestra en el encabezado de la app */
define('CIUDAD', ajuste('ciudad', 'Mi Ciudad'));

/** Zona horaria local (PHP timezone string) */
define('TIMEZONE', 'America/Argentina/Buenos_Aires');
date_default_timezone_set(TIMEZONE);

// ------------------------------------------------------------
//  CLUBES (6 clubes, fácil de agregar/quitar)
//  Cada entrada: 'slug' => 'Nombre visible'
//  El slug se guarda en la BD; el nombre se muestra en la UI.
// ------------------------------------------------------------
$clubes = [
    'club_norte'    => 'Club Norte',
    'club_sur'      => 'Club Sur',
    'club_centro'   => 'Club Centro',
    'club_este'     => 'Club Este',
    'club_oeste'    => 'Club Oeste',
    'club_premier'  => 'Club Premier',
];

// ------------------------------------------------------------
//  CANCHAS por club (total 14 en el ejemplo)
//  Formato: 'slug_club' => ['Cancha 1', 'Cancha 2', ...]
// ------------------------------------------------------------
$canchas_por_club = [
    'club_norte'   => ['Cancha 1', 'Cancha 2', 'Cancha 3'],
    'club_sur'     => ['Cancha 1', 'Cancha 2', 'Cancha 3'],
    'club_centro'  => ['Cancha 1', 'Cancha 2'],
    'club_este'    => ['Cancha 1', 'Cancha 2'],
    'club_oeste'   => ['Cancha 1', 'Cancha 2'],
    'club_premier' => ['Cancha 1', 'Cancha 2'],
    // Total: 3+3+2+2+2+2 = 14 canchas
];

// ------------------------------------------------------------
//  CATEGORÍAS de juego
// ------------------------------------------------------------
$categorias = [
    'principiante' => 'Principiante',
    '8va'         => '8va',
    '7ma'         => '7ma',
    '6ta'         => '6ta',
    '5ta'         => '5ta',
    '4ta'         => '4ta',
];

// ------------------------------------------------------------
//  TIPO DE PARTIDO
// ------------------------------------------------------------
$tipos = [
    'caballeros' => 'Caballeros',
    'damas'      => 'Damas',
    'mixto'      => 'Mixto',
];

// ------------------------------------------------------------
//  ESTILO DE PARTIDO (reemplaza a la nota libre)
// ------------------------------------------------------------
$estilos = [
    'amistoso'    => 'Amistoso',
    'competitivo' => 'Competitivo',
    'me_adapto'   => 'Me adapto',
];

// ------------------------------------------------------------
//  LADOS DE CANCHA preferidos
// ------------------------------------------------------------
$lados = [
    'derecha'     => 'Derecha / Drive',
    'reves'       => 'Revés / Zurdo/Diestro',
    'indistinto'  => 'Indistinto',
];

// ------------------------------------------------------------
//  HORARIOS DE INICIO de partido (cada 30 min, HH:MM)
//  Cada partido dura DURACION_PARTIDO_MIN. El último inicio es 21:30.
// ------------------------------------------------------------
define('PRIMER_HORARIO', ajuste('primer_horario', '07:00'));
define('ULTIMO_HORARIO', ajuste('ultimo_horario', '21:30'));
define('DURACION_PARTIDO_MIN', (int) ajuste('duracion', '90'));

$franjas = [];
for ($t = strtotime(PRIMER_HORARIO); $t <= strtotime(ULTIMO_HORARIO); $t += 30 * 60) {
    $franjas[] = date('H:i', $t);
}

// ------------------------------------------------------------
//  REGLAS DE EXPIRACIÓN
//  Un aviso se borra solo cuando termina el último partido
//  posible: horario "hasta" + DURACION_PARTIDO_MIN.
// ------------------------------------------------------------

// ------------------------------------------------------------
//  ANTI-SPAM
//  1 aviso por IP cada LIMITE_HORAS_IP horas (localhost no tiene límite).
//  La IP se guarda cifrada (hash con IP_SALT), nunca a la vista.
// ------------------------------------------------------------
define('LIMITE_HORAS_IP', (int) ajuste('limite_horas', '4'));

// ------------------------------------------------------------
//  OPCIONES DE LA APP (se cambian desde el panel)
// ------------------------------------------------------------
define('PERMITIR_PAREJA',   ajuste('permitir_pareja', '1') === '1');
define('PERMITIR_MANANA',   ajuste('permitir_manana', '1') === '1');
define('MOSTRAR_COMO_FUNC', ajuste('mostrar_como_funciona', '1') === '1');
define('TITULO_PORTADA',    ajuste('titulo', '¿Te falta uno?'));
define('SUBTITULO_PORTADA', ajuste('subtitulo', 'Jugadores disponibles para sumarse a tu partido en {ciudad}.'));
define('LOGO_URL',          ajuste('logo', ''));
/** Foto del hero de la portada (desktop). Se sube desde Admin → Logo. */
define('HERO_IMG',          ajuste('hero', ''));

// Contactos: cuántos jugadores distintos puede contactar una persona por día.
// 0 = sin límite.
define('LIMITE_CONTACTOS',      (int) ajuste('limite_contactos', '10'));

// Cuentas de jugadores (opcionales, cuenta.php). Apagado: no aparecen en el menú y /cuenta solo lo usa el admin para probar.
define('CUENTAS_ACTIVAS', ajuste('cuentas_activas', '0') === '1');

// ------------------------------------------------------------
//  SAL SECRETA para los hash de IP y de los links de gestión.
//  Vive en data/ip.salt (fuera de git; /data no se sirve por HTTP).
//  Si no existe, se crea una nueva (instalación limpia).
//  ⚠ En un sitio con datos, copiar la existente ANTES de subir este archivo:
//    con otra sal dejan de andar los links privados de los avisos.
// ------------------------------------------------------------
define('IP_SALT', (static function (): string {
    $f = __DIR__ . '/data/ip.salt';
    if (is_file($f) && ($s = trim((string) file_get_contents($f))) !== '') {
        return $s;
    }
    $s = bin2hex(random_bytes(16));
    if (!is_dir(dirname($f))) {
        @mkdir(dirname($f), 0755, true);
    }
    @file_put_contents($f, $s, LOCK_EX);
    return $s;
})());

// ------------------------------------------------------------
//  BASE DE DATOS
// ------------------------------------------------------------
define('DB_DRIVER',   'sqlite');  // 'sqlite' | 'mysql'
define('DB_SQLITE',   __DIR__ . '/data/padel.sqlite');

// MySQL (descomentar y completar si se usa MySQL):
// define('DB_HOST',   'localhost');
// define('DB_NAME',   'padel_disponible');
// define('DB_USER',   'root');
// define('DB_PASS',   '');
// define('DB_CHARSET','utf8mb4');
