<?php

namespace App\Http\Requests\Citizen;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class DetectCitizenZoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'latitude' => [
                'bail',
                'required',
                'numeric',
                'between:-90,90',
            ],
            'longitude' => [
                'bail',
                'required',
                'numeric',
                'between:-180,180',
            ],
            'accuracy' => [
                'bail',
                'required',
                'numeric',
                'gt:0',
                'max:50',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'latitude.required' => 'La latitud es obligatoria.',
            'latitude.numeric' => 'La latitud debe ser numérica.',
            'latitude.between' => 'La latitud no es válida.',
            'longitude.required' => 'La longitud es obligatoria.',
            'longitude.numeric' => 'La longitud debe ser numérica.',
            'longitude.between' => 'La longitud no es válida.',
            'accuracy.required' => 'La precisión GPS es obligatoria.',
            'accuracy.numeric' => 'La precisión debe ser numérica.',
            'accuracy.gt' => 'La precisión GPS debe ser mayor que cero.',
            'accuracy.max' => 'La ubicación tiene poca precisión. Intenta obtenerla nuevamente.',
        ];
    }

    protected function failedValidation(
        Validator $validator
    ): void {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Revise los datos ingresados.',
                'errors' => $validator->errors(),
            ], 422)
        );
    }
}
