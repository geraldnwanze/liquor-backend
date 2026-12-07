<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\BulkEnquiryStatus;
use App\Http\Controllers\Controller;
use App\Models\BulkEnquiry;
use App\Services\Administration\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

class BulkEnquiryController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $status = $request->validate(['status' => ['nullable', Rule::enum(BulkEnquiryStatus::class)]])['status'] ?? BulkEnquiryStatus::New->value;

        $page = BulkEnquiry::query()->where('status', $status)->latest()->latest('id')->paginate(25);
        $page->getCollection()->transform(fn (BulkEnquiry $e) => $this->present($e));

        return JsonResource::collection($page);
    }

    public function update(Request $request, BulkEnquiry $enquiry): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(BulkEnquiryStatus::class)],
            'staff_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $enquiry->forceFill($data)->save();
        $this->audit->record('enquiry.updated', $enquiry, ['status' => $data['status']]);

        return response()->json(['data' => $this->present($enquiry)]);
    }

    /** @return array<string, mixed> */
    private function present(BulkEnquiry $e): array
    {
        return [
            'id' => $e->id,
            'name' => $e->name,
            'phone' => $e->phone,
            'email' => $e->email,
            'event_type' => $e->event_type->label(),
            'event_date' => $e->event_date?->toDateString(),
            'state' => $e->state,
            'city' => $e->city,
            'guests' => $e->guests,
            'details' => $e->details,
            'status' => $e->status->value,
            'staff_note' => $e->staff_note,
            'created_at' => $e->created_at->toIso8601String(),
        ];
    }
}
