<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FileImportObservation extends Model
{
    use HasFactory;

    protected $table = 'file_import_observations';

    protected $fillable = [
        'file_import_id',
        'row_number',
        'column_name',
        'received_value',
        'severity',
        'issue_message',
    ];

    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
        ];
    }

    public function fileImport(): BelongsTo
    {
        return $this->belongsTo(FileImport::class);
    }
}
