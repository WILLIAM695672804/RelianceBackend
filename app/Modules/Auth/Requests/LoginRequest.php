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
            // Application mobile : session maintenue par le cookie « se souvenir de moi ».
            'remember' => 'sometimes|boolean',
        ];
    }
}