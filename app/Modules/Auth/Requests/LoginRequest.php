<?php

namespace App\Modules\Auth\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email'    => 'required|email',
            'password' => 'required|string',
            'code'     => 'nullable|string',
            // Jeton d'appareil reconnu (application mobile) ; le site emploie un cookie.
            'device_token' => 'nullable|string',
            'wants_device_token' => 'sometimes|boolean',
            // Application mobile : session maintenue par le cookie « se souvenir de moi ».
            'remember' => 'sometimes|boolean',
        ];
    }
}