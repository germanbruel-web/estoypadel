<?php
declare(strict_types=1);
// ============================================================
//  sitemap.php — Mapa del sitio para buscadores y herramientas de IA.
//  Se sirve como /sitemap.xml (regla en .htaccess).
//  Incluye el inicio, la ayuda (como-funciona.php), las ciudades activas y sus clubes. Las ciudades demo no van.
//  Los partidos no se listan: duran horas y vencen solos.
// ============================================================
require_once __DIR__ . '/lib-partidos.php';

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$base = urlBase();
$urls = [
    ['loc' => $base, 'freq' => 'daily', 'prio' => '1.0'],
    ['loc' => $base . 'como-funciona.php', 'freq' => 'monthly', 'prio' => '0.8'],
];

try {
    $pdo = getDB();
    foreach (ciudadesActivas($pdo) as $ciudad) {
        if ((int) ($ciudad['demo'] ?? 0) === 1) {
            continue;
        }
        $urls[] = ['loc' => $base . 'index.php?c=' . rawurlencode((string) $ciudad['slug']), 'freq' => 'hourly', 'prio' => '0.9'];
        foreach (clubesDeCiudad($pdo, (int) $ciudad['id']) as $club) {
            $urls[] = ['loc' => $base . 'club/' . rawurlencode((string) $club['slug']), 'freq' => 'daily', 'prio' => '0.7'];
        }
    }
} catch (Throwable $e) {
    // Sin base: igual devolvemos el inicio
}

$x = fn($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', "\n";
foreach ($urls as $u) {
    echo '  <url><loc>', $x($u['loc']), '</loc><changefreq>', $u['freq'], '</changefreq><priority>', $u['prio'], '</priority></url>', "\n";
}
echo '</urlset>', "\n";
