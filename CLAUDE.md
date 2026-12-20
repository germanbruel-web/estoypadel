# CLAUDE.md — Padel Disponible

## Stack y entorno
- **Backend**: PHP 8.2+ con PDO (SQLite por defecto; MySQL como alternativa).
- **Frontend**: HTML5 semántico, CSS propio (`app.css`, `partidos.css`, `<style>` de `index.php`) + `tw.css` (Tailwind fijo, solo en `index.php`), JavaScript vanilla (`fetch`). Sin CDN de Tailwind ni DaisyUI: pesaban ~230 KB y frenaban el celular.
- **Entorno local**: XAMPP Apache en `http://localhost/padel-disponible/` (opcionalmente expuesto con Cloudflare Tunnel; ver `config.php`).
- **Producción**: Hostinger (`estoypadel.com.ar`). Sin build step. Auto-deploy desde GitHub (`germanbruel-web/estoypadel`, rama `main`): **cada push a `main` publica en producción al instante**. Probar en local antes de pushear. `data/` y `uploads/` viven solo en el servidor y el deploy no los toca.
- **Base de datos**: `data/padel.sqlite` creado automáticamente al primer acceso. El esquema y las migraciones viven en `db.php`.
- **Marca visible**: "ESTOY padel" (el proyecto/carpeta se llama padel-disponible).

## Arquitectura de archivos
```
padel-disponible/
├── CLAUDE.md
├── .htaccess          # Links cortos: /p/<id>-... → partido.php, /club/<slug> → club.php, /cuenta[/v|e|r/<token>] → cuenta.php · bloquea .md y archivos/carpetas con punto
├── config.php         # Constantes globales; la mayoría se lee de la tabla `ajustes` (editable en admin)
├── db.php             # Conexión PDO + creación/migración de esquema (disponibilidades, partidos, clubes, ciudades, banners, estadísticas…)
├── lib-partidos.php   # Lógica compartida: partidos que buscan jugador, clubes, ciudades, roles, cifrado de accesos
├── lib-cuenta.php     # Cuentas opcionales de jugadores: sesión (cookie pd_cuenta), links por email, límites, CSRF
├── lib-correo.php     # Envío de emails por SMTP (PHPMailer en lib/phpmailer/); sin data/correo.php, en local los guarda en data/correo-log/
├── cuenta.php         # Crear cuenta, entrar (contraseña o link mágico), olvidé mi contraseña, Mi cuenta
├── correo.ejemplo.php # Modelo de data/correo.php (sin datos reales)
├── backup.php         # Copia diaria de la base (solo consola/cron): data/backups/, últimos 14 días
├── demo-rellenar.php  # Rellena las ciudades demo con avisos y partidos de ejemplo para hoy y mañana (solo consola/cron, cada 48 h)
├── lib/               # Terceros, sin composer (.htaccess deny all): phpmailer/ = PHPMailer 6.12.0 (ver LEEME.txt con los sha256)
├── api.php            # API JSON: GET lista / POST action=create|delete|partido_*
├── index.php          # Tablero principal mobile-first (jugadores disponibles + formulario)
├── elegir-ciudad.php  # "¿Dónde jugás?" — incluido por index.php, no se abre directo
├── onboarding.php     # Bienvenida de 3 pantallas (incluido por index.php)
├── partido.php        # Página de un partido (?id=N | /p/N-...) y alta (?nuevo=1, solo clubes)
├── club.php           # Página pública de un club (/club/<slug>)
├── clubes.php         # Login/panel de clubes ("Me falta gente")
├── alta-club.php      # Formulario de alta para clubes sin usuario: manda los datos por email a ESTOY padel (no guarda nada)
├── como-funciona.php  # Ayuda para jugadores y clubes (pestaña "Ayuda", menú ☰ y "¿Cómo funciona?" del tablero)
├── admin.php          # Panel admin: ajustes, logo, banners, ciudades, clubes, moderación
├── seed.php           # Datos de ejemplo (solo localhost)
├── app.css, partidos.css, tw.css, img/, *.png, og-*.jpg|png
├── robots.txt, llms.txt, sitemap.php  # Buscadores e IA (/sitemap.xml → sitemap.php vía .htaccess)
├── data/              # .htaccess deny all · padel.sqlite · accesos.key (llave AES) · correo.php (buzón SMTP) · backups/ — fuera de git
├── uploads/           # Imágenes subidas desde admin; .htaccess bloquea ejecutar scripts — fuera de git
└── RESPALDO/          # Copias viejas, backups de base y zips de subida; .htaccess deny all — fuera de git
```

