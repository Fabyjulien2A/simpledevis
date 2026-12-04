<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentReportingAllocation extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['revision', 'amounts'];

    protected $casts = ['revision' => 'integer', 'amounts' => 'array'];
}
