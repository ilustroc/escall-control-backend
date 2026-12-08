<?php

namespace App\Services;

use App\Models\DocumentTemplate;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;
use RuntimeException;

/**
 * Motor documental basado en PHPWord (almacenamiento privado en storage/app/private).
 */
class DocumentGeneratorService
{
    public const AUTHORIZED_VARIABLES = [
        'cliente_nombre' => 'Nombre completo del cliente',
        'cliente_dni' => 'DNI del cliente',
        'operacion' => 'Código de operación',
        'cartera' => 'Cartera asignada',
        'asesor' => 'Asesor responsable',
        'saldo_pendiente' => 'Saldo pendiente',
        'monto_pagado' => 'Monto pagado',
        'fecha_pago' => 'Fecha de pago',
        'fecha_generacion' => 'Fecha de generación',
        'usuario_generador' => 'Usuario generador',
    ];

    /**
     * Detecta variables ${...} en un archivo .docx usando PHPWord TemplateProcessor.
     *
     * @return string[]
     */
    public function extractVariables(string $fullPath): array
    {
        if (! file_exists($fullPath)) {
            throw new RuntimeException('El archivo Word de la plantilla no existe.');
        }

        $processor = new TemplateProcessor($fullPath);
        $rawVars = $processor->getVariables();

        return array_values(array_unique(array_map(
            static fn (string $v) => '${'.$v.'}',
            $rawVars
        )));
    }

    /**
     * Genera un archivo .docx en almacenamiento privado.
     * Conserva el diseño original usando PHPWord TemplateProcessor.
     */
    public function generateDocx(
        DocumentTemplate $template,
        string $docCode,
        array $variables
    ): string {
        $relativePath = "documents/generated/{$docCode}.docx";
        $fullOutPath = Storage::disk('local')->path($relativePath);

        $dir = dirname($fullOutPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // Normalizar claves quitando ${ y }
        $cleanVars = [];
        foreach ($variables as $key => $val) {
            $normalizedKey = trim((string) $key);
            $normalizedKey = preg_replace('/^\$\{|\}$/', '', $normalizedKey);
            if ($normalizedKey !== '' && array_key_exists($normalizedKey, self::AUTHORIZED_VARIABLES)) {
                $cleanVars[$normalizedKey] = (string) ($val ?? 'Sin información');
            }
        }

        if (! $template->storage_path || ! Storage::disk('local')->exists($template->storage_path)) {
            throw new RuntimeException('La plantilla Word no tiene archivo físico. Edítela y vuelva a cargar el DOCX original.');
        }

        $processor = new TemplateProcessor(Storage::disk('local')->path($template->storage_path));
        $missing = array_diff($processor->getVariables(), array_keys($cleanVars));
        if ($missing !== []) {
            throw new RuntimeException('Variables sin resolver en la plantilla: '.implode(', ', $missing));
        }
        Settings::setOutputEscapingEnabled(true);
        foreach ($cleanVars as $key => $value) {
            $processor->setValue($key, $value);
        }
        if ($processor->getVariables() !== []) {
            throw new RuntimeException('Quedaron variables sin sustituir en el archivo Word.');
        }
        $processor->saveAs($fullOutPath);

        return $relativePath;
    }
}
