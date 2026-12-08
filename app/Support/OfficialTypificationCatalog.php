<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fuente única de verdad para la paleta oficial definitiva de 17 tipificaciones
 * de ESCALL Control (alineada con Escall-Production).
 *
 * - Identidad única por código (CAN y PPC comparten descripción "CANCELACION TOTAL").
 * - 3 tipos de contacto oficiales: CONTACTO EFECTIVO (verde), CONTACTO NO EFECTIVO (naranja), NO CONTACTO (rojo).
 * - Pesos oficiales 1..17 (nunca reutilizar IDs numéricos antiguos como pesos).
 */
final class OfficialTypificationCatalog
{
    public const CONTACT_EFFECTIVE = 'CONTACTO EFECTIVO';

    public const CONTACT_NON_EFFECTIVE = 'CONTACTO NO EFECTIVO';

    public const CONTACT_NONE = 'NO CONTACTO';

    /**
     * @var array<string, array{
     *   code: string,
     *   description: string,
     *   contact_type: string,
     *   weight: int,
     *   color: string,
     *   group_code: string,
     *   is_effective: bool,
     *   generates_promise: bool
     * }>
     */
    public const PALETTE = [
        'CAN' => ['code' => 'CAN', 'description' => 'CANCELACION TOTAL', 'contact_type' => self::CONTACT_EFFECTIVE, 'weight' => 1, 'color' => 'green', 'group_code' => 'CD', 'is_effective' => true, 'generates_promise' => false],
        'PPC' => ['code' => 'PPC', 'description' => 'CANCELACION TOTAL', 'contact_type' => self::CONTACT_EFFECTIVE, 'weight' => 2, 'color' => 'green', 'group_code' => 'CD', 'is_effective' => true, 'generates_promise' => true],
        'PPM' => ['code' => 'PPM', 'description' => 'ACUERDO EN CUOTAS', 'contact_type' => self::CONTACT_EFFECTIVE, 'weight' => 3, 'color' => 'green', 'group_code' => 'CD', 'is_effective' => true, 'generates_promise' => true],
        'PAR' => ['code' => 'PAR', 'description' => 'A CUENTA EN BASE A ACUERDO', 'contact_type' => self::CONTACT_EFFECTIVE, 'weight' => 4, 'color' => 'green', 'group_code' => 'CD', 'is_effective' => true, 'generates_promise' => true],
        'RPP' => ['code' => 'RPP', 'description' => 'SEGUIMIENTO A UN PAGO VIGENTE', 'contact_type' => self::CONTACT_EFFECTIVE, 'weight' => 5, 'color' => 'green', 'group_code' => 'CD', 'is_effective' => true, 'generates_promise' => false],
        'TAT' => ['code' => 'TAT', 'description' => 'FUTURO PAGO SIN CONFIRMAR', 'contact_type' => self::CONTACT_EFFECTIVE, 'weight' => 6, 'color' => 'green', 'group_code' => 'CD', 'is_effective' => true, 'generates_promise' => false],
        'VLL' => ['code' => 'VLL', 'description' => 'SOLICITA VOLVER A LLAMAR', 'contact_type' => self::CONTACT_EFFECTIVE, 'weight' => 7, 'color' => 'green', 'group_code' => 'CD', 'is_effective' => true, 'generates_promise' => false],
        'REC' => ['code' => 'REC', 'description' => 'RECLAMO', 'contact_type' => self::CONTACT_EFFECTIVE, 'weight' => 8, 'color' => 'green', 'group_code' => 'CD', 'is_effective' => true, 'generates_promise' => false],
        'REN' => ['code' => 'REN', 'description' => 'RENUENTE', 'contact_type' => self::CONTACT_EFFECTIVE, 'weight' => 9, 'color' => 'green', 'group_code' => 'CD', 'is_effective' => true, 'generates_promise' => false],
        'MCT' => ['code' => 'MCT', 'description' => 'FAMILIAR O TERCERO', 'contact_type' => self::CONTACT_NON_EFFECTIVE, 'weight' => 10, 'color' => 'orange', 'group_code' => 'CI', 'is_effective' => false, 'generates_promise' => false],
        'FAL' => ['code' => 'FAL', 'description' => 'FALLECIDO', 'contact_type' => self::CONTACT_NON_EFFECTIVE, 'weight' => 11, 'color' => 'orange', 'group_code' => 'CI', 'is_effective' => false, 'generates_promise' => false],
        'NTT' => ['code' => 'NTT', 'description' => 'SIN IDENTIFICAR SI ES TITULAR O TERCERO', 'contact_type' => self::CONTACT_NON_EFFECTIVE, 'weight' => 12, 'color' => 'orange', 'group_code' => 'CI', 'is_effective' => false, 'generates_promise' => false],
        'HOM' => ['code' => 'HOM', 'description' => 'HOMONIMIA', 'contact_type' => self::CONTACT_NON_EFFECTIVE, 'weight' => 13, 'color' => 'orange', 'group_code' => 'CI', 'is_effective' => false, 'generates_promise' => false],
        'DES' => ['code' => 'DES', 'description' => 'DESCONOCIDO', 'contact_type' => self::CONTACT_NON_EFFECTIVE, 'weight' => 14, 'color' => 'orange', 'group_code' => 'CI', 'is_effective' => false, 'generates_promise' => false],
        'GRB' => ['code' => 'GRB', 'description' => 'CASILLA DE VOZ', 'contact_type' => self::CONTACT_NONE, 'weight' => 15, 'color' => 'red', 'group_code' => 'NC', 'is_effective' => false, 'generates_promise' => false],
        'ILC' => ['code' => 'ILC', 'description' => 'NRO. INCORRECTO, NO EXISTE, SUSPENDIDO O FUERA DE SERVICIO', 'contact_type' => self::CONTACT_NONE, 'weight' => 16, 'color' => 'red', 'group_code' => 'NC', 'is_effective' => false, 'generates_promise' => false],
        'NOC' => ['code' => 'NOC', 'description' => 'SIN ÉXITO DE CONTACTABILIDAD', 'contact_type' => self::CONTACT_NONE, 'weight' => 17, 'color' => 'red', 'group_code' => 'NC', 'is_effective' => false, 'generates_promise' => false],
    ];

