<?php
declare(strict_types=1);

// ============================================================
//  api.php — REST API de Padel Disponible
//  GET  /api.php          → lista disponibilidades vigentes
//  POST /api.php          → action=create | action=delete
// ============================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib-partidos.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// ---- Helpers -----------------------------------------------

function json_ok(mixed $data): never
{
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function json_err(string $msg, int $code = 400): never
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function sanitizeText(string $val, int $max = 100): string
{
    return mb_substr(trim(strip_tags($val)), 0, $max);
}

function sanitizeWhatsapp(string $val): string
{
    // Solo dígitos; prefijo país opcional
    return preg_replace('/\D/', '', $val);
}

function calcularFechaJuego(string $dia): string
{
    $offset = ($dia === 'manana') ? '+1 day' : 'today';
    return (new DateTimeImmutable($offset))->format('Y-m-d');
}

function calcularExpira(string $fechaJuego, string $franjaHasta): string
{
    // Expira cuando termina el último partido posible
    $dt = new DateTimeImmutable("{$fechaJuego} {$franjaHasta}:00");
    return $dt->modify('+' . DURACION_PARTIDO_MIN . ' minutes')->format('Y-m-d H:i:s');
}

function validarCategorias(): array
{
    global $categorias;
    return array_keys($categorias);
}

function validarLados(): array
{
    global $lados;
    return array_keys($lados);
}

function validarClubes(): array
{
    global $clubes;
    return array_keys($clubes);
}

function validarFranjas(): array
{
    global $franjas;
    return $franjas;
}

/**
 * Marcas cifradas del dispositivo: el ID de la página y la cookie del servidor.
 * Si el navegador no tiene la cookie, se la crea (dura 1 año, no la lee JavaScript).
 */
function dispositivoHashes(array $body): array
{
    $hashes = [];
    $disp = preg_replace('/[^a-zA-Z0-9-]/', '', (string) ($body['dispositivo'] ?? ''));
    if ($disp !== '') {
        $hashes[] = hash('sha256', IP_SALT . 'disp:' . $disp);
    }
    $ck = preg_replace('/[^a-f0-9]/', '', (string) ($_COOKIE['pd_dev'] ?? ''));
    if (strlen($ck) !== 32) {
        $ck = bin2hex(random_bytes(16));
        setcookie('pd_dev', $ck, ['expires' => time() + 31536000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }
    $hashes[] = hash('sha256', IP_SALT . 'cookie:' . $ck);
    // Huella del navegador (pantalla, idioma, zona horaria, dibujo de canvas...) + la red desde
    // donde se conecta. No cambia en modo incógnito ni al borrar cookies, así que frena a quien
    // abre una ventana nueva para publicar otro aviso. Se combina con la red para que dos
    // personas con el mismo modelo de celular en lugares distintos no se confundan.
    $huella = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($body['huella'] ?? '')));
    if (strlen($huella) >= 16 && strlen($huella) <= 64) {
        $ip  = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $red = str_contains($ip, ':')
            ? implode(':', array_slice(explode(':', $ip), 0, 4))
            : implode('.', array_slice(explode('.', $ip), 0, 3));
        $hashes[] = hash('sha256', IP_SALT . 'huella:' . $huella . '|' . $red);
    }
    return $hashes;
}

// ---- Limpiar vencidos (se ejecuta en cada GET) -------------

function limpiarVencidos(PDO $pdo): void
{
    // expira_en se guarda en hora local (TIMEZONE), así que se compara
    // con la hora local de PHP y no con datetime('now') de SQLite (UTC).
    $stmt = $pdo->prepare(
        "DELETE FROM disponibilidades WHERE expira_en < :ahora"
    );
    $stmt->execute([':ahora' => date('Y-m-d H:i:s')]);
    limpiarPartidosVencidos($pdo);
    borrarFotosHuerfanas($pdo);
}

// ---- Fotos de perfil ---------------------------------------
// Viven en uploads/fotos/ y solo mientras exista el aviso que las usa.

const FOTOS_DIR = __DIR__ . '/uploads/fotos';
const FOTO_PATRON = '/^f-[a-f0-9]{32}\.(webp|jpg)$/';

/**
 * Valida la foto que manda el navegador (data URL ya recortada a cuadrado chico)
 * y la guarda. Devuelve el nombre del archivo, null si no vino foto, o corta con error.
 */
function guardarFoto(string $dataUrl): ?string
{
    if ($dataUrl === '') return null;
    if (strlen($dataUrl) > 120000 || !preg_match('#^data:image/(?:webp|jpeg|png);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
        json_err('No pudimos usar esa foto. Probá con otra.');
    }
    $bin  = base64_decode($m[1], true);
    $info = $bin !== false ? @getimagesizefromstring($bin) : false;
    if (!$info || !in_array($info[2], [IMAGETYPE_WEBP, IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
        || $info[0] < 32 || $info[1] < 32 || $info[0] > 512 || $info[1] > 512) {
        json_err('No pudimos usar esa foto. Probá con otra.');
    }
    if (!is_dir(FOTOS_DIR) && !@mkdir(FOTOS_DIR, 0755, true)) {
        json_err('No pudimos guardar la foto. Publicá sin foto o probá más tarde.', 500);
    }
    // Con GD se vuelve a dibujar la imagen: quita datos ocultos (ubicación, etc.) y todo lo que no sea imagen
    if (function_exists('imagecreatefromstring') && ($img = @imagecreatefromstring($bin))) {
        $webp = function_exists('imagewebp');
        $nombre = 'f-' . bin2hex(random_bytes(16)) . ($webp ? '.webp' : '.jpg');
        $ok = $webp ? imagewebp($img, FOTOS_DIR . '/' . $nombre, 80) : imagejpeg($img, FOTOS_DIR . '/' . $nombre, 82);
        imagedestroy($img);
    } elseif ($info[2] !== IMAGETYPE_PNG) {
        $nombre = 'f-' . bin2hex(random_bytes(16)) . ($info[2] === IMAGETYPE_WEBP ? '.webp' : '.jpg');
        $ok = file_put_contents(FOTOS_DIR . '/' . $nombre, $bin) !== false;
    } else {
        $ok = false;
    }
    if (!$ok) {
        json_err('No pudimos guardar la foto. Publicá sin foto o probá más tarde.', 500);
    }
    return $nombre;
}

/** Borra las fotos que ya no usa ningún aviso (vencido o dado de baja, también desde el panel) */
function borrarFotosHuerfanas(PDO $pdo): void
{
    if (!is_dir(FOTOS_DIR)) return;
    $enUso = array_flip($pdo->query("SELECT foto FROM disponibilidades WHERE foto IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN));
    foreach (scandir(FOTOS_DIR) ?: [] as $archivo) {
        $ruta = FOTOS_DIR . '/' . $archivo;
        // 10 minutos de margen: una foto recién subida todavía puede estar guardándose con su aviso
        if (preg_match(FOTO_PATRON, $archivo) && !isset($enUso[$archivo]) && filemtime($ruta) < time() - 600) {
            @unlink($ruta);
        }
    }
}

// ---- Router ------------------------------------------------

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    if (isset($_GET['partidos'])) {
        limpiarVencidos(getDB());
        partidosListar();
    }
    handleGet();
} elseif ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    // Acepta tanto JSON body como form-data
    if (empty($body)) {
        $body = $_POST;
    }
    $action = $body['action'] ?? '';
    match ($action) {
        'create' => handleCreate($body),
        'delete' => handleDelete($body),
        'contact' => handleContact($body),
        // Partidos que buscan jugador (lib-partidos.php)
        'partido_create' => partidoCrear($body),
        'partido_join'   => partidoSumarme($body),
        'partido_unjoin' => partidoBajarme($body),
        'partido_panel'  => partidoPanel($body),
        'partido_estado' => partidoEstado($body),
        'partido_delete' => partidoBorrar($body),
        default  => json_err('Acción no reconocida.'),
    };
} else {
    json_err('Método no permitido.', 405);
}

// ============================================================
//  GET — Lista disponibilidades vigentes
// ============================================================

function handleGet(): never
{
    $pdo = getDB();
    limpiarVencidos($pdo);

    // Cada ciudad ve solo sus avisos
    $ciudad = resolverCiudad($pdo, (string) ($_GET['ciudad'] ?? ''));
    if (!$ciudad) {
        json_err('Elegí una ciudad.', 400);
    }

    // Filtros opcionales via query string
    $filters = ['ciudad_id = :ciudad'];
    $params  = [':ciudad' => (int) $ciudad['id']];

    // "hoy"/"mañana" se calcula con fecha_juego: un aviso publicado ayer
    // para "mañana" hoy tiene que aparecer como "hoy".
    if (!empty($_GET['dia']) && in_array($_GET['dia'], ['hoy', 'manana'], true)) {
        $filters[] = "fecha_juego = :fecha";
        $params[':fecha'] = calcularFechaJuego($_GET['dia']);
    }
    if (!empty($_GET['modalidad']) && in_array($_GET['modalidad'], ['solo', 'pareja'], true)) {
        $filters[] = "modalidad = :modalidad";
        $params[':modalidad'] = $_GET['modalidad'];
    }
    if (!empty($_GET['tipo']) && in_array($_GET['tipo'], ['caballeros', 'damas', 'mixto'], true)) {
        $filters[] = "tipo = :tipo";
        $params[':tipo'] = $_GET['tipo'];
    }
    // Avisos disponibles en un horario: desde <= hora <= hasta
    if (!empty($_GET['hora']) && preg_match('/^\d{2}:\d{2}$/', $_GET['hora'])) {
        $filters[] = "franja <= :hora AND COALESCE(franja_hasta, franja) >= :hora2";
        $params[':hora']  = $_GET['hora'];
        $params[':hora2'] = $_GET['hora'];
    }
    if (!empty($_GET['estilo'])) {
        $filters[] = "estilo = :estilo";
        $params[':estilo'] = sanitizeText($_GET['estilo'], 20);
    }
    if (!empty($_GET['categoria'])) {
        $cat = sanitizeText($_GET['categoria'], 20);
        // Busca en ambos jugadores
        $filters[] = "(categoria1 = :cat OR categoria2 = :cat2)";
        $params[':cat']  = $cat;
        $params[':cat2'] = $cat;
    }

    $where = $filters ? ('WHERE ' . implode(' AND ', $filters)) : '';
    $sql   = "SELECT
                id, modalidad, tipo, estilo,
                nombre1, categoria1, lado1,
                nombre2, categoria2, lado2,
                dia, franja, COALESCE(franja_hasta, franja) AS franja_hasta,
                (instagram IS NOT NULL AND instagram <> '') AS tiene_ig,
                emergencia, foto, fecha_juego, creado_en
              FROM disponibilidades
              {$where}
              ORDER BY fecha_juego ASC, franja ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $hoy = calcularFechaJuego('hoy');
    foreach ($rows as &$row) {
        $row['dia'] = ($row['fecha_juego'] === $hoy) ? 'hoy' : 'manana';
        $row['tiene_ig'] = (bool) $row['tiene_ig'];
        $row['emergencia'] = (bool) $row['emergencia'];
        $row['foto'] = ($row['foto'] && preg_match(FOTO_PATRON, $row['foto'])) ? 'uploads/fotos/' . $row['foto'] : null;
        // pin_baja_hash NUNCA se devuelve. El WhatsApp y el Instagram tampoco: se piden con action=contact
    }
    unset($row);

    json_ok($rows);
}

// ============================================================
//  POST action=create — Publicar disponibilidad
// ============================================================

function handleCreate(array $body): never
{
    // ---- Honeypot anti-spam --------------------------------
    if (!empty($body['website'])) {
        json_err('Spam detectado.', 422);
    }

    $pdo = getDB();
    global $categorias, $lados, $franjas, $tipos, $estilos;

    $ciudad = resolverCiudad($pdo, (string) ($body['ciudad'] ?? ''));
    if (!$ciudad) {
        json_err('Elegí una ciudad antes de publicar.');
    }

    $modalidad = $body['modalidad'] ?? '';
    if (!in_array($modalidad, ['solo', 'pareja'], true)) {
        json_err('Modalidad inválida. Usar "solo" o "pareja".');
    }
    if ($modalidad === 'pareja' && !PERMITIR_PAREJA) {
        json_err('Por ahora solo se puede publicar de a un jugador.');
    }

    $tipo = $body['tipo'] ?? '';
    if (!array_key_exists($tipo, $tipos)) {
        json_err('Elegí si el partido es de caballeros, damas o mixto.');
    }

    $estilo = $body['estilo'] ?? '';
    if (!array_key_exists($estilo, $estilos)) {
        json_err('Elegí qué tipo de partido buscás.');
    }

    // ---- Jugador 1 (obligatorio) ---------------------------
    $nombre1    = sanitizeText($body['nombre1'] ?? '', 60);
    $categoria1 = sanitizeText($body['categoria1'] ?? '', 20);
    $lado1      = sanitizeText($body['lado1'] ?? '', 20);

    if ($nombre1 === '') {
        json_err('El nombre del jugador 1 es obligatorio.');
    }
    if (!array_key_exists($categoria1, $categorias)) {
        json_err('Categoría del jugador 1 inválida.');
    }
    if (!array_key_exists($lado1, $lados)) {
        json_err('Lado del jugador 1 inválido.');
    }

    // ---- Jugador 2 (solo en pareja) ------------------------
    $nombre2    = null;
    $categoria2 = null;
    $lado2      = null;

    if ($modalidad === 'pareja') {
        $nombre2    = sanitizeText($body['nombre2'] ?? '', 60);
        $categoria2 = sanitizeText($body['categoria2'] ?? '', 20);
        $lado2      = sanitizeText($body['lado2'] ?? '', 20);

        if ($nombre2 === '') {
            json_err('El nombre del jugador 2 es obligatorio en modalidad pareja.');
        }
        if (!array_key_exists($categoria2, $categorias)) {
            json_err('Categoría del jugador 2 inválida.');
        }
        if (!array_key_exists($lado2, $lados)) {
            json_err('Lado del jugador 2 inválido.');
        }
    }

    // ---- Horario y lugar -----------------------------------
    $dia    = $body['dia'] ?? '';
    $franja      = (string) ($body['franja_desde'] ?? $body['franja'] ?? '');
    $franjaHasta = (string) ($body['franja_hasta'] ?? $franja);

    if (!in_array($dia, ['hoy', 'manana'], true)) {
        json_err('Día inválido. Usar "hoy" o "manana".');
    }
    if ($dia === 'manana' && !PERMITIR_MANANA) {
        json_err('Por ahora solo se puede publicar para hoy.');
    }
    if (!in_array($franja, $franjas, true) || !in_array($franjaHasta, $franjas, true)) {
        json_err('Horario inválido.');
    }
    if ($franjaHasta < $franja) {
        json_err('El horario "hasta" tiene que ser después del "desde".');
    }

    // Para hoy, el primer horario tiene que ser futuro
    if ($dia === 'hoy' && $franja <= date('H:i')) {
        json_err('Ese horario ya pasó para hoy.');
    }

    // ---- Jugador de emergencias (opcional, solo de a uno) ---
    $emergencia = filter_var($body['emergencia'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($emergencia && $modalidad !== 'solo') {
        json_err('Jugador de emergencias es solo para quien se suma solo.');
    }
    if ($emergencia && !filter_var($body['compromiso'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        json_err('Para ser Jugador de emergencias tenés que comprometerte a llegar en ' . EMERGENCIA_LLEGADA_MIN
            . ' minutos, ' . EMERGENCIA_MAXIMO_MIN . ' como máximo.');
    }

    // ---- Clubes: ya no se eligen (se juega en cualquier club).
    // La columna clubes_pref queda vacía por compatibilidad con la tabla.
    $clubesPref = [];

    // ---- Contacto ------------------------------------------
    $instagram = instagramUsuario((string) ($body['instagram'] ?? ''));
    if ($instagram === null) {
        json_err('Revisá tu usuario de Instagram: solo letras, números, puntos y guiones bajos. Ej: @juanperez');
    }
    $whatsapp = celularAR((string) ($body['whatsapp'] ?? ''));
    if ($whatsapp === null) {
        json_err('Tu teléfono no corresponde a un celular de Argentina. Escribí el código de área y el número, sin 0 ni 15. Ej: 351 123 4567.');
    }

    // La nota libre se reemplazó por "estilo"; la columna queda vacía
    $nota = '';

    // ---- PIN de baja ---------------------------------------
    $pin = $body['pin_baja'] ?? '';
    if (!preg_match('/^\d{4}$/', (string) $pin)) {
        json_err('El PIN tiene que ser de 4 números.');
    }
    $pinHash = password_hash((string) $pin, PASSWORD_DEFAULT);

    // ---- Calcular fechas -----------------------------------
    $fechaJuego = calcularFechaJuego($dia);
    $expiraEn   = calcularExpira($fechaJuego, $franjaHasta);

    // ---- Límite: 1 aviso por WhatsApp por día --------------
    $dup = $pdo->prepare(
        "SELECT COUNT(*) FROM disponibilidades WHERE whatsapp = :wa AND fecha_juego = :fecha"
    );
    $dup->execute([':wa' => $whatsapp, ':fecha' => $fechaJuego]);
    if ((int) $dup->fetchColumn() > 0) {
        json_err('Ya tenés un aviso publicado para ' . ($dia === 'hoy' ? 'hoy' : 'mañana')
            . ' con este WhatsApp. Dalo de baja si querés publicar otro.', 409);
    }

    // ---- Límite: 1 aviso por IP cada LIMITE_HORAS_IP horas -
    $ip      = $_SERVER['REMOTE_ADDR'] ?? '';
    $esLocal = in_array($ip, ['127.0.0.1', '::1'], true);
    $ipHash  = hash('sha256', IP_SALT . $ip);
    if (!$esLocal) {
        $pdo->exec("DELETE FROM publicaciones_ip WHERE creado_en < datetime('now', '-1 day')");
        $q = $pdo->prepare(
            "SELECT MAX(creado_en) FROM publicaciones_ip
             WHERE ip_hash = :ip AND creado_en > datetime('now', :ventana)"
        );
        $q->execute([':ip' => $ipHash, ':ventana' => '-' . LIMITE_HORAS_IP . ' hours']);
        $ultimo = $q->fetchColumn();
        if ($ultimo) {
            $libre = (new DateTimeImmutable($ultimo . ' UTC'))
                ->modify('+' . LIMITE_HORAS_IP . ' hours')
                ->setTimezone(new DateTimeZone(TIMEZONE))
                ->format('H:i');
            json_err("Ya se publicó un aviso desde esta conexión hace poco. Podés publicar otro a partir de las {$libre} hs.", 429);
        }
    }

    // ---- Límite: 1 aviso por dispositivo cada LIMITE_HORAS_IP horas
    // Se usan dos marcas del mismo celular: el ID que guarda la página (localStorage) y una
    // cookie que pone el servidor. Para saltear el límite habría que borrar las dos.
    // Funciona también en localhost, así se puede probar en la PC.
    $dispHashes = dispositivoHashes($body);
    if ($dispHashes && LIMITE_HORAS_IP > 0) {
        $pdo->exec("DELETE FROM publicaciones_disp WHERE creado_en < datetime('now', '-1 day')");
        $marcas = implode(',', array_fill(0, count($dispHashes), '?'));
        $q = $pdo->prepare(
            "SELECT MAX(creado_en) FROM publicaciones_disp
             WHERE disp_hash IN ({$marcas}) AND creado_en > datetime('now', ?)"
        );
        $q->execute([...$dispHashes, '-' . LIMITE_HORAS_IP . ' hours']);
        $ultimo = $q->fetchColumn();
        if ($ultimo) {
            $libre = (new DateTimeImmutable($ultimo . ' UTC'))
                ->modify('+' . LIMITE_HORAS_IP . ' hours')
                ->setTimezone(new DateTimeZone(TIMEZONE))
                ->format('H:i');
            json_err("Ya publicaste un aviso desde este dispositivo hace poco (también cuenta el modo incógnito). Podés publicar otro a partir de las {$libre} hs.", 429);
        }
    }
    $dispHash = $dispHashes[0] ?? null;

    // ---- Bloqueados desde el panel (celular, conexión o dispositivo) no publican
    $bq = $pdo->prepare(
        "SELECT COUNT(*) FROM bloqueos WHERE (tipo = 'cel' AND valor = ?) OR (tipo = 'ip' AND valor = ?)"
        . ($dispHashes ? " OR (tipo = 'disp' AND valor IN (" . implode(',', array_fill(0, count($dispHashes), '?')) . "))" : '')
    );
    $bq->execute([$whatsapp, $esLocal ? '-' : $ipHash, ...$dispHashes]);
    if ((int) $bq->fetchColumn() > 0) {
        json_err('No pudimos publicar tu aviso. Si creés que es un error, escribile al administrador.', 403);
    }

    // ---- Foto de perfil (opcional): se guarda recién cuando pasó todos los controles
    $foto = guardarFoto((string) ($body['foto'] ?? ''));

    // ---- Insertar ------------------------------------------
    $stmt = $pdo->prepare("
        INSERT INTO disponibilidades
            (modalidad, tipo, estilo, nombre1, categoria1, lado1,
             nombre2, categoria2, lado2,
             dia, franja, franja_hasta, clubes_pref,
             whatsapp, instagram, nota, pin_baja_hash,
             fecha_juego, expira_en, ciudad_id, emergencia, foto)
        VALUES
            (:modalidad, :tipo, :estilo, :nombre1, :categoria1, :lado1,
             :nombre2, :categoria2, :lado2,
             :dia, :franja, :franja_hasta, :clubes_pref,
             :whatsapp, :instagram, :nota, :pin_baja_hash,
             :fecha_juego, :expira_en, :ciudad_id, :emergencia, :foto)
    ");
    $stmt->execute([
        ':modalidad'    => $modalidad,
        ':tipo'         => $tipo,
        ':estilo'       => $estilo,
        ':nombre1'      => $nombre1,
        ':categoria1'   => $categoria1,
        ':lado1'        => $lado1,
        ':nombre2'      => $nombre2,
        ':categoria2'   => $categoria2,
        ':lado2'        => $lado2,
        ':dia'          => $dia,
        ':franja'       => $franja,
        ':franja_hasta' => $franjaHasta,
        ':clubes_pref'  => json_encode($clubesPref, JSON_UNESCAPED_UNICODE),
        ':whatsapp'     => $whatsapp,
        ':instagram'    => $instagram !== '' ? $instagram : null,
        ':nota'         => $nota !== '' ? $nota : null,
        ':pin_baja_hash'=> $pinHash,
        ':fecha_juego'  => $fechaJuego,
        ':expira_en'    => $expiraEn,
        ':ciudad_id'    => (int) $ciudad['id'],
        ':emergencia'   => $emergencia ? 1 : 0,
        ':foto'         => $foto,
    ]);

    $newId = (int) $pdo->lastInsertId();
    sumarEstadistica($pdo, 'avisos', (int) $ciudad['id']);
    $pdo->prepare("INSERT INTO publicaciones_ip (ip_hash) VALUES (:ip)")->execute([':ip' => $ipHash]);
    foreach ($dispHashes as $dh) {
        $pdo->prepare("INSERT INTO publicaciones_disp (disp_hash) VALUES (:d)")->execute([':d' => $dh]);
    }
    json_ok(['id' => $newId, 'expira_en' => $expiraEn]);
}

// ============================================================
//  POST action=delete — Dar de baja con PIN
// ============================================================

function handleDelete(array $body): never
{
    $pdo = getDB();

    $id  = (int) ($body['id'] ?? 0);
    $pin = (string) ($body['pin_baja'] ?? '');

    if ($id <= 0 || $pin === '') {
        json_err('Ingresá tu PIN.');
    }

    // Buscar solo el hash (nunca devolver pin_baja_hash al exterior)
    $stmt = $pdo->prepare(
        "SELECT id, pin_baja_hash, foto FROM disponibilidades WHERE id = :id"
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();

    if (!$row) {
        json_err('Aviso no encontrado.', 404);
    }

    if (!password_verify($pin, $row['pin_baja_hash'])) {
        // Timing-safe; misma respuesta para evitar enumeración
        json_err('El PIN no es correcto.', 403);
    }

    $del = $pdo->prepare("DELETE FROM disponibilidades WHERE id = :id");
    $del->execute([':id' => $id]);
    if ($row['foto'] && preg_match(FOTO_PATRON, $row['foto'])) {
        @unlink(FOTOS_DIR . '/' . $row['foto']);
    }

    json_ok(['deleted' => $id]);
}

// ============================================================
//  POST action=contact — Pedir el WhatsApp de un jugador
//  Requiere nombre y celular de quien contacta. Queda registrado,
//  con límite diario por celular, conexión y dispositivo.
// ============================================================

function handleContact(array $body): never
{
    if (!empty($body['website'])) {
        json_err('Spam detectado.', 422);
    }
    $pdo = getDB();

    $id     = (int) ($body['id'] ?? 0);
    $nombre = sanitizeText((string) ($body['nombre'] ?? ''), 60);
    $cel    = celularAR((string) ($body['celular'] ?? '')) ?? '';

    if (mb_strlen($nombre) < 3 || !str_contains($nombre, ' ')) {
        json_err('Escribí tu nombre y apellido.');
    }
    if ($cel === '') {
        json_err('Tu teléfono no corresponde a un celular de Argentina. Escribí el código de área y el número, sin 0 ni 15. Ej: 351 123 4567.');
    }

    $stmt = $pdo->prepare(
        "SELECT d.id, d.nombre1, d.whatsapp, d.instagram, d.ciudad_id, d.emergencia, d.fecha_juego,
                COALESCE(d.franja_hasta, d.franja) AS hasta, c.nombre AS ciudad, COALESCE(c.demo, 0) AS demo
         FROM disponibilidades d LEFT JOIN ciudades c ON c.id = d.ciudad_id
         WHERE d.id = :id AND d.expira_en >= :ahora"
    );
    $stmt->execute([':id' => $id, ':ahora' => date('Y-m-d H:i:s')]);
    $aviso = $stmt->fetch();
    if (!$aviso) {
        json_err('Este aviso ya no está disponible.', 404);
    }
    // Llamada de emergencia: viene con una oferta (50% de la cancha o invitación).
    // Sin oferta es un contacto común, también para quien se anotó como Jugador de emergencias.
    $oferta = (string) ($body['oferta'] ?? '');
    $oferta = ($oferta !== '' && (int) $aviso['emergencia'] === 1) ? $oferta : null;
    if ($oferta !== null) {
        if (!array_key_exists($oferta, OFERTAS_EMERGENCIA)) {
            json_err('Elegí qué le ofrecés: pagarle el 50% de la cancha o invitarlo.');
        }
        // Si ya no llega a salvar un partido de EMERGENCIA_JUEGO_MIN en su último horario, no tiene sentido llamarlo
        $margen = DURACION_PARTIDO_MIN - EMERGENCIA_MAXIMO_MIN - EMERGENCIA_JUEGO_MIN;
        $tope   = (new DateTimeImmutable("{$aviso['fecha_juego']} {$aviso['hasta']}:00"))->modify(sprintf('%+d minutes', $margen));
        if (new DateTimeImmutable() > $tope) {
            json_err('Ya no llega a tiempo para jugar al menos ' . EMERGENCIA_JUEGO_MIN . ' minutos.', 409);
        }
    }
    // Ciudad demo: los avisos son de ejemplo, no se da ningún número ni se registra
    if ((int) $aviso['demo'] === 1) {
        json_ok(['demo' => true]);
    }

    $ip       = $_SERVER['REMOTE_ADDR'] ?? '';
    $esLocal  = in_array($ip, ['127.0.0.1', '::1'], true);
    $ipHash   = hash('sha256', IP_SALT . $ip);
    $disp     = preg_replace('/[^a-zA-Z0-9-]/', '', (string) ($body['dispositivo'] ?? ''));
    $dispHash = $disp !== '' ? hash('sha256', IP_SALT . 'disp:' . $disp) : null;

    // ---- Bloqueos -----------------------------------------
    $b = $pdo->prepare(
        "SELECT COUNT(*) FROM bloqueos
         WHERE (tipo = 'cel' AND valor = :cel) OR (tipo = 'ip' AND valor = :ip) OR (tipo = 'disp' AND valor = :disp)"
    );
    $b->execute([':cel' => $cel, ':ip' => $esLocal ? '-' : $ipHash, ':disp' => $dispHash ?? '-']);
    if ((int) $b->fetchColumn() > 0) {
        json_err('No pudimos procesar el contacto. Si creés que es un error, escribile al administrador.', 403);
    }

    // ---- Límite diario (jugadores distintos) ---------------
    $hoy = date('Y-m-d');
    $limite = LIMITE_CONTACTOS;
    // Acceso especial (clubes, organizadores): límite propio cargado en el panel, 0 = sin límite.
    // Vale solo con la sesión del club iniciada: el celular escrito en el formulario no prueba nada
    // (cualquiera podría poner el de un club). Los especiales viejos, sin acceso unido, se reconocen
    // por celular pero también exigen sesión (de un club o del administrador). Se cuenta solo por su celular: un club puede compartir conexión.
    $limEsp = false;
    $sesClub = accesoSesion($pdo);
    if ($sesClub !== null || sesionGestion()['admin']) {
        $esp = $pdo->prepare(
            "SELECT limite FROM accesos_especiales
             WHERE acceso_id = :a OR (acceso_id IS NULL AND celular = :c)
             ORDER BY acceso_id IS NULL LIMIT 1"
        );
        $esp->execute([':a' => (int) ($sesClub['acceso_id'] ?? 0), ':c' => $cel]);
        $limEsp = $esp->fetchColumn();
    }
    $especial = $limEsp !== false;
    if ($especial) {
        $limite = (int) $limEsp;
    }

    $ya = $pdo->prepare("SELECT COUNT(*) FROM contactos WHERE fecha = :f AND aviso_id = :a AND celular = :c");
    $ya->execute([':f' => $hoy, ':a' => $id, ':c' => $cel]);
    $repetido = (int) $ya->fetchColumn() > 0;

    if ($limite > 0 && !$repetido) {
        $cuenta = function (string $campo, string $valor) use ($pdo, $hoy): int {
            $q = $pdo->prepare("SELECT COUNT(DISTINCT aviso_id) FROM contactos WHERE fecha = :f AND {$campo} = :v");
            $q->execute([':f' => $hoy, ':v' => $valor]);
            return (int) $q->fetchColumn();
        };
        $supera = $cuenta('celular', $cel) >= $limite;
        // Por conexión se permite el triple, porque las redes de celular
        // a veces comparten la misma IP entre muchas personas.
        if (!$supera && !$esLocal && !$especial) {
            $supera = $cuenta('ip_hash', $ipHash) >= $limite * 3
                || ($dispHash !== null && $cuenta('disp_hash', $dispHash) >= $limite);
        }
        if ($supera) {
            json_err("Llegaste al límite de {$limite} jugadores contactados por hoy. Mañana podés seguir.", 429);
        }
    }

    // ---- Registrar y devolver el WhatsApp de ese jugador ----
    if (!$repetido) {
        $pdo->prepare(
            "INSERT INTO contactos (fecha, creado_en, aviso_id, aviso_nombre, nombre, celular, ip_hash, disp_hash, oferta)
             VALUES (:f, :t, :a, :an, :n, :c, :ip, :d, :o)"
        )->execute([
            ':f' => $hoy, ':t' => date('Y-m-d H:i:s'), ':a' => $id, ':an' => $aviso['nombre1'],
            ':n' => $nombre, ':c' => $cel, ':ip' => $ipHash, ':d' => $dispHash, ':o' => $oferta,
        ]);
        sumarEstadistica($pdo, 'contactos', $aviso['ciudad_id'] !== null ? (int) $aviso['ciudad_id'] : null);
        if (random_int(1, 50) === 1) {
            $pdo->prepare("DELETE FROM contactos WHERE fecha < :f")->execute([':f' => date('Y-m-d', strtotime('-90 days'))]);
        }
    } elseif ($oferta !== null) {
        // Volvió a llamar al mismo jugador hoy y cambió la oferta: queda la última
        $pdo->prepare("UPDATE contactos SET oferta = :o WHERE fecha = :f AND aviso_id = :a AND celular = :c")
            ->execute([':o' => $oferta, ':f' => $hoy, ':a' => $id, ':c' => $cel]);
    }

    json_ok(['whatsapp' => $aviso['whatsapp'], 'instagram' => $aviso['instagram'] ?: null]);
}
