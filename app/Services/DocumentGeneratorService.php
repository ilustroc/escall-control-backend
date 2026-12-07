<?php

namespace App\Services;

use App\Models\DocumentTemplate;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\TemplateProcessor;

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
            return [];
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
     * Si la plantilla tiene un .docx físico almacenado, usa PHPWord TemplateProcessor;
     * en caso contrario genera un DOCX corporativo válido con PHPWord.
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

        if ($template->storage_path && Storage::disk('local')->exists($template->storage_path)) {
            $templateFullPath = Storage::disk('local')->path($template->storage_path);
            $processor = new TemplateProcessor($templateFullPath);
            foreach ($cleanVars as $k => $v) {
                $processor->setValue($k, $v);
            }
            $processor->saveAs($fullOutPath);

            return $relativePath;
        }

        // Generación corporativa base mediante PHPWord
        $phpWord = new PhpWord();
        $section = $phpWord->addSection();
        $section->addText('ESCALL PERÚ — ESCALL CONTROL', ['bold' => true, 'size' => 15, 'color' => '0035C8']);
        $section->addText($template->name, ['bold' => true, 'size' => 13, 'color' => '0F172A']);
        $section->addText("Código: {$docCode} | Tipo: {$template->document_type} | Versión: v{$template->current_version}", ['size' => 9, 'color' => '64748B']);
        $section->addTextBreak(1);

        foreach ($cleanVars as $k => $v) {
            $label = self::AUTHORIZED_VARIABLES[$k] ?? $k;
            $textRun = $section->addTextRun();
            $textRun->addText("{$label}: ", ['bold' => true, 'size' => 10]);
            $textRun->addText($v, ['size' => 10]);
        }

        $writer = IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($fullOutPath);

        return $relativePath;
    }
}
