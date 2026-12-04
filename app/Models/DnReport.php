<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DnReport extends Model
{
    protected $table = 'dn_reports';

    public const STATUS_FLOW = ['released', 'handed_to_movers', 'signed', 'returned'];

    public const STATUS_LABELS = [
        'released' => 'Released by Client',
        'handed_to_movers' => 'Handed to Movers',
        'signed' => 'Signed by Customer',
        'returned' => 'Returned to Jakarta',
    ];

    protected $fillable = [
        'no_sttb',
        'no_bp',
        'no_dn',
        'customer_id',
        'city',
        'status',
        'released_by',
        'released_at',
        'handed_to_movers_by',
        'handed_to_movers_at',
        'handed_to_movers_pic',
        'signed_by',
        'signed_at',
        'returned_by',
        'returned_at',
        'received_by_name',
        'scan_file',
        'note',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'released_at' => 'datetime',
            'handed_to_movers_at' => 'datetime',
            'signed_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by', 'id');
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by', 'id');
    }

    public function handedToMoversBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handed_to_movers_by', 'id');
    }

    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by', 'id');
    }

    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by', 'id');
    }

    public function nextStatus(): ?string
    {
        $index = array_search($this->status, self::STATUS_FLOW);

        return self::STATUS_FLOW[$index + 1] ?? null;
    }
}
