<?php

namespace App\Http\Requests\Traceroutes;

use App\Support\TracerouteSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Stored traceroute settings. Admin-only (route middleware). */
class UpdateTracerouteSettingsRequest extends FormRequest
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
            'interval_minutes' => ['required', 'integer', Rule::in(TracerouteSettings::INTERVALS)],
            'healthy_days' => ['required', 'integer', Rule::in(TracerouteSettings::HEALTHY_DAYS)],
            'alert_days' => ['required', 'integer', Rule::in(TracerouteSettings::ALERT_DAYS)],
        ];
    }
}
