<?php

namespace Tests\Feature;

use App\Models\ContactGroup;
use App\Models\ContactResult;
use App\Models\ContactResultAlias;
use Database\Seeders\ContactCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ContactCatalogSeeder::class);
    }

    /**
     * Verifica que existan exactamente los 4 grupos de contacto oficiales.
     */
    public function test_four_contact_groups_exist_with_exact_codes(): void
    {
        $this->assertDatabaseCount('contact_groups', 4);

        $expectedGroups = [
            1 => ['code' => 'CD', 'name' => 'CONTACTO DIRECTO'],
            2 => ['code' => 'CI', 'name' => 'INDIRECTO'],
            3 => ['code' => 'IL', 'name' => 'ILOCALIZADO'],
            4 => ['code' => 'NC', 'name' => 'NO CONTACTO'],
        ];

        foreach ($expectedGroups as $id => $expected) {
            $group = ContactGroup::find($id);
            $this->assertNotNull($group, "El grupo con ID {$id} debe existir.");
            $this->assertSame($expected['code'], $group->code);
            $this->assertSame($expected['name'], $group->name);
        }
    }

    /**
     * Verifica que existan exactamente las 15 tipificaciones oficiales con sus IDs 1 a 15.
     */
    public function test_fifteen_official_contact_results_exist(): void
    {
        $this->assertDatabaseCount('contact_results', 15);

        $expectedResults = [
            1 => ['name' => 'CANCELACION', 'group_id' => 1, 'generates_promise' => false],
            2 => ['name' => 'PAGO PARCIAL', 'group_id' => 1, 'generates_promise' => false],
            3 => ['name' => 'CONVENIO DE PAGO', 'group_id' => 1, 'generates_promise' => false],
            4 => ['name' => 'PROMESA DE PAGO', 'group_id' => 1, 'generates_promise' => true],
            5 => ['name' => 'NEGOCIACION', 'group_id' => 1, 'generates_promise' => false],
            6 => ['name' => 'RECORDATORIO DE PAGO', 'group_id' => 1, 'generates_promise' => false],
            7 => ['name' => 'SEGUIMIENTO', 'group_id' => 1, 'generates_promise' => false],
            8 => ['name' => 'TITULAR SOLICITA VOLVER A LLAMAR', 'group_id' => 1, 'generates_promise' => false],
            9 => ['name' => 'RECLAMO', 'group_id' => 1, 'generates_promise' => false],
            10 => ['name' => 'ENCARGO EN DOMICILIO', 'group_id' => 2, 'generates_promise' => false],
            11 => ['name' => 'ILOCALIZADO', 'group_id' => 3, 'generates_promise' => false],
            12 => ['name' => 'NUMERO EQUIVOCADO', 'group_id' => 3, 'generates_promise' => false],
            13 => ['name' => 'FALLECIDO', 'group_id' => 3, 'generates_promise' => false],
            14 => ['name' => 'BUZON DE VOZ', 'group_id' => 4, 'generates_promise' => false],
            15 => ['name' => 'NO CONTESTA', 'group_id' => 4, 'generates_promise' => false],
        ];

        foreach ($expectedResults as $id => $expected) {
            $result = ContactResult::find($id);
            $this->assertNotNull($result, "La tipificación con ID {$id} debe existir.");
            $this->assertSame($expected['name'], $result->name);
            $this->assertSame($expected['group_id'], $result->contact_group_id);
            $this->assertSame($expected['generates_promise'], (bool) $result->generates_promise);
        }
    }

    /**
     * Verifica que los alias del procedimiento almacenado resuelvan correctamente.
     */
    public function test_crm_aliases_map_to_official_results(): void
    {
        $alias = ContactResultAlias::where('alias_raw', 'ENCARGO EN DOMICILIO(PAPA, MAMA, HERMANOS, CONYUGUE)')->first();
        $this->assertNotNull($alias);
        $this->assertSame(10, $alias->contact_result_id);

        $pdpAlias = ContactResultAlias::where('alias_raw', 'PDP')->first();
        $this->assertNotNull($pdpAlias);
        $this->assertSame(4, $pdpAlias->contact_result_id);
    }
}
