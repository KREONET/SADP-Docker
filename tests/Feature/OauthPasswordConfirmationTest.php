<?php

use App\Livewire\Profile\Index as ProfileIndex;
use App\Models\InstanceSettings;
use App\Models\OauthIdentity;
use App\Models\OauthSetting;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Once;
use Laravel\Socialite\Facades\Socialite;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('app.maintenance.store', 'array');
    config()->set('app.maintenance.driver', 'file');

    InstanceSettings::forceCreate([
        'id' => 0,
        'is_registration_enabled' => false,
    ]);

    Once::flush();

    OauthSetting::create([
        'provider' => 'authentik',
        'client_id' => 'client-id',
        'client_secret' => 'client-secret',
        'redirect_uri' => 'https://coolify.example.com/auth/authentik/callback',
        'base_url' => 'https://authentik.example.com',
        'enabled' => true,
    ]);
});

function linkAuthentikIdentityForConfirmation(User $user, string $providerUserId): OauthIdentity
{
    return OauthIdentity::create([
        'user_id' => $user->id,
        'provider' => 'authentik',
        'issuer' => 'https://authentik.example.com',
        'provider_user_id' => $providerUserId,
        'email' => $user->email,
    ]);
}

describe('confirmation requirement', function () {
    it('skips the password for a user with a password and a linked identity', function () {
        $user = User::factory()->create(['password' => Hash::make('secret-password')]);
        linkAuthentikIdentityForConfirmation($user, 'authentik-id');
        $this->actingAs($user);

        expect($user->requiresPasswordConfirmation())->toBeFalse()
            ->and(shouldSkipPasswordConfirmation())->toBeTrue()
            ->and(verifyPasswordConfirmation(''))->toBeTrue()
            ->and(verifyPasswordConfirmation('wrong-password'))->toBeTrue();
    });

    it('skips the password for a user with a linked identity and no password', function () {
        $user = User::factory()->create();
        $user->forceFill(['password' => null])->save();
        linkAuthentikIdentityForConfirmation($user, 'authentik-id');
        $this->actingAs($user);

        expect($user->requiresPasswordConfirmation())->toBeFalse()
            ->and(shouldSkipPasswordConfirmation())->toBeTrue()
            ->and(verifyPasswordConfirmation(''))->toBeTrue();
    });

    it('requires the correct password for a user without a linked identity', function () {
        $user = User::factory()->create(['password' => Hash::make('secret-password')]);
        $this->actingAs($user);

        expect($user->requiresPasswordConfirmation())->toBeTrue()
            ->and(shouldSkipPasswordConfirmation())->toBeFalse()
            ->and(verifyPasswordConfirmation('wrong-password'))->toBeFalse()
            ->and(verifyPasswordConfirmation(''))->toBeFalse()
            ->and(verifyPasswordConfirmation(['secret-password']))->toBeFalse()
            ->and(verifyPasswordConfirmation('secret-password'))->toBeTrue();
    });

    it('keeps skipping confirmation for a user without a password and without an identity', function () {
        $user = User::factory()->create();
        $user->forceFill(['password' => null])->save();
        $this->actingAs($user);

        expect($user->requiresPasswordConfirmation())->toBeFalse()
            ->and(shouldSkipPasswordConfirmation())->toBeTrue();
    });

    it('skips the password for everyone when two-step confirmation is disabled', function () {
        InstanceSettings::query()->update(['disable_two_step_confirmation' => true]);
        Once::flush();
        $user = User::factory()->create(['password' => Hash::make('secret-password')]);
        $this->actingAs($user);

        expect(shouldSkipPasswordConfirmation())->toBeTrue()
            ->and(verifyPasswordConfirmation('wrong-password'))->toBeTrue();
    });
});

