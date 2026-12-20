<?php
declare(strict_types=1);

// ============================================================
//  db.php — Conexión PDO y auto-creación del esquema
// ============================================================

require_once __DIR__ . '/config.php';

// ---- Jugador de emergencias -------------------------------
//  Suplente de último momento: llega rápido y a cambio paga menos la cancha.
const EMERGENCIA_LLEGADA_MIN = 15;  // minutos para llegar desde que lo llaman
const EMERGENCIA_MAXIMO_MIN  = 20;  // tope de minutos
const EMERGENCIA_JUEGO_MIN   = 60;  // minutos de partido que tiene que salvar como mínimo
const OFERTAS_EMERGENCIA = [
    'mitad'  => 'Yo te pago el 50% de la cancha',
    'invito' => 'Yo invito',
];

function getDB(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    if (DB_DRIVER === 'sqlite') {
        // ---- SQLite ----------------------------------------
        $dir = dirname(DB_SQLITE);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $dsn = 'sqlite:' . DB_SQLITE;
        $pdo = new PDO($dsn, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL;');
        $pdo->exec('PRAGMA foreign_keys=ON;');
        $pdo->exec('PRAGMA busy_timeout=3000;');   // si otra visita está escribiendo, espera hasta 3 s en vez de fallar

    } else {
        // ---- MySQL -----------------------------------------
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            DB_HOST, DB_NAME, DB_CHARSET
        );
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
        ]);
    }

    crearEsquema($pdo);
    return $pdo;
}

/** Suma 1 a un contador del día (vistas | unicos | avisos | contactos), global y por ciudad */
function sumarEstadistica(PDO $pdo, string $campo, ?int $ciudadId = null): void
{
    if (!in_array($campo, ['vistas', 'unicos', 'avisos', 'contactos'], true)) {
        return;
    }
    $hoy = date('Y-m-d');
    $pdo->prepare("INSERT OR IGNORE INTO estadisticas (fecha) VALUES (:f)")->execute([':f' => $hoy]);
    $pdo->prepare("UPDATE estadisticas SET {$campo} = {$campo} + 1 WHERE fecha = :f")->execute([':f' => $hoy]);
    if ($ciudadId !== null) {
        $pdo->prepare("INSERT OR IGNORE INTO estadisticas_ciudad (fecha, ciudad_id) VALUES (:f, :c)")->execute([':f' => $hoy, ':c' => $ciudadId]);
        $pdo->prepare("UPDATE estadisticas_ciudad SET {$campo} = {$campo} + 1 WHERE fecha = :f AND ciudad_id = :c")->execute([':f' => $hoy, ':c' => $ciudadId]);
    }
}

/** Registra una visita a la portada (ignora bots) */
function registrarVisita(PDO $pdo, ?int $ciudadId = null): void
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '' || preg_match('/bot|crawl|spider|slurp|facebookexternalhit|whatsapp|preview|curl|wget|python|headless/i', $ua)) {
        return;
    }
    $hoy  = date('Y-m-d');
    $base = IP_SALT . 'visita:' . ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $ua . '|' . $hoy;
    $ins  = $pdo->prepare("INSERT OR IGNORE INTO visitantes_dia (fecha, hash) VALUES (:f, :h)");

    sumarEstadistica($pdo, 'vistas');
    $ins->execute([':f' => $hoy, ':h' => hash('sha256', $base)]);
    if ($ins->rowCount() > 0) {
        sumarEstadistica($pdo, 'unicos');
    }
    if ($ciudadId !== null) {
        // Por ciudad se cuenta aparte (sin volver a sumar al total general)
        $pdo->prepare("INSERT OR IGNORE INTO estadisticas_ciudad (fecha, ciudad_id) VALUES (:f, :c)")->execute([':f' => $hoy, ':c' => $ciudadId]);
        $pdo->prepare("UPDATE estadisticas_ciudad SET vistas = vistas + 1 WHERE fecha = :f AND ciudad_id = :c")->execute([':f' => $hoy, ':c' => $ciudadId]);
        $ins->execute([':f' => $hoy, ':h' => hash('sha256', $base . '|c' . $ciudadId)]);
        if ($ins->rowCount() > 0) {
            $pdo->prepare("UPDATE estadisticas_ciudad SET unicos = unicos + 1 WHERE fecha = :f AND ciudad_id = :c")->execute([':f' => $hoy, ':c' => $ciudadId]);
        }
    }
    if (random_int(1, 50) === 1) {
        $pdo->prepare("DELETE FROM visitantes_dia WHERE fecha < :f")->execute([':f' => date('Y-m-d', strtotime('-2 days'))]);
    }
}

// ---- Ciudades ---------------------------------------------

/**
 * Normaliza un celular argentino al formato de WhatsApp: 549 + código de área + número (13 dígitos).
 * Acepta "+54 9 351 123-4567", "0351 15 1234567", "351 15 1234567", "3511234567", etc.
 * Devuelve null si no es un celular de Argentina.
 */
