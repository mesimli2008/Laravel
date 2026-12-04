<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\PasswordResetCodeMail;
use App\Mail\RegistrationVerificationCodeMail;
use App\Models\ApiToken;
use App\Models\OtpCode;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $existingUser = User::query()->where('email', $request->input('email'))->first();

        if ($existingUser !== null) {
            if ($existingUser->email_verified_at !== null) {
                $request->validate([
                    'email' => ['unique:users,email'],
                ]);
            }

            $code = $this->createOtp($existingUser, OtpCode::PURPOSE_REGISTRATION);

            Mail::to($existingUser->email)->send(new RegistrationVerificationCodeMail($code));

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
        ]);

        $code = $this->createOtp($user, OtpCode::PURPOSE_REGISTRATION);

        Mail::to($user->email)->send(new RegistrationVerificationCodeMail($code));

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

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);
        $user = User::query()->where('email', $validated['email'])->first();

        if ($user !== null) {
            $code = $this->createOtp($user, OtpCode::PURPOSE_PASSWORD_RESET);

            Mail::to($user->email)->send(new PasswordResetCodeMail($code));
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
