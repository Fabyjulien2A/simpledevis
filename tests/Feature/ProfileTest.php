<?php

it('exports only the account business records and omits credentials and provider payloads', function () {
    $owner = \App\Models\User::factory()->create(['stripe_id' => 'cus_private_fixture']);
    $other = \App\Models\User::factory()->create();
    $owner->company()->create(['company_name' => 'Entreprise propriétaire'])->superPdpConnection()->create([
        'access_token' => 'TOKEN_NEVER_EXPORTED', 'refresh_token' => 'REFRESH_NEVER_EXPORTED', 'status' => 'connected',
    ]);
    $owner->clients()->create(['company_name' => 'Client exportable']);
    $other->clients()->create(['company_name' => 'Client autre compte']);

    $url = route('profile.export');
    $this->get($url)->assertRedirect(route('login'));
    $response = $this->actingAs($owner)->get($url)->assertOk()->assertDownload('simpledevis-donnees.json');
    $content = $response->streamedContent();
    $export = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    expect($export['clients'][0]['company_name'])->toBe('Client exportable')
        ->and($content)->not->toContain('Client autre compte', 'TOKEN_NEVER_EXPORTED', 'REFRESH_NEVER_EXPORTED', 'cus_private_fixture', 'password');
});

use App\Models\User;

it('provides a French missing page with a way back to SimpleDevis', function () {
    $this->get('/page-de-qualification-inexistante')->assertNotFound()
        ->assertSee('Page introuvable')->assertSee('Retour à l’accueil');
});

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get('/profile');

    $response->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $user->refresh();

    $this->assertSame('Test User', $user->name);
    $this->assertSame('test@example.com', $user->email);
    $this->assertNull($user->email_verified_at);
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $this->assertNotNull($user->refresh()->email_verified_at);
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete('/profile', [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/');

    $this->assertGuest();
    $this->assertNull($user->fresh());
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from('/profile')
        ->delete('/profile', [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrorsIn('userDeletion', 'password')
        ->assertRedirect('/profile');

    $this->assertNotNull($user->fresh());
});
