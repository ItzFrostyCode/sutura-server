<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\PendingOwnerSignup;
use App\Models\RememberedDeviceToken;
use App\Models\Role;
use App\Models\User;
use App\Notifications\CustomerWelcomeNotification;
use App\Support\ActivityRecorder;
use App\Support\EmailAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $existing = User::where('email', $request->email)->first();

        // An existing row with no real password yet is a "shadow" account —
        // auto-created by a guest booking with a random, never-communicated
        // password. Let this registration claim it instead of bouncing on a
        // false-positive duplicate-email error; a fully-claimed account
        // (owner, staff, or an already-registered customer) is still blocked.
        // A shop account (owner, manager, staff) or admin is never claimable by public sign-up, even without a password yet.
        $isShopAccount = $existing && $existing->roles()->whereIn('name', ['store_owner', 'branch_manager', 'staff', 'admin'])->exists();
        if ($existing && ($existing->password_set_at !== null || $isShopAccount)) {
            return response()->json([
                'success' => false,
                'message' => 'This email is already registered. Please log in instead.',
                'errors' => ['email' => ['This email is already registered.']],
            ], 422);
        }

        // If no account exists with this email, check if an unclaimed walk-in
        // shadow account was created at the store counter matching this phone
        // number with a synthetic email (walkin_%@sutura.com):
        if (! $existing && $request->filled('phone')) {
            $canonical = \App\Support\PhoneNumber::normalize($request->phone);
            $phoneVariants = collect([$canonical, $request->phone])->filter()->unique()->values();
            if ($canonical && str_starts_with($canonical, '+63')) {
                $national = '0'.substr($canonical, 3);
                $phoneVariants->push($national, substr($canonical, 1));
            }
            $existing = User::whereIn('phone', $phoneVariants->all())
                ->where('email', 'like', 'walkin_%@sutura.com')
                ->whereNull('password_set_at')
                ->first();
        }

        if ($existing) {
            $user = $existing;
            $user->update([
                'name' => $request->name,
                'email' => $request->email,
                // Their own sign-up email is now where updates go, not the
                // (possibly shared) address staff typed for them as a walk-in.
                'contact_email' => null,
                'password' => Hash::make($request->password),
                'password_set_at' => now(),
                'phone' => $request->phone ?? $user->phone,
                'gender' => $request->gender ?? $user->gender,
            ]);
        } else {
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'password_set_at' => now(),
                'phone' => $request->phone,
                'gender' => $request->gender,
            ]);
        }

        // Public sign-up only ever makes a customer, whatever else the request says.
        $role = Role::where('name', 'customer')->first();
        if ($role && ! $user->hasRole($role->name)) {
            $user->roles()->attach($role->id);
        }

        $token = $user->createToken('auth_token')->plainTextToken;
        ActivityRecorder::forUser($request, $user, $existing ? 'account_activated' : 'account_registered', $existing ? 'Activated their account' : 'Created an account');

        try {
            $user->notify(new CustomerWelcomeNotification($user));
        } catch (\Throwable $e) {
            Log::warning("Customer welcome email failed: {$e->getMessage()}");
        }

        return response()->json([
            'success' => true,
            'message' => $existing ? 'Account activated — your previous booking history is now linked to this account.' : 'Account created successfully. A confirmation email has been sent.',
            'data' => [
                'user' => $user->load('roles:id,name'),
                'token' => $token,
                'device_token' => RememberedDeviceToken::issueForUser($user, $request->userAgent()),
            ],
        ], 201);
    }

    /**
     * "Can this email still sign up?" asked by the sign-up forms before they ask for a password. Same rule the
     * sign-ups themselves enforce (EmailAvailability). Throttled hard in routes/api.php: it does say whether an email has
     * an account, as the sign-up error always did, so it must not be usable to sweep a list of addresses.
     */
    public function checkEmail(Request $request): JsonResponse
    {
        $email = Str::lower(trim((string) $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:191']])['email']));
        // deliverable: the domain takes mail (a made-up or misspelt domain does not). The shop sign-up refuses those.
        $deliverable = \Illuminate\Support\Facades\Validator::make(['email' => $email], ['email' => 'email:dns'])->passes();

        return response()->json(['success' => true, 'data' => ['available' => ! EmailAvailability::taken($email), 'deliverable' => $deliverable]]);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->email)->first();

        // A shop owner who signed up but has not opened the emailed link has no account yet. If they know the
        // password they chose, say so, instead of the generic "incorrect" that makes them doubt their password.
        if (! $user) {
            $pending = PendingOwnerSignup::where('email', Str::lower(trim($request->email)))->whereNull('verified_at')->first();
            if ($pending && Hash::check($request->password, $pending->password)) {
                return response()->json([
                    'success' => false,
                    'code' => 'email_unconfirmed',
                    'message' => 'Please confirm your email first. Open the link we sent to '.$pending->email.' (check spam), or sign up again to get a new link.',
                ], 403);
            }
        }

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Incorrect email or password.',
            ], 401);
        }

        $roles = $user->roles()->pluck('name');

        // System Admins sign in only through the separate admin portal
        // (Admin\AdminAuthController). Same generic message as a wrong
        // password, so this public form can't be used to learn which
        // emails belong to admins.
        if ($roles->contains('admin')) {
            return response()->json([
                'success' => false,
                'message' => 'Incorrect email or password.',
            ], 401);
        }

        // Account awaiting required email verification:
        // Only checked after credentials have been verified.
        if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            return response()->json([
                'success' => false,
                'code' => 'email_unverified',
                'message' => 'Please verify your email address before signing in.',
            ], 403);
        }

        if ($user->suspended_at !== null) {
            return response()->json([
                'success' => false,
                'message' => 'This account has been suspended. Please contact SUTURA support.',
            ], 403);
        }

        if ($mismatch = $this->portalMismatch($request->input('portal'), $roles->all())) {
            return response()->json(['success' => false, 'message' => $mismatch], 422);
        }

        ActivityRecorder::forUser($request, $user, 'signed_in', 'Signed in');
        $deviceToken = RememberedDeviceToken::issueForUser($user, $request->userAgent());

        return response()->json([
            'success' => true,
            'data' => $this->issueSessionPayload($user, $deviceToken),
        ]);
    }

    /**
     * One-tap sign-in for a remembered profile on this browser using a rotated
     * device token (never a password bypass — requires a cryptographically random
     * token previously issued after full authentication).
     */
    public function quickLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
            'device_token' => ['required', 'string', 'min:32', 'max:128'],
            'portal' => ['nullable', 'string', 'in:customer,store'],
        ]);

        $user = User::find($validated['user_id']);
        if (! $user) {
            return response()->json([
                'success' => false,
                'code' => 'device_token_invalid',
                'message' => 'Your remembered profile on this browser expired. Please enter your password.',
            ], 401);
        }

        $roles = $user->roles()->pluck('name');
        if ($roles->contains('admin')) {
            return response()->json([
                'success' => false,
                'code' => 'device_token_invalid',
                'message' => 'Please enter your password to sign in.',
            ], 401);
        }

        if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            return response()->json([
                'success' => false,
                'code' => 'email_unverified',
                'message' => 'Please verify your email address before signing in.',
            ], 403);
        }

        if ($user->suspended_at !== null) {
            return response()->json([
                'success' => false,
                'message' => 'This account has been suspended. Please contact SUTURA support.',
            ], 403);
        }

        if ($mismatch = $this->portalMismatch($validated['portal'] ?? null, $roles->all())) {
            return response()->json(['success' => false, 'message' => $mismatch], 422);
        }

        $newDeviceToken = RememberedDeviceToken::rotateForUser($user->id, $validated['device_token']);
        if (! $newDeviceToken) {
            return response()->json([
                'success' => false,
                'code' => 'device_token_invalid',
                'message' => 'Your remembered profile on this browser expired. Please enter your password.',
            ], 401);
        }

        ActivityRecorder::forUser($request, $user, 'signed_in', 'Signed in with remembered profile');

        return response()->json([
            'success' => true,
            'data' => $this->issueSessionPayload($user, $newDeviceToken),
        ]);
    }

    public function rememberDevice(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->hasRole('admin')) {
            return response()->json(['success' => false, 'message' => 'Not supported for admin accounts.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'device_token' => RememberedDeviceToken::issueForUser($user, $request->userAgent()),
            ],
        ]);
    }

    public function forgetDevice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
            'device_token' => ['required', 'string', 'min:32', 'max:128'],
        ]);

        RememberedDeviceToken::revokeToken((int) $validated['user_id'], $validated['device_token']);

        return response()->json(['success' => true]);
    }

    private function issueSessionPayload(User $user, string $deviceToken): array
    {
        $token = $user->createToken('auth_token')->plainTextToken;

        $user->load('roles:id,name', 'stores');

        $staffProfile = null;
        if ($user->hasRole('staff') || $user->hasRole('branch_manager')) {
            $user->load(['staffProfile.store', 'staffProfile.branch']);
            if ($user->staffProfile) {
                $staffProfile = $user->staffProfile;
            }
        }

        $store = $user->stores->first() ?? $staffProfile?->store;
        $store?->loadMissing('owner:id,name,email');

        return [
            'user' => $user,
            'staff_profile' => $staffProfile,
            'store' => $store,
            'token' => $token,
            'device_token' => $deviceToken,
        ];
    }

    /**
     * The Sign In page's Customer / Shop Owner switch. Only checked after
     * the password is verified, so it reveals nothing to a guesser; it just
     * points a real user at the tab their account actually belongs to.
     */
    private function portalMismatch(?string $portal, array $roles): ?string
    {
        $isStoreSide = array_intersect($roles, ['store_owner', 'branch_manager', 'staff']) !== [];
        $isCustomer = in_array('customer', $roles, true);

        if ($portal === 'customer' && ! $isCustomer && $isStoreSide) {
            return 'This is a shop account. Switch to the Shop tab to sign in.';
        }
        if ($portal === 'store' && ! $isStoreSide) {
            return 'This is a customer account. Switch to the Customer tab to sign in.';
        }

        return null;
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $user = User::where('email', $request->email)->first();

        // If the email is not registered, do not generate a token or send an email.
        // Return a consistent generic response to prevent account enumeration.
        if (! $user) {
            return response()->json([
                'success' => true,
                'message' => 'If an account exists for this email, you’ll receive password-reset instructions.',
            ]);
        }

        if ($user->suspended_at !== null) {
            return response()->json([
                'success' => false,
                'message' => 'This account has been suspended. Please contact SUTURA support.',
            ], 403);
        }

        if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            return response()->json([
                'success' => false,
                'code' => 'email_unverified',
                'message' => 'Please verify your email address before requesting a password reset.',
            ], 403);
        }

        try {
            $status = Password::sendResetLink($request->only('email'));

            if ($status === Password::RESET_LINK_SENT) {
                return response()->json([
                    'success' => true,
                    'message' => 'If an account exists for this email, you’ll receive password-reset instructions.',
                ]);
            }

            if ($status === Password::RESET_THROTTLED) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please wait a moment before requesting another password reset link.',
                ], 429);
            }

            return response()->json([
                'success' => false,
                'message' => 'Unable to send password reset instructions. Please try again later.',
            ], 500);
        } catch (\Throwable $e) {
            Log::error("Password reset mail delivery failed for {$request->email}: {$e->getMessage()}");

            return response()->json([
                'success' => false,
                'message' => 'Email delivery failed. Please check your internet connection or mail service configuration and try again.',
            ], 503);
        }
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                // Choosing a password via a reset link also satisfies an
                // admin-issued temporary password's forced change.
                $user->forceFill([
                    'password' => Hash::make($password),
                    'must_change_password' => false,
                ])->save();

                // Invalidate all existing tokens/sessions on password reset
                $user->tokens()->delete();
                RememberedDeviceToken::revokeAllForUser($user->id);

                ActivityRecorder::forUser(request(), $user, 'password_reset', 'Reset their password with an email link');
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'success' => false,
                'message' => 'This reset link is invalid or has expired. Please request a new one.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Password reset successfully. Please log in with your new password.',
        ]);
    }

    /**
     * A new browser tab opened from a signed-in SUTURA tab ("Open link in new
     * tab") borrows that tab's login (lib/tabSession.ts) and trades the copied
     * token for one of its own here. Each tab then signs out on its own: logout
     * deletes only that tab's token, never the tab it was opened from.
     * Same user, same name and abilities (an admin token stays admin-only).
     */
    public function tabToken(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken();
        $token = $request->user()->createToken($current->name ?? 'auth_token', $current->abilities ?? ['*'])->plainTextToken;

        return response()->json(['success' => true, 'data' => ['token' => $token]]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Logged out.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('roles:id,name', 'stores');

        $staffProfile = null;
        if ($user->hasRole('staff') || $user->hasRole('branch_manager')) {
            $user->load(['staffProfile.store', 'staffProfile.branch']);
            if ($user->staffProfile) {
                $staffProfile = $user->staffProfile;
            }
        }

        $store = $user->stores->first() ?? $staffProfile?->store;
        $store?->loadMissing('owner:id,name,email');

        return response()->json([
            'success' => true,
            'data' => [
                'user' => $user,
                'staff_profile' => $staffProfile,
                'store' => $store,
            ],
        ]);
    }
}
