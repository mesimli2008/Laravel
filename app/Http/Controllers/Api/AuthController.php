<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\PasswordResetCodeMail;
use App\Mail\RegistrationVerificationCodeMail;
use App\Models\ApiToken;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\BrevoEmailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    public function register(Request $request, BrevoEmailService $brevoEmailService): JsonResponse
    {
        $email = strtolower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);

        $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $existingUser = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($existingUser !== null) {
            if ($existingUser->email_verified_at !== null) {
                return response()->json(['message' => 'This email is already registered.'], 422);
            }

            $code = $this->createOtp($existingUser, OtpCode::PURPOSE_REGISTRATION);

            $mailError = $brevoEmailService->sendMailable(
                $existingUser->email,
                new RegistrationVerificationCodeMail($code),
                isHtml: false,
            );

            if ($mailError !== null) {
                return response()->json(['message' => $mailError], 502);
            }

            return response()->json([
                'message' => 'Təsdiq kodu e-poçt ünvanınıza göndərildi.',
                'user' => $existingUser,
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:4'],
            'position' => ['nullable', 'string', 'max:255'],
        ], [
            'email.unique' => 'This email is already registered.',
        ]);

        $position = match (true) {
            $validated['email'] === 'mesimlitunar2008@gmail.com' => 'Team Lead',
            ($validated['position'] ?? null) === 'Team Lead' => 'Team Member',
            default => ($validated['position'] ?? null) ?: 'Team Member',
        };

        $user = User::query()->create([
            ...$validated,
            'position' => $position,
            'password' => Hash::make($validated['password']),
            'email_verified_at' => now(),
        ]);

        $code = $this->createOtp($user, OtpCode::PURPOSE_REGISTRATION);

        $mailError = $brevoEmailService->sendMailable(
            $user->email,
            new RegistrationVerificationCodeMail($code),
            isHtml: false,
        );

        if ($mailError !== null) {
            return response()->json(['message' => $mailError], 502);
        }

        return response()->json([
            'message' => 'Təsdiq kodu e-poçt ünvanınıza göndərildi.',
            'user' => $user,
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', $validated['email'])->first();

        if ($user === null || ! Hash::check($validated['password'], $user->password)) {
            return response()->json(['message' => 'E-poçt və ya şifrə yanlışdır'], 401);
        }

        if ($validated['email'] === 'mesimlitunar2008@gmail.com' && $user->position !== 'Team Lead') {
            $user->position = 'Team Lead';
            $user->save();
        }

        return response()->json([
            'token_type' => 'Bearer',
            'token' => $this->issueToken($user),
            'user' => $user,
        ]);
    }

    public function setPassword(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'token' => ['required', 'string', 'size:64'],
                'email' => ['required', 'email', 'max:255'],
                'password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()],
            ]);

            $user = User::query()->where('email', $validated['email'])->first();

            if ($user === null) {
                return response()->json(['message' => 'Dəvət linki yanlışdır və ya vaxtı bitib'], 401);
            }

            $plainTextToken = DB::transaction(function () use ($user, $validated): ?string {
                $invite = DB::table('invite_tokens')
                    ->where('user_id', $user->id)
                    ->lockForUpdate()
                    ->first();

                if (
                    $invite === null
                    || Carbon::parse($invite->expires_at, 'UTC')->isPast()
                    || ! hash_equals($invite->token_hash, hash('sha256', $validated['token']))
                ) {
                    return null;
                }

                $user->forceFill([
                    'password' => $validated['password'],
                    'email_verified_at' => now(),
                ])->save();

                DB::table('invite_tokens')->where('user_id', $user->id)->delete();
                ApiToken::query()->where('user_id', $user->id)->delete();

                return $this->issueToken($user);
            });

            if ($plainTextToken === null) {
                return response()->json(['message' => 'Dəvət linki yanlışdır və ya vaxtı bitib'], 401);
            }

            return response()->json([
                'token_type' => 'Bearer',
                'token' => $plainTextToken,
                'user' => $user->refresh(),
            ]);
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => $exception->errors(),
            ], 422);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => $exception->getMessage()], 500);
        }
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'digits:6'],
        ]);
        $user = User::query()->where('email', $validated['email'])->first();

        if ($user === null) {
            return response()->json(['message' => 'Təsdiq kodu yanlışdır və ya vaxtı bitib.'], 401);
        }

        $verified = DB::transaction(function () use ($user, $validated): bool {
            $otp = OtpCode::query()
                ->where('user_id', $user->id)
                ->where('purpose', OtpCode::PURPOSE_REGISTRATION)
                ->lockForUpdate()
                ->first();

            if ($otp === null || ! $this->isValidOtp($otp, $validated['code'])) {
                return false;
            }

            $otp->delete();
            $user->forceFill(['email_verified_at' => now()])->save();

            return true;
        });

        if (! $verified) {
            return response()->json(['message' => 'Təsdiq kodu yanlışdır və ya vaxtı bitib.'], 401);
        }

        return response()->json([
            'token_type' => 'Bearer',
            'token' => $this->issueToken($user),
            'user' => $user,
        ]);
    }

    public function forgotPassword(Request $request, BrevoEmailService $brevoEmailService): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);
        $user = User::query()->where('email', $validated['email'])->first();

        if ($user !== null) {
            $code = $this->createOtp($user, OtpCode::PURPOSE_PASSWORD_RESET);

            $brevoEmailService->sendMailable(
                $user->email,
                new PasswordResetCodeMail($code),
                isHtml: false,
            );
        }

        return response()->json([
            'message' => 'E-poçt mövcuddursa, şifrə yeniləmə kodu göndərildi.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:8'],
        ]);
        $user = User::query()->where('email', $validated['email'])->first();

        if ($user === null) {
            return response()->json(['message' => 'Təsdiq kodu yanlışdır və ya vaxtı bitib.'], 401);
        }

        $reset = DB::transaction(function () use ($user, $validated): bool {
            $otp = OtpCode::query()
                ->where('user_id', $user->id)
                ->where('purpose', OtpCode::PURPOSE_PASSWORD_RESET)
                ->lockForUpdate()
                ->first();

            if ($otp === null || ! $this->isValidOtp($otp, $validated['code'])) {
                return false;
            }

            $user->password = $validated['password'];
            $user->save();
            $otp->delete();
            ApiToken::query()->where('user_id', $user->id)->delete();

            return true;
        });

        if (! $reset) {
            return response()->json(['message' => 'Təsdiq kodu yanlışdır və ya vaxtı bitib.'], 401);
        }

        return response()->json(['message' => 'Şifrə uğurla yeniləndi.']);
    }

    private function createOtp(User $user, string $purpose): string
    {
        $code = (string) random_int(100000, 999999);

        OtpCode::query()->updateOrCreate(
            ['user_id' => $user->id, 'purpose' => $purpose],
            [
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes(10),
                'attempts' => 0,
            ],
        );

        return $code;
    }

    private function issueToken(User $user): string
    {
        $plainTextToken = Str::random(64);

        ApiToken::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainTextToken),
            'expires_at' => now()->addDays(30),
        ]);

        return $plainTextToken;
    }

    private function isValidOtp(OtpCode $otp, string $code): bool
    {
        if (! $otp->expires_at->isFuture() || $otp->attempts >= 5) {
            $otp->delete();

            return false;
        }

        if (! Hash::check($code, $otp->code_hash)) {
            $otp->increment('attempts');

            if ($otp->refresh()->attempts >= 5) {
                $otp->delete();
            }

            return false;
        }

        return true;
    }
}