## REGLA DE ORO — Human in the loop al publicar (commit / push / deploy)
**Nunca publicar nada sin confirmación explícita de German en ese mismo momento.** Push a `main` = producción.
Antes de cualquier `git commit`, `git push` o deploy a Hostinger, SIEMPRE:
1. Explicar en breve qué se hizo (qué cambió y en qué archivos).
2. Preguntar si ya lo probó en local (`http://localhost/padel-disponible/`) o si quiere que lo pruebe yo.
3. Preguntar si quiere publicarlo, y esperar un "sí" claro.
Una aprobación vale para ese cambio solo: el siguiente se vuelve a preguntar.

## Reglas de seguridad — SIEMPRE
- Usar **prepared statements** en todas las consultas PDO; nunca interpolar input en SQL.
- Escapar toda salida HTML con `htmlspecialchars($val, ENT_QUOTES, 'UTF-8')`.
- Escapar datos en JS con `json_encode` o doble escape antes de insertar en el DOM.
- Nunca devolver `pin_baja` en respuestas GET/lista de la API.
- Mantener `/data/.htaccess` y `/RESPALDO/.htaccess` con `Require all denied` (Apache 2.4).
- No dejar copias (`*-backup.php`, `.sqlite`, `.zip`, scripts de diagnóstico) sueltas en la raíz: van a `RESPALDO/`.
- Nunca subir `data/`, `uploads/` ni `RESPALDO/` al repo.
- Limpiar y validar WhatsApp: solo dígitos, longitud 10–15.
- Honeypot anti-spam: campo `website` debe llegar vacío en POST.
- PIN de baja: mínimo 4 caracteres, almacenar con `password_hash`.
- Cuentas: nunca devolver el email de un usuario en respuestas públicas (API, tablero, partidos). Respuestas iguales exista o no la cuenta ("Si el email está registrado…"). De sesiones y links solo se guarda el hash del token.
- `data/correo.php` (contraseña del buzón) vive solo en el servidor: nunca al repo ni al chat.

## Reglas de trabajo
- Proponer plan breve antes de cambios amplios (> 2 archivos o lógica core).
- Verificar sintaxis PHP tras cada cambio: `php -l <archivo>`.
- Probar flujo HTTP/JSON con curl o Postman tras modificar `api.php`.
- Pedir confirmación antes de **borrar** archivos o modificar `config.php` y `db.php`.
- Mantener el bundle liviano: sin npm, sin frameworks JS, sin composer salvo necesidad real.
- Git: repo propio en esta carpeta (rama `main`). Commits atómicos con mensaje descriptivo; usar git en vez de copias `-backup`.
- Push a `main` = deploy a producción: ver **REGLA DE ORO** arriba.

## Convenciones de código
- PHP: tipos estrictos (`declare(strict_types=1)`), `camelCase` variables, `snake_case` columnas BD.
- JS: `const`/`let`, arrow functions, sin `var`.
- CSS: clases propias en el CSS del proyecto. Si se agregan clases de Tailwind en `index.php`/`onboarding.php`, regenerar `tw.css`:
  1. Bajar el CLI standalone oficial v3.4.17 (`tailwindcss-windows-x64.exe` de github.com/tailwindlabs/tailwindcss/releases) fuera del proyecto y verificar su sha256.
  2. Config con `content: ["index.php", "onboarding.php"]`, entrada `@tailwind base; @tailwind components; @tailwind utilities;`, salida `--minify`.
  3. Reemplazar la parte de Tailwind en `tw.css` conservando el encabezado y, al final, el spinner `.loading` y las bases `:where(.hero)`/`:where(.card)`. Subir `?v=` en el `<link>`.
  - `tw.css` va **último** en el `<head>` (como lo inyectaba el CDN): no moverlo sin comparar estilos.
