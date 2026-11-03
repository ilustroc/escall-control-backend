<?php

namespace App\Services;

use App\Models\Advisor;
use App\Models\AdvisorAlias;
use App\Models\Assignment;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\Entity;
use App\Models\FileImport;
use App\Models\FileImportObservation;
use App\Models\Payment;
use App\Models\Portfolio;
use App\Models\PortfolioAlias;
use App\Models\User;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportService
{
    public function __construct(
        protected PaymentPromiseService $promiseService,
        protected LinkHistoricalInteractionsService $linkService
    ) {}

    /**
     * Procesa la importación de un archivo de asignaciones (cartera / deudores).
     */
    public function processAssignments(
        UploadedFile|string $fileOrContent,
        string $fileName,
        string $periodCode,
        ?User $user = null
    ): FileImport {
        $rows = $this->parseFileContent($fileOrContent);

        $period = AssignmentPeriod::firstOrCreate(
            ['code' => $periodCode],
            [
                'name' => 'Periodo ' . $periodCode,
                'start_date' => Carbon::createFromFormat('Ym', $periodCode)->startOfMonth()->toDateString(),
                'end_date' => Carbon::createFromFormat('Ym', $periodCode)->endOfMonth()->toDateString(),
                'is_active' => true,
            ]
        );

        $fileHash = is_string($fileOrContent) ? hash('sha256', $fileOrContent) : hash_file('sha256', $fileOrContent->getRealPath());

        $import = FileImport::create([
            'file_type' => FileImport::TYPE_ASSIGNMENTS,
            'file_name' => $fileName,
            'file_hash' => $fileHash,
            'period' => $periodCode,
            'total_rows' => count($rows),
            'valid_rows' => 0,
            'observed_rows' => 0,
            'status' => 'processing',
            'imported_by_user_id' => $user?->id,
        ]);

        if (empty($rows)) {
            $import->update([
                'status' => FileImport::STATUS_FAILED,
                'error_message' => 'El archivo no contiene filas de datos.',
            ]);
            return $import;
        }

        $headers = array_shift($rows);
        $import->update(['total_rows' => count($rows)]);
        $headerMap = $this->mapHeaders($headers);

        $validCount = 0;
        $observedCount = 0;

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2; // +1 cabecera, +1 base 1
            if (empty(array_filter($row))) {
                continue;
            }

            $docNumberRaw = $this->getValue($row, $headerMap, ['DOCUMENTO', 'DNI', 'RUC', 'NUM_DOC', 'CLIENTE_DOC']);
            $fullName = $this->getValue($row, $headerMap, ['TITULAR', 'NOMBRE', 'CLIENTE', 'NOMBRES', 'RAZON_SOCIAL']);
            $accountNumberRaw = $this->getValue($row, $headerMap, ['CADENA', 'CUENTA', 'NUM_CUENTA', 'CODIGO_CUENTA', 'CODIGO', 'ID_DEUDOR']);
            $totalDebtRaw = $this->getValue($row, $headerMap, ['DEUDA_TOTAL', 'TOTAL_DEUDA', 'DEUDA', 'SALDO_TOTAL', 'MONTO_DEUDA']);
            $capitalRaw = $this->getValue($row, $headerMap, ['CAPITAL', 'SALDO_CAPITAL', 'MONTO_CAPITAL']);
            $interestRaw = $this->getValue($row, $headerMap, ['INTERESES', 'INTERES', 'SALDO_INTERES']);
            $accumPaymentRaw = $this->getValue($row, $headerMap, ['ACUM_PAGO', 'PAGO_ACUMULADO', 'TOTAL_PAGADO', 'PAGOS']);
            $portfolioNameRaw = $this->getValue($row, $headerMap, ['ENTIDAD', 'CARTERA', 'BANCO']);
            $advisorNameRaw = $this->getValue($row, $headerMap, ['ASESOR', 'GESTOR', 'ASESOR_ASIGNADO']);
            $phoneRaw = $this->getValue($row, $headerMap, ['CEL', 'TELEFONO', 'CELULAR', 'TEL_1']);
            $altPhoneRaw = $this->getValue($row, $headerMap, ['CEL2', 'TELEFONO2', 'TEL_2', 'CELULAR2']);
            $phone3Raw = $this->getValue($row, $headerMap, ['CEL3', 'TELEFONO3', 'TEL_3', 'CELULAR3']);
            $email = $this->getValue($row, $headerMap, ['EMAIL', 'CORREO']);
            $department = $this->getValue($row, $headerMap, ['DPTO', 'DEPARTAMENTO', 'CIUDAD', 'REGION']);
            $cosechaRaw = $this->getValue($row, $headerMap, ['COSECHA', 'AÑO_CASTIGO', 'ANO_CASTIGO', 'ANIO_CASTIGO', 'SEGMENTO']);
            $estadoRaw = $this->getValue($row, $headerMap, ['ESTADO', 'ESTADO_CUENTA', 'STATUS', 'ESTADO_ASIGNACION']);
            $estadoPagoRaw = $this->getValue($row, $headerMap, ['ESTADO_PAGO', 'SITUACION_PAGO', 'SITUACION', 'SITUACION_CREDITO']);

            // Reconocimiento no ambiguo de ESTADO vs ESTADO_PAGO sin perder información
            $accountStatus = 'activa';
            $paymentStatus = null;
            $assignmentStatus = 'vigente';

            if ($estadoRaw !== null && $estadoPagoRaw !== null) {
                $accountStatus = mb_strtolower(trim((string) $estadoRaw));
                $paymentStatus = mb_strtoupper(trim((string) $estadoPagoRaw));
            } elseif ($estadoPagoRaw !== null) {
                $paymentStatus = mb_strtoupper(trim((string) $estadoPagoRaw));
                $accountStatus = 'activa';
            } elseif ($estadoRaw !== null) {
                $trimmedEstado = mb_strtolower(trim((string) $estadoRaw));
                if (in_array($trimmedEstado, ['pendiente', 'pagado', 'cancelado', 'convenio', 'sin_pago', 'sin pago', 'al dia', 'al_dia', 'parcial', 'judicial'])) {
                    $paymentStatus = mb_strtoupper(trim((string) $estadoRaw));
                    $accountStatus = 'activa';
                } else {
                    $accountStatus = $trimmedEstado;
                    $paymentStatus = null;
                }
            }

            if ($accountStatus && in_array(mb_strtolower($accountStatus), ['retirado', 'retirada', 'inactivo', 'inactiva', 'baja', 'finalizado'])) {
                $assignmentStatus = 'inactiva';
            }

            // Validaciones por fila
            if (empty($docNumberRaw)) {
                $this->addObservation($import->id, $rowNumber, 'DOCUMENTO', null, 'error', 'Documento de identidad obligatorio no encontrado');
                $observedCount++;
                continue;
            }

            // Preservar ceros iniciales como string de texto sin castear a números
            $cleanDoc = preg_replace('/[^0-9A-Za-z]/', '', trim((string) $docNumberRaw));
            if (ctype_digit($cleanDoc) && strlen($cleanDoc) <= 8) {
                $docNumber = str_pad($cleanDoc, 8, '0', STR_PAD_LEFT);
            } else {
                $docNumber = $cleanDoc;
            }

            $phone = $phoneRaw !== null ? trim((string) $phoneRaw) : null;
            $altPhone = $altPhoneRaw !== null ? trim((string) $altPhoneRaw) : null;
            if ($altPhone === null && $phone3Raw !== null) {
                $altPhone = trim((string) $phone3Raw);
            } elseif ($altPhone !== null && $phone3Raw !== null) {
                $altPhone .= ' / ' . trim((string) $phone3Raw);
            }

            $totalDebt = (float) str_replace([',', ' '], '', $totalDebtRaw ?? '0');
            $capital = (float) str_replace([',', ' '], '', $capitalRaw ?? '0');
            $interest = (float) str_replace([',', ' '], '', $interestRaw ?? '0');
            $accumPayment = (float) str_replace([',', ' '], '', $accumPaymentRaw ?? '0');
            if ($capital === 0.0 && $totalDebt > 0) {
                $capital = $totalDebt * 0.85;
                $interest = $totalDebt * 0.15;
            }

            try {
                DB::transaction(function () use (
                    $docNumber,
                    $fullName,
                    $accountNumberRaw,
                    $totalDebt,
                    $capital,
                    $interest,
                    $accumPayment,
                    $portfolioNameRaw,
                    $advisorNameRaw,
                    $phone,
                    $altPhone,
                    $email,
                    $department,
                    $cosechaRaw,
                    $accountStatus,
                    $paymentStatus,
                    $assignmentStatus,
                    $period,
                    &$validCount,
                    &$observedCount,
                    $import,
                    $rowNumber
                ) {
                    // 1. Cliente (no duplicar clientes existentes, actualizar datos demográficos)
                    $client = Client::updateOrCreate(
                        ['document_number' => $docNumber],
                        [
                            'document_type' => strlen($docNumber) === 11 ? 'RUC' : 'DNI',
                            'full_name' => $fullName ? mb_strtoupper(trim($fullName)) : "CLIENTE {$docNumber}",
                            'phone' => $phone ?: null,
                            'alt_phone' => $altPhone ?: null,
                            'email' => $email ? trim($email) : null,
                            'department' => $department ? mb_strtoupper(trim($department)) : null,
                            'is_demo' => false,
                        ]
                    );

                    // 2. Homologación de Cartera
                    $portfolio = $this->resolvePortfolio($portfolioNameRaw);
                    if (! $portfolio && $portfolioNameRaw) {
                        $this->addObservation($import->id, $rowNumber, 'ENTIDAD', $portfolioNameRaw, 'warning', "Cartera '{$portfolioNameRaw}' no homologada. Se utilizó cartera general.");
                    }

                    // 3. Cuenta de Deudor (un DNI puede poseer múltiples cuentas/cadenas independientes)
                    $accCode = $accountNumberRaw !== null ? trim((string) $accountNumberRaw) : "ACC-{$docNumber}";
                    $account = ClientAccount::updateOrCreate(
                        [
                            'client_id' => $client->id,
                            'account_number' => $accCode,
                        ],
                        [
                            'portfolio_id' => $portfolio?->id ?? 1,
                            'capital_amount' => $capital,
                            'interest_amount' => $interest,
                            'total_debt' => $totalDebt > 0 ? $totalDebt : ($capital + $interest),
                            'accumulated_payment' => $accumPayment,
                            'debt_age_bucket' => $cosechaRaw ? mb_strtoupper(trim((string) $cosechaRaw)) : null,
                            'currency' => 'PEN',
                            'status' => $accountStatus ?: 'activa',
                            'payment_status' => $paymentStatus,
                            'is_demo' => false,
                        ]
                    );

                    // 4. Homologación de Asesor (NO inventar asesores si el archivo no incluye este dato)
                    $advisor = $this->resolveAdvisor($advisorNameRaw);
                    if (! $advisor && $advisorNameRaw) {
                        $this->addObservation($import->id, $rowNumber, 'ASESOR', $advisorNameRaw, 'warning', "Asesor '{$advisorNameRaw}' no homologado. Asignación registrada sin asesor asignado.");
                    }

                    // 5. Asignación en el periodo (NO sobrescribe asignaciones de periodos anteriores)
                    Assignment::updateOrCreate(
                        [
                            'client_account_id' => $account->id,
                            'assignment_period_id' => $period->id,
                        ],
                        [
                            'advisor_id' => $advisor?->id, // NULL si no está especificado. No inventar IDs ficticios.
                            'assigned_at' => Carbon::now('America/Lima'),
                            'status' => $assignmentStatus ?: 'vigente',
                            'is_demo' => false,
                        ]
                    );

                    $validCount++;
                });
            } catch (Exception $e) {
                $this->addObservation($import->id, $rowNumber, 'GENERAL', null, 'error', 'Error al persistir registro: ' . $e->getMessage());
                $observedCount++;
            }
        }

        // 6. Ejecutar vinculación automática e idempotente de gestiones históricas correspondientes
        $this->linkService->linkUnlinkedInteractions(
            periodCode: $periodCode,
            portfolioCode: null
        );

        $importStatus = ($observedCount === 0)
            ? FileImport::STATUS_COMPLETED
            : ($validCount > 0 ? FileImport::STATUS_OBSERVED : FileImport::STATUS_FAILED);

        $import->update([
            'valid_rows' => $validCount,
            'observed_rows' => $observedCount,
            'status' => $importStatus,
        ]);

        return $import;
    }

    /**
     * Procesa la importación de un archivo de pagos bancarios.
     * Estructura: CODIGO | ASESORES | FECHA | MONTO | OPERACIÓN
     */
    public function processPayments(
        UploadedFile|string $fileOrContent,
        string $fileName,
        string $periodCode,
        ?User $user = null
    ): FileImport {
        $rows = $this->parseFileContent($fileOrContent);
        $fileHash = is_string($fileOrContent) ? hash('sha256', $fileOrContent) : hash_file('sha256', $fileOrContent->getRealPath());

        $import = FileImport::create([
            'file_type' => FileImport::TYPE_PAYMENTS,
            'file_name' => $fileName,
            'file_hash' => $fileHash,
            'period' => $periodCode,
            'total_rows' => count($rows),
            'valid_rows' => 0,
            'observed_rows' => 0,
            'status' => 'processing',
            'imported_by_user_id' => $user?->id,
        ]);

        if (empty($rows)) {
            $import->update([
                'status' => FileImport::STATUS_FAILED,
                'error_message' => 'El archivo de pagos está vacío.',
            ]);
            return $import;
        }

        $headers = array_shift($rows);
        $import->update(['total_rows' => count($rows)]);
        $headerMap = $this->mapHeaders($headers);

        $validCount = 0;
        $observedCount = 0;

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;
            if (empty(array_filter($row))) {
                continue;
            }

            $rawCode = $this->getValue($row, $headerMap, ['CODIGO', 'CODIGO_PAGO', 'CUENTA', 'ID_DEUDOR']);
            $advisorRaw = $this->getValue($row, $headerMap, ['ASESORES', 'ASESOR', 'GESTOR']);
            $dateRaw = $this->getValue($row, $headerMap, ['FECHA', 'FECHA_PAGO', 'FECHA_ABONO']);
            $amountRaw = $this->getValue($row, $headerMap, ['MONTO', 'IMPORTE', 'TOTAL_PAGO']);
            $operationNumber = $this->getValue($row, $headerMap, ['OPERACIÓN', 'OPERACION', 'NRO_OP', 'VOUCHER']);

            if (empty($rawCode) || empty($amountRaw)) {
                $this->addObservation($import->id, $rowNumber, 'CODIGO/MONTO', null, 'error', 'Fila sin código de identificación o sin monto de pago.');
                $observedCount++;
                continue;
            }

            $amount = (float) str_replace([',', ' '], '', $amountRaw);
            if ($amount <= 0) {
                $this->addObservation($import->id, $rowNumber, 'MONTO', $amountRaw, 'error', 'Monto de abono debe ser mayor a cero.');
                $observedCount++;
                continue;
            }

            $paymentDate = Carbon::now('America/Lima')->toDateString();
            if ($dateRaw) {
                try {
                    $paymentDate = Carbon::parse($dateRaw)->toDateString();
                } catch (Exception) {}
            }

            // Detección de duplicado por nro de operación bancaria y fecha
            $opCode = $operationNumber ? trim($operationNumber) : 'OP-' . substr(md5("{$rawCode}-{$paymentDate}-{$amount}"), 0, 8);
            $duplicate = Payment::where('operation_number', $opCode)->where('payment_date', $paymentDate)->first();
            if ($duplicate) {
                $this->addObservation($import->id, $rowNumber, 'OPERACIÓN', $opCode, 'warning', "Operación {$opCode} ya registrada previamente. Duplicado evitado.");
                $observedCount++;
                continue;
            }

            // Homologación de cliente a partir de CODIGO (ej. 27834618-TRUJILLO)
            $extractedDoc = null;
            if (preg_match('/^(\d{8,11})/', trim($rawCode), $matches)) {
                $extractedDoc = $matches[1];
            }

            $client = null;
            if ($extractedDoc) {
                $client = Client::where('document_number', $extractedDoc)->first();
            }
            if (! $client) {
                $client = Client::whereHas('accounts', function ($q) use ($rawCode) {
                    $q->where('account_number', $rawCode);
                })->first();
            }

            $advisor = $this->resolveAdvisor($advisorRaw);

            $payment = Payment::create([
                'file_import_id' => $import->id,
                'client_id' => $client?->id,
                'portfolio_id' => $client?->accounts()->first()?->portfolio_id ?? 1,
                'advisor_id' => $advisor?->id ?? $client?->accounts()->first()?->assignments()->first()?->advisor_id,
                'client_account_id' => $client?->accounts()->first()?->id,
                'account_code_raw' => $rawCode,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'channel' => 'Ventanilla BCP',
                'operationNumber' => $opCode,
                'operation_number' => $opCode,
                'advisor_name_raw' => $advisorRaw,
                'reconciliation_status' => Payment::STATUS_UNMATCHED,
                'reconciled' => false,
            ]);

            if (! $client) {
                $this->addObservation($import->id, $rowNumber, 'CODIGO', $rawCode, 'warning', "Código '{$rawCode}' no coincide directamente con clientes existentes. Registrado como pendiente de conciliación.");
                $observedCount++;
            }

            $validCount++;
        }

        // Ejecutar conciliación automática con promesas de pago
        $this->promiseService->autoReconcilePayments();

        $status = ($observedCount === 0)
            ? FileImport::STATUS_COMPLETED
            : ($validCount > 0 ? FileImport::STATUS_OBSERVED : FileImport::STATUS_FAILED);

        $import->update([
            'valid_rows' => $validCount,
            'observed_rows' => $observedCount,
            'status' => $status,
        ]);

        return $import;
    }

    /**
     * Parsea archivos CSV, TSV y XLSX tolerando comas, punto y coma o tabuladores.
     */
    protected function parseFileContent(UploadedFile|string $fileOrContent): array
    {
        // 1. Detección de XLSX mediante extensión o magic bytes PK\x03\x04
        if ($fileOrContent instanceof UploadedFile) {
            $ext = strtolower($fileOrContent->getClientOriginalExtension());
            if ($ext === 'xlsx' || $this->isZipArchive($fileOrContent->getRealPath())) {
                return $this->parseXlsxFile($fileOrContent->getRealPath());
            }
            $content = file_get_contents($fileOrContent->getRealPath());
        } elseif (is_string($fileOrContent) && file_exists($fileOrContent)) {
            if (str_ends_with(strtolower($fileOrContent), '.xlsx') || $this->isZipArchive($fileOrContent)) {
                return $this->parseXlsxFile($fileOrContent);
            }
            $content = file_get_contents($fileOrContent);
        } elseif (is_string($fileOrContent) && str_starts_with($fileOrContent, "PK\x03\x04")) {
            $temp = tempnam(sys_get_temp_dir(), 'xlsx_');
            file_put_contents($temp, $fileOrContent);
            $rows = $this->parseXlsxFile($temp);
            @unlink($temp);
            return $rows;
        } else {
            $content = (string) $fileOrContent;
        }

        // 2. Procesamiento de texto CSV / TSV
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $lines = explode("\n", trim($content));

        if (empty($lines)) {
            return [];
        }

        // Detección automática de delimitador (;, ,, \t, |)
        $firstLine = $lines[0];
        $delimiters = [';', ',', "\t", '|'];
        $bestDelimiter = ';';
        $maxCount = 0;
        foreach ($delimiters as $delim) {
            $count = substr_count($firstLine, $delim);
            if ($count > $maxCount) {
                $maxCount = $count;
                $bestDelimiter = $delim;
            }
        }

        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') continue;
            $rows[] = str_getcsv($line, $bestDelimiter);
        }

        return $rows;
    }

    protected function isZipArchive(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if (! $fh) return false;
        $bytes = fread($fh, 4);
        fclose($fh);
        return $bytes === "PK\x03\x04";
    }

    protected function parseXlsxFile(string $filePath): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            return [];
        }

        $sharedStrings = [];
        $stringsXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($stringsXml !== false) {
            $xml = @simplexml_load_string($stringsXml);
            if ($xml) {
                foreach ($xml->si as $val) {
                    if (isset($val->t)) {
                        $sharedStrings[] = (string) $val->t;
                    } elseif (isset($val->r)) {
                        $str = '';
                        foreach ($val->r as $run) {
                            $str .= (string) $run->t;
                        }
                        $sharedStrings[] = $str;
                    } else {
                        $sharedStrings[] = '';
                    }
                }
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        if ($sheetXml === false) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (str_starts_with($name, 'xl/worksheets/sheet') && str_ends_with($name, '.xml')) {
                    $sheetXml = $zip->getFromIndex($i);
                    break;
                }
            }
        }
        $zip->close();

        if ($sheetXml === false) {
            return [];
        }

        $xml = @simplexml_load_string($sheetXml);
        if (! $xml || ! isset($xml->sheetData)) {
            return [];
        }

        $rows = [];
        foreach ($xml->sheetData->row as $r) {
            $rowCells = [];
            $colIndex = 0;
            foreach ($r->c as $c) {
                $cellRef = (string) $c['r'];
                preg_match('/^[A-Z]+/', $cellRef, $matches);
                $colLetter = $matches[0] ?? '';
                $targetCol = $this->columnLetterToIndex($colLetter);

                while ($colIndex < $targetCol) {
                    $rowCells[] = '';
                    $colIndex++;
                }

                $type = (string) ($c['t'] ?? '');
                $val = '';
                if ($type === 's') {
                    $idx = (int) $c->v;
                    $val = $sharedStrings[$idx] ?? '';
                } elseif ($type === 'inlineStr' && isset($c->is->t)) {
                    $val = (string) $c->is->t;
                } elseif (isset($c->v)) {
                    $val = (string) $c->v;
                }

                $rowCells[] = $val;
                $colIndex++;
            }
            $rows[] = $rowCells;
        }

        return $rows;
    }

    protected function columnLetterToIndex(string $letter): int
    {
        $letter = strtoupper($letter);
        $len = strlen($letter);
        $index = 0;
        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letter[$i]) - ord('A') + 1);
        }
        return $index - 1;
    }

    protected function mapHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $index => $header) {
            $clean = mb_strtoupper(trim(str_replace(['"', "'", "\xEF\xBB\xBF"], '', $header)));
            $map[$clean] = $index;
        }
        return $map;
    }

    protected function getValue(array $row, array $headerMap, array $possibleNames): ?string
    {
        foreach ($possibleNames as $name) {
            if (isset($headerMap[$name])) {
                $col = $headerMap[$name];
                return isset($row[$col]) ? trim($row[$col]) : null;
            }
        }
        return null;
    }

    protected function resolvePortfolio(?string $name): ?Portfolio
    {
        if (! $name) return null;
        $clean = mb_strtoupper(trim($name));

        $p = Portfolio::where('name', $clean)->orWhere('code', $clean)->first();
        if ($p) return $p;

        $alias = PortfolioAlias::where('alias_raw', $clean)->first();
        if ($alias) return $alias->portfolio;

        // Búsqueda parcial
        return Portfolio::where('name', 'like', "%{$clean}%")->first();
    }

    protected function resolveAdvisor(?string $name): ?Advisor
    {
        if (! $name) return null;
        $clean = mb_strtoupper(trim($name));

        $adv = Advisor::where('name', $clean)->orWhere('code', $clean)->first();
        if ($adv) return $adv;

        $alias = AdvisorAlias::where('alias_raw', $clean)->first();
        if ($alias) return $alias->advisor;

        return Advisor::where('name', 'like', "%{$clean}%")->first();
    }

    protected function addObservation(
        int $importId,
        int $rowNumber,
        ?string $columnName,
        ?string $receivedValue,
        string $severity,
        string $message
    ): void {
        FileImportObservation::create([
            'file_import_id' => $importId,
            'row_number' => $rowNumber,
            'column_name' => $columnName,
            'received_value' => $receivedValue,
            'severity' => $severity,
            'issue_message' => $message,
        ]);
    }
}
