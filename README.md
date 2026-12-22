# ESTOY padel

Web para completar partidos de pádel: une a los clubes que tienen un partido armado y les falta gente con los jugadores que quieren jugar hoy o mañana. El contacto es directo por WhatsApp. No es un sistema de reserva de canchas.

**Sitio:** [estoypadel.com.ar](https://estoypadel.com.ar/)

## Qué hace

- **Jugadores:** eligen su ciudad y avisan que están disponibles, con categoría, lado de la cancha y horario. El aviso vence solo. No hace falta tener cuenta; la cuenta es opcional.
- **Clubes:** entran con un acceso que les da el administrador, publican los partidos a los que les falta gente y confirman a quienes se suman. Cada partido tiene un link corto para compartir.
- **Administración:** ciudades, clubes, banners, textos, límites y moderación desde un panel.

## Tecnología

- PHP 8.2+ con PDO y SQLite
- HTML, CSS y JavaScript sin frameworks
- Sin npm, sin composer y sin paso de build
- Emails por SMTP con PHPMailer (incluido en `lib/phpmailer/`)

## Instalación local

Hace falta Apache con `mod_rewrite` y PHP 8.2+ con las extensiones `pdo_sqlite`, `mbstring`, `openssl` y `gd`. Con XAMPP:

1. Clonar el repo dentro de `htdocs`:

   ```
   git clone https://github.com/germanbruel-web/estoypadel.git padel-disponible
   ```

2. Abrir `http://localhost/padel-disponible/`. La base `data/padel.sqlite` se crea sola en la primera visita.
3. Abrir `http://localhost/padel-disponible/admin.php` y crear la contraseña del panel.
4. Opcional: abrir `http://localhost/padel-disponible/seed.php` para cargar avisos de ejemplo (solo funciona en localhost).

**Emails:** en local no hace falta configurar nada, se guardan en `data/correo-log/`. Para mandarlos de verdad, copiar `correo.ejemplo.php` como `data/correo.php` y completar los datos del buzón.

## Archivos principales

| Archivo | Para qué sirve |
| --- | --- |
| `index.php` | Tablero de jugadores disponibles |
| `partido.php` | Página y alta de un partido |
| `club.php` | Página pública de un club |
| `clubes.php` | Panel de los clubes |
| `cuenta.php` | Cuentas opcionales de jugadores |
| `admin.php` | Panel de administración |
| `api.php` | API JSON |
| `config.php` | Valores por defecto (la mayoría se cambia desde el panel) |
| `db.php` | Conexión, esquema y migraciones |
| `lib-*.php` | Lógica compartida: partidos, cuentas y correo |

El detalle completo, las reglas de producto y las convenciones de código están en [CLAUDE.md](CLAUDE.md).

## Publicación

**Cada push a `main` se publica al instante en producción** (Hostinger). Probar siempre en local antes de pushear.

`data/` (base, claves y configuración del correo) y `uploads/` (imágenes) viven solo en el servidor: no están en el repo y el deploy no los toca.

Tareas programadas en el servidor, por cron:

- `backup.php`: copia diaria de la base; guarda las últimas 14.
- `demo-rellenar.php`: cada 48 horas, renueva los datos de ejemplo de las ciudades demo.