describe('oauth confirmation route', function () {
    it('no longer exists', function () {
        $user = User::factory()->create();
        linkAuthentikIdentityForConfirmation($user, 'authentik-id');

        expect(Route::has('auth.confirm'))->toBeFalse();

        Socialite::shouldReceive('driver')->never();

        // The path falls through to the catch-all route and stays inside Coolify.
        $response = $this->actingAs($user)->get('/auth/authentik/confirm');

        $response->assertRedirect();
        expect($response->headers->get('Location'))->toStartWith(url('/'));
    });

    it('keeps the normal login flow and does not mark the session as password confirmed', function () {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        linkAuthentikIdentityForConfirmation($user, 'owner-authentik-id');

        $provider = Mockery::mock();
        $provider->shouldReceive('setConfig')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn((object) [
            'email' => 'owner@example.com',
            'name' => 'Provider User',
            'id' => 'owner-authentik-id',
            'user' => ['email_verified' => true],
        ]);
        Socialite::shouldReceive('driver')->with('authentik')->andReturn($provider);

        $this->get(route('auth.callback', 'authentik'))->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        expect(session('auth.password_confirmed_at'))->toBeNull();
    });
});

describe('two-factor setup', function () {
    beforeEach(function () {
        $this->team = Team::factory()->create(['show_boarding' => false]);
    });

    it('asks a user with a linked identity and no password to set a password before enabling 2fa', function () {
        $user = User::factory()->create();
        $user->forceFill(['password' => null])->save();
        $this->team->members()->attach($user, ['role' => 'owner']);
        linkAuthentikIdentityForConfirmation($user, 'authentik-id');

        $this->actingAs($user)
            ->withSession(['currentTeam' => $this->team])
            ->post(route('two-factor.enable'))
            ->assertRedirect(route('password.confirm'));

        expect($user->fresh()->two_factor_secret)->toBeNull();
    });

    it('sends a user with a linked identity to the password confirmation before a 2fa change on the profile page', function (string $method) {
        $user = User::factory()->create(['name' => 'SSO user', 'password' => Hash::make('secret-password')]);
        $user->forceFill([
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
        $this->team->members()->attach($user, ['role' => 'owner']);
        linkAuthentikIdentityForConfirmation($user, 'authentik-id');
        $this->actingAs($user)->withSession(['currentTeam' => $this->team]);
        session(['currentTeam' => $this->team]);

        Livewire::test(ProfileIndex::class)
            ->call($method, '')
            ->assertRedirect(route('password.confirm'));

        $user->refresh();
        expect($user->two_factor_confirmed_at)->not->toBeNull()
            ->and(decrypt($user->two_factor_secret))->toBe('secret')
            ->and(session('url.intended'))->toBe(route('profile'));
    })->with(['disableTwoFactor', 'regenerateRecoveryCodes', 'enableTwoFactor']);

    it('lets a user with a linked identity change 2fa on the profile page after a recent password confirmation', function () {
        $user = User::factory()->create(['name' => 'SSO user', 'password' => Hash::make('secret-password')]);
        $secret = app(Google2FA::class)->generateSecretKey();
        $user->forceFill([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
        $this->team->members()->attach($user, ['role' => 'owner']);
        linkAuthentikIdentityForConfirmation($user, 'authentik-id');
        $this->actingAs($user)->withSession(['currentTeam' => $this->team]);
        session(['currentTeam' => $this->team, 'auth.password_confirmed_at' => time()]);

        Livewire::test(ProfileIndex::class)
            // An SSO user with two-factor authentication also confirms with a current code in the dialog.
            ->call('disableTwoFactor', app(Google2FA::class)->getCurrentOtp($secret))
            ->assertRedirect(route('profile'));

        expect($user->fresh()->two_factor_secret)->toBeNull();
    });

    it('still asks a password user without a linked identity to confirm the password', function () {
        $user = User::factory()->create(['password' => Hash::make('secret-password')]);
        $this->team->members()->attach($user, ['role' => 'owner']);

        $this->actingAs($user)
            ->withSession(['currentTeam' => $this->team])
            ->post(route('two-factor.enable'))
            ->assertRedirect(route('password.confirm'));

        expect($user->fresh()->two_factor_secret)->toBeNull();
    });
});
