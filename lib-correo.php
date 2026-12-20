<?php
declare(strict_types=1);
// ============================================================
//  lib-correo.php — Envío de emails (links de la cuenta)
//  Por SMTP con PHPMailer (lib/phpmailer/, copiado a mano, sin composer).
//  Los datos del buzón viven en data/correo.php, solo en el servidor (ver correo.ejemplo.php).
//  Sin ese archivo, en localhost el email se guarda en data/correo-log/ para probar sin mandar nada;
//  en el servidor, enviarCorreo() devuelve false.
// ============================================================

require_once __DIR__ . '/config.php';

/** Datos del buzón (host, puerto, usuario, pass, de, de_nombre) o null si no está configurado */
function correoConfig(): ?array
{
    $f = __DIR__ . '/data/correo.php';
    if (!is_file($f)) return null;
    $c = require $f;
    return (is_array($c) && !empty($c['host']) && !empty($c['usuario']) && !empty($c['pass'])) ? $c : null;
}

function correoEsLocal(): bool
{
    return in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true) || PHP_SAPI === 'cli';
}

/**
 * Manda un email. Devuelve true si salió (o, en local sin buzón, si quedó guardado en data/correo-log/).
 * $responderA: a quién va la respuesta si el que lo recibe toca "Responder" (por ejemplo, el club que pidió el alta).
 */
function enviarCorreo(string $para, string $asunto, string $html, string $texto, ?string $responderA = null): bool
{
    $cfg = correoConfig();
    if ($cfg === null) {
        if (!correoEsLocal()) {
            error_log('ESTOY padel: falta data/correo.php, no se mandó el email.');
            return false;
        }
        $dir = __DIR__ . '/data/correo-log';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $nombre = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.html';
        $cab = '<!-- Para: ' . htmlspecialchars($para, ENT_QUOTES, 'UTF-8') . ' · Asunto: ' . htmlspecialchars($asunto, ENT_QUOTES, 'UTF-8') . " -->\n";
        return @file_put_contents($dir . '/' . $nombre, $cab . $html, LOCK_EX) !== false;
    }
    $base = __DIR__ . '/lib/phpmailer/';
    if (!is_file($base . 'PHPMailer.php')) {
        error_log('ESTOY padel: falta PHPMailer en lib/phpmailer/, no se mandó el email.');
        return false;
    }
    require_once $base . 'Exception.php';
    require_once $base . 'PHPMailer.php';
    require_once $base . 'SMTP.php';
    try {
        $m = new PHPMailer\PHPMailer\PHPMailer(true);
        $m->isSMTP();
        $m->Host       = (string) $cfg['host'];
        $m->Port       = (int) ($cfg['puerto'] ?? 465);
        $m->SMTPAuth   = true;
        $m->Username   = (string) $cfg['usuario'];
        $m->Password   = (string) $cfg['pass'];
        // 'ssl' (puerto 465), 'tls' (587, STARTTLS) o 'ninguna' (solo para pruebas en la propia PC)
        $seg = (string) ($cfg['seguridad'] ?? ($m->Port === 465 ? 'ssl' : 'tls'));
        $m->SMTPSecure = $seg === 'ssl' ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : ($seg === 'tls' ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS : '');
        $m->SMTPAutoTLS = $seg !== 'ninguna';
        $m->CharSet    = 'UTF-8';
        $m->XMailer    = ' ';   // sin el encabezado que dice qué versión de PHPMailer usamos
        $m->Timeout    = 15;
        $m->setFrom((string) ($cfg['de'] ?? $cfg['usuario']), (string) ($cfg['de_nombre'] ?? 'ESTOY padel'));
        $m->addAddress($para);
        if ($responderA !== null && $responderA !== '') $m->addReplyTo($responderA);
        $m->isHTML(true);
        $m->Subject = $asunto;
        $m->Body    = $html;
        $m->AltBody = $texto;
        $m->send();
        return true;
    } catch (Throwable $e) {
        error_log('ESTOY padel: no se pudo mandar el email: ' . $e->getMessage());
        return false;
    }
}

/**
 * Email de la cuenta con la marca: título, párrafo y un botón con el link.
 * Devuelve [html, texto]. Todo lo que entra se escapa.
 */