function celularAR(string $valor): ?string
{
    $d = (string) preg_replace('/\D/', '', $valor);
    if (str_starts_with($d, '00')) $d = substr($d, 2);
    if (str_starts_with($d, '54')) { $d = substr($d, 2); if (str_starts_with($d, '9')) $d = substr($d, 1); }
    if (str_starts_with($d, '0')) $d = substr($d, 1);
    if (strlen($d) === 12) {
        // Sacar el "15" que va después del código de área (2, 3 o 4 dígitos)
        foreach (str_starts_with($d, '11') ? [2] : [3, 4, 2] as $a) {
            if (substr($d, $a, 2) === '15') { $d = substr($d, 0, $a) . substr($d, $a + 2); break; }
        }
    }
    // 10 dígitos; los códigos de área empiezan con 11, 2 o 3
    if (!preg_match('/^(11|[23]\d)\d{8}$/', $d)) {
        return null;
    }
    return '549' . $d;
}

/**
 * Normaliza un usuario de Instagram: acepta "@usuario", "usuario" o el link del perfil.
 * Devuelve '' si viene vacío y null si no es un usuario válido.
 */
function instagramUsuario(string $valor): ?string
{
    $v = strtolower(trim($valor));
    if ($v === '') return '';
    $v = (string) preg_replace('#^(https?://)?(www\.)?(instagram\.com|instagr\.am)/#', '', $v);
    $v = ltrim((string) preg_replace('#[/?].*$#', '', $v), '@');
    if (!preg_match('/^[a-z0-9._]{1,30}$/', $v) || str_starts_with($v, '.') || str_ends_with($v, '.') || str_contains($v, '..')) {
        return null;
    }
    return $v;
}

