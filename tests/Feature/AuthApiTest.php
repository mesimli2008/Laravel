<?php

namespace Tests\Feature;

use App\Mail\PasswordResetCodeMail;
use App\Mail\RegistrationVerificationCodeMail;
use App\Models\ApiToken;
use App\Models\OtpCode;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_login_returns_a_token_without_sending_otp(): void
    {
        Mail::fake();
        $user = User::factory()->create([
            'password' => 'correct-password',
            'email_verified_at' => null,
        ]);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'correct-password',
        ])
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $user->id);
        $token = $response->json('token');

        $this->assertNotEmpty($token);
        $this->assertDatabaseHas('api_tokens', [
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
        ]);
        $this->assertDatabaseCount('otp_codes', 0);
        Mail::assertNothingSent();

        $this->withToken($token)->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_login_rejects_an_incorrect_password_without_sending_mail(): void
    {
        Mail::fake();
        $user = User::factory()->create(['password' => 'correct-password']);

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'incorrect-password',
        ])
            ->assertUnauthorized();

        $this->assertDatabaseCount('otp_codes', 0);
        Mail::assertNothingSent();
    }

    public function test_registration_sends_hashed_otp_and_verification_issues_a_token(): void
    {
        Mail::fake();

        $registration = $this->postJson('/api/register', [
            'name' => 'New Member',
            'email' => 'new-member@example.com',
            'password' => 'new-password',
        ])
            ->assertCreated()
            ->assertJsonMissingPath('token')
            ->assertJsonPath('user.email', 'new-member@example.com');
        $user = User::query()->findOrFail($registration->json('user.id'));
        $otp = OtpCode::query()->where('user_id', $user->id)->firstOrFail();
        $code = '';

        Mail::assertSent(RegistrationVerificationCodeMail::class, function (RegistrationVerificationCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        $this->assertSame(OtpCode::PURPOSE_REGISTRATION, $otp->purpose);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertTrue(Hash::check($code, $otp->code_hash));
        $this->assertNull($user->email_verified_at);
        $this->assertDatabaseCount('api_tokens', 0);

        $loginResponse = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'new-password',
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
        $this->assertNotEmpty($loginResponse->json('token'));
        Mail::assertSentTimes(RegistrationVerificationCodeMail::class, 1);

        $response = $this->postJson('/api/verify-otp', [
            'email' => $user->email,
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $user->id);
        $token = $response->json('token');

        $this->assertNotEmpty($token);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseHas('api_tokens', [
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
        ]);
        $this->assertDatabaseMissing('otp_codes', ['user_id' => $user->id]);

        $this->withToken($token)->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $user->id);

        $this->postJson('/api/verify-otp', [
            'email' => $user->email,
            'code' => $code,
        ])->assertUnauthorized();
    }

    public function test_registering_an_existing_unverified_email_resends_a_new_otp(): void
    {
        Mail::fake();

        $firstRegistration = $this->postJson('/api/register', [
            'name' => 'Pending User',
            'email' => 'pending-user@example.com',
            'password' => 'pending-password',
        ])->assertCreated();
        $user = User::query()->findOrFail($firstRegistration->json('user.id'));
        $firstCode = '';

        Mail::assertSent(RegistrationVerificationCodeMail::class, function (RegistrationVerificationCodeMail $mail) use (&$firstCode): bool {
            $firstCode = $mail->code;

            return true;
        });
        OtpCode::query()->where('user_id', $user->id)->update(['attempts' => 3]);

        $this->postJson('/api/register', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonMissingPath('token');

        $otp = OtpCode::query()->where('user_id', $user->id)->firstOrFail();
        $latestCode = '';

        Mail::assertSentTimes(RegistrationVerificationCodeMail::class, 2);
        Mail::assertSent(RegistrationVerificationCodeMail::class, function (RegistrationVerificationCodeMail $mail) use (&$latestCode): bool {
            $latestCode = $mail->code;

            return true;
        });

        $this->assertMatchesRegularExpression('/^\d{6}$/', $firstCode);
        $this->assertSame(0, $otp->attempts);
        $this->assertTrue(Hash::check($latestCode, $otp->code_hash));
        $this->assertSame(1, OtpCode::query()->where('user_id', $user->id)->count());

        $this->postJson('/api/verify-otp', [
            'email' => $user->email,
            'code' => $latestCode,
        ])->assertOk();
    }

    public function test_forgot_password_sends_an_otp_but_does_not_disclose_unknown_email(): void
    {
        Mail::fake();
        $user = User::factory()->create();

        $this->postJson('/api/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', 'E-poçt mövcuddursa, şifrə yeniləmə kodu göndərildi.');

        $otp = OtpCode::query()
            ->where('user_id', $user->id)
            ->where('purpose', OtpCode::PURPOSE_PASSWORD_RESET)
            ->firstOrFail();
        $code = '';

        Mail::assertSent(PasswordResetCodeMail::class, function (PasswordResetCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertTrue(Hash::check($code, $otp->code_hash));

        $this->postJson('/api/forgot-password', ['email' => 'missing@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'E-poçt mövcuddursa, şifrə yeniləmə kodu göndərildi.');

        Mail::assertSentTimes(PasswordResetCodeMail::class, 1);
    }

    public function test_valid_password_reset_otp_updates_password_and_revokes_tokens(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);
        $this->createOtp($user, OtpCode::PURPOSE_PASSWORD_RESET);
        ApiToken::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'existing-api-token'),
            'expires_at' => now()->addDay(),
        ]);

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'code' => '123456',
            'password' => 'new-secure-password',
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Şifrə uğurla yeniləndi.');

        $this->assertTrue(Hash::check('new-secure-password', $user->fresh()->password));
        $this->assertDatabaseMissing('otp_codes', ['user_id' => $user->id]);
        $this->assertDatabaseCount('api_tokens', 0);
    }

    public function test_invalid_password_reset_otp_does_not_change_password(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);
        $oldPasswordHash = $user->password;
        $this->createOtp($user, OtpCode::PURPOSE_PASSWORD_RESET);

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'code' => '654321',
            'password' => 'new-secure-password',
        ])->assertUnauthorized();

        $this->assertSame($oldPasswordHash, $user->fresh()->password);
        $this->assertDatabaseHas('otp_codes', [
            'user_id' => $user->id,
            'attempts' => 1,
        ]);
    }

    public function test_five_incorrect_otp_attempts_invalidate_the_code(): void
    {
        $user = User::factory()->create();
        $this->createOtp($user, OtpCode::PURPOSE_REGISTRATION);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/verify-otp', [
                'email' => $user->email,
                'code' => '654321',
            ])->assertUnauthorized();
        }

        $this->assertDatabaseMissing('otp_codes', ['user_id' => $user->id]);
        $this->assertDatabaseCount('api_tokens', 0);
    }

    private function createOtp(User $user, string $purpose): OtpCode
    {
        return OtpCode::query()->create([
            'user_id' => $user->id,
            'purpose' => $purpose,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);
    }
}
