<?php
/**
 * ESCALL Control — Front Controller Laravel bajo /api para subdominio único en cPanel.
 *
 * Ubicación real en servidor cPanel (usuario: escarperu):
 *   DocumentRoot del subdominio: /home/escarperu/public_html/control.escallperu.com/
 *   Este archivo se copia como:  /home/escarperu/public_html/control.escallperu.com/api-index.php
 *   El código fuente Laravel vive FUERA de public_html en:
 *     /home/escarperu/apps/escall-control/backend
 */

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

$backendPath = '/home/escarperu/apps/escall-control/backend';

if (file_exists($maintenance = $backendPath.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

require $backendPath.'/vendor/autoload.php';

/** @var Application $app */
$app = require_once $backendPath.'/bootstrap/app.php';

$app->handleRequest(Request::capture());
