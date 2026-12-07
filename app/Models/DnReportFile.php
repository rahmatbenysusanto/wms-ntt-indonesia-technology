<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DnReportFile extends Model
{
    protected $table = 'dn_report_files';

    protected $fillable = ['dn_report_id', 'no_dn', 'scan_file', 'created_by'];

    public function report(): BelongsTo
    {
        return $this->belongsTo(DnReport::class, 'dn_report_id', 'id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }
}
