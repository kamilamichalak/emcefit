<?php

namespace App\Http\Requests;

use App\Domain\Clients\Actions\SendClientInvitation;
use App\Domain\Clients\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class ActivateAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Dostep chroni podpisany link (weryfikowany w kontrolerze), nie logowanie.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'password' => ['required', 'confirmed', Password::defaults()],
            'terms_accepted' => ['accepted'],
            'health_declaration' => ['accepted'],
        ];

        // Konto z adresem zastępczym z importu (np. @test.pl): klientka musi podać swój prawdziwy
        // e-mail — inaczej po aktywacji nie zaloguje się ani nie dostanie maila z resetem hasła.
        if ($this->needsRealEmail()) {
            $rules['email'] = [
                'required',
                'email',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && SendClientInvitation::isPlaceholderEmail($value)) {
                        $fail('Podaj swój prawdziwy adres e-mail.');
                    }
                },
                Rule::unique('users', 'email')->ignore($this->activatedClient()->user_id),
            ];
        }

        return $rules;
    }

    public function needsRealEmail(): bool
    {
        return SendClientInvitation::isPlaceholderEmail($this->activatedClient()->user->email);
    }

    /** Nowy adres e-mail do zapisania na koncie albo null, gdy konto ma już prawdziwy adres. */
    public function newEmail(): ?string
    {
        return $this->needsRealEmail() ? mb_strtolower(trim($this->string('email')->toString())) : null;
    }

    private function activatedClient(): Client
    {
        /** @var Client $client */
        $client = $this->route('client');

        return $client;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email') && is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'terms_accepted.accepted' => 'Musisz zaakceptować regulamin, aby kontynuować.',
            'health_declaration.accepted' => 'Musisz złożyć oświadczenie o braku przeciwwskazań zdrowotnych.',
            'email.required' => 'Podaj swój adres e-mail — będzie loginem do konta.',
            'email.email' => 'To nie wygląda na poprawny adres e-mail.',
            'email.unique' => 'Ten adres jest już przypisany do innego konta. Napisz do nas przez „Pomoc”, wyjaśnimy to.',
        ];
    }

    public function password(): string
    {
        return $this->string('password')->toString();
    }
}
