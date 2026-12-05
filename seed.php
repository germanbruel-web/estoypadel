<?php
declare(strict_types=1);

// ============================================================
//  seed.php — Carga avisos de ejemplo para ver el tablero lleno.
//  Abrir:  http://localhost/padel-disponible/seed.php
//  Borrar: http://localhost/padel-disponible/seed.php?borrar=1
//  Solo funciona en localhost. Los avisos de ejemplo usan
//  WhatsApp 549000000xxxx y PIN 1234.
// ============================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

header('Content-Type: text/plain; charset=utf-8');

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (PHP_SAPI !== 'cli' && !in_array($ip, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit("seed.php solo funciona en localhost.\n");
}

$pdo = getDB();

// Siempre borra los avisos de ejemplo anteriores
$pdo->exec("DELETE FROM disponibilidades WHERE whatsapp LIKE '549000000%'");

if (isset($_GET['borrar'])) {
    exit("Avisos de ejemplo borrados.\n");
}

// Generador de avisos de ejemplo (siempre el mismo resultado)
mt_srand(42);
$hombres = ['Martín Gómez','Diego Pereyra','Nico Álvarez','Juan Torres','Pablo Ríos','Federico Castro','Rodrigo Paz','Tomás Paz',
            'Santiago Molina','Mariano Díaz','Gonzalo Vera','Emiliano Romero','Leandro Ortiz','Bruno Silva','Matías Suárez',
            'Lucas Giménez','Ignacio Rojas','Facundo Luna','Joaquín Ramos','Sebastián Ferreyra','Andrés Cabrera','Hernán Godoy'];
$mujeres = ['Lucía Fernández','Sofía Ruiz','Carolina Medina','Ana López','Valeria Sosa','Julieta Herrera','Florencia Acosta',
            'Agustina Benítez','Camila Núñez','Micaela Ríos','Paula Domínguez','Victoria Morales','Belén Castro','Rocío Peralta'];
$notas = [null, null, null, 'Tengo cancha reservada, falta uno', 'Amistoso, buen nivel', 'Partido a 3 sets',
          'Recién empiezo, tranqui', 'Me sumo a cualquier partido', 'Juego de revés, zurdo', 'Partido competitivo',
          'Puedo en cualquier club', 'Buscamos revancha 😄', 'Llevo pelotas nuevas'];
$cats  = ['8va', '7ma', '7ma', '6ta', '6ta', '6ta', '5ta', '5ta', '4ta', 'principiante'];
$ladosEj = ['derecha', 'reves', 'indistinto'];
$pick = fn(array $a) => $a[mt_rand(0, count($a) - 1)];

$ahora      = date('H:i');
$franjasHoy = array_values(array_filter($franjas, fn($f) => $f > $ahora));
$total      = 44;
$cantHoy    = $franjasHoy ? min(14, max(4, count($franjasHoy) * 2)) : 0;

$avisos = [];
for ($i = 0; $i < $total; $i++) {
    $tipo      = $pick(['caballeros', 'caballeros', 'caballeros', 'damas', 'damas', 'mixto']);
    $modalidad = mt_rand(0, 9) < 6 ? 'solo' : 'pareja';
    $nombres   = $tipo === 'damas' ? $mujeres : ($tipo === 'caballeros' ? $hombres : array_merge($hombres, $mujeres));
    $cat       = $pick($cats);
    $j1 = [$pick($nombres), $cat, $pick($ladosEj)];
    $j2 = null;
    if ($modalidad === 'pareja') {
        $pool = $tipo === 'mixto' ? (in_array($j1[0], $hombres, true) ? $mujeres : $hombres) : $nombres;
        do { $n2 = $pick($pool); } while ($n2 === $j1[0]);
        $j2 = [$n2, mt_rand(0, 3) ? $cat : $pick($cats), $pick($ladosEj)];
    }
    $esHoy = $i < $cantHoy;
    $lista = $esHoy ? $franjasHoy : $franjas;
    $n     = count($lista);
    // Más avisos a la tarde/noche, como en la vida real
    $desdeIdx = $esHoy ? mt_rand(0, $n - 1) : (mt_rand(0, 9) < 7 ? mt_rand((int) ($n * 0.55), $n - 1) : mt_rand(0, $n - 1));
    $largo    = $pick([0, 0, 1, 2, 3, 4, 7]);   // en pasos de 30 min
    $hastaIdx = min($n - 1, $desdeIdx + $largo);
    $avisos[] = [$modalidad, $tipo, $j1, $j2, null, $esHoy ? 'hoy' : 'manana', $lista[$desdeIdx], $lista[$hastaIdx]];
}

$stmt = $pdo->prepare("
    INSERT INTO disponibilidades
        (modalidad, tipo, estilo, nombre1, categoria1, lado1, nombre2, categoria2, lado2,
         dia, franja, franja_hasta, clubes_pref, whatsapp, nota, pin_baja_hash, fecha_juego, expira_en, ciudad_id)
    VALUES
        (:modalidad, :tipo, :estilo, :nombre1, :categoria1, :lado1, :nombre2, :categoria2, :lado2,
         :dia, :franja, :hasta, '[]', :whatsapp, :nota, :pin, :fecha, :expira, :ciudad)
");

$pin = password_hash('1234', PASSWORD_DEFAULT);
// Los avisos se reparten entre las ciudades activas (la primera recibe más)
$idsCiudades = array_map('intval', array_column(ciudadesActivas($pdo), 'id'));
$hoy = date('Y-m-d');
$manana = date('Y-m-d', strtotime('+1 day'));
$creados = ['hoy' => 0, 'manana' => 0];

foreach ($avisos as $i => [$modalidad, $tipo, $j1, $j2, $nota, $dia, $franja, $hasta]) {
    $fecha  = $dia === 'hoy' ? $hoy : $manana;
    $expira = (new DateTimeImmutable("$fecha $hasta:00"))
        ->modify('+' . DURACION_PARTIDO_MIN . ' minutes')->format('Y-m-d H:i:s');

    $stmt->execute([
        ':modalidad'  => $modalidad,
        ':tipo'       => $tipo,
        ':estilo'     => $pick(['amistoso', 'amistoso', 'competitivo', 'me_adapto', 'me_adapto']),
        ':nombre1'    => $j1[0], ':categoria1' => $j1[1], ':lado1' => $j1[2],
        ':nombre2'    => $j2[0] ?? null, ':categoria2' => $j2[1] ?? null, ':lado2' => $j2[2] ?? null,
        ':dia'        => $dia,
        ':franja'     => $franja,
        ':hasta'      => $hasta,
        ':whatsapp'   => sprintf('549000000%04d', $i + 1),
        ':nota'       => $nota,
        ':pin'        => $pin,
        ':fecha'      => $fecha,
        ':expira'     => $expira,
        ':ciudad'     => count($idsCiudades) > 1 && mt_rand(0, 2) === 0 ? $pick(array_slice($idsCiudades, 1)) : $idsCiudades[0],
    ]);
    $creados[$dia]++;
}

echo "Listo: {$creados['hoy']} avisos para hoy y {$creados['manana']} para mañana.\n";
echo "PIN de todos los avisos de ejemplo: 1234\n";
echo "Para borrarlos: seed.php?borrar=1\n";
