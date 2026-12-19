<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\Phone;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    public const MAX_ATTEMPTS = 5;

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string'],
        ];
    }

    public function attributes(): array
    {
        return ['phone' => 'numéro de téléphone', 'password' => 'mot de passe'];
    }

    public function phone(): string
    {
        return Phone::normalize((string) $this->input('phone'));
    }

    /**
     * @throws ValidationException
     */
    public function authenticate(): User
    {
        $this->ensureIsNotRateLimited();

        $user = User::with('shop')->where('phone', $this->phone())->first();

        if (! $user || ! Hash::check((string) $this->input('password'), $user->password)) {
            RateLimiter::hit($this->throttleKey(), 60);
            event(new Failed('web', $user, ['phone' => $this->phone()]));

            throw ValidationException::withMessages(['phone' => 'Numéro ou mot de passe incorrect.']);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages(['phone' => 'Ce compte est désactivé. Adressez-vous au patron.']);
        }

        if ($user->shop && ! $user->shop->is_active) {
            throw ValidationException::withMessages(['phone' => 'Votre boutique est archivée. Adressez-vous au patron.']);
        }

        RateLimiter::clear($this->throttleKey());
        Auth::login($user);

        return $user;
    }

    /**
     * @throws ValidationException
     */
    private function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), self::MAX_ATTEMPTS)) {
            return;
        }

        event(new Lockout($this));
        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'phone' => "Trop de tentatives. Réessayez dans {$seconds} secondes.",
        ]);
    }

    public function throttleKey(): string
    {
        return $this->phone().'|'.$this->ip();
    }
}
