<?php

namespace Database\Seeders;

use App\Models\ContactGroup;
use App\Models\ContactResult;
use App\Models\ContactResultAlias;
use Illuminate\Database\Seeder;

class ContactCatalogSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $groups = [
            [
                'id' => 1,
                'code' => 'CD',
                'name' => 'CONTACTO DIRECTO',
                'display_order' => 1,
            ],
            [
                'id' => 2,
                'code' => 'CI',
                'name' => 'INDIRECTO',
                'display_order' => 2,
            ],
            [
                'id' => 3,
                'code' => 'IL',
                'name' => 'ILOCALIZADO',
                'display_order' => 3,
            ],
            [
                'id' => 4,
                'code' => 'NC',
                'name' => 'NO CONTACTO',
                'display_order' => 4,
            ],
        ];

        foreach ($groups as $group) {
            ContactGroup::updateOrCreate(['id' => $group['id']], $group);
        }

        $results = [
            ['id' => 1, 'contact_group_id' => 1, 'code' => 'CANCELACION', 'name' => 'CANCELACION', 'is_effective_contact' => true, 'generates_promise' => false],
            ['id' => 2, 'contact_group_id' => 1, 'code' => 'PAGO_PARCIAL', 'name' => 'PAGO PARCIAL', 'is_effective_contact' => true, 'generates_promise' => false],
            ['id' => 3, 'contact_group_id' => 1, 'code' => 'CONVENIO_PAGO', 'name' => 'CONVENIO DE PAGO', 'is_effective_contact' => true, 'generates_promise' => false],
            ['id' => 4, 'contact_group_id' => 1, 'code' => 'PROMESA_PAGO', 'name' => 'PROMESA DE PAGO', 'is_effective_contact' => true, 'generates_promise' => true],
            ['id' => 5, 'contact_group_id' => 1, 'code' => 'NEGOCIACION', 'name' => 'NEGOCIACION', 'is_effective_contact' => true, 'generates_promise' => false],
            ['id' => 6, 'contact_group_id' => 1, 'code' => 'RECORDATORIO_PAGO', 'name' => 'RECORDATORIO DE PAGO', 'is_effective_contact' => true, 'generates_promise' => false],
            ['id' => 7, 'contact_group_id' => 1, 'code' => 'SEGUIMIENTO', 'name' => 'SEGUIMIENTO', 'is_effective_contact' => true, 'generates_promise' => false],
            ['id' => 8, 'contact_group_id' => 1, 'code' => 'SOLICITA_LLAMAR', 'name' => 'TITULAR SOLICITA VOLVER A LLAMAR', 'is_effective_contact' => true, 'generates_promise' => false],
            ['id' => 9, 'contact_group_id' => 1, 'code' => 'RECLAMO', 'name' => 'RECLAMO', 'is_effective_contact' => true, 'generates_promise' => false],
            ['id' => 10, 'contact_group_id' => 2, 'code' => 'ENCARGO_DOMICILIO', 'name' => 'ENCARGO EN DOMICILIO', 'is_effective_contact' => false, 'generates_promise' => false],
            ['id' => 11, 'contact_group_id' => 3, 'code' => 'ILOCALIZADO', 'name' => 'ILOCALIZADO', 'is_effective_contact' => false, 'generates_promise' => false],
            ['id' => 12, 'contact_group_id' => 3, 'code' => 'NUMERO_EQUIVOCADO', 'name' => 'NUMERO EQUIVOCADO', 'is_effective_contact' => false, 'generates_promise' => false],
            ['id' => 13, 'contact_group_id' => 3, 'code' => 'FALLECIDO', 'name' => 'FALLECIDO', 'is_effective_contact' => false, 'generates_promise' => false],
            ['id' => 14, 'contact_group_id' => 4, 'code' => 'BUZON_VOZ', 'name' => 'BUZON DE VOZ', 'is_effective_contact' => false, 'generates_promise' => false],
            ['id' => 15, 'contact_group_id' => 4, 'code' => 'NO_CONTESTA', 'name' => 'NO CONTESTA', 'is_effective_contact' => false, 'generates_promise' => false],
        ];

        foreach ($results as $result) {
            ContactResult::updateOrCreate(['id' => $result['id']], $result);
        }

        $aliases = [
            ['contact_result_id' => 10, 'alias_raw' => 'ENCARGO EN DOMICILIO(PAPA, MAMA, HERMANOS, CONYUGUE)'],
            ['contact_result_id' => 10, 'alias_raw' => 'TERCERO EN DOMICILIO'],
            ['contact_result_id' => 10, 'alias_raw' => 'MENSAJE CON FAMILIAR'],
            ['contact_result_id' => 4, 'alias_raw' => 'COMPROMISO DE PAGO'],
            ['contact_result_id' => 4, 'alias_raw' => 'PDP'],
            ['contact_result_id' => 14, 'alias_raw' => 'BUZON'],
            ['contact_result_id' => 14, 'alias_raw' => 'CASILLA DE VOZ'],
            ['contact_result_id' => 15, 'alias_raw' => 'NO CONTESTA / APAGADO'],
            ['contact_result_id' => 15, 'alias_raw' => 'TIMBRA Y CORTA'],
            ['contact_result_id' => 12, 'alias_raw' => 'EQUIVOCADO'],
            ['contact_result_id' => 11, 'alias_raw' => 'NUMERO NO EXISTE'],
            ['contact_result_id' => 1, 'alias_raw' => 'CANCELADO'],
            ['contact_result_id' => 2, 'alias_raw' => 'ABONO PARCIAL'],
            ['contact_result_id' => 15, 'alias_raw' => 'NOC'],
            ['contact_result_id' => 5, 'alias_raw' => 'REN'],
            ['contact_result_id' => 12, 'alias_raw' => 'DES'],
            ['contact_result_id' => 8, 'alias_raw' => 'TAT'],
            ['contact_result_id' => 10, 'alias_raw' => 'MCT'],
            ['contact_result_id' => 14, 'alias_raw' => 'GRB'],
            ['contact_result_id' => 12, 'alias_raw' => 'NTT'],
            ['contact_result_id' => 8, 'alias_raw' => 'VLL'],
            ['contact_result_id' => 4, 'alias_raw' => 'PPC'],
            ['contact_result_id' => 4, 'alias_raw' => 'PPM'],
            ['contact_result_id' => 6, 'alias_raw' => 'RPP'],
            ['contact_result_id' => 11, 'alias_raw' => 'ILC'],
            ['contact_result_id' => 1, 'alias_raw' => 'CAN'],
            ['contact_result_id' => 13, 'alias_raw' => 'FAL'],
            ['contact_result_id' => 9, 'alias_raw' => 'REC'],
            ['contact_result_id' => 5, 'alias_raw' => 'TITULAR NO QUIERE PAGAR'],
            ['contact_result_id' => 5, 'alias_raw' => 'TITULAR REALIZA PROPUESTA DE PAGO'],
            ['contact_result_id' => 10, 'alias_raw' => 'ENCARGO EN TERCEROS(OTROS FAMILIARES Y AMISTADOES)'],
            ['contact_result_id' => 12, 'alias_raw' => 'WHATSAPP - EQUVOCADO'],
            ['contact_result_id' => 12, 'alias_raw' => 'WHATSAPP - EQUIVOCADO'],
            ['contact_result_id' => 11, 'alias_raw' => 'HOM'],
            ['contact_result_id' => 11, 'alias_raw' => 'HOMONIMIA'],
        ];

        foreach ($aliases as $alias) {
            ContactResultAlias::firstOrCreate(
                [
                    'contact_result_id' => $alias['contact_result_id'],
                    'alias_raw' => $alias['alias_raw'],
                ],
                $alias
            );
        }
    }
}
