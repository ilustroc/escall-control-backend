-- ============================================================================
-- ESCALL Control — Permisos SQL mínimos de SOLO LECTURA sobre escarperu_production
-- Ejecutar con un usuario administrativo MySQL/cPanel (NO ejecutar desde Laravel)
-- Reemplazar <PASSWORD_SEGURO_RO> por una contraseña robusta generada en cPanel.
-- ============================================================================

-- 1. Crear usuario dedicado de solo lectura (si cPanel no lo creó previamente)
-- CREATE USER 'escarperu_ctrl_ro'@'localhost' IDENTIFIED BY '<PASSWORD_SEGURO_RO>';

-- 2. Revocar cualquier privilegio previo por seguridad
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'escarperu_ctrl_ro'@'localhost';

-- 3. Otorgar SELECT estrictamente sobre las tablas y vista reales necesarias de escarperu_production
GRANT SELECT ON `escarperu_production`.`carteras` TO 'escarperu_ctrl_ro'@'localhost';
GRANT SELECT ON `escarperu_production`.`cartera_aliases` TO 'escarperu_ctrl_ro'@'localhost';
GRANT SELECT ON `escarperu_production`.`asignacion_versiones` TO 'escarperu_ctrl_ro'@'localhost';
GRANT SELECT ON `escarperu_production`.`asignaciones` TO 'escarperu_ctrl_ro'@'localhost';
GRANT SELECT ON `escarperu_production`.`gestiones_sp` TO 'escarperu_ctrl_ro'@'localhost';
GRANT SELECT ON `escarperu_production`.`vw_gestiones_homologadas` TO 'escarperu_ctrl_ro'@'localhost';
GRANT SELECT ON `escarperu_production`.`tipificaciones` TO 'escarperu_ctrl_ro'@'localhost';
GRANT SELECT ON `escarperu_production`.`tipificaciones_homologaciones` TO 'escarperu_ctrl_ro'@'localhost';
GRANT SELECT ON `escarperu_production`.`llamadas_intentos` TO 'escarperu_ctrl_ro'@'localhost';
GRANT SELECT ON `escarperu_production`.`sp_ingesta_runs` TO 'escarperu_ctrl_ro'@'localhost';
GRANT SELECT ON `escarperu_production`.`sp_ingesta_cursors` TO 'escarperu_ctrl_ro'@'localhost';

-- NOTA: NO se otorga INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, EXECUTE, TRIGGER ni FILE.
-- NOTA: NO se otorga acceso a users, admin_audit_logs, reportes_configuracion ni tablas de staging.

FLUSH PRIVILEGES;
