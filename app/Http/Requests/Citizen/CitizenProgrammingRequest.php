<?php

namespace App\Http\Requests\Citizen;

use App\Models\admin\Programming;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class CitizenProgrammingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $pagination = [
            'page' => ['sometimes', 'required', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
            'zone_id' => ['prohibited'],
        ];

        if ($this->routeIs('citizen.programmings.today')) {
            return array_merge($pagination, [
                'month' => ['prohibited'],
                'from' => ['prohibited'],
                'to' => ['prohibited'],
                'status' => ['prohibited'],
            ]);
        }

        return array_merge($pagination, [
            'month' => [
                'nullable',
                'date_format:Y-m',
                'prohibits:from,to',
            ],
            'from' => [
                'nullable',
                'required_with:to',
                'date_format:Y-m-d',
            ],
            'to' => [
                'nullable',
                'required_with:from',
                'date_format:Y-m-d',
                'after_or_equal:from',
            ],
            'status' => [
                'nullable',
                Rule::in([
                    Programming::STATUS_PROGRAMMED,
                    Programming::STATUS_RESCHEDULED,
                    Programming::STATUS_STARTED,
                    Programming::STATUS_FINISHED,
                ]),
            ],
        ]);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (!$this->filled('from') || !$this->filled('to')) {
                return;
            }

            $from = CarbonImmutable::parse(
                $this->input('from'),
                'America/Lima'
            );

            $to = CarbonImmutable::parse(
                $this->input('to'),
                'America/Lima'
            );

            if ($from->diffInDays($to) > 91) {
                $validator->errors()->add(
                    'to',
                    'El intervalo no puede superar los 92 días.'
                );
            }
        });
    }

    public function messages(): array
    {
        return [
            'month.date_format' => 'El mes debe tener el formato AAAA-MM.',
            'month.prohibits' => 'No combines el mes con un intervalo de fechas.',
            'from.required_with' => 'Indica la fecha inicial.',
            'from.date_format' => 'La fecha inicial debe tener el formato AAAA-MM-DD.',
            'to.required_with' => 'Indica la fecha final.',
            'to.date_format' => 'La fecha final debe tener el formato AAAA-MM-DD.',
            'to.after_or_equal' => 'La fecha final no puede ser anterior a la inicial.',
            'status.in' => 'El estado seleccionado no es válido.',
            'zone_id.prohibited' => 'La zona se obtiene de tu cuenta ciudadana.',
            'per_page.between' => 'La cantidad de registros debe estar entre 1 y 100.',
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => 'Revisa los filtros ingresados.',
            'errors' => $validator->errors(),
        ], 422));
    }
}