    /** @var array<string, string> Equivalencias oficiales verificadas de Escall-Production */
    public const ALIASES = [
        'NO CONTESTA' => 'NOC',
        'NO CONTESTA / APAGADO' => 'NOC',
        'TIMBRA Y CORTA' => 'NOC',
        'SIN EXITO DE CONTACTABILIDAD' => 'NOC',
        'TITULAR SOLICITA VOLVER A LLAMAR' => 'VLL',
        'SOLICITA VOLVER A LLAMAR' => 'VLL',
        'NUMERO EQUIVOCADO' => 'ILC',
        'EQUIVOCADO' => 'ILC',
        'NUMERO NO EXISTE' => 'ILC',
        'WHATSAPP - EQUVOCADO' => 'ILC',
        'WHATSAPP - EQUIVOCADO' => 'ILC',
        'ILOCALIZADO' => 'ILC',
        'ENCARGO EN DOMICILIO(PAPA, MAMA, HERMANOS, CONYUGUE)' => 'MCT',
        'ENCARGO EN TERCEROS(OTROS FAMILIARES Y AMISTADOES)' => 'MCT',
        'ENCARGO EN TERCEROS' => 'MCT',
        'ENCARGO EN DOMICILIO' => 'MCT',
        'TERCERO EN DOMICILIO' => 'MCT',
        'MENSAJE CON FAMILIAR' => 'MCT',
        'FAMILIAR O TERCERO' => 'MCT',
        'BUZON DE VOZ' => 'GRB',
        'BUZON' => 'GRB',
        'CASILLA DE VOZ' => 'GRB',
        'TITULAR NO QUIERE PAGAR' => 'REN',
        'RENUENTE' => 'REN',
        'RECLAMO' => 'REC',
        'FALLECIDO' => 'FAL',
        'HOMONIMIA' => 'HOM',
        'DESCONOCIDO' => 'DES',
        'SEGUIMIENTO' => 'TAT',
        'NEGOCIACION' => 'TAT',
        'PROMESA DE PAGO' => 'TAT',
        'TITULAR REALIZA PROPUESTA DE PAGO' => 'TAT',
        'FUTURO PAGO SIN CONFIRMAR' => 'TAT',
        'RECORDATORIO DE PAGO' => 'RPP',
        'SEGUIMIENTO A UN PAGO VIGENTE' => 'RPP',
        'CANCELACION' => 'CAN',
        'CANCELADO' => 'CAN',
        'CONVENIO DE PAGO' => 'PPM',
        'ACUERDO EN CUOTAS' => 'PPM',
        'PAGO PARCIAL' => 'PAR',
        'ABONO PARCIAL' => 'PAR',
        'A CUENTA EN BASE A ACUERDO' => 'PAR',
    ];

