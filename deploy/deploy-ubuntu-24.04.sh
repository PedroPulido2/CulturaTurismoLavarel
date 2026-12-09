#!/usr/bin/env bash
# Despliegue en Ubuntu 24.04 + Apache + PHP 8.4 (bare metal).
# Uso: sudo bash deploy/deploy-ubuntu-24.04.sh [/var/www/cultura-turismo] [rama]
# Idempotente en lo esencial; revisa docs/DESPLIEGUE-APACHE-UBUNTU-24.04.md antes.
set -euo pipefail

APP_DIR="${1:-/var/www/cultura-turismo}"
BRANCH="${2:-main}"

export DEBIAN_FRONTEND=noninteractive

echo "==> 1/8 Repositorios PHP 8.4 y Node 22"
apt-get update
apt-get install -y --no-install-recommends software-properties-common curl ca-certificates lsb-release
add-apt-repository -y ppa:ondrej/php
curl -fsSL https://deb.nodesource.com/setup_22.x | bash -

echo "==> 2/8 Apache + PHP 8.4 + extensiones Laravel 12/pgsql"
apt-get update
apt-get install -y --no-install-recommends \
  apache2 \
  php8.4 php8.4-cli php8.4-common php8.4-mbstring php8.4-xml php8.4-curl \
  php8.4-zip php8.4-gd php8.4-intl php8.4-bcmath php8.4-pgsql php8.4-exif php8.4-opcache \
  libapache2-mod-php8.4 \
  git unzip nodejs
a2enmod rewrite headers proxy proxy_http

echo "==> 3/8 Composer"
if ! command -v composer >/dev/null 2>&1; then
  EXPECTED_SHA="$(curl -fsSL https://composer.github.io/installer.sig)"
  php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
  ACTUAL_SHA="$(php -r "echo hash_file('sha384', 'composer-setup.php');")"
  [ "$EXPECTED_SHA" = "$ACTUAL_SHA" ] || { echo "Composer checksum invalido"; exit 1; }
  php composer-setup.php --install-dir=/usr/local/bin --filename=composer
  rm composer-setup.php
fi

echo "==> 4/8 Codigo en $APP_DIR ($BRANCH)"
mkdir -p "$APP_DIR"
if [ -d "$APP_DIR/.git" ]; then
  git -C "$APP_DIR" fetch origin
  git -C "$APP_DIR" checkout "$BRANCH"
  git -C "$APP_DIR" pull --ff-only origin "$BRANCH"
else
  echo "Clona el repo en $APP_DIR y vuelve a correr (o ajusta la ruta). Rama: $BRANCH"
  exit 1
fi
cd "$APP_DIR"

echo "==> 5/8 .env y php.ini de produccion"
[ -f .env ] || cp .env.example .env
echo "Edita .env (APP_KEY, JWT_SECRET, DB_*, MAIL_*, FRONTEND_URL, Drive) antes de seguir."
cp deploy/php/99-cultura-turismo.ini /etc/php/8.4/apache2/conf.d/99-cultura-turismo.ini
cp deploy/php/99-cultura-turismo.ini /etc/php/8.4/cli/conf.d/99-cultura-turismo.ini

echo "==> 6/8 Dependencias + build"
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
php artisan key:generate --force --no-interaction || true
npm install --ignore-scripts
npm run build
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
php artisan storage:link || true

echo "==> 7/8 Migraciones stock + cache"
php artisan migrate --force
php artisan optimize
php artisan queue:restart || true

echo "==> 8/8 Apache vhost"
cp deploy/apache/cultura-turismo.conf /etc/apache2/sites-available/cultura-turismo.conf
echo "Ajusta ServerName/DocumentRoot en /etc/apache2/sites-available/cultura-turismo.conf si tu ruta difiere de $APP_DIR."
a2ensite cultura-turismo
a2dissite 000-default || true
apache2ctl configtest
systemctl reload apache2

echo "==> 9/9 Queue worker + scheduler"
sed "s#__APP_DIR__#$APP_DIR#g" deploy/systemd/cultura-turismo-queue.service > /etc/systemd/system/cultura-turismo-queue.service
sed "s#__APP_DIR__#$APP_DIR#g" deploy/cron/cultura-turismo > /etc/cron.d/cultura-turismo
chmod 644 /etc/cron.d/cultura-turismo
systemctl daemon-reload
systemctl enable --now cultura-turismo-queue

echo "==> 10/10 Front Next.js (mismo dominio, reverse proxy a :3000)"
if [ -z "${FRONT_REPO:-}" ]; then
  echo "FRONT_REPO vacío: se omite el front (solo back + /api). '/' muestra la vista welcome hasta desplegar el front."
else
  FRONT_BRANCH="${FRONT_BRANCH:-main}"
  FRONT_SRC="${FRONT_SRC:-${APP_DIR}-front}"
  if [ -d "$FRONT_SRC/.git" ]; then
    git -C "$FRONT_SRC" fetch origin
    git -C "$FRONT_SRC" checkout "$FRONT_BRANCH"
    git -C "$FRONT_SRC" pull --ff-only origin "$FRONT_BRANCH"
  else
    git clone --branch "$FRONT_BRANCH" "$FRONT_REPO" "$FRONT_SRC"
  fi
  cd "$FRONT_SRC"
  if [ -f package-lock.json ]; then npm ci --ignore-scripts; else npm install --ignore-scripts; fi
  # NEXT_PUBLIC_API_URL es build-time: /api = mismo origen, sin CORS.
  # Si cambia, hay que reconstruir el front.
  NEXT_PUBLIC_API_URL=/api npm run build
  # Layout output:standalone: el server corre desde .next/standalone con
  # public/ y .next/static copiados dentro (igual que el Dockerfile).
  mkdir -p .next/standalone/public .next/standalone/.next
  cp -r public/. .next/standalone/public/ 2>/dev/null || true
  cp -r .next/static/. .next/standalone/.next/static/ 2>/dev/null || true
  chown -R www-data:www-data "$FRONT_SRC"
  sed "s#__FRONT_SRC__#$FRONT_SRC#g" "$APP_DIR/deploy/systemd/cultura-turismo-front.service" > /etc/systemd/system/cultura-turismo-front.service
  systemctl daemon-reload
  systemctl enable cultura-turismo-front
  systemctl restart cultura-turismo-front
  cd "$APP_DIR"
fi

echo "Listo. Verifica con: curl -I http://localhost/api/prestadores-turisticos y docs/DESPLIEGUE-APACHE-UBUNTU-24.04.md"
