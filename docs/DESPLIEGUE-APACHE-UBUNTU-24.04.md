# Despliegue: Apache en Ubuntu 24.04 + PHP 8.4

Fuente de verdad del runtime Docker equivalente: `Dockerfile` (Stage 3).

## 1. Requisitos del servidor

- Ubuntu 24.04, Apache 2.4, PHP **8.4** (`composer.json` exige `^8.4`; el PHP
  por defecto de Noble es 8.3, usar PPA `ondrej/php` como hace
  `deploy/deploy-ubuntu-24.04.sh`).
- Extensiones: `mbstring xml curl zip gd intl bcmath pgsql exif opcache`
  + `libapache2-mod-php8.4` (o `php8.4-fpm`, ver alternativa en el vhost).
- Módulos Apache: `rewrite headers`.
- Node 20 + `npm run build` (genera `public/build`, ignorado por git).
- Acceso saliente al Postgres externo (Render, `DB_SSLMODE=require` por defecto).

## 2. Instalación

```bash
sudo bash deploy/deploy-ubuntu-24.04.sh /var/www/cultura-turismo main
```

Con front (Vite/React, mismo dominio `https://turismo.sogamoso.org`):

```bash
sudo FRONT_REPO=https://github.com/<org>/<front>.git FRONT_BRANCH=main \
  bash deploy/deploy-ubuntu-24.04.sh /var/www/cultura-turismo main
```

Sin `FRONT_REPO` se despliega solo el back (`/api` + welcome en `/`).
Con `FRONT_REPO` se clona/actualiza el front, se corre su `npm run build`
(base `/` por defecto) y se copia `dist/` al `public/` del back:
`/` y las rutas SPA (`/activar-cuenta`, `/restablecer-password`, …)
las sirve el `index.html` del front; `/api/*`, `/storage/*`, `/build/*`
y `/up` siguen yendo a Laravel (ver `public/.htaccess`). El front debe
llamar al API por rutas relativas (`/api/...`, mismo origen, sin CORS).

El script instala dependencias, Composer, clona/actualiza el código,
copia `deploy/php/99-cultura-turismo.ini`, instala vendors, genera el build,
ajusta permisos, corre migraciones, publica el vhost y recarga Apache.

## 3. Variables `.env` (producción)

Copiar desde `.env.example` (sin secretos) y definir:

| Clave | Valor prod |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL` | URL pública del API (ej. `https://turismo.sogamoso.org`) |
| `APP_KEY`, `JWT_SECRET` | Generar/rotar una vez; no regenerar `APP_KEY` a ciegas |
| `DB_*` | Postgres prod (host/puerto/bd/usuario/clave, `DB_SSLMODE=require`) |
| `FOTOS_DRIVER`, `CLIENT_*`, `REFRESH_TOKEN`, `ID_CARPETA_*` | Credenciales Drive reales |
| `MAIL_*` | SMTP real + remitente |
| `FRONTEND_URL` (+ paths) | Origen del front para activación/reset |

## 4. Puntos que NO hace Laravel solo

- Migraciones del repo = tablas stock (`users/cache/jobs/tokens`); el dominio
  vive en el esquema externo `culturayturismo` y **no** lo crean.
- `storage/app/private/archivos` (gestor, 2 GB por archivo) y fotos locales:
  respaldar/restaurar fuera del deploy.
- `QUEUE_CONNECTION/CACHE/SESSION=database`: el deploy instala y habilita
  `cultura-turismo-queue.service` (`queue:work database`) + `/etc/cron.d/cultura-turismo`
  (`schedule:run` cada minuto). Verificar con `systemctl status cultura-turismo-queue`.
- HTTPS con certbot tras validar el vhost en puerto 80.

## 5. Verificación

```bash
apache2ctl configtest
php -v            # 8.4.x
php -m | grep -Ei 'pgsql|gd|intl|bcmath|zip|exif|opcache'
curl -I http://localhost/api/prestadores-turisticos
curl -s http://localhost/ | head -c 200                    # index.html del front (o welcome si no hay front)
curl -s http://localhost/activar-cuenta | head -c 200      # mismo index.html del front (fallback SPA)
curl -I http://localhost/up                               # 200 del back (no lo captura el fallback)
php artisan migrate --force --pretend
ls -la public/build storage/app/public public/assets public/index.html
tail -f storage/logs/laravel.log /var/log/apache2/cultura-turismo-error.log
```

## 6. Problemas típicos

- `404` en `/api/*`: falta `AllowOverride All` / `mod_rewrite` o
  `DocumentRoot` no apunta a `.../public`.
- Ruta del front (`/activar-cuenta`) devuelve 404 de Laravel: no se copió
  `dist/` a `public/` (revisa `FRONT_REPO`) o falta `AllowOverride All`.
- `401` inesperado en gestor lectura: `GET /archivos`, `GET /carpetas` y
  `GET .../descargar` son públicos; el resto exige `auth.jwt`.
- `413 / Uploaded file failed`: `php.ini` productivo no aplicado
  (`99-cultura-turismo.ini`) o `LimitRequestBody/Timeout` del vhost.
- `could not find driver pgsql`: falta `php8.4-pgsql`.
- `Vite manifest not found`: no se corrió `npm run build`.
- `Permission denied storage`: `chown www-data:www-data + chmod 775`
  en `storage bootstrap/cache`.
