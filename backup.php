<?php
declare(strict_types=1);
// ============================================================
//  backup.php — Copia diaria de la base (solo por consola / cron)
//  Hostinger → hPanel → Avanzado → Cron Jobs, una vez por día:
//      php /home/<usuario>/domains/estoypadel.com.ar/public_html/backup.php
//  Guarda data/backups/padel-AAAAMMDD.sqlite (VACUUM INTO: copia consistente aunque haya visitas)
//  y deja solo las últimas BACKUP_DIAS copias. data/ no se sirve por HTTP ni va a git.
// ============================================================
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/config.php';

const BACKUP_DIAS = 14;

if (DB_DRIVER !== 'sqlite') exit("backup.php: solo para SQLite.\n");
$dir = __DIR__ . '/data/backups';
if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
    fwrite(STDERR, "backup.php: no se pudo crear data/backups\n");
    exit(1);
}
$destino = $dir . '/padel-' . date('Ymd') . '.sqlite';
if (is_file($destino)) unlink($destino);   // si corre dos veces el mismo día, queda la última

try {
    $pdo = new PDO('sqlite:' . DB_SQLITE, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout=10000;');
    $q = $pdo->prepare('VACUUM INTO :d');
    $q->execute([':d' => $destino]);
    // Comprobar que la copia abre y está sana
    $copia = new PDO('sqlite:' . $destino, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $estado = (string) $copia->query('PRAGMA integrity_check')->fetchColumn();
    $copia = null;
    if ($estado !== 'ok') throw new RuntimeException('la copia no pasó integrity_check: ' . $estado);
} catch (Throwable $e) {
    fwrite(STDERR, 'backup.php: ' . $e->getMessage() . "\n");
    exit(1);
}

$copias = glob($dir . '/padel-*.sqlite') ?: [];
rsort($copias);
foreach (array_slice($copias, BACKUP_DIAS) as $vieja) unlink($vieja);

echo 'Copia lista: data/backups/' . basename($destino) . ' (' . round(filesize($destino) / 1024) . " KB)\n";
