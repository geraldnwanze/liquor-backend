<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\BulkEnquiryRequest;
use App\Models\BulkEnquiry;
use App\Notifications\BulkEnquiryReceivedNotification;
use App\Services\Administration\SettingsRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Notification;

class BulkEnquiryController extends Controller
{
    public function store(BulkEnquiryRequest $request, SettingsRepository $settings): JsonResponse
    {
        $received = response()->json(['message' => "Thank you. We've received your request and will contact you with a quote."], 201);

        // A field people never see. Only a script fills it in, and it is told the same thing as everyone else.
        if ($request->filled('website')) {
            return $received;
        }

        $enquiry = BulkEnquiry::create($request->validated());

        $shop = $settings->get('business', 'email');
        if ($shop) {
            Notification::route('mail', $shop)->notify(new BulkEnquiryReceivedNotification($enquiry));
        }

        return $received;
    }
}
