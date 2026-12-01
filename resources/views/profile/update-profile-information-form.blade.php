<x-form-section submit="updateProfileInformation">
    <x-slot name="title">
        {{ __('Profile information') }}
    </x-slot>

    <x-slot name="description">
        @if ($this->user->isSsoManaged()){{ __('Your name. Your email address comes from InfoDot.') }}@else{{ __('Update your account\'s profile information and email address.') }}@endif
    </x-slot>

    <x-slot name="form">
        <!-- Name -->
        <div class="fx-field">
            <x-label for="name" value="{{ __('Name') }}" />
            <x-input id="name" type="text" wire:model="state.name" required autocomplete="name" />
            <x-input-error for="name" />
        </div>

        <!-- Email -->
        <div class="fx-field">
            <x-label for="email" value="{{ __('Email') }}" />
            @if ($this->user->isSsoManaged())
                <x-input id="email" type="email" wire:model="state.email" readonly aria-describedby="email-owner" autocomplete="username" />
                <p id="email-owner" class="fx-hint">{{ __('This is the address on your InfoDot account. Change it there and it follows you here.') }}</p>
            @else
                <x-input id="email" type="email" wire:model="state.email" required autocomplete="username" />
            @endif
            <x-input-error for="email" />

            @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::emailVerification()) && ! $this->user->hasVerifiedEmail())
                <p class="fx-hint">
                    {{ __('Your email address is unverified.') }}

                    <button type="button" class="fx-linkbtn" wire:click.prevent="sendEmailVerification">
                        {{ __('Click here to re-send the verification email.') }}
                    </button>
                </p>

                @if ($this->verificationLinkSent)
                    <p class="fx-ok-note" role="status">
                        <x-fx.icon name="check" />{{ __('A new verification link has been sent to your email address.') }}
                    </p>
                @endif
            @endif
        </div>
    </x-slot>

    <x-slot name="actions">
        <x-action-message on="saved">
            {{ __('Saved.') }}
        </x-action-message>

        <x-button wire:loading.attr="disabled" wire:target="photo">
            {{ __('Save') }}
        </x-button>
    </x-slot>
</x-form-section>
