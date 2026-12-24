<?php

namespace App\Http\Requests\Cmdb;

use App\Enums\BillingPeriod;
use App\Enums\LicenseType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LicenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('edit-cmdb');
    }

    /** Les champs texte « 90, 30, 7 » et « a@x.cg ; b@y.cg » deviennent des listes avant validation. */
    protected function prepareForValidation(): void
    {
        $split = fn (?string $v, string $pattern) => array_values(array_filter(array_map('trim', preg_split($pattern, (string) $v) ?: []), fn ($x) => $x !== ''));

        $this->merge([
            'alert_days' => array_map(fn ($d) => is_numeric($d) ? (int) $d : $d, $split($this->input('alert_days_text'), '/[\s,;]+/')),
            'extra_recipients' => array_map('mb_strtolower', $split($this->input('extra_recipients_text'), '/[\s,;]+/')),
            'currency' => mb_strtoupper(trim((string) $this->input('currency', 'XAF'))) ?: 'XAF',
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:200'],
            'reference' => ['nullable', 'string', 'max:120'],
            'type' => ['required', Rule::enum(LicenseType::class)],
            'vendor_id' => ['nullable', 'exists:vendors,id'],
            'application_id' => ['nullable', 'exists:applications,id'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'metric' => ['nullable', 'string', 'max:60'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'billing_period' => ['nullable', Rule::enum(BillingPeriod::class)],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => [
                Rule::requiredIf(fn () => ! in_array($this->input('type'), [LicenseType::Perpetual->value, LicenseType::Other->value], true)),
                'nullable', 'date', 'after_or_equal:starts_at',
            ],
            'auto_renew' => ['boolean'],
            'alert_days' => ['array', 'max:12'],
            'alert_days.*' => ['integer', 'min:0', 'max:730', 'distinct'],
            'extra_recipients' => ['array', 'max:20'],
            'extra_recipients.*' => ['email', 'max:255', 'distinct'],
            'recipient_ids' => ['array'],
            'recipient_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function messages(): array
    {
        return [
            'expires_at.required' => 'Indiquez la date d\'échéance : c\'est elle qui déclenche les alertes.',
            'alert_days.*.integer' => 'Les seuils d\'alerte sont des nombres de jours, séparés par des virgules (ex. 90, 30, 7).',
            'extra_recipients.*.email' => '« :input » n\'est pas une adresse e-mail valide.',
            'currency.regex' => 'La devise s\'écrit en 3 lettres (XAF, EUR, USD…).',
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nom', 'reference' => 'référence', 'vendor_id' => 'éditeur', 'application_id' => 'application',
            'quantity' => 'quantité', 'metric' => 'unité', 'cost' => 'coût', 'currency' => 'devise',
            'billing_period' => 'périodicité', 'starts_at' => 'date de début', 'expires_at' => 'date d\'échéance',
            'alert_days.*' => 'seuil d\'alerte', 'recipient_ids.*' => 'destinataire', 'notes' => 'notes',
        ];
    }

    /** @return array<string, mixed> */
    public function licenseData(): array
    {
        $data = $this->safe()->except(['recipient_ids']);
        $data['alert_days'] = $data['alert_days'] ?: null; // vide = seuils par défaut
        $data['extra_recipients'] = $data['extra_recipients'] ?: null;

        return $data;
    }
}
