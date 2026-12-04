<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceReportingAssessment extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['company_id', 'revision', 'period_start', 'period_end', 'facts', 'result'];

    protected function casts(): array
    {
        return ['company_id' => 'integer', 'revision' => 'integer', 'period_start' => 'date', 'period_end' => 'date', 'facts' => 'array', 'result' => 'array'];
    }
}
