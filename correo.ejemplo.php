<?php
// ============================================================
//  correo.ejemplo.php — Modelo de data/correo.php (sin datos reales)
//  En el servidor: copiar como data/correo.php y completar con el buzón de Hostinger.
//  data/ no se sube a git ni se sirve por HTTP. La contraseña nunca va en este archivo.
// ============================================================
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) { http_response_code(404); exit; }

return [
    'host'      => 'smtp.hostinger.com',
    'puerto'    => 465,                              // 465 = SSL; 587 = STARTTLS ('seguridad' => 'tls')
    'usuario'   => 'no-responder@estoypadel.com.ar',
    'pass'      => '',                               // la contraseña del buzón, solo en data/correo.php
    'de'        => 'no-responder@estoypadel.com.ar',
    'de_nombre' => 'ESTOY padel',
    // 'avisos' => 'otra@casilla.com',              // opcional: adónde llegan las altas de clubes (si no, a 'de')
];
