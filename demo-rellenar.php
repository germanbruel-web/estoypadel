<?php
declare(strict_types=1);
// ============================================================
//  demo-rellenar.php — Rellena las ciudades demo con avisos y partidos de ejemplo
//  para hoy y mañana (solo por consola / cron). Hace lo mismo que el botón "Rellenar"
//  de admin → Ciudades, en todas las ciudades demo activas.
//  Hostinger → hPanel → Avanzado → Cron Jobs, cada 48 h a la madrugada (antes del primer horario):
//      php /home/<usuario>/domains/estoypadel.com.ar/public_html/demo-rellenar.php
//  Reemplaza solo los datos de ejemplo (WhatsApp 549000000xxxx); lo que cargue la gente no se toca.
// ============================================================
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib-partidos.php';

try {
    $pdo = getDB();
    $ciudades = $pdo->query("SELECT id, nombre FROM ciudades WHERE demo = 1 AND activa = 1 ORDER BY id")->fetchAll();
    if (!$ciudades) exit("demo-rellenar.php: no hay ciudades demo activas.\n");
    foreach ($ciudades as $c) {
        $r  = rellenarDemo($pdo, (int) $c['id'], $franjas);
        $rp = rellenarPartidosDemo($pdo, (int) $c['id'], $franjas);
        echo date('Y-m-d H:i') . " {$c['nombre']}: avisos {$r['hoy']} hoy + {$r['manana']} mañana · "
           . "partidos {$rp['hoy']} hoy + {$rp['manana']} mañana en {$rp['clubes']} clubes\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'demo-rellenar.php: ' . $e->getMessage() . "\n");
    exit(1);
}
