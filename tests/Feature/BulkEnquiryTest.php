<?php

use App\Models\BulkEnquiry;
use App\Models\User;
use App\Notifications\BulkEnquiryReceivedNotification;
use App\Services\Administration\SettingsRepository;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/** @return array<string, mixed> */
function enquiryPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ada Obi',
        'phone' => '0803 123 4567',
        'event_type' => 'wedding',
        'event_date' => now()->addMonth()->toDateString(),
        'state' => 'Anambra',
        'guests' => 300,
        'details' => '20 cartons of champagne',
    ], $overrides);
}

it('saves a request for a quote and emails the shop without repeating what was typed', function () {
    Notification::fake();
    app(SettingsRepository::class)->set('business', 'email', 'sales@shop.test');

    guest()->postJson('/api/v1/bulk-enquiries', enquiryPayload(['name' => '[Click](http://evil.test)', 'details' => '<script>x</script>Champagne']))->assertCreated();

    $enquiry = BulkEnquiry::sole();
    expect($enquiry->phone)->toBe('+2348031234567')
        ->and($enquiry->details)->toBe('xChampagne')
        ->and($enquiry->status->value)->toBe('new');

    Notification::assertSentOnDemand(BulkEnquiryReceivedNotification::class, function (BulkEnquiryReceivedNotification $notification, array $channels, AnonymousNotifiable $to) {
        $mail = (string) $notification->toMail($to)->render();

        return $to->routes['mail'] === 'sales@shop.test' && ! str_contains($mail, 'evil.test') && ! str_contains($mail, 'Champagne');
    });
});

it('still keeps the enquiry when the shop has no email address set', function () {
    Notification::fake();

    guest()->postJson('/api/v1/bulk-enquiries', enquiryPayload())->assertCreated();

    expect(BulkEnquiry::count())->toBe(1);
    Notification::assertNothingSent();
});

it('rejects an enquiry that cannot be answered', function (array $payload, string $field) {
    guest()->postJson('/api/v1/bulk-enquiries', enquiryPayload($payload))->assertUnprocessable()->assertJsonValidationErrorFor($field);

    expect(BulkEnquiry::count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'not a Nigerian mobile' => [['phone' => '12345'], 'phone'],
    'a date in the past' => [['event_date' => '2020-01-01'], 'event_date'],
    'an unknown event' => [['event_type' => 'rave'], 'event_type'],
    'no drinks described' => [['details' => ''], 'details'],
]);

it('quietly drops submissions that fill in the hidden field', function () {
    guest()->postJson('/api/v1/bulk-enquiries', enquiryPayload(['website' => 'http://spam.test']))->assertCreated();

    expect(BulkEnquiry::count())->toBe(0);
});

it('limits how often one visitor can send', function () {
    foreach (range(1, 3) as $attempt) {
        guest()->postJson('/api/v1/bulk-enquiries', enquiryPayload())->assertCreated();
    }

    guest()->postJson('/api/v1/bulk-enquiries', enquiryPayload())->assertTooManyRequests();
});

it('lets order and customer staff work through enquiries', function (string $role) {
    $enquiry = BulkEnquiry::factory()->create();
    BulkEnquiry::factory()->create()->forceFill(['status' => 'closed'])->save();
    $staff = orderStaff($role);

    asStaff($staff)->getJson('/api/v1/admin/enquiries')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $enquiry->id);
    asStaff($staff)->patchJson("/api/v1/admin/enquiries/{$enquiry->id}", ['status' => 'contacted', 'staff_note' => 'Sent a quote'])
        ->assertOk()->assertJsonPath('data.status', 'contacted');

    expect($enquiry->refresh()->staff_note)->toBe('Sent a quote');
})->with(['order-manager', 'customer-support']);

it('hides enquiries from everyone else', function () {
    BulkEnquiry::factory()->create();

    guest()->getJson('/api/v1/admin/enquiries')->assertUnauthorized();
    asStaff(User::factory()->create())->getJson('/api/v1/admin/enquiries')->assertForbidden();
    asStaff(orderStaff('content-editor'))->getJson('/api/v1/admin/enquiries')->assertForbidden();
});
