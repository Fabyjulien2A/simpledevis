<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:' . User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'plan' => ['nullable', 'in:pro'],
        ], [
            'name.required' => 'Renseignez votre nom.',
            'name.max' => 'Votre nom ne doit pas dépasser 255 caractères.',
            'email.required' => 'Renseignez votre adresse e-mail.',
            'email.lowercase' => 'Saisissez votre adresse e-mail en minuscules.',
            'email.email' => 'Saisissez une adresse e-mail valide.',
            'email.max' => 'Votre adresse e-mail ne doit pas dépasser 255 caractères.',
            'email.unique' => 'Un compte utilise déjà cette adresse e-mail.',
            'password.required' => 'Renseignez votre mot de passe.',
            'password.confirmed' => 'Les deux mots de passe doivent correspondre.',
            'password.min' => 'Votre mot de passe doit comporter au moins :min caractères.',
            'plan.in' => 'Cette offre est indisponible. Vous pouvez créer un compte gratuit ou choisir Pro sur la page Tarifs.',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        event(new Registered($user));

        Auth::login($user);

        if ($request->plan === 'pro') {
            return redirect()->route('billing.index', ['plan' => 'pro']);
        }

        // Sinon inscription classique -> plan gratuit
        return redirect(route('dashboard', absolute: false));
    }
}