function correoPlantilla(string $titulo, string $parrafo, string $boton, string $url, string $pie): array
{
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $html = '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($titulo) . '</title></head>'
        . '<body style="margin:0;background:#f2f2f4;font-family:Arial,Helvetica,sans-serif;color:#17171a">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f2f2f4;padding:24px 12px"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px;background:#ffffff;border-radius:16px;overflow:hidden">'
        . '<tr><td style="background:#141416;padding:18px 24px;font-size:20px;font-weight:bold;color:#ffffff">ESTOY <span style="color:#c6f432">padel</span></td></tr>'
        . '<tr><td style="padding:26px 24px 8px"><h1 style="margin:0 0 12px;font-size:22px;line-height:1.2">' . $e($titulo) . '</h1>'
        . '<p style="margin:0 0 22px;font-size:16px;line-height:1.5;color:#3a3a40">' . $e($parrafo) . '</p>'
        . '<p style="margin:0 0 22px"><a href="' . $e($url) . '" style="display:inline-block;background:#c6f432;color:#141414;font-weight:bold;font-size:16px;text-decoration:none;padding:13px 22px;border-radius:12px">' . $e($boton) . '</a></p>'
        . '<p style="margin:0 0 8px;font-size:13px;color:#6b6b73">Si el botón no anda, copiá este link:<br><span style="word-break:break-all;color:#3a3a40">' . $e($url) . '</span></p>'
        . '<p style="margin:16px 0 22px;font-size:13px;color:#6b6b73">' . $e($pie) . '</p></td></tr>'
        . '</table></td></tr></table></body></html>';
    $texto = "$titulo\n\n$parrafo\n\n$boton: $url\n\n$pie\n\nESTOY padel";
    return [$html, $texto];
}

/** Adónde llegan los avisos internos de ESTOY padel (altas de clubes): 'avisos' de data/correo.php o, si no está, el buzón que manda. */
function correoAvisos(): string
{
    $c = correoConfig();
    return (string) ($c['avisos'] ?? $c['de'] ?? $c['usuario'] ?? 'info@estoypadel.com.ar');
}

/**
 * Email interno con una lista de datos (etiqueta → valor), sin botón. Devuelve [html, texto]. Todo se escapa.
 * Las filas con valor vacío no se muestran.
 */
function correoDatos(string $titulo, string $intro, array $filas, string $pie = ''): array
{
    $e = fn($v) => nl2br(htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'));
    $filas = array_filter($filas, fn($v) => trim((string) $v) !== '');
    $tr = '';
    foreach ($filas as $k => $v) {
        $tr .= '<tr><td style="padding:8px 10px 8px 0;font-size:14px;color:#6b6b73;vertical-align:top;white-space:nowrap">' . $e($k) . '</td>'
             . '<td style="padding:8px 0;font-size:15px;color:#17171a;font-weight:bold;word-break:break-word">' . $e($v) . '</td></tr>';
    }
    $html = '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($titulo) . '</title></head>'
        . '<body style="margin:0;background:#f2f2f4;font-family:Arial,Helvetica,sans-serif;color:#17171a">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f2f2f4;padding:24px 12px"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:16px;overflow:hidden">'
        . '<tr><td style="background:#141416;padding:18px 24px;font-size:20px;font-weight:bold;color:#ffffff">ESTOY <span style="color:#c6f432">padel</span></td></tr>'
        . '<tr><td style="padding:26px 24px 8px"><h1 style="margin:0 0 12px;font-size:22px;line-height:1.2">' . $e($titulo) . '</h1>'
        . '<p style="margin:0 0 16px;font-size:16px;line-height:1.5;color:#3a3a40">' . $e($intro) . '</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #e6e6ea;margin:0 0 16px">' . $tr . '</table>'
        . ($pie !== '' ? '<p style="margin:0 0 22px;font-size:13px;color:#6b6b73">' . $e($pie) . '</p>' : '')
        . '</td></tr></table></td></tr></table></body></html>';
    $texto = "$titulo\n\n$intro\n\n";
    foreach ($filas as $k => $v) $texto .= "$k: $v\n";
    return [$html, $texto . ($pie !== '' ? "\n$pie\n" : '') . "\nESTOY padel"];
}
