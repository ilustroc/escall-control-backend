<?php

namespace App\Http\Resources;

use App\Models\Interaction;
use App\Support\OfficialTypificationCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contrato REST unificado para Gestiones (consumido por GestionesPage y Ficha 360°).
 * - Resuelve operación verificable: solo muestra accountNumber cuando existe client_account_id
 *   explícito o exactamente 1 cuenta elegible del cliente en esa cartera (nunca elige arbitrariamente).
 * - Resuelve tipo de contacto oficial y peso desde OfficialTypificationCatalog.
 * - Mantiene alias heredados (customerId, customerDoc, customerName, dateTime, notes) para compatibilidad.
 *
 * @mixin Interaction
 */
class InteractionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Interaction $int */
        $int = $this->resource;

        // Resolver cuenta/operación verificable (sin vincular arbitrariamente si hay varias)
        $accountNumber = null;
        $clientAccountId = $int->client_account_id ? (string) $int->client_account_id : null;
        if ($int->relationLoaded('clientAccount') && $int->clientAccount) {
            $accountNumber = (string) $int->clientAccount->account_number;
        } elseif ($int->relationLoaded('client') && $int->client && $int->client->relationLoaded('accounts')) {
            $eligible = $int->client->accounts->filter(
                fn ($acc) => ! $acc->is_demo && (int) $acc->portfolio_id === (int) $int->portfolio_id
            );
            if ($eligible->count() === 1) {
                $single = $eligible->first();
                $accountNumber = (string) $single->account_number;
                $clientAccountId = (string) $single->id;
            }
        }

        // Resolver código, descripción, tipo de contacto y peso oficiales
        $cr = $int->contactResult;
        $officialCode = OfficialTypificationCatalog::resolveCode($cr?->code)
            ?? OfficialTypificationCatalog::resolveCode($int->result_type_raw)
            ?? $cr?->code;

        $paletteItem = $officialCode && isset(OfficialTypificationCatalog::PALETTE[$officialCode])
            ? OfficialTypificationCatalog::PALETTE[$officialCode]
            : null;

        $typificationDescription = $paletteItem['description'] ?? ($cr?->name ?? $int->result_type_raw ?? 'Sin tipificar');
        $contactType = $paletteItem['contact_type']
            ?? $cr?->official_contact_type
            ?? $this->mapLegacyGroupToOfficial($cr?->group?->code);
        $weight = $paletteItem['weight'] ?? ($cr?->weight !== null ? (int) $cr->weight : null);
        $color = $paletteItem['color'] ?? $this->colorForContactType($contactType);

        // Resolver asesor real o usuario creador (sin inventar nombres ficticios)
        $advisorName = $int->advisor?->name
            ?? ($int->relationLoaded('createdBy') && $int->createdBy ? $int->createdBy->name : null)
            ?? ($int->advisor_name_raw ?: 'Sin asesor identificado');

        $managedAtIso = $int->managed_at?->timezone('America/Lima')->toIso8601String();
        $dateOnly = $int->managed_at?->timezone('America/Lima')->format('Y-m-d');
        $timeOnly = $int->managed_at?->timezone('America/Lima')->format('H:i');

        return [
            'id' => (string) $int->id,
            'clientId' => $int->client_id ? (string) $int->client_id : null,
            'documentNumber' => (string) $int->document_number,
            'clientName' => $int->client?->full_name ?? 'Titular sin ficha vinculada',
            'portfolioId' => $int->portfolio_id ? (string) $int->portfolio_id : null,
            'portfolioName' => $int->portfolio?->name ?? ($int->portfolio_code_raw ?: 'Sin cartera'),
            'portfolioCodeRaw' => $int->portfolio_code_raw,
            'clientAccountId' => $clientAccountId,
            'accountNumber' => $accountNumber,
            'phone' => $int->phone,
            'advisorId' => $int->advisor_id ? (string) $int->advisor_id : null,
            'advisorName' => $advisorName,
            'createdByUserId' => $int->created_by_user_id ? (string) $int->created_by_user_id : null,
            'createdByUserName' => $int->relationLoaded('createdBy') ? $int->createdBy?->name : null,
            'managedAt' => $managedAtIso,
            'date' => $dateOnly,
            'time' => $timeOnly,
            'channel' => $int->channel ?? 'call',
            'contactResultId' => $int->contact_result_id ? (string) $int->contact_result_id : null,
            'typificationCode' => $officialCode,
            'typificationDescription' => $typificationDescription,
            'typificationRaw' => $int->result_type_raw,
            'contactType' => $contactType,
            'weight' => $weight,
            'color' => $color,
            'observation' => $int->observation ?? '',
            'nextCallAt' => $int->next_call_at?->timezone('America/Lima')->toIso8601String(),
            'commitmentDate' => $int->commitment_date_raw?->toDateString(),
            'commitmentAmount' => $int->commitment_amount_raw !== null ? (float) $int->commitment_amount_raw : null,
            'sourceSystem' => $int->source_system ?? 'control',
            'isDemo' => (bool) ($int->is_demo ?? false),

            // Alias heredados para compatibilidad con pruebas y consumidores previos
            'customerId' => $int->client_id ? (string) $int->client_id : null,
            'customerDoc' => (string) $int->document_number,
            'customerName' => $int->client?->full_name ?? 'Titular sin ficha vinculada',
            'dateTime' => $managedAtIso,
            'typification' => $typificationDescription,
            'notes' => $int->observation ?? '',
        ];
    }

    protected function mapLegacyGroupToOfficial(?string $groupCode): string
    {
        return match (strtoupper((string) $groupCode)) {
            'CD' => OfficialTypificationCatalog::CONTACT_EFFECTIVE,
            'CI' => OfficialTypificationCatalog::CONTACT_NON_EFFECTIVE,
            default => OfficialTypificationCatalog::CONTACT_NONE,
        };
    }

    protected function colorForContactType(string $contactType): string
    {
        return match ($contactType) {
            OfficialTypificationCatalog::CONTACT_EFFECTIVE => 'green',
            OfficialTypificationCatalog::CONTACT_NON_EFFECTIVE => 'orange',
            default => 'red',
        };
    }
}
