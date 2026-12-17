<?php

namespace App\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AccountSettingsController extends Controller
{
    use PasswordValidationRules, ProfileValidationRules;

    public function edit(Request $request): View
    {
        return view('account.edit', ['account' => $this->account($request)]);
    }

    public function update(Request $request): RedirectResponse
    {
        $account = $this->account($request);

        $validated = $request->validateWithBag('profile', [
            ...$this->profileRules($account->id),
            'photo' => [
                'nullable',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
                'dimensions:max_width=4096,max_height=4096',
            ],
        ]);

        $disk = Storage::disk('local');
        $newPhotoPath = null;

        if ($request->hasFile('photo')) {
            $newPhotoPath = $request->file('photo')->store('profile-photos', 'local');

            if ($newPhotoPath === false) {
                throw ValidationException::withMessages([
                    'photo' => 'The profile photo could not be saved. Please try again.',
                ])->errorBag('profile');
            }
        }

        try {
            $previousPhotoPath = DB::transaction(
                function () use ($account, $validated, $newPhotoPath): ?string {
                    $user = User::query()->lockForUpdate()->findOrFail($account->id);
                    $previousPhotoPath = $user->profile_photo_path;

                    $user->fill([
                        'name' => $validated['name'],
                        'email' => $validated['email'],
                    ]);

                    if ($user->isDirty('email')) {
                        $user->email_verified_at = null;
                    }

                    if ($newPhotoPath !== null) {
                        $user->profile_photo_path = $newPhotoPath;
                    }

                    $user->saveOrFail();

                    return $previousPhotoPath;
                },
                3
            );
        } catch (Throwable $exception) {
            if ($newPhotoPath !== null) {
                $disk->delete($newPhotoPath);
            }

            throw $exception;
        }

        if ($newPhotoPath !== null && $previousPhotoPath !== null && $previousPhotoPath !== $newPhotoPath) {
            $disk->delete($previousPhotoPath);
        }

        return to_route('account.edit')->with('success', 'Profile updated.');
    }

    public function photo(Request $request): StreamedResponse
    {
        $path = $this->account($request)->profile_photo_path;
        $disk = Storage::disk('local');

        abort_if($path === null || $disk->missing($path), 404);

        return $disk->response($path, headers: [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $account = $this->account($request);

        $validated = $request->validateWithBag('changePassword', [
            'current_password' => ['required', 'string'],
            'password' => $this->passwordRules(),
        ]);

        DB::transaction(function () use ($account, $validated): void {
            $user = User::query()->lockForUpdate()->findOrFail($account->id);

            if (!Hash::check($validated['current_password'], $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => 'Your current password is incorrect.',
                ])->errorBag('changePassword');
            }

            $user->password = Hash::make($validated['password']);
            $user->saveOrFail();
        }, 3);

        $request->session()->regenerate(true);

        return redirect()->to(route('account.edit') . '#password')
            ->with('success', 'Password updated.');
    }

    private function account(Request $request): User
    {
        abort_if($request->session()->has('impersonator_id'), 403);

        return $request->user();
    }
}