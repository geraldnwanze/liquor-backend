<?php

namespace App\Models;

use App\Enums\BulkEnquiryStatus;
use App\Enums\EventType;
use Database\Factories\BulkEnquiryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** A request for a large or event order, to be quoted by a person. Nothing is priced or reserved by it. */
#[Fillable(['name', 'phone', 'email', 'event_type', 'event_date', 'state', 'city', 'guests', 'details'])]
class BulkEnquiry extends Model
{
    /** @use HasFactory<BulkEnquiryFactory> */
    use HasFactory, HasUuids;

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'new'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['event_type' => EventType::class, 'event_date' => 'date', 'status' => BulkEnquiryStatus::class];
    }
}