/** "San Carlos de Bariloche" → "san-carlos-de-bariloche" */
function slugCiudad(string $nombre): string
{
    $s = strtr(mb_strtolower(trim($nombre)), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
    $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    return substr($s, 0, 50);
}

/** Ciudades activas, en orden */
function ciudadesActivas(PDO $pdo): array
{
    return $pdo->query("SELECT id, slug, nombre, demo FROM ciudades WHERE activa = 1 ORDER BY orden, nombre")->fetchAll();
}

/** Busca una ciudad activa por slug. Si hay una sola ciudad activa, la devuelve aunque no se pase slug. */
function resolverCiudad(PDO $pdo, string $slug, bool $unicaPorDefecto = true): ?array
{
    if ($slug !== '') {
        $q = $pdo->prepare("SELECT id, slug, nombre, demo FROM ciudades WHERE slug = :s AND activa = 1");
        $q->execute([':s' => $slug]);
        if ($c = $q->fetch()) {
            return $c;
        }
    }
    $activas = ciudadesActivas($pdo);
    return $unicaPorDefecto && count($activas) === 1 ? $activas[0] : null;
}

function crearEsquema(PDO $pdo): void
{
    // Tabla principal de disponibilidades
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS disponibilidades (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            modalidad     TEXT    NOT NULL CHECK(modalidad IN ('solo','pareja')),
            tipo          TEXT    NOT NULL DEFAULT 'mixto',  -- caballeros | damas | mixto
            estilo        TEXT    NOT NULL DEFAULT 'me_adapto', -- amistoso | competitivo | me_adapto

            -- Jugador 1 (siempre presente)
            nombre1       TEXT    NOT NULL,
            categoria1    TEXT    NOT NULL,
            lado1         TEXT    NOT NULL,

            -- Jugador 2 (solo en modalidad 'pareja')
            nombre2       TEXT,
            categoria2    TEXT,
            lado2         TEXT,

            -- Horario y lugar
            dia           TEXT    NOT NULL CHECK(dia IN ('hoy','manana')),
            franja        TEXT    NOT NULL,  -- horario desde (HH:MM)
            franja_hasta  TEXT,              -- horario hasta (HH:MM), inicio del último partido posible
            clubes_pref   TEXT    NOT NULL,  -- JSON array de slugs

            -- Contacto
            whatsapp      TEXT    NOT NULL,
            nota          TEXT,

            -- Control
            pin_baja_hash TEXT    NOT NULL,
            fecha_juego   TEXT    NOT NULL,  -- YYYY-MM-DD para índice
            expira_en     TEXT    NOT NULL,  -- datetime ISO para limpieza
            creado_en     TEXT    NOT NULL DEFAULT (datetime('now'))
        )
    ");

    // Migración: agregar columna "tipo" a bases creadas antes
    $cols = array_column($pdo->query("PRAGMA table_info(disponibilidades)")->fetchAll(), 'name');
    if (!in_array('tipo', $cols, true)) {
        $pdo->exec("ALTER TABLE disponibilidades ADD COLUMN tipo TEXT NOT NULL DEFAULT 'mixto'");
    }

    if (!in_array('estilo', $cols, true)) {
        $pdo->exec("ALTER TABLE disponibilidades ADD COLUMN estilo TEXT NOT NULL DEFAULT 'me_adapto'");
    }
    if (!in_array('franja_hasta', $cols, true)) {
        $pdo->exec("ALTER TABLE disponibilidades ADD COLUMN franja_hasta TEXT");
        $pdo->exec("UPDATE disponibilidades SET franja_hasta = franja WHERE franja_hasta IS NULL");
    }

    // "Suma / Libre" se reemplazó por "Principiante"
    $pdo->exec("UPDATE disponibilidades SET categoria1 = 'principiante' WHERE categoria1 = 'suma_libre'");
    $pdo->exec("UPDATE disponibilidades SET categoria2 = 'principiante' WHERE categoria2 = 'suma_libre'");

    // Registro de dispositivos (ID al azar guardado en el navegador, cifrado)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS publicaciones_disp (
            disp_hash  TEXT NOT NULL,
            creado_en  TEXT NOT NULL DEFAULT (datetime('now'))
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pub_disp ON publicaciones_disp(disp_hash, creado_en)");

    // Ajustes del panel de administración (clave => valor)
    $pdo->exec("CREATE TABLE IF NOT EXISTS ajustes (clave TEXT PRIMARY KEY, valor TEXT)");

    // Banners de auspiciantes
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS banners (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            nombre     TEXT    NOT NULL,
            imagen     TEXT    NOT NULL,             -- ruta relativa en uploads/
            link       TEXT,
            ubicacion  TEXT    NOT NULL CHECK(ubicacion IN ('lateral_izq','lateral_der','footer')),
            activo     INTEGER NOT NULL DEFAULT 1,
            orden      INTEGER NOT NULL DEFAULT 0,
            creado_en  TEXT    NOT NULL DEFAULT (datetime('now'))
        )
    ");

    // Estadísticas: un registro por día (histórico permanente)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS estadisticas (
            fecha    TEXT PRIMARY KEY,           -- YYYY-MM-DD (hora local)
            vistas   INTEGER NOT NULL DEFAULT 0, -- páginas vistas
            unicos   INTEGER NOT NULL DEFAULT 0, -- visitantes únicos del día
            avisos   INTEGER NOT NULL DEFAULT 0  -- avisos publicados
        )
    ");
    $colsEst = array_column($pdo->query("PRAGMA table_info(estadisticas)")->fetchAll(), 'name');
    if (!in_array('contactos', $colsEst, true)) {
        $pdo->exec("ALTER TABLE estadisticas ADD COLUMN contactos INTEGER NOT NULL DEFAULT 0");
    }

    // Registro de contactos: quién pidió el WhatsApp de qué jugador
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS contactos (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            fecha         TEXT    NOT NULL,            -- YYYY-MM-DD (hora local)
            creado_en     TEXT    NOT NULL,            -- YYYY-MM-DD HH:MM:SS (hora local)
            aviso_id      INTEGER NOT NULL,
            aviso_nombre  TEXT    NOT NULL,            -- jugador contactado
            nombre        TEXT    NOT NULL,            -- quien contacta
            celular       TEXT    NOT NULL,
            ip_hash       TEXT    NOT NULL,
            disp_hash     TEXT
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_contactos_fecha ON contactos(fecha)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_contactos_cel ON contactos(celular, fecha)");

    // Bloqueos (celular, conexión o dispositivo)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS accesos_especiales (
            celular    TEXT PRIMARY KEY,               -- 549 + área + número
            nombre     TEXT NOT NULL,
            limite     INTEGER NOT NULL DEFAULT 0,     -- contactos por día; 0 = sin límite
            creado_en  TEXT NOT NULL DEFAULT (datetime('now'))
        )
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS bloqueos (
            tipo       TEXT NOT NULL CHECK(tipo IN ('cel','ip','disp')),
            valor      TEXT NOT NULL,
            motivo     TEXT,
            creado_en  TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (tipo, valor)
        )
    ");

    // ---- Ciudades ----------------------------------------------
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ciudades (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            slug       TEXT    NOT NULL UNIQUE,     -- para el link: ?c=cordoba
            nombre     TEXT    NOT NULL,
            activa     INTEGER NOT NULL DEFAULT 1,
            orden      INTEGER NOT NULL DEFAULT 0,
            creado_en  TEXT    NOT NULL DEFAULT (datetime('now'))
        )
    ");
    if ((int) $pdo->query("SELECT COUNT(*) FROM ciudades")->fetchColumn() === 0) {
        // Primera vez: se crea la ciudad que estaba en Ajustes
        $nom = trim((string) ($pdo->query("SELECT valor FROM ajustes WHERE clave = 'ciudad'")->fetchColumn() ?: '')) ?: 'Mi Ciudad';
        $pdo->prepare("INSERT INTO ciudades (slug, nombre) VALUES (:s, :n)")->execute([':s' => slugCiudad($nom) ?: 'mi-ciudad', ':n' => $nom]);
    }
    $colsCiu = array_column($pdo->query("PRAGMA table_info(ciudades)")->fetchAll(), 'name');
    if (!in_array('demo', $colsCiu, true)) {
        // Ciudad de demostración: avisos de ejemplo, el contacto no abre WhatsApp
        $pdo->exec("ALTER TABLE ciudades ADD COLUMN demo INTEGER NOT NULL DEFAULT 0");
        $pdo->exec("UPDATE ciudades SET demo = 1 WHERE slug = 'mi-ciudad'");
    }
    $primera = (int) $pdo->query("SELECT MIN(id) FROM ciudades")->fetchColumn();
    $colsDisp = array_column($pdo->query("PRAGMA table_info(disponibilidades)")->fetchAll(), 'name');
    if (!in_array('ciudad_id', $colsDisp, true)) {
        $pdo->exec("ALTER TABLE disponibilidades ADD COLUMN ciudad_id INTEGER");
        $pdo->exec("UPDATE disponibilidades SET ciudad_id = {$primera}");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_disp_ciudad ON disponibilidades(ciudad_id, fecha_juego)");
    }
    if (!in_array('instagram', $colsDisp, true)) {
        $pdo->exec("ALTER TABLE disponibilidades ADD COLUMN instagram TEXT");
    }
    // Jugador de emergencias: marca en el aviso y oferta elegida por quien lo llama
    if (!in_array('emergencia', $colsDisp, true)) {
        $pdo->exec("ALTER TABLE disponibilidades ADD COLUMN emergencia INTEGER NOT NULL DEFAULT 0");
    }
    // Foto de perfil del jugador 1: nombre del archivo en uploads/fotos/. Se borra con el aviso.
    if (!in_array('foto', $colsDisp, true)) {
        $pdo->exec("ALTER TABLE disponibilidades ADD COLUMN foto TEXT");
    }
    $colsCto = array_column($pdo->query("PRAGMA table_info(contactos)")->fetchAll(), 'name');
    if (!in_array('oferta', $colsCto, true)) {
        $pdo->exec("ALTER TABLE contactos ADD COLUMN oferta TEXT");  // mitad | invito | NULL (contacto común)
    }
    // Banners: se suma la ubicación "logo" (carrusel del footer). SQLite no deja cambiar un CHECK,
    // así que se rehace la tabla copiando los datos.
    $sqlBan = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'banners'")->fetchColumn();
    if ($sqlBan !== '' && !str_contains($sqlBan, "'logo'")) {
        $pdo->beginTransaction();
        $pdo->exec("ALTER TABLE banners RENAME TO banners_viejo");
        $pdo->exec("
            CREATE TABLE banners (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                nombre     TEXT    NOT NULL,
                imagen     TEXT    NOT NULL,
                link       TEXT,
                ubicacion  TEXT    NOT NULL CHECK(ubicacion IN ('lateral_izq','lateral_der','footer','logo')),
                activo     INTEGER NOT NULL DEFAULT 1,
                orden      INTEGER NOT NULL DEFAULT 0,
                creado_en  TEXT    NOT NULL DEFAULT (datetime('now')),
                ciudad_id  INTEGER
            )
        ");
        $colsViejo = array_column($pdo->query("PRAGMA table_info(banners_viejo)")->fetchAll(), 'name');
        $ciu = in_array('ciudad_id', $colsViejo, true) ? 'ciudad_id' : 'NULL';
        $pdo->exec("INSERT INTO banners (id, nombre, imagen, link, ubicacion, activo, orden, creado_en, ciudad_id)
                    SELECT id, nombre, imagen, link, ubicacion, activo, orden, creado_en, {$ciu} FROM banners_viejo");
        $pdo->exec("DROP TABLE banners_viejo");
        $pdo->commit();
    }
    $colsBan = array_column($pdo->query("PRAGMA table_info(banners)")->fetchAll(), 'name');
    // Ajuste de cada logo del carrusel: tamaño (%) y fondo del recuadro
    if (!in_array('escala', $colsBan, true)) {
        $pdo->exec("ALTER TABLE banners ADD COLUMN escala INTEGER NOT NULL DEFAULT 100");
    }
    if (!in_array('ajuste', $colsBan, true)) {
        $pdo->exec("ALTER TABLE banners ADD COLUMN ajuste TEXT NOT NULL DEFAULT 'contain'");   // contain = ajustar, cover = llenar
    }
    if (!in_array('posicion', $colsBan, true)) {
        $pdo->exec("ALTER TABLE banners ADD COLUMN posicion TEXT NOT NULL DEFAULT 'center'");  // left | center | right
    }
    if (!in_array('imagen_movil', $colsBan, true)) {
        $pdo->exec("ALTER TABLE banners ADD COLUMN imagen_movil TEXT");  // versión horizontal de los laterales para tablet/celular
    }
    if (!in_array('fondo', $colsBan, true)) {
        $pdo->exec("ALTER TABLE banners ADD COLUMN fondo TEXT NOT NULL DEFAULT 'oscuro'");
    }
    if (!in_array('ciudad_id', $colsBan, true)) {
        $pdo->exec("ALTER TABLE banners ADD COLUMN ciudad_id INTEGER");   // NULL = todas las ciudades
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS estadisticas_ciudad (
            fecha      TEXT    NOT NULL,
            ciudad_id  INTEGER NOT NULL,
            vistas     INTEGER NOT NULL DEFAULT 0,
            unicos     INTEGER NOT NULL DEFAULT 0,
            avisos     INTEGER NOT NULL DEFAULT 0,
            contactos  INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (fecha, ciudad_id)
        )
    ");

    // Visitantes del día (cifrado), solo para contar únicos. Se borra a los 2 días.
    $pdo->exec("CREATE TABLE IF NOT EXISTS visitantes_dia (fecha TEXT NOT NULL, hash TEXT NOT NULL, PRIMARY KEY (fecha, hash))");

    // Registro de publicaciones por IP (anti-spam). No se borra al dar de baja.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS publicaciones_ip (
            ip_hash    TEXT NOT NULL,
            creado_en  TEXT NOT NULL DEFAULT (datetime('now'))
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pub_ip ON publicaciones_ip(ip_hash, creado_en)");

    // Índices para las consultas más frecuentes
    $pdo->exec("
        CREATE INDEX IF NOT EXISTS idx_fecha_juego
            ON disponibilidades(fecha_juego);
    ");
    $pdo->exec("
        CREATE INDEX IF NOT EXISTS idx_expira_en
            ON disponibilidades(expira_en);
    ");
    $pdo->exec("
        CREATE INDEX IF NOT EXISTS idx_modalidad
            ON disponibilidades(modalidad);
    ");

    // ---- Partidos que buscan jugador ------------------------
    // Clubes de cada ciudad: se cargan desde el panel. Cada club tiene su página (club/<slug>)
    // y un usuario (su slug) con contraseña para entrar a clubes.php y publicar sus partidos.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS clubes (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            ciudad_id   INTEGER NOT NULL,
            slug        TEXT    NOT NULL UNIQUE,      -- link de su página
            nombre      TEXT    NOT NULL,
            direccion   TEXT,
            pass_hash   TEXT,                          -- password_hash de la contraseña del club
            activo      INTEGER NOT NULL DEFAULT 1,
            orden       INTEGER NOT NULL DEFAULT 0,
            creado_en   TEXT    NOT NULL DEFAULT (datetime('now'))
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_clubes_ciudad ON clubes(ciudad_id, activo, orden)");
    $colsClub = array_column($pdo->query("PRAGMA table_info(clubes)")->fetchAll(), 'name');
    if (!in_array('pass_hash', $colsClub, true)) {
        $pdo->exec("ALTER TABLE clubes ADD COLUMN pass_hash TEXT");   // antes era un link privado (clave_hash, ya no se usa)
    }
    if (!in_array('logo', $colsClub, true)) {
        $pdo->exec("ALTER TABLE clubes ADD COLUMN logo TEXT");        // uploads/club-<hex>.<ext>, se sube desde el panel
    }

    // Accesos de cada club: uno por responsable (quien arma los partidos). Cualquiera entra al panel del club.
    // pass_cifrada = la misma contraseña cifrada (AES-256-GCM, llave en data/accesos.key) para que el
    // administrador la pueda volver a ver; el ingreso se valida siempre contra pass_hash.
    $habiaAccesos = (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'club_accesos'")->fetchColumn();
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS club_accesos (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            club_id         INTEGER NOT NULL,
            usuario         TEXT    NOT NULL UNIQUE,
            responsable     TEXT    NOT NULL,
            pass_hash       TEXT    NOT NULL,
            pass_cifrada    TEXT,
            activo          INTEGER NOT NULL DEFAULT 1,
            creado_en       TEXT    NOT NULL DEFAULT (datetime('now')),
            ultimo_ingreso  TEXT
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_accesos_club ON club_accesos(club_id)");
    if (!$habiaAccesos) {
        // Una sola vez: el usuario y la contraseña que ya tenía cada club pasan a ser su acceso "Principal"
        $pdo->exec("INSERT OR IGNORE INTO club_accesos (club_id, usuario, responsable, pass_hash)
                    SELECT id, slug, 'Principal', pass_hash FROM clubes WHERE pass_hash IS NOT NULL AND pass_hash <> ''");
    }

    // Un partido (o americanito) armado al que le falta gente: de 1 a 16 jugadores o de 1 a 4 parejas
    $defPartidos = "(
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            ciudad_id    INTEGER NOT NULL,
            club_id      INTEGER,                      -- club de la lista de la ciudad
            club_texto   TEXT,                         -- solo si la ciudad todavía no tiene clubes cargados
            cancha       TEXT,
            verificado   INTEGER NOT NULL DEFAULT 0,   -- lo publicó el club con su link privado
            fecha_juego  TEXT    NOT NULL,             -- YYYY-MM-DD (hora local)
            hora         TEXT    NOT NULL,             -- HH:MM
            formato      TEXT    NOT NULL DEFAULT 'partido' CHECK(formato IN ('partido', 'americanito')),
            faltan_tipo  TEXT    NOT NULL DEFAULT 'jugador' CHECK(faltan_tipo IN ('jugador', 'pareja')),
            faltan       INTEGER NOT NULL CHECK(faltan BETWEEN 1 AND 16),
            categoria    TEXT    NOT NULL,
            tipo         TEXT    NOT NULL,
            organizador  TEXT    NOT NULL,
            whatsapp     TEXT    NOT NULL,             -- nunca se publica
            pin_hash     TEXT    NOT NULL,
            token_hash   TEXT    NOT NULL,             -- acceso del organizador desde su celular
            estado       TEXT    NOT NULL DEFAULT 'abierto' CHECK(estado IN ('abierto', 'completo')),
            ip_hash      TEXT,
            creado_en    TEXT    NOT NULL,
            expira_en    TEXT    NOT NULL,
            acceso_id    INTEGER                       -- qué acceso del club lo publicó
        )";
    $pdo->exec("CREATE TABLE IF NOT EXISTS partidos " . $defPartidos);
    $colsPtd = array_column($pdo->query("PRAGMA table_info(partidos)")->fetchAll(), 'name');
    if (!in_array('acceso_id', $colsPtd, true)) {
        $pdo->exec("ALTER TABLE partidos ADD COLUMN acceso_id INTEGER");   // qué acceso del club lo publicó
    }
    // Tablas de antes: "faltan" solo admitía 1 o 2 y no había formato. SQLite no deja cambiar esa regla,
    // así que se rearma la tabla copiando todos los partidos (quedan como "Partido" de jugadores). Una sola vez.
    if (!in_array('formato', array_column($pdo->query("PRAGMA table_info(partidos)")->fetchAll(), 'name'), true)) {
        $pdo->exec('PRAGMA foreign_keys=OFF');      // que borrar la tabla vieja no borre a los que se sumaron
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!in_array('formato', array_column($pdo->query("PRAGMA table_info(partidos)")->fetchAll(), 'name'), true)) {
                $cols = 'id, ciudad_id, club_id, club_texto, cancha, verificado, fecha_juego, hora, faltan, categoria, tipo,
                         organizador, whatsapp, pin_hash, token_hash, estado, ip_hash, creado_en, expira_en, acceso_id';
                $pdo->exec("DROP TABLE IF EXISTS partidos_nuevo");
                $pdo->exec("CREATE TABLE partidos_nuevo " . $defPartidos);
                $pdo->exec("INSERT INTO partidos_nuevo ($cols) SELECT $cols FROM partidos");
                $pdo->exec("DROP TABLE partidos");
                $pdo->exec("ALTER TABLE partidos_nuevo RENAME TO partidos");
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            $pdo->exec('PRAGMA foreign_keys=ON');
            throw $e;
        }
        $pdo->exec('PRAGMA foreign_keys=ON');
    }
    // Acceso especial (límite de contactos) atado a un acceso de club: se edita junto con su usuario y contraseña
    $colsEsp = array_column($pdo->query("PRAGMA table_info(accesos_especiales)")->fetchAll(), 'name');
    if (!in_array('acceso_id', $colsEsp, true)) {
        $pdo->exec("ALTER TABLE accesos_especiales ADD COLUMN acceso_id INTEGER");
    }
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_especiales_acceso ON accesos_especiales(acceso_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_partidos_ciudad ON partidos(ciudad_id, fecha_juego, estado)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_partidos_club ON partidos(club_id, fecha_juego)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_partidos_expira ON partidos(expira_en)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_partidos_wa ON partidos(whatsapp, fecha_juego)");

    // Jugadores que se sumaron a un partido. El organizador elige y les escribe.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS postulaciones (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            partido_id      INTEGER NOT NULL REFERENCES partidos(id) ON DELETE CASCADE,
            nombre          TEXT    NOT NULL,
            categoria       TEXT    NOT NULL,
            lado            TEXT    NOT NULL,
            whatsapp        TEXT    NOT NULL,          -- solo lo ve el organizador
            hora_propuesta  TEXT,                      -- NULL = le viene bien la hora del partido
            token_hash      TEXT    NOT NULL,          -- para bajarse desde su celular
            ip_hash         TEXT,
            creado_en       TEXT    NOT NULL,
            UNIQUE (partido_id, whatsapp)
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_post_partido ON postulaciones(partido_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_post_ip ON postulaciones(ip_hash, creado_en)");
    // Estado de cada sumado (pendiente · confirmado · descartado · sin_lugar · liberado). Ver POST_ESTADOS en lib-partidos.php
    $colsPost = array_column($pdo->query("PRAGMA table_info(postulaciones)")->fetchAll(), 'name');
    if (!in_array('estado', $colsPost, true))       $pdo->exec("ALTER TABLE postulaciones ADD COLUMN estado TEXT NOT NULL DEFAULT 'pendiente'");
    if (!in_array('liberado_por', $colsPost, true)) $pdo->exec("ALTER TABLE postulaciones ADD COLUMN liberado_por INTEGER");
    if (!in_array('estado_en', $colsPost, true))    $pdo->exec("ALTER TABLE postulaciones ADD COLUMN estado_en TEXT");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_post_wa ON postulaciones(whatsapp, estado)");
    // Historial de confirmaciones: huella del WhatsApp, nunca el número (sobrevive a la limpieza de partidos vencidos)
    $pdo->exec("CREATE TABLE IF NOT EXISTS confirmaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, wa_hash TEXT NOT NULL, club_id INTEGER, creado_en TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_conf_wa ON confirmaciones(wa_hash)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_conf_post ON confirmaciones(post_id)");

    // ---- Cuentas de jugadores (opcionales; ver lib-cuenta.php) ----
    //  SQL que sirve igual en MySQL: fechas en texto UTC 'Y-m-d H:i:s' calculadas en PHP, sin funciones de fecha.
    //  El email se guarda en minúsculas. De sesiones y links solo se guarda el hash del token.
    $pdo->exec("CREATE TABLE IF NOT EXISTS usuarios (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL UNIQUE,
        email_ok_en TEXT,
        pass_hash TEXT,
        nombre TEXT,
        whatsapp TEXT,
        wa_hash TEXT,
        categoria TEXT,
        lado TEXT,
        ciudad_id INTEGER,
        creado_en TEXT NOT NULL,
        ultimo_ingreso TEXT
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS usuario_sesiones (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        usuario_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        creado_en TEXT NOT NULL,
        usado_en TEXT NOT NULL,
        expira_en TEXT NOT NULL,
        agente TEXT
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_usess_usuario ON usuario_sesiones(usuario_id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS usuario_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        usuario_id INTEGER NOT NULL,
        tipo TEXT NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        creado_en TEXT NOT NULL,
        expira_en TEXT NOT NULL,
        usado_en TEXT
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_utok_usuario ON usuario_tokens(usuario_id, tipo)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS cuenta_intentos (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        clave_hash TEXT NOT NULL,
        tipo TEXT NOT NULL,
        creado_en TEXT NOT NULL
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cint ON cuenta_intentos(clave_hash, tipo, creado_en)");
}

/** Usuario de Instagram inventado a partir del nombre (solo para avisos demo). */
function igDemo(string $nombre): string
{
    $t = strtolower(strtr($nombre, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ñ'=>'n']));
    [$n, $a] = array_pad(explode(' ', $t, 2), 2, '');
    $estilos = ["$n.$a", "{$n}_$a", "$n$a", "$n.$a.padel", "{$n}padel", substr($n, 0, 1) . $a, "$n.$a" . random_int(10, 99)];
    return preg_replace('/[^a-z0-9._]/', '', $estilos[random_int(0, count($estilos) - 1)]);
}

/**
 * Llena una ciudad demo con avisos de ejemplo al azar para hoy y mañana.
 * Antes borra los avisos de ejemplo anteriores de esa ciudad (WhatsApp 549000000xxxx).
 * Devuelve ['hoy' => n, 'manana' => n].
 */
function rellenarDemo(PDO $pdo, int $ciudadId, array $franjas): array
{
    $pdo->prepare("DELETE FROM disponibilidades WHERE ciudad_id = :c AND whatsapp LIKE '549000000%'")->execute([':c' => $ciudadId]);

    $hombres = ['Martín Gómez','Diego Pereyra','Nico Álvarez','Juan Torres','Pablo Ríos','Federico Castro','Rodrigo Paz','Tomás Paz',
                'Santiago Molina','Mariano Díaz','Gonzalo Vera','Emiliano Romero','Leandro Ortiz','Bruno Silva','Matías Suárez',
                'Lucas Giménez','Ignacio Rojas','Facundo Luna','Joaquín Ramos','Sebastián Ferreyra','Andrés Cabrera','Hernán Godoy'];
    $mujeres = ['Lucía Fernández','Sofía Ruiz','Carolina Medina','Ana López','Valeria Sosa','Julieta Herrera','Florencia Acosta',
                'Agustina Benítez','Camila Núñez','Micaela Ríos','Paula Domínguez','Victoria Morales','Belén Castro','Rocío Peralta'];
    $notas = [null, null, null, null, 'Tengo cancha reservada, falta uno', 'Amistoso, buen nivel', 'Partido a 3 sets',
              'Recién empiezo, tranqui', 'Me sumo a cualquier partido', 'Juego de revés, zurdo', 'Partido competitivo',
              'Puedo en cualquier club', 'Buscamos revancha 😄', 'Llevo pelotas nuevas'];
    $cats  = ['8va', '7ma', '7ma', '6ta', '6ta', '6ta', '5ta', '5ta', '4ta', 'principiante'];
    $lados = ['derecha', 'reves', 'indistinto'];
    $pick  = fn(array $a) => $a[random_int(0, count($a) - 1)];

    $ahora      = date('H:i');
    $franjasHoy = array_values(array_filter($franjas, fn($f) => $f > $ahora));
    $cantHoy    = $franjasHoy ? min(16, max(4, count($franjasHoy) * 2)) : 0;
    $cantManana = random_int(18, 26);
    $hoy        = date('Y-m-d');
    $manana     = date('Y-m-d', strtotime('+1 day'));
    $pin        = password_hash('1234', PASSWORD_DEFAULT);
    $base       = random_int(1, 9000);

    $stmt = $pdo->prepare("
        INSERT INTO disponibilidades
            (modalidad, tipo, estilo, nombre1, categoria1, lado1, nombre2, categoria2, lado2,
             dia, franja, franja_hasta, clubes_pref, whatsapp, instagram, nota, pin_baja_hash, fecha_juego, expira_en, ciudad_id, emergencia)
        VALUES
            (:modalidad, :tipo, :estilo, :n1, :c1, :l1, :n2, :c2, :l2,
             :dia, :franja, :hasta, '[]', :wa, :ig, :nota, :pin, :fecha, :expira, :ciudad, :emergencia)
    ");
    $creados = ['hoy' => 0, 'manana' => 0];
    $pdo->beginTransaction();
    for ($i = 0; $i < $cantHoy + $cantManana; $i++) {
        $esHoy = $i < $cantHoy;
        $lista = $esHoy ? $franjasHoy : $franjas;
        $n     = count($lista);
        if ($n === 0) continue;
        $tipo      = $pick(['caballeros', 'caballeros', 'caballeros', 'damas', 'damas', 'mixto']);
        // El primer aviso de cada día es siempre un Jugador de emergencias; además, 1 de cada 4 de los que van solos
        $primeroDelDia = $i === 0 || $i === $cantHoy;
        $modalidad  = ($primeroDelDia || random_int(0, 9) < 6) ? 'solo' : 'pareja';
        $emergencia = $modalidad === 'solo' && ($primeroDelDia || random_int(1, 4) === 1) ? 1 : 0;
        $nombres  = $tipo === 'damas' ? $mujeres : ($tipo === 'caballeros' ? $hombres : array_merge($hombres, $mujeres));
        $cat = $pick($cats);
        $n1  = $pick($nombres);
        $n2 = $c2 = $l2 = null;
        if ($modalidad === 'pareja') {
            $pool = $tipo === 'mixto' ? (in_array($n1, $hombres, true) ? $mujeres : $hombres) : $nombres;
            do { $n2 = $pick($pool); } while ($n2 === $n1);
            $c2 = random_int(0, 3) ? $cat : $pick($cats);
            $l2 = $pick($lados);
        }
        // Más avisos a la tarde/noche, como en la vida real
        $desde = $esHoy ? random_int(0, $n - 1) : (random_int(0, 9) < 7 ? random_int((int) ($n * 0.55), $n - 1) : random_int(0, $n - 1));
        $hasta = min($n - 1, $desde + $pick([0, 0, 1, 2, 3, 4, 7]));
        $fecha = $esHoy ? $hoy : $manana;
        $expira = (new DateTimeImmutable("$fecha {$lista[$hasta]}:00"))->modify('+' . DURACION_PARTIDO_MIN . ' minutes')->format('Y-m-d H:i:s');
        $stmt->execute([
            ':modalidad' => $modalidad, ':tipo' => $tipo,
            ':estilo' => $pick(['amistoso', 'amistoso', 'competitivo', 'me_adapto', 'me_adapto']),
            ':n1' => $n1, ':c1' => $cat, ':l1' => $pick($lados), ':n2' => $n2, ':c2' => $c2, ':l2' => $l2,
            ':dia' => $esHoy ? 'hoy' : 'manana', ':franja' => $lista[$desde], ':hasta' => $lista[$hasta],
            ':wa' => sprintf('549000000%04d', ($base + $i) % 10000), ':ig' => random_int(1, 100) <= 40 ? igDemo($n1) : null, ':nota' => $pick($notas), ':pin' => $pin,
            ':fecha' => $fecha, ':expira' => $expira, ':ciudad' => $ciudadId, ':emergencia' => $emergencia,
        ]);
        $creados[$esHoy ? 'hoy' : 'manana']++;
    }
    $pdo->commit();
    return $creados;
}
