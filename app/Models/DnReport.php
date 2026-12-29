<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DnReport extends Model
{
    protected $table = 'dn_reports';

    public const STATUS_FLOW = ['released', 'handed_to_movers', 'on_delivery', 'signed', 'returned', 'received_by_client'];

    public const STATUS_LABELS = [
        'released' => 'Released by Client',
        'handed_to_movers' => 'Handed to Movers',
        'on_delivery' => 'On Delivery to Customer',
        'signed' => 'Signed by Customer',
        'returned' => 'Returned to Jakarta',
        'received_by_client' => 'Received by Client',
    ];

    /** A DN is completed once it reaches the last stage; every earlier stage is incomplete. */
    public const COMPLETED_STATUS = 'received_by_client';

    public const STATUS_BADGES = [
        'released' => 'bg-secondary-subtle text-secondary',
        'handed_to_movers' => 'bg-warning text-dark',
        'on_delivery' => 'bg-primary-subtle text-primary',
        'signed' => 'bg-info-subtle text-info',
        'returned' => 'bg-success-subtle text-success',
        'received_by_client' => 'bg-success',
    ];

    /** Column holding the PIC name of each stage; the release stage has none. */
    public const PIC_FIELDS = [
        'handed_to_movers' => 'handed_to_movers_pic',
        'on_delivery' => 'on_delivery_pic',
        'signed' => 'signed_pic',
        'returned' => 'received_by_name',
        'received_by_client' => 'received_by_client_pic',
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
        'on_delivery_by',
        'on_delivery_at',
        'on_delivery_pic',
        'signed_by',
        'signed_at',
        'signed_pic',
        'returned_by',
        'returned_at',
        'received_by_name',
        'received_by_client_by',
        'received_by_client_at',
        'received_by_client_pic',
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
            'on_delivery_at' => 'datetime',
            'signed_at' => 'datetime',
            'returned_at' => 'datetime',
            'received_by_client_at' => 'datetime',
        ];
    }

    /**
     * One DN report can carry several DN numbers, each with its own signed PDF.
     */
    public function files(): HasMany
    {
        return $this->hasMany(DnReportFile::class, 'dn_report_id', 'id');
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

    public function onDeliveryBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'on_delivery_by', 'id');
    }

    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by', 'id');
    }

    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by', 'id');
    }

    public function receivedByClientBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_client_by', 'id');
    }

    public function nextStatus(): ?string
    {
        $index = array_search($this->status, self::STATUS_FLOW);

        return self::STATUS_FLOW[$index + 1] ?? null;
    }
}
