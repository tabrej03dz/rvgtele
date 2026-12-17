@extends('layouts.crm')

@section('title', 'Profile Settings')

@section('content')
    <div class="mx-auto max-w-4xl space-y-5">
        <h1 class="text-xl font-bold text-slate-900">Profile Settings</h1>

        <section class="rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="edit-profile-heading">
            <h2 id="edit-profile-heading" class="text-base font-semibold text-slate-900">Edit Profile</h2>

            <form method="POST" action="{{ route('account.update') }}"
                enctype="multipart/form-data" class="mt-4 space-y-4">
                @csrf
                @method('PATCH')

                <div class="flex flex-wrap items-center gap-4">
                    <div class="flex h-16 w-16 shrink-0 items-center justify-center overflow-hidden rounded-full bg-slate-800 font-bold text-white">
                        @if ($account->profile_photo_path)
                            <img src="{{ route('account.photo') }}" alt="Current profile photo"
                                class="h-full w-full object-cover">
                        @else
                            <span>{{ $account->initials() }}</span>
                        @endif
                    </div>

                    <div class="min-w-0">
                        <label for="profile-photo" class="block text-sm font-medium text-slate-700">Profile Photo</label>
                        <input id="profile-photo" name="photo" type="file"
                            accept="image/jpeg,image/png,image/webp" aria-describedby="profile-photo-help"
                            class="mt-1 block max-w-full text-sm text-slate-700">
                        <p id="profile-photo-help" class="mt-1 text-xs text-slate-500">JPG, PNG or WebP up to 2 MB.</p>
                        @error('photo', 'profile')
                            <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="profile-name" class="block text-sm font-medium text-slate-700">Name</label>
                        <input id="profile-name" name="name" type="text" required maxlength="255"
                            autocomplete="name" value="{{ old('name', $account->name) }}"
                            class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                        @error('name', 'profile')
                            <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="profile-email" class="block text-sm font-medium text-slate-700">Email</label>
                        <input id="profile-email" name="email" type="email" required maxlength="255"
                            autocomplete="email" value="{{ old('email', $account->email) }}"
                            class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                        @error('email', 'profile')
                            <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800">
                    Save Profile
                </button>
            </form>
        </section>

        <section id="password" class="scroll-mt-24 rounded-xl border border-slate-200 bg-white p-5"
            aria-labelledby="change-password-heading">
            <h2 id="change-password-heading" class="text-base font-semibold text-slate-900">Change Password</h2>

            <form method="POST" action="{{ route('account.password.update') }}" class="mt-4 max-w-md space-y-4">
                @csrf
                @method('PUT')

                <div>
                    <label for="current-password" class="block text-sm font-medium text-slate-700">Current Password</label>
                    <input id="current-password" name="current_password" type="password" required
                        autocomplete="current-password"
                        class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                    @error('current_password', 'changePassword')
                        <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="new-password" class="block text-sm font-medium text-slate-700">New Password</label>
                    <input id="new-password" name="password" type="password" required autocomplete="new-password"
                        class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                    @error('password', 'changePassword')
                        <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="confirm-password" class="block text-sm font-medium text-slate-700">Confirm New Password</label>
                    <input id="confirm-password" name="password_confirmation" type="password" required
                        autocomplete="new-password"
                        class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                </div>

                <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800">
                    Update Password
                </button>
            </form>
        </section>
    </div>
@endsection