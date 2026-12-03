<?php

namespace App\Http\Requests\Citizen;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class AssignCitizenZoneManuallyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'zone_id' => [
                'bail',
                'required',
                'integer',
                'min:1',
                'exists:zones,id',
            ],
            'expected_zone_id' => [
                'present',
                'nullable',
                'integer',
                'min:1',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'zone_id.required' => 'Debes seleccionar una zona.',
            'zone_id.integer' => 'La zona seleccionada no es válida.',
            'zone_id.exists' => 'La zona seleccionada no existe.',
            'expected_zone_id.present' => 'Debes indicar tu zona actual.',
            'expected_zone_id.integer' => 'La zona actual no es válida.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Revisa los datos ingresados.',
                'errors' => $validator->errors(),
            ], 422)
        );
    }
}