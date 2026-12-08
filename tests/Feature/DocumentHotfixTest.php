<?php

namespace Tests\Feature;

use App\Models\DocumentTemplate;
use App\Models\GeneratedDocument;
use App\Models\User;
use Database\Seeders\AdvisorAndUserSeeder;
use Database\Seeders\IhmUniversitySeeder;
use Database\Seeders\PortfolioSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;
use ZipArchive;

class DocumentHotfixTest extends TestCase
{
    use RefreshDatabase;

    public function test_repairs_existing_template_and_generates_downloadable_word_from_original(): void
    {
        Storage::fake('local');
        $this->seed([RoleSeeder::class, AdvisorAndUserSeeder::class, PortfolioSeeder::class, IhmUniversitySeeder::class]);
        $admin = User::where('email', 'admin@demo.test')->firstOrFail();
        $template = DocumentTemplate::create([
            'code' => 'TPL-DOC-01',
            'name' => 'Reporte de seguimiento de cuenta',
            'document_type' => 'Reporte ejecutivo',
            'file_name' => 'original.docx',
            'current_version' => '1.0',
            'active' => true,
            'responsible_user_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')->postJson('/api/documents/generate', [
            'templateId' => $template->id,
            'format' => 'DOCX',
            'synthetic' => true,
        ])->assertStatus(422)->assertJsonFragment(['message' => 'La plantilla Word no tiene archivo físico. Edítela y vuelva a cargar el DOCX original.']);

        $tempPath = tempnam(sys_get_temp_dir(), 'escall_doc_');
        $path = $tempPath.'.docx';
        unlink($tempPath);
        $word = new PhpWord;
        $section = $word->addSection();
        $section->addText('ESCALL LOGO');
        $section->addText('${cliente_nombre} · ${cliente_dni} · ${operacion} · ${cartera} · ${asesor}');
        $section->addText('${saldo_pendiente} · ${monto_pagado} · ${fecha_pago} · ${fecha_generacion} · ${usuario_generador}');
        IOFactory::createWriter($word, 'Word2007')->save($path);

        try {
            $updated = $this->actingAs($admin, 'sanctum')->post('/api/admin/templates/'.$template->id, [
                '_method' => 'PUT',
                'name' => $template->name,
                'documentType' => $template->document_type,
                'file' => new UploadedFile($path, 'original.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true),
            ]);
            $updated->assertOk()->assertJsonPath('data.id', (string) $template->id)->assertJsonPath('data.version', '1.1')->assertJsonPath('data.fileExists', true);
            $this->assertSame(1, DocumentTemplate::where('code', 'TPL-DOC-01')->count());
            $this->assertCount(10, $updated->json('data.detectedVariables'));

            $generated = $this->actingAs($admin, 'sanctum')->postJson('/api/documents/generate', [
                'templateId' => $template->id,
                'format' => 'DOCX',
                'synthetic' => true,
            ]);
            $generated->assertCreated()->assertJsonPath('data.status', 'Completado');
            $documentId = $generated->json('data.id');
            $this->actingAs($admin, 'sanctum')->get('/api/documents/'.$documentId.'/download')->assertOk();
            $this->actingAs($admin, 'sanctum')->get('/api/admin/templates/'.$template->id.'/download')->assertOk();
            $this->assertDatabaseHas('generated_documents', ['id' => $documentId, 'format' => 'DOCX']);
            $docxPath = Storage::disk('local')->path(GeneratedDocument::findOrFail($documentId)->storage_path);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($docxPath) === true);
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            $this->assertIsString($xml);
            $this->assertStringContainsString('ESCALL LOGO', $xml);
            $this->assertStringContainsString('Cliente de prueba &amp; Cía.', $xml);
            $this->assertStringNotContainsString('${', $xml);

            config()->set('services.ilovepdf.locked_by_server', true);
            config()->set('services.ilovepdf.public_key', 'synthetic_test_key');
            config()->set('services.ilovepdf.secret_key', 'synthetic_test_secret');
            Http::preventStrayRequests();
            Http::fake([
                'https://api.ilovepdf.com/v1/auth' => Http::response(['token' => 'synthetic_token'], 200),
                'https://api.ilovepdf.com/v1/start/officepdf' => Http::response(['server' => 'api12.ilovepdf.com', 'task' => 'synthetic_task'], 200),
                'https://api12.ilovepdf.com/v1/upload' => Http::response(['server_filename' => 'synthetic.docx'], 200),
                'https://api12.ilovepdf.com/v1/process' => Http::response(['download_filename' => 'synthetic.pdf'], 200),
                'https://api12.ilovepdf.com/v1/download/synthetic_task' => Http::response("%PDF-1.4\n%%EOF", 200),
            ]);
            $pdf = $this->actingAs($admin, 'sanctum')->postJson('/api/documents/generate', [
                'templateId' => $template->id,
                'format' => 'PDF',
                'synthetic' => true,
            ]);
            $pdf->assertCreated()->assertJsonPath('data.status', 'Completado');
            $pdfId = $pdf->json('data.id');
            $this->actingAs($admin, 'sanctum')->get('/api/documents/'.$pdfId.'/download?format=pdf')->assertOk();
            $this->actingAs($admin, 'sanctum')->get('/api/documents/'.$pdfId.'/download?format=docx')->assertOk();
            $this->assertDatabaseHas('document_conversion_logs', ['generated_document_id' => $pdfId, 'status' => 'Completado']);
        } finally {
            @unlink($path);
        }
    }
}
