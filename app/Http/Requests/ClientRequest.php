<?php

namespace App\Http\Requests;

use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Used for both create and update; the route-bound {client} (if any) is excluded from duplicate checks. */
class ClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        $client = $this->route('client');

        return $client instanceof Client ? $this->user()->can('update', $client) : $this->user()->can('create', Client::class);
    }

    protected function prepareForValidation(): void
    {
        $url = trim((string) $this->input('website_url'));
        if ($url !== '' && ! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }
        $this->merge(['website_url' => $url, 'name' => trim((string) $this->input('name'))]);
    }

    public function rules(): array
    {
        $ignore = $this->route('client')?->id;

        return [
            'name' => ['required', 'string', 'max:150', Rule::unique('clients', 'name')->ignore($ignore)],
            'website_url' => ['required', 'string', 'max:255', 'url:http,https'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'users' => ['nullable', 'array'],
            'users.*' => ['integer', Rule::exists('users', 'id')->where('role', 'member')],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->has('website_url')) {
                return;
            }
            $host = Client::normalizeHost($this->input('website_url'));
            if (! str_contains($host, '.')) {
                $v->errors()->add('website_url', 'Enter a full website address, e.g. https://example.com/.');

                return;
            }
            $dupe = Client::where('website_host', $host)->when($this->route('client'), fn ($q, $c) => $q->whereKeyNot($c->id))->first();
            if ($dupe) {
                $v->errors()->add('website_url', "A client for this website already exists ({$dupe->name}).");
            }
        }];
    }

    public function validated($key = null, $default = null)
    {
        $data = parent::validated($key, $default);
        if ($key === null) {
            $data['website_host'] = Client::normalizeHost($data['website_url']);
        }

        return $data;
    }
}
