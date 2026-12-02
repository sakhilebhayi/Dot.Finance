@php
    $managedByInfoDot = auth()->user()->isSsoManaged();
    $infoDotAccount = rtrim((string) config('ecosystem.platforms.infodot.url', 'https://infodot.co.za'), '/').'/user/profile/edit';
@endphp
<x-app-layout title="Profile and settings">
    <x-fx.page-head title="Profile and settings" :sub="$managedByInfoDot ? 'Your name and the way you sign in. InfoDot keeps your sign-in details.' : 'Your sign-in details, security and the devices you are signed in on.'" />

    <div class="fx-settings-stack">
        {{-- EA-7 (D-02): the person's right of access (POPIA s23): everything held about them, as a file. --}}
        <x-action-section>
            <x-slot name="title">Download my data</x-slot>
            <x-slot name="description">A copy of what Dot.Finance holds about you.</x-slot>
            <x-slot name="content">
                <p class="fx-lede">A JSON file with your profile, the companies you belong to, and what you entered in your own books and activity. A company's own books are not in it: they belong to the company, and its owner can export them. Passwords and values kept encrypted are left out.</p>
                <form method="POST" action="{{ route('privacy.export') }}" class="fx-formactions">
                    @csrf
                    <button type="submit" class="fx-btn fx-btn--primary">Download my data</button>
                </form>
            </x-slot>
        </x-action-section>

        @if (Laravel\Fortify\Features::canUpdateProfileInformation())
            @livewire('profile.update-profile-information-form')
        @endif

        @if ($managedByInfoDot)
            {{-- InfoDot owns this person's identity: the password, two-step sign-in and signed-in devices live there, and an account
                 made by InfoDot has no local password to confirm a delete with. The controls would only dead-end, so they are not shown. --}}
            <x-action-section>
                <x-slot name="title">Sign-in and security</x-slot>
                <x-slot name="description">You sign in to Dot.Finance with your InfoDot account.</x-slot>
                <x-slot name="content">
                    <p class="fx-lede">Your password, two-step sign-in, the devices you are signed in on and deleting your account are all managed in InfoDot, so a change there applies to every Dot platform.</p>
                    <div class="fx-formactions">
                        <a class="fx-btn fx-btn--primary" href="{{ $infoDotAccount }}" rel="noopener">Manage sign-in on InfoDot</a>
                    </div>
                </x-slot>
            </x-action-section>
        @else
            @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
                @livewire('profile.update-password-form')
            @endif

            @if (Laravel\Fortify\Features::canManageTwoFactorAuthentication())
                @livewire('profile.two-factor-authentication-form')
            @endif

            @livewire('profile.logout-other-browser-sessions-form')

            @if (Laravel\Jetstream\Jetstream::hasAccountDeletionFeatures())
                @livewire('profile.delete-user-form')
            @endif
        @endif
    </div>
</x-app-layout>
