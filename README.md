# ESCALL Control — Backend API & Migraciones
**Sistema:** ESCALL Control · ESCALL Perú  
**Stack:** Laravel 12 / PHP 8.2+ / MySQL / Sanctum / Scheduler  
**Repositorio:** `ilustroc/escall-control-backend`  

---

## 1. Arquitectura de Conexiones de Base de Datos

El sistema está configurado con dos conexiones MySQL totalmente independientes en `config/database.php`:

### Conexión 1: `mysql` (Base de Datos Propia)
- **Base de datos:** `escall_control`
- **Permisos:** Lectura, escritura, DDL (migraciones), transacciones.
- **Propósito:** Almacena todos los modelos de ESCALL Control: usuarios, roles, clientes, cuentas, asignaciones, tipificaciones, gestiones consolidadas, promesas de pago, pagos bancarios, conciliaciones, importaciones y alertas operativas.
- **Regla estricta:** **Todas las migraciones se ejecutan exclusiva y obligatoriamente sobre esta conexión.**

### Conexión 2: `mysql_origen` (CRM Operativo Existente)
- **Base de datos:** `ESCALL`
- **Permisos:** Exclusivamente ejecución del procedimiento almacenado autorizado `CALL ESCALL.sp_gestiones(?, ?)`.
- **Regla estricta:** **Bajo ninguna circunstancia se ejecutan migraciones ni modificaciones estructurales sobre esta base de datos.**

---

## 2. Requisitos Previos

- PHP 8.2 o superior (probado en PHP 8.5) con extensiones `pdo_mysql`, `mbstring`, `openssl`, `json`.
- Composer 2.8+
- MySQL 8.0+

---

## 3. Configuración Inicial del Entorno

1. Copiar el archivo de variables de entorno:
   ```bash
   cp .env.example .env
   ```

2. Generar la clave de la aplicación:
   ```bash
   php artisan key:generate
   ```

3. Configurar en `.env` las credenciales de ambas conexiones:
   ```env
   # Base propia ESCALL Control (lectura y escritura)
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=escall_control
   DB_USERNAME=root
   DB_PASSWORD=root

   # Base CRM origen ESCALL (solo ejecución de sp_gestiones)
   DB_ORIGEN_HOST=51.79.49.105
   DB_ORIGEN_PORT=3306
   DB_ORIGEN_DATABASE=ESCALL
   DB_ORIGEN_USERNAME=escall
   DB_ORIGEN_PASSWORD="tu_password_aqui"
   ```

4. Ejecutar las migraciones y seeders oficiales:
   ```bash
   php artisan migrate --seed
   ```

---

## 4. Endpoints REST de la API

Todas las respuestas son en formato JSON estructurado. Las rutas protegidas requieren cabecera `Authorization: Bearer {token}` mediante Laravel Sanctum.

### Autenticación y Perfil
- `POST /api/auth/login` — Autenticación con email y contraseña.
- `POST /api/auth/logout` — Cierre de sesión y revocación de token.
- `GET  /api/auth/me` — Perfil del usuario autenticado con rol y asesor vinculado.

### Catálogos Oficiales
- `GET  /api/catalogs/carteras` — Carteras y entidades bancarias activas.
- `GET  /api/catalogs/asesores` — Asesores comerciales activos.
- `GET  /api/catalogs/tipificaciones` — 4 grupos y 15 tipificaciones oficiales homologadas.

### Clientes y Ficha 360°
- `GET  /api/clients` — Directorio con paginación, filtros de periodo/cartera/estado y aislamiento por asesor.
- `GET  /api/clients/{id}` — Ficha 360° con cuentas, deudas, gestiones, promesas y pagos (403 para clientes no asignados a un asesor).

### Gestiones (CRM Homologado)
- `GET  /api/interactions` — Bitácora de gestiones con tipificaciones oficiales y filtros.

### Dashboard y Rendimiento
- `GET  /api/dashboard/kpis` — Métricas operativas (cobertura, intensidad, contactabilidad, CD/CI/IL/NC, promesas, recaudación, evolución horaria y diaria).
- `GET  /api/advisors/performance` — Tabla de rendimiento por asesor (aislada a fila propia para asesores).

### Promesas de Pago (PDP)
- `GET  /api/promises` — Compromisos derivados de tipificación 4, con estados dinámicos (`vigente`, `vence_hoy`, `vencida`, `cumplida`, `incumplida`) y conciliación automática.

### Pagos y Conciliación
- `GET  /api/payments` — Comprobantes de pago bancarios con totales y estados de conciliación.
- `GET  /api/payments/{id}` — Detalle del pago y su vinculación con cliente o promesa.
- `POST /api/payments/reconcile` — Conciliación manual autorizada de un pago contra una promesa (exclusivo Analista / Supervisor / Administrador).

### Importaciones Masivas
- `GET  /api/imports` — Historial de lotes cargados.
- `POST /api/imports/assignments` — Carga masiva de cartera/asignaciones con validación de columnas y periodo.
- `POST /api/imports/payments` — Carga masiva de pagos bancarios y auto-conciliación.
- `GET  /api/imports/{id}` — Detalle de lote importado.
- `GET  /api/imports/{id}/observations` — Observaciones de filas observadas.
- `GET  /api/imports/{id}/observations/export` — Descarga de incidencias en CSV.

### Sincronización Automática CRM
- `GET  /api/sync/status` — Estado del cursor incremental (15 min con 5 min de solapamiento).
- `GET  /api/sync/runs` — Historial de ejecuciones y métricas de deduplicación.
- `POST /api/sync/retry` — Reintento manual / forzado (Administrador y Analista).

### Alertas Operativas
- `GET  /api/alerts` — Alertas de cobertura, promesas por vencer, sincronización y calidad.
- `POST /api/alerts/{id}/ack` — Confirmación y archivo de alerta atendida.

### Reportes y Exportaciones
- `GET  /api/reports/preview` — Vista previa de los 10 reportes analíticos.
- `GET  /api/reports/export` — Descarga directa de archivo CSV en codificación UTF-8 BOM.

### Administración y Parámetros
- `GET    /api/admin/users` — Gestión de usuarios y roles.
- `POST   /api/admin/users` — Registro de nuevo usuario.
- `PUT    /api/admin/users/{id}` — Modificación de cuenta.
- `PATCH  /api/admin/users/{id}/toggle-status` — Activación/desactivación de acceso.
- `GET    /api/admin/parameters` — Parámetros y umbrales del sistema.
- `PUT    /api/admin/parameters/{id}` — Actualización de valores con auditoría.

---

## 5. Tareas Programadas (Scheduler)

La sincronización periódica con el procedimiento `CALL ESCALL.sp_gestiones(?, ?)` se ejecuta cada 15 minutos en segundo plano con protección contra ejecuciones concurrentes:

```bash
# Ejecutar en segundo plano o mediante cron del sistema:
php artisan schedule:work

# O ejecutar puntualmente el comando de extracción:
php artisan escall:sync-gestiones
```

---

## 6. Pruebas Automatizadas

El backend dispone de una suite de 51 pruebas automatizadas con 765 aserciones cubriendo todos los escenarios funcionales, aislamiento por roles y salvaguardas matemáticas:

```bash
php artisan test
```