- Fechas: siempre UTC internamente; mostrar en zona local del browser.
- IDs de API: enteros autoincrement; nunca exponer rutas de disco.

## Reglas de producto (decididas por German)
- **Partidos de club = hora fija.** Un partido publicado por un club ya está armado: quien se suma va a esa hora. No hay opción "Otra hora" en `partido.php` y `partidoSumarme()` (lib-partidos.php) ignora cualquier `hora` que llegue (`hora_propuesta` siempre NULL; la columna queda solo por datos viejos). No volver a agregar propuesta de horario.
- **Contactar jugadores** (`handleContact` en api.php): límite diario de jugadores distintos (`LIMITE_CONTACTOS`, editable en admin; 10 por defecto), contado por celular, por dispositivo y por conexión (el triple). Repetir el mismo jugador el mismo día no suma. Clubes con acceso especial tienen su propio límite.
- **Celular**: encabezado = logo + menú ☰ (`menuMovilHtml`); barra de abajo solo íconos con "Quiero jugar" como pelota verde lima (`tabbarHtml`).
- **Jugadores disponibles sin nadie**: tarjetas skeleton, sin texto; con filtros, solo "Quitar filtros".
- **Logos de abajo**: se titulan "Empresas adheridas" (no "Auspician").
- **Confirmación de jugadores en partidos de club** (`postulaciones.estado`: pendiente · confirmado · descartado · sin_lugar · liberado):
  - Un jugador puede estar esperando en hasta `SOLAPADOS_MAX` (3) partidos que se pisan (mismo día, menos de `DURACION_PARTIDO_MIN` entre inicios). Si ya lo confirmaron en uno, no se puede sumar a otro a esa hora.
  - Cuando un club lo confirma, el sistema lo baja solo de los otros (`liberado`, con `liberado_por`). Si el club deshace, vuelve a esperar en los que sigan abiertos.
  - El botón **Confirmar** del panel marca al jugador y abre WhatsApp con el mensaje listo (`partidoConfirmar`).
  - Nivel: no se limita quién se suma; el panel le muestra al club señales (nivel comparado con el partido, veces que ya lo confirmaron, en cuántos otros está anotado a esa hora).
  - Al confirmar a todos los que faltan (una pareja = 2), el partido se cierra solo y los que esperaban quedan `sin_lugar` ("Esta vez no quedaste"). El historial de confirmaciones vive en `confirmaciones` (huella del WhatsApp, sin el número).

- **Cuentas de jugadores (opcionales).** Jugar sin cuenta sigue funcionando igual. La cuenta guarda email, nombre, WhatsApp (sin verificar), categoría y lado, y los copia a `pd_yo` (el perfil del celular) con `cuentaPerfilJs()`. Se entra con contraseña o con link mágico; el email se confirma con un link. Interruptor `cuentas_activas` en admin (apagado: solo el admin usa /cuenta). Sin verificación de WhatsApp ni tilde de nivel por cuenta. Etapas siguientes: formularios que se completan solos y "Mis avisos/partidos" desde cualquier dispositivo; foto de perfil.

## Extensibilidad prevista
- Agregar club o ciudad: desde `admin.php` (tablas `clubes`, `club_accesos`, `ciudades`).
- Agregar categoría: editar `$categorias` en `config.php`.
- Textos, horarios y límites: desde `admin.php` (tabla `ajustes`); los valores por defecto están en `config.php`.
- Cambiar a MySQL: `DB_DRIVER` y bloque MySQL en `config.php`.
