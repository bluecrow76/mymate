<?php

namespace App\Http\Requests\AsLookup;

use App\Support\AsLookupSettings;
use App\Support\OutboundHostGuard;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** AS lookup settings. Admin-only (route middleware). */
class UpdateAsLookupSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'type' => ['required', Rule::in([AsLookupSettings::LOCAL, AsLookupSettings::REMOTE])],
            'auto_update' => ['required', 'boolean'],
            'interval' => ['required', Rule::in(AsLookupSettings::INTERVALS)],
            'warn_months' => ['required', 'integer', Rule::in(AsLookupSettings::WARN_MONTHS)],
            'source_url' => ['required', 'string', 'max:500', 'url:http,https', function (string $attr, mixed $value, Closure $fail): void {
                // A name that doesn't resolve right now may still be right: the download checks again.
                if (OutboundHostGuard::inspectUrl((string) $value)->isBlocked()) {
                    $fail('The download address can\'t be a loopback, link-local or reserved address.');
                }
            }],
        ];
    }
}