    /** Códigos o textos crudos que respaldan la creación de una promesa de pago (cuando existe fecha y monto válidos) */
    public const BACKED_PROMISE_CODES = ['PPC', 'PPM', 'PAR'];

    public static function normalize(?string $raw): string
    {
        $clean = str_replace(["\xEF\xBB\xBF", "\xC2\xA0", "\u{200B}"], ['', ' ', ' '], $raw ?? '');
        $clean = str_replace(["\u{2013}", "\u{2014}", "\u{2212}"], '-', $clean);
        $clean = preg_replace('/\s*-\s*/u', ' - ', trim($clean)) ?? trim($clean);
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return strtr(mb_strtoupper($clean, 'UTF-8'), [
            'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A',
            'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
        ]);
    }

    /**
     * Resuelve cualquier código, descripción o texto crudo CRM al código oficial de 3 letras (CAN..NOC).
     */
    public static function resolveCode(?string $raw): ?string
    {
        $norm = self::normalize($raw);
        if ($norm === '') {
            return null;
        }

        if (isset(self::PALETTE[$norm])) {
            return $norm;
        }

        // Prefijo "COD - DESCRIPCION"
        if (preg_match('/^([A-Z]{3})\s*-\s*/', $norm, $m) && isset(self::PALETTE[$m[1]])) {
            return $m[1];
        }

        if (isset(self::ALIASES[$norm])) {
            return self::ALIASES[$norm];
        }

        foreach (self::PALETTE as $code => $item) {
            if (self::normalize($item['description']) === $norm) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Indica si una gestión respalda la creación de una promesa de pago formal
     * (nunca confunde cancelación/negociación sin compromiso respaldado con dinero recibido).
     */
    public static function isBackedPromise(?string $officialCode, ?string $rawTypification): bool
    {
        if ($officialCode !== null && in_array(strtoupper($officialCode), self::BACKED_PROMISE_CODES, true)) {
            return true;
        }

        $normRaw = self::normalize($rawTypification);

        return in_array($normRaw, [
            'PROMESA DE PAGO',
            'COMPROMISO DE PAGO',
            'CONVENIO DE PAGO',
            'ACUERDO EN CUOTAS',
            'PAGO PARCIAL',
            'PDP',
        ], true);
    }

    /**
     * Sincroniza de forma idempotente y no destructiva los 17 códigos oficiales en contact_results
     * y sus equivalencias en contact_result_aliases, retornando mapa code => contact_result_id.
     *
     * @return array<string, int>
     */
    public static function syncToDatabase(?string $connection = null): array
    {
        $db = $connection ? DB::connection($connection) : DB::connection();
        $now = Carbon::now('America/Lima')->toDateTimeString();

        $groupIds = [];
        foreach ($db->table('contact_groups')->get() as $g) {
            $groupIds[strtoupper((string) $g->code)] = (int) $g->id;
        }

        foreach ([
            'CD' => ['name' => 'CONTACTO DIRECTO', 'display_order' => 1],
            'CI' => ['name' => 'INDIRECTO', 'display_order' => 2],
            'NC' => ['name' => 'NO CONTACTO', 'display_order' => 4],
        ] as $gCode => $meta) {
            if (! isset($groupIds[$gCode])) {
                $groupIds[$gCode] = (int) $db->table('contact_groups')->insertGetId([
                    'code' => $gCode,
                    'name' => $meta['name'],
                    'display_order' => $meta['display_order'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $codeToId = [];
        foreach (self::PALETTE as $code => $item) {
            $groupId = $groupIds[$item['group_code']] ?? array_values($groupIds)[0];
            $existing = $db->table('contact_results')->where('code', $code)->first();

            if ($existing) {
                $id = (int) $existing->id;
                $db->table('contact_results')->where('id', $id)->update([
                    'contact_group_id' => $groupId,
                    'name' => $item['description'],
                    'weight' => $item['weight'],
                    'official_contact_type' => $item['contact_type'],
                    'is_effective_contact' => $item['is_effective'],
                    'generates_promise' => $item['generates_promise'],
                    'updated_at' => $now,
                ]);
            } else {
                $id = (int) $db->table('contact_results')->insertGetId([
                    'contact_group_id' => $groupId,
                    'code' => $code,
                    'name' => $item['description'],
                    'weight' => $item['weight'],
                    'official_contact_type' => $item['contact_type'],
                    'is_effective_contact' => $item['is_effective'],
                    'generates_promise' => $item['generates_promise'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $codeToId[$code] = $id;
        }

        foreach (self::ALIASES as $aliasRaw => $targetCode) {
            $resultId = $codeToId[$targetCode] ?? null;
            if (! $resultId) {
                continue;
            }
            $exists = $db->table('contact_result_aliases')
                ->where('contact_result_id', $resultId)
                ->where('alias_raw', $aliasRaw)
                ->exists();
            if (! $exists) {
                $db->table('contact_result_aliases')->insert([
                    'contact_result_id' => $resultId,
                    'alias_raw' => $aliasRaw,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        return $codeToId;
    }

    /**
     * Retorna la estructura agrupada de 3 tipos de contacto oficiales y los 17 códigos ordenados por peso.
     */
    public static function groupedForApi(array $codeToId = []): array
    {
        $groups = [
            self::CONTACT_EFFECTIVE => ['code' => 'CONTACTO_EFECTIVO', 'name' => self::CONTACT_EFFECTIVE, 'color' => 'green', 'order' => 1, 'results' => []],
            self::CONTACT_NON_EFFECTIVE => ['code' => 'CONTACTO_NO_EFECTIVO', 'name' => self::CONTACT_NON_EFFECTIVE, 'color' => 'orange', 'order' => 2, 'results' => []],
            self::CONTACT_NONE => ['code' => 'NO_CONTACTO', 'name' => self::CONTACT_NONE, 'color' => 'red', 'order' => 3, 'results' => []],
        ];

        foreach (self::PALETTE as $code => $item) {
            $groups[$item['contact_type']]['results'][] = [
                'id' => $codeToId[$code] ?? $item['weight'],
                'code' => $code,
                'name' => $item['description'],
                'description' => $item['description'],
                'label' => "{$code} - {$item['description']}",
                'contactType' => $item['contact_type'],
                'weight' => $item['weight'],
                'color' => $item['color'],
                'isEffectiveContact' => $item['is_effective'],
                'generatesPromise' => $item['generates_promise'],
            ];
        }

        return array_values($groups);
    }
}
