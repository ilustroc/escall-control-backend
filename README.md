# ESCALL Control — Backend API & Migraciones

Backend oficial para **ESCALL Control** desarrollado en **Laravel 12 / PHP 8.2+** con arquitectura de doble conexión MySQL para integración incremental con el CRM operativo de ESCALL Perú.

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

4. Crear la base de datos `escall_control` si aún no existe:
   ```sql
   CREATE DATABASE IF NOT EXISTS escall_control CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

---

## 4. Migraciones y Seeders

Todas las tablas, relaciones, índices y restricciones están definidas mediante archivos de migración de Laravel. **No crear tablas manualmente por phpMyAdmin ni scripts SQL sueltos.**

### Ejecutar todas las migraciones:
```bash
php artisan migrate
```

### Ejecutar migraciones con seeders completos:
```bash
php artisan migrate:fresh --seed
```

### Ejecutar únicamente los seeders:
```bash
php artisan db:seed
```

### Estructura de migraciones ejecutadas:
1. `2026_01_01_000001_create_roles_table.php`: 4 roles del sistema.
2. `2026_01_01_000002_create_advisors_table.php`: Asesores y alias para homologación de SP.
3. `2026_01_01_000003_create_users_table.php`: Usuarios con foreign key a rol y asesor.
4. `2026_01_01_000004_create_entities_and_portfolios_tables.php`: Entidades, carteras y alias.
5. `2026_01_01_000005_create_assignment_periods_table.php`: Periodos mensuales de asignación.
6. `2026_01_01_000006_create_clients_and_accounts_tables.php`: Clientes (con ceros iniciales de DNI conservados), cuentas de deuda y asignaciones.
7. `2026_01_01_000007_create_contact_groups_and_results_tables.php`: 4 grupos oficiales y 15 tipificaciones con IDs 1 al 15 y tabla de alias.
8. `2026_01_01_000008_create_sync_and_staging_tables.php`: Cursores, trazabilidad de ejecuciones de SP y tabla staging.
9. `2026_01_01_000009_create_interactions_table.php`: Gestiones consolidadas con índice compuesto analítico y huella SHA-256 para idempotencia.
10. `2026_01_01_000010_create_payment_promises_table.php`: Promesas de pago derivadas estrictamente de gestiones con ID 4.
11. `2026_01_01_000011_create_file_imports_tables.php`: Trazabilidad de archivos de asignaciones y pagos.
12. `2026_01_01_000012_create_payments_and_reconciliations_tables.php`: Pagos reales bancarios y conciliación con promesas.
13. `2026_01_01_000013_create_alerts_and_parameters_tables.php`: Alertas operativas, auditoría y parámetros globales.

---

## 5. Catálogo Oficial de Tipificaciones

El sistema implementa estrictamente los **4 grupos** y las **15 tipificaciones oficiales**:

| ID | Grupo | Código | Resultado | Genera PDP |
|---:|---|---|---|:---:|
| 1 | CONTACTO DIRECTO | `CANCELACION` | CANCELACION | No |
| 2 | CONTACTO DIRECTO | `PAGO_PARCIAL` | PAGO PARCIAL | No |
| 3 | CONTACTO DIRECTO | `CONVENIO_PAGO` | CONVENIO DE PAGO | No |
| 4 | CONTACTO DIRECTO | `PROMESA_PAGO` | PROMESA DE PAGO | **Sí** |
| 5 | CONTACTO DIRECTO | `NEGOCIACION` | NEGOCIACION | No |
| 6 | CONTACTO DIRECTO | `RECORDATORIO_PAGO` | RECORDATORIO DE PAGO | No |
| 7 | CONTACTO DIRECTO | `SEGUIMIENTO` | SEGUIMIENTO | No |
| 8 | CONTACTO DIRECTO | `SOLICITA_LLAMAR` | TITULAR SOLICITA VOLVER A LLAMAR | No |
| 9 | CONTACTO DIRECTO | `RECLAMO` | RECLAMO | No |
| 10 | INDIRECTO | `ENCARGO_DOMICILIO` | ENCARGO EN DOMICILIO | No |
| 11 | ILOCALIZADO | `ILOCALIZADO` | ILOCALIZADO | No |
| 12 | ILOCALIZADO | `NUMERO_EQUIVOCADO` | NUMERO EQUIVOCADO | No |
| 13 | ILOCALIZADO | `FALLECIDO` | FALLECIDO | No |
| 14 | NO CONTACTO | `BUZON_VOZ` | BUZON DE VOZ | No |
| 15 | NO CONTACTO | `NO_CONTESTA` | NO CONTESTA | No |

*Nota:* `ILOCALIZADO` se mantiene separado de `NO CONTACTO`. Etiquetas complejas como `ENCARGO EN DOMICILIO(PAPA, MAMA, HERMANOS, CONYUGUE)` se mapean automáticamente al ID 10 mediante la tabla `contact_result_aliases`.

---

## 6. Usuarios Demostrativos

Todos los usuarios tienen la contraseña cifrada: `Demo2026*`

| Rol | Correo | Alcance y Permisos |
|---|---|---|
| **Administrador** | `admin@escall.pe` | Control total, configuración, reportes ejecutivos, auditoría. |
| **Supervisor** | `supervisor@escall.pe` | Monitoreo de equipo, seguimiento de metas, asignaciones. |
| **Analista** | `analista@escall.pe` | Cargas masivas, calidad de datos, homologación, reprocesos. |
| **Asesor** | `asesor@escall.pe` | Acceso aislado a clientes, gestiones y promesas de Juan Perez. |

---

## 7. Comando de Sincronización con `sp_gestiones`

Para consultar el procedimiento almacenado en el CRM de origen de forma incremental cada 15 minutos:

```bash
# Sincronización normal programada
php artisan escall:sync-gestiones

# Reproceso histórico o forzar rango específico
php artisan escall:sync-gestiones --start="2026-09-10 10:30:00" --end="2026-09-10 10:50:00" --trigger=manual

# Modo simulación (pruebas locales sin acceso a servidor remoto)
php artisan escall:sync-gestiones --simulate
```

### Características de integración:
- **Idempotencia:** Calcula una huella SHA-256 (`source_fingerprint`) para cada fila. Ejecutar dos veces el mismo rango nunca duplica gestiones.
- **Solapamiento:** Maneja 5 minutos de ventana retrospectiva para capturar registros tardíos.
- **Sanitización:** Fechas `0000-00-00` o vacías se convierten a `NULL`.
- **Derivación de promesas:** Solo tipificación ID 4 con fecha válida y monto > 0 genera una promesa de pago en `payment_promises`.

---

## 8. Pruebas Automatizadas

Para ejecutar la suite de pruebas unitarias y de integración:

```bash
php artisan test
```

### Cobertura de pruebas:
- `DatabaseMigrationAndSchemaTest`: Verifica la existencia e integridad de las 15 tablas y columnas críticas.
- `ContactCatalogSeederTest`: Verifica la creación exacta de los 4 grupos y las 15 tipificaciones con sus IDs 1 a 15 y resolución de alias.
- `AdvisorAndUserRolesTest`: Verifica los 4 roles, los 10 asesores, los 4 usuarios demo con `Demo2026*` y el aislamiento del asesor.
- `SpGestionesIntegrationTest`: Prueba el servicio de integración, sanitización de `0000-00-00`, conservación de ceros a la izquierda en DNI, deduplicación y derivación de PDP.
- `ConnectionsConfigurationTest`: Comprueba el aislamiento de las conexiones `mysql` y `mysql_origen`.
