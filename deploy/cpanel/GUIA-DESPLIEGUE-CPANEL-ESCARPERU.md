# ESCALL Control — Guía de Despliegue Productivo en cPanel (`escarperu` · PHP 8.2.36)

> **Regla de oro:** No cambiar la versión global de PHP del hosting, no ejecutar migraciones/seeders/escrituras sobre `escarperu_production` y no modificar `Escall-Production`.

---

## 1. Entorno real del hosting cPanel (`escarperu`)

- **PHP web y CLI:** `8.2.36` (Laravel 12 compatible)
- **Composer:** `2.10.3`
- **Node.js / NPM:** `22.23.5` / `10.9.9` en `/opt/alt/alt-nodejs22/root/usr/bin`
- **Backend (fuera del DocumentRoot):** `/home/escarperu/apps/escall-control/backend`
- **Frontend (fuera del DocumentRoot):** `/home/escarperu/apps/escall-control/frontend`
- **Subdominio HTTPS único:** `https://control.escallperu.com`
- **DocumentRoot público:** `/home/escarperu/public_html/control.escallperu.com`
  - Raíz (`/`) → archivos compilados de React (`dist/`)
  - `/api/*` → Laravel mediante `api-index.php` y `.htaccess` (código Laravel fuera de `public_html`)

### Extensiones PHP requeridas (verificar con `composer check-platform-reqs --lock --no-dev`)
`ctype`, `curl`, `dom`, `fileinfo`, `filter`, `gd`, `hash`, `libxml`, `mbstring`, `openssl`, `pcre`, `pdo_mysql`, `session`, `tokenizer`, `xml`, `xmlwriter`, `zip`, `zlib`.

> En cPanel (**Select PHP Version / MultiPHP**), verificar especialmente que **`gd`** y **`zip`** estén habilitadas (requeridas por `phpoffice/phpword 1.4.0`).

---

## 2. Permisos SQL mínimos (`escarperu_production`)

1. Crear base administrativa independiente `escarperu_control` (`utf8mb4_unicode_ci`) y usuario `escarperu_ctrl_usr`.
2. Crear usuario dedicado de solo lectura `escarperu_ctrl_ro` y ejecutar [mysql_production_readonly_grants.sql](./mysql_production_readonly_grants.sql) para conceder únicamente `GRANT SELECT` sobre las 11 tablas/vistas necesarias de `escarperu_production`.

---

## 3. Comandos exactos por SSH (instalación limpia)

### Paso A — Backend Laravel 12 (PHP 8.2.36)
```bash
mkdir -p /home/escarperu/apps/escall-control
cd /home/escarperu/apps/escall-control
git clone -b feature/php82-cpanel-compatibility https://github.com/ilustroc/escall-control-backend.git backend
cd /home/escarperu/apps/escall-control/backend

php -v
composer check-platform-reqs --lock --no-dev
composer install --no-dev --optimize-autoloader --no-interaction

cp .env.example .env
chmod 600 .env
# Editar .env con credenciales de escarperu_control y escarperu_ctrl_ro (sin tocar escarperu_production)

php artisan key:generate --force
php artisan migrate --force
php artisan db:seed --force
php artisan escall:create-admin
php artisan config:cache
php artisan route:cache
chmod -R 775 storage bootstrap/cache
```

### Paso B — Frontend React y publicación en DocumentRoot
```bash
export PATH="/opt/alt/alt-nodejs22/root/usr/bin:$PATH"
cd /home/escarperu/apps/escall-control
git clone -b feature/ihm-fullstack-integration https://github.com/ilustroc/escall-control-frontend.git frontend
cd /home/escarperu/apps/escall-control/frontend

cat << 'EOF' > .env.production.local
VITE_APP_DATA_MODE=api
VITE_API_BASE_URL=/api
EOF

npm ci
npm run build

# Publicar únicamente artefactos públicos en DocumentRoot (nunca .env, vendor, storage, .git ni evidencias)
mkdir -p /home/escarperu/public_html/control.escallperu.com
cp -R dist/* /home/escarperu/public_html/control.escallperu.com/
cp deploy/cpanel/.htaccess /home/escarperu/public_html/control.escallperu.com/.htaccess
cp /home/escarperu/apps/escall-control/backend/deploy/cpanel/public_html_api_index.php /home/escarperu/public_html/control.escallperu.com/api-index.php
```

### Nota sobre CPNGINX + Apache
- El archivo `.htaccess` utiliza reglas estándar `mod_rewrite` + `mod_headers` compatibles con Apache detrás de **CPNGINX** (reverse proxy estático).
- Si CPNGINX intercepta rutas `/api/*` antes de llegar a Apache, desactivar *Static File Cache* para `/api` o confirmar que las peticiones dinámicas sin archivo físico en disco se reenvían a Apache (`proxy_pass`).

---

## 4. Verificación post-despliegue
```bash
curl -sS https://control.escallperu.com/api/health
# Confirmar: "status":"ok", "databaseGuard":true, "dataSource":"production_readonly", "syncSchedulerEnabled":false

# Confirmar que no se exponen archivos privados (deben responder 403 o 404):
curl -I https://control.escallperu.com/.env
curl -I https://control.escallperu.com/.git/HEAD
curl -I https://control.escallperu.com/evidencias/
```


---

## 5. Importación física ETL desde `escarperu_production` hacia `escarperu_control`

Una vez ejecutadas las migraciones (incluyendo `2026_12_07_000005_create_production_etl_tables`), ejecutar por SSH:

```bash
cd /home/escarperu/apps/escall-control/backend

# 1. Aplicar migración de tablas ETL (solo sobre escarperu_control)
php artisan migrate --force

# 2. Simulación sin escrituras (verifica DATABASE(), CURRENT_USER(), homologación y paridad)
php artisan escall:import-production --dry-run

# 3. Importación física por etapas (idempotente y reanudable con cursores)
php artisan escall:import-production --only=clients --batch=1000
php artisan escall:import-production --only=interactions --batch=1000

# O importación integral en una sola ejecución:
# php artisan escall:import-production --only=all --batch=1000
```

> **Importante:** Mantener en `.env` `ESCALL_SYNC_SCHEDULER_ENABLED=false`, `ESCALL_ALLOW_OPERATIONAL_WRITES=false` y `ESCALL_ALLOW_EXTERNAL_PII_TRANSFER=false` incluso al operar con `ESCALL_DATA_SOURCE=local` sobre los datos ya importados en `escarperu_control`.
