<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-039 2026-12-20 addendum: where every ops alert goes. An empty list
 * means every active admin (BackupFailureAlerter::recipients()).
 */
class UpdateOpsAlertEmailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $emails = $this->input('ops_alert_emails');
        if (is_array($emails)) {
            $this->merge(['ops_alert_emails' => array_values(array_filter(array_map(
                fn ($e) => is_string($e) ? mb_strtolower(trim($e)) : $e,
                $emails,
            ), fn ($e) => $e !== '' && $e !== null))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ops_alert_emails' => ['present', 'array', 'max:10'],
            'ops_alert_emails.*' => ['required', 'string', 'email:rfc', 'max:254', 'distinct'],
        ];
    }
}
