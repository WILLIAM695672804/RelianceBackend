<?php

namespace App\Modules\Finance\Requests;

use App\Modules\Finance\Services\PaymentGateway\PaymentGatewayFactory;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

class RechargeWalletRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            // XAF sans décimales : NotchPay rejette les montants fractionnaires.
            'amount' => 'required|integer|min:100',
            'method' => ['required', Rule::in(PaymentGatewayFactory::methods())],
            'phone_number' => 'required_if:method,momo,om|string',
        ];
    }
}
