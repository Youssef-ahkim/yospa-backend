<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $sanitize = static function (mixed $value): mixed {
            if (! is_string($value)) {
                return $value;
            }
            return trim(strip_tags($value));
        };

        $merged = [];
        foreach (['full_name', 'spa_name', 'city', 'team_size', 'message'] as $field) {
            if ($this->has($field)) {
                $clean = $sanitize($this->input($field));
                $merged[$field] = ($clean === '' && in_array($field, ['city', 'team_size', 'message'], true))
                    ? null
                    : $clean;
            }
        }

        if ($this->has('email') && is_string($this->input('email'))) {
            $merged['email'] = mb_strtolower(trim($this->input('email')), 'UTF-8');
        }

        if ($this->has('phone') && is_string($this->input('phone'))) {
            $merged['phone'] = trim(strip_tags($this->input('phone')));
        }

        if ($this->has('plan_interest') && is_string($this->input('plan_interest'))) {
            $merged['plan_interest'] = strtolower(trim($this->input('plan_interest')));
        }

        if (! empty($merged)) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        return [
            'website'        => ['prohibited'],
            'company_url'    => ['prohibited'],
            'full_name'      => ['required', 'string', 'max:120'],
            'spa_name'       => ['required', 'string', 'max:150'],
            'email'          => ['required', 'email:rfc', 'max:150'],
            'phone'          => ['required', 'string', 'min:8', 'max:25'],
            'city'           => ['nullable', 'string', 'max:100'],
            'branches_count' => ['nullable', 'integer', 'min:1', 'max:500'],
            'team_size'      => ['nullable', 'string', 'max:50'],
            'plan_interest'  => ['nullable', 'string', 'in:classic,premium,enterprise'],
            'message'        => ['nullable', 'string', 'max:2000'],
        ];
    }
}
