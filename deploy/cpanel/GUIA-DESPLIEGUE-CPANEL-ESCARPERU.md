# ESCALL Control — Guía de Despliegue Productivo en cPanel (`escarperu`)

> **Regla de oro:** No ejecutar migraciones, seeders ni escrituras sobre `escarperu_production`. `Escall-Production` continúa siendo el único responsable de la ingesta SP de gestiones y llamadas.

---

## 1. Arquitectura en subdominio HTTPS único

- **Usuario cPanel:** `escarperu`
- **Subdominio HTTPS:** `https://control.escallperu.com` (o el subdominio corporativo asignado con AutoSSL/Let's Encrypt)
- **DocumentRoot (único directorio público):** `/home/escarperu/control.escallperu.com/`
  - Contiene **exclusivamente** el contenido compilado de `dist/` de React, `.htaccess` y `api-index.php`.
  - **Nunca** subir `.env`, `vendor/`, `storage/`, `.git/` ni `evidencias/` al DocumentRoot.
- **Código fuente Laravel (fuera del DocumentRoot):** `/home/escarperu/escall-control-backend/`

---

## 2. Bases de datos y permisos SQL mínimos

1. Crear base independiente `escarperu_control` (`utf8mb4_unicode_ci`) y usuario dedicado `escarperu_ctrl_usr` con permisos sobre `escarperu_control` únicamente.
2. Crear usuario dedicado de **solo lectura** `escarperu_ctrl_ro` y ejecutar [mysql_production_readonly_grants.sql](./mysql_production_readonly_grants.sql) para otorgar `GRANT SELECT` exclusivamente sobre:
   - `carteras`, `cartera_aliases`
   - `asignacion_versiones`, `asignaciones`
   - `gestiones_sp`, `vw_gestiones_homologadas`
   - `tipificaciones`, `tipificaciones_homologaciones`
   - `llamadas_intentos`
   - `sp_ingesta_runs`, `sp_ingesta_cursors`

---

## 3. Variables de entorno requeridas

### Backend (`/home/escarperu/escall-control-backend/.env`, permisos `600`)
Ver plantilla completa sin credenciales en `.env.example`:
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://control.escallperu.com`, `FRONTEND_URL=https://control.escallperu.com`
- `ESCALL_DATA_SOURCE=production_readonly`
- `ESCALL_SYNC_SCHEDULER_ENABLED=false` (evita duplicar sincronización SP)
- `ESCALL_ALLOW_OPERATIONAL_WRITES=false` (bloquea importaciones/conciliaciones sobre datos operativos)
- `ESCALL_ALLOW_EXTERNAL_PII_TRANSFER=false` (bloquea envío de PII/datos financieros reales a iLovePDF/Brevo hasta autorización expresa)
- `DB_DATABASE=escarperu_control`, `DB_USERNAME=escarperu_ctrl_usr`, `DB_PASSWORD=<clave_control>`
- `DB_PROD_RO_DATABASE=escarperu_production`, `DB_PROD_RO_USERNAME=escarperu_ctrl_ro`, `DB_PROD_RO_PASSWORD=<clave_ro>`
- `ESCALL_ALLOWED_DATABASES=escarperu_control`
- `ESCALL_BLOCKED_DATABASES=escarperu_production,escarperu_software,ESCALL`

### Frontend (compilación previa al despliegue)
```env
VITE_APP_DATA_MODE=api
VITE_API_BASE_URL=/api
```

---

## 4. Pasos de instalación (manuales, sin despliegue automático)

1. **Backend:**
   ```bash
   cd /home/escarperu/escall-control-backend
   composer install --no-dev --optimize-autoloader --no-interaction
   php artisan key:generate --force
   php artisan migrate --force
   php artisan db:seed --force
   php artisan escall:create-admin
   php artisan config:cache
   php artisan route:cache
   chmod -R 775 storage bootstrap/cache
   ```
   > En `APP_ENV=production`, `db:seed` solo siembra `RoleSeeder` y `ContactCatalogSeeder` (sin cuentas ni contraseñas compartidas). El primer administrador se crea interactivamente con `php artisan escall:create-admin`.
2. **Front Controller `/api`:**
   - Copiar `deploy/cpanel/public_html_api_index.php` a `/home/escarperu/control.escallperu.com/api-index.php`.
3. **Frontend:**
   - Compilar `npm ci && npm run build` y subir el contenido de `dist/` + `deploy/cpanel/.htaccess` a `/home/escarperu/control.escallperu.com/`.
4. **Verificación post-despliegue:**
   - `GET https://control.escallperu.com/api/health` → `status: ok`, `databaseGuard: true`, `dataSource: production_readonly`, `syncSchedulerEnabled: false`.
   - Comprobar que `/.env`, `/.git/HEAD`, `/evidencias/` devuelven `403/404`.

---

## 5. Relaciones no disponibles en `escarperu_production` (documentadas sin inventar)

- **Asignación por asesor (`advisor_id`):** La tabla real `escarperu_production.asignaciones` no incluye asignación individual por asesor. Por seguridad, en modo `production_readonly` el rol **Asesor** queda bloqueado (`HTTP 403`) hasta incorporar una tabla de asignación oficial autorizada.
- **Tabla independiente de pagos:** `escarperu_production` no dispone de tabla `pagos`; se expone `estado_pago` en `asignaciones` y promesas (`fecha_pago`, `monto_pago`) derivadas de `gestiones_sp`.
- **Catálogo independiente de teléfonos:** Los teléfonos mostrados en la Ficha 360° se agregan de forma transparente desde `gestiones_sp.telefono` y `llamadas_intentos.telefono`.
