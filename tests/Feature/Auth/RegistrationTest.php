<?php

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('registering for Pro opens the local subscription page before any Checkout', function () {
    $response = $this->post('/register', [
        'name' => 'Test User', 'email' => 'pro@example.test',
        'password' => 'password', 'password_confirmation' => 'password', 'plan' => 'pro',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('billing.index', ['plan' => 'pro']));
    $this->get(route('billing.index', ['plan' => 'pro']))->assertOk()->assertSee('Continuer vers l’abonnement Pro');
    expect(auth()->user()->stripeId())->toBeNull();
});

test('registration keeps the Pro choice and safe fields after validation errors', function () {
    $page = route('register', ['plan' => 'pro']);
    $this->from($page)->post(route('register'), [
        'name' => 'Compte fictif', 'email' => 'test@example.test',
        'password' => 'fixture-password', 'password_confirmation' => 'different', 'plan' => 'pro',
    ])->assertRedirect($page)->assertSessionHasErrors('password');

    $this->get($page)->assertOk()
        ->assertSee('Les deux mots de passe doivent correspondre.')
        ->assertSee('aria-describedby="password-errors"', false)
        ->assertSee('name="plan" value="pro"', false)
        ->assertSee('value="Compte fictif"', false)
        ->assertSee('value="test@example.test"', false)
        ->assertDontSee('fixture-password');

    $this->assertGuest();
});

test('registration does not forward an unavailable offer', function () {
    $this->get(route('register', ['plan' => 'business']))->assertOk()
        ->assertDontSee('Offre sélectionnée')->assertDontSee('name="plan"', false);
    $this->get(route('register', ['plan' => ['pro']]))->assertOk()
        ->assertDontSee('name="plan"', false);
});
