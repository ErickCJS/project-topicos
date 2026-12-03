<?php

namespace App\Http\Requests\Citizen;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

class RegisterCitizenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->email)) {
            $this->merge([
                'email' => mb_strtolower(trim($this->email)),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'dni' => [
                'required',
                'string',
                'regex:/^[0-9]{8}$/D',
                'unique:citizens,dni',
            ],

            'first_name' => [
                'required',
                'string',
                'max:100',
            ],

            'last_name' => [
                'required',
                'string',
                'max:100',
            ],

            'email' => [
                'required',
                'string',
                'email',
                'max:150',
                'unique:citizens,email',
            ],

            'password' => [
                'bail',
                'required',
                'string',
                'min:8',
                'max:72',
                'confirmed',
                function ($attribute, $value, $fail) {
                    if (strlen($value) > 72 || str_contains($value, "\0")) {
                        $fail('La contraseña tiene una longitud o formato no permitido.');
                    }
                },
            ],

            'zone_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'dni.required' => 'Ingrese su DNI.',
            'dni.regex' => 'El DNI debe contener exactamente 8 dígitos.',
            'dni.unique' => 'El DNI ya se encuentra registrado.',

            'first_name.required' => 'Ingrese sus nombres.',
            'first_name.max' => 'Los nombres no deben superar 100 caracteres.',

            'last_name.required' => 'Ingrese sus apellidos.',
            'last_name.max' => 'Los apellidos no deben superar 100 caracteres.',

            'email.required' => 'Ingrese su correo electrónico.',
            'email.email' => 'Ingrese un correo electrónico válido.',
            'email.unique' => 'El correo ya se encuentra registrado.',

            'password.required' => 'Ingrese una contraseña.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'password.max' => 'La contraseña es demasiado extensa.',
            'password.confirmed' => 'Las contraseñas no coinciden.',

            'zone_id.prohibited' => 'La zona debe confirmarse posteriormente.',
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Revise los datos ingresados.',
                'errors' => $validator->errors(),
            ], 422)
        );
    }
}