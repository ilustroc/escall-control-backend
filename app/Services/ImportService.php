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
        protected PaymentPromiseService $promiseService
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

            $docNumber = $this->getValue($row, $headerMap, ['DOCUMENTO', 'DNI', 'RUC', 'NUM_DOC', 'CLIENTE_DOC']);
            $fullName = $this->getValue($row, $headerMap, ['TITULAR', 'NOMBRE', 'CLIENTE', 'NOMBRES']);
            $accountNumber = $this->getValue($row, $headerMap, ['CADENA', 'CUENTA', 'NUM_CUENTA', 'CODIGO_CUENTA', 'CODIGO']);
            $totalDebtRaw = $this->getValue($row, $headerMap, ['DEUDA_TOTAL', 'TOTAL_DEUDA', 'DEUDA', 'SALDO_TOTAL', 'MONTO_DEUDA']);
            $capitalRaw = $this->getValue($row, $headerMap, ['CAPITAL', 'SALDO_CAPITAL']);
            $interestRaw = $this->getValue($row, $headerMap, ['INTERESES', 'INTERES']);
            $portfolioNameRaw = $this->getValue($row, $headerMap, ['ENTIDAD', 'CARTERA', 'BANCO']);
            $advisorNameRaw = $this->getValue($row, $headerMap, ['ASESOR', 'GESTOR', 'ASESOR_ASIGNADO']);
            $phone = $this->getValue($row, $headerMap, ['TELEFONO', 'CELULAR', 'TEL_1']);
            $altPhone = $this->getValue($row, $headerMap, ['TELEFONO2', 'TEL_2', 'CELULAR2']);
            $email = $this->getValue($row, $headerMap, ['EMAIL', 'CORREO']);
            $department = $this->getValue($row, $headerMap, ['DEPARTAMENTO', 'CIUDAD', 'REGION']);

            // Validaciones por fila
            if (empty($docNumber)) {
                $this->addObservation($import->id, $rowNumber, 'DOCUMENTO', null, 'error', 'Documento de identidad obligatorio no encontrado');
                $observedCount++;
                continue;
            }

            // Preservar ceros iniciales como string
            $docNumber = str_pad(trim((string) $docNumber), 8, '0', STR_PAD_LEFT);
            $totalDebt = (float) str_replace([',', ' '], '', $totalDebtRaw ?? '0');
            $capital = (float) str_replace([',', ' '], '', $capitalRaw ?? '0');
            $interest = (float) str_replace([',', ' '], '', $interestRaw ?? '0');
            if ($capital === 0.0 && $totalDebt > 0) {
                $capital = $totalDebt * 0.85;
                $interest = $totalDebt * 0.15;
            }

            try {
                DB::transaction(function () use (
                    $docNumber,
                    $fullName,
                    $accountNumber,
                    $totalDebt,
                    $capital,
                    $interest,
                    $portfolioNameRaw,
                    $advisorNameRaw,
                    $phone,
                    $altPhone,
                    $email,
                    $department,
                    $period,
                    &$validCount,
                    &$observedCount,
                    $import,
                    $rowNumber
                ) {
                    // 1. Cliente
                    $client = Client::updateOrCreate(
                        ['document_number' => $docNumber],
                        [
                            'document_type' => strlen($docNumber) === 11 ? 'RUC' : 'DNI',
                            'full_name' => $fullName ? mb_strtoupper(trim($fullName)) : "CLIENTE {$docNumber}",
                            'phone' => $phone ? trim($phone) : null,
                            'alt_phone' => $altPhone ? trim($altPhone) : null,
                            'email' => $email ? trim($email) : null,
                            'department' => $department ? mb_strtoupper(trim($department)) : null,
                        ]
                    );

                    // 2. Homologación de Cartera
                    $portfolio = $this->resolvePortfolio($portfolioNameRaw);

                    // 3. Cuenta de Deudor
                    $accCode = $accountNumber ? trim($accountNumber) : "ACC-{$docNumber}";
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
                            'currency' => 'PEN',
                            'status' => 'activa',
                        ]
                    );

                    // 4. Homologación de Asesor
                    $advisor = $this->resolveAdvisor($advisorNameRaw);
                    if (! $advisor && $advisorNameRaw) {
                        $this->addObservation($import->id, $rowNumber, 'ASESOR', $advisorNameRaw, 'warning', "Asesor '{$advisorNameRaw}' no homologado. Asignado a asesor general.");
                    }

                    // 5. Asignación en el periodo
                    Assignment::updateOrCreate(
                        [
                            'client_account_id' => $account->id,
                            'assignment_period_id' => $period->id,
                        ],
                        [
                            'advisor_id' => $advisor?->id ?? 1,
                            'assigned_at' => Carbon::now('America/Lima'),
                            'status' => 'vigente',
                        ]
                    );

                    $validCount++;
                });
            } catch (Exception $e) {
                $this->addObservation($import->id, $rowNumber, 'GENERAL', null, 'error', 'Error al persistir registro: ' . $e->getMessage());
                $observedCount++;
            }
        }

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
     * Parsea CSV o TSV tolerando comas, punto y coma o tabuladores.
     */
    protected function parseFileContent(UploadedFile|string $fileOrContent): array
    {
        $content = is_string($fileOrContent) ? $fileOrContent : file_get_contents($fileOrContent->getRealPath());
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
