<?php

namespace App\Http\Requests\Passport;

use Illuminate\Foundation\Http\FormRequest;

class AuthForget extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'email'      => 'required|string|max:64|regex:/^[\x21-\x3F\x41-\x7E]+@[\x21-\x3F\x41-\x7E]+\z/',
            'password'   => 'required|string|min:8|max:64',
            // Nhận cả số nguyên từ JSON; regex tự từ chối mảng, còn digits của Laravel 8 thì không
            'email_code' => 'required|regex:/^[0-9]{6}\z/',
        ];
    }

    public function messages()
    {
        return [
            'email.required' => __('Email can not be empty'),
            'email.string' => __('Email format is incorrect'),
            'email.max' => __('Email format is incorrect'),
            'email.regex' => __('Email format is incorrect'),
            'password.required' => __('Password can not be empty'),
            'password.min' => __('Password must be greater than 8 digits'),
            'email_code.required' => __('Email verification code cannot be empty'),
            'email_code.regex' => __('Incorrect email verification code')
        ];
    }
}
