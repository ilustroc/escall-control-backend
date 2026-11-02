<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class ConnectionsConfigurationTest extends TestCase
{
    /**
     * Verifica que ambas conexiones MySQL independientes estén configuradas en config/database.php.
     */
    public function test_two_independent_connections_are_configured(): void
    {
        $mysql = Config::get('database.connections.mysql');
        $mysqlOrigen = Config::get('database.connections.mysql_origen');

        $this->assertIsArray($mysql, 'La conexión mysql debe estar definida.');
        $this->assertIsArray($mysqlOrigen, 'La conexión mysql_origen debe estar definida.');

        $this->assertSame('mysql', $mysql['driver']);
        $this->assertSame('mysql', $mysqlOrigen['driver']);

        // Base de datos CRM de origen exclusiva para SP
        $this->assertSame('ESCALL', $mysqlOrigen['database']);
    }
}
