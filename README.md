# ESCALL Control — Backend API (Laravel 13)

API REST corporativa de **ESCALL Control** construida sobre **Laravel 13**, **Laravel Sanctum**, **MySQL/MariaDB** y **PHPWord**, con soporte para autenticación por roles, Ficha 360° de clientes, alertas operativas, notificaciones persistentes, gestión documental Word y adaptador preparado para **iLovePDF API**.

## Requisitos
- PHP 8.3+ (verificado con PHP 8.5.0)
- Composer 2.8+
- MySQL 8.0+ o MariaDB 10.6+ (`utf8mb4` / `utf8mb4_unicode_ci`, zona horaria `America/Lima`)

## Instalación local reproducible
```bash
composer install
cp .env.example .env
php artisan key:generate
```

Crear bases locales independientes en MySQL:
```sql
CREATE DATABASE IF NOT EXISTS escall_control_ihm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS escall_control_ihm_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Ejecutar migraciones y seeders sintéticos:
```bash
php artisan migrate
php artisan db:seed
php artisan db:seed --class=IhmUniversitySeeder
php artisan serve --host=127.0.0.1 --port=8000
```

## Protección `DatabaseGuard`
`App\Services\DatabaseGuard` verifica la base de datos activa antes de operaciones críticas y bloquea cualquier escritura accidental sobre bases productivas configuradas en `ESCALL_BLOCKED_DATABASES`.

## Endpoints principales (53 rutas `/api/*`)
- **Salud:** `GET /api/health`
- **Autenticación (Sanctum):** `POST /api/auth/login` (con `throttle:15,1`), `GET /api/auth/me`, `POST /api/auth/logout`
- **Operaciones:** `/api/clients`, `/api/clients/{id}`, `/api/interactions`, `/api/dashboard/kpis`, `/api/advisors/performance`, `/api/promises`, `/api/payments`, `/api/sync/*`, `/api/imports/*`, `/api/reports/*`
- **Alertas:** `GET /api/alerts`, `GET /api/alerts/summary`, `GET /api/alerts/{id}`, `POST /api/alerts/{id}/ack`
- **Notificaciones persistentes:** `GET /api/notifications`, `GET /api/notifications/unread-count`, `POST /api/notifications/{id}/read`, `POST /api/notifications/read-all`, `GET/PUT /api/notifications/preferences`
- **Gestión documental (PHPWord + iLovePDF):** `GET/POST /api/admin/templates`, `PUT /api/admin/templates/{id}`, `GET /api/admin/templates/{id}/versions`, `POST /api/documents/preview`, `POST /api/documents/generate`, `GET /api/documents`, `GET /api/documents/{id}/status`, `GET /api/documents/{id}/download`

## Configuración de iLovePDF API
Definir únicamente en el `.env` privado del servidor (nunca en React ni en el repositorio):
```env
ILOVEPDF_PUBLIC_KEY=
ILOVEPDF_SECRET_KEY=
```
Sin estas credenciales, `GET /api/health` reporta `ilovepdfConfigured: false` y las solicitudes de conversión PDF devuelven HTTP `503` con mensaje descriptivo.

## Pruebas
```bash
composer validate --no-check-all
php artisan test --filter=FullStackIntegrationTest
```
