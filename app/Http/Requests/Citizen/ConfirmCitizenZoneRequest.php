<?php

namespace App\Http\Requests\Citizen;

class ConfirmCitizenZoneRequest extends DetectCitizenZoneRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'zone_id' => [
                'required',
                'integer',
                'min:1',
            ],
            'expected_zone_id' => [
                'present',
                'nullable',
                'integer',
                'min:1',
            ],
        ]);
    }

    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'zone_id.required' => 'Debes confirmar una zona.',
            'zone_id.integer' => 'La zona seleccionada no es válida.',
            'zone_id.min' => 'La zona seleccionada no es válida.',
            'expected_zone_id.present' => 'Debes indicar tu zona actual.',
            'expected_zone_id.integer' => 'La zona actual no es válida.',
            'expected_zone_id.min' => 'La zona actual no es válida.',
        ]);
    }
}
