<?php

namespace App\Http\Requests;

use App\Enums\EventType;
use App\Support\NigerianPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkEnquiryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['name', 'email', 'state', 'city', 'details'] as $key) {
            if (is_string($this->input($key))) {
                $value = trim(strip_tags($this->input($key)));
                $merge[$key] = $value === '' ? null : $value;
            }
        }
        if (is_string($this->input('phone'))) {
            $merge['phone'] = NigerianPhone::normalize($this->input('phone')) ?? $this->input('phone');
        }
        $this->merge($merge);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'regex:/^\+234[789]\d{9}$/'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
            'event_type' => ['required', Rule::enum(EventType::class)],
            // Compared with the shop's own date, not UTC's.
            'event_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now('Africa/Lagos')->toDateString()],
            'state' => ['required', 'string', 'max:80'],
            'city' => ['nullable', 'string', 'max:80'],
            'guests' => ['nullable', 'integer', 'between:1,100000'],
            'details' => ['required', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a Nigerian mobile number, for example 0803 123 4567.',
            'event_date.after_or_equal' => 'Choose today or a later date.',
            'details.required' => 'Tell us what drinks you need.',
        ];
    }
}
