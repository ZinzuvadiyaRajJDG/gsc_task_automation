<?php

namespace App\Http\Requests;

use App\Models\Client;
use App\Services\Gsc\ComparisonPeriods;
use App\Services\Gsc\DateRangeValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class FetchGscDataRequest extends FormRequest
{
    public function authorize(): bool
    {
        $client = Client::find($this->input('client_id'));

        return $client && $this->user()->can('fetchData', $client);
    }

    public function rules(): array
    {
        return [
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'search_type' => ['required', 'in:'.implode(',', config('gsc.search_types'))],
            'current_start' => ['required', 'date_format:Y-m-d'],
            'current_end' => ['required', 'date_format:Y-m-d'],
            'previous_start' => ['required', 'date_format:Y-m-d'],
            'previous_end' => ['required', 'date_format:Y-m-d'],
            'include_query_pages' => ['nullable', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->hasAny(['current_start', 'current_end', 'previous_start', 'previous_end'])) {
                return;
            }
            foreach (app(DateRangeValidator::class)->errors($this->periods()) as $field => $message) {
                $v->errors()->add($field, $message);
            }
        }];
    }

    public function periods(): ComparisonPeriods
    {
        return ComparisonPeriods::fromArray($this->all());
    }
}
