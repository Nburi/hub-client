{{--
    The hub connection in the account settings: connect, or disconnect. Renders nothing without a hub.

    Use:  include 'hub-client::account' with ['return' => '/einstellungen', 'setPasswordUrl' => route('password.set')]

    $return          where the person lands after connecting or disconnecting (a path on this app)
    $setPasswordUrl  optional: "Passwort festlegen", shown instead of "Trennen" while the person has no password of their own
--}}
@php
    use NothingToDo\HubClient\Facades\Hub;
    use NothingToDo\HubClient\HubAccounts;

    $hubUser = $user ?? auth()->user();
@endphp
{{-- An app that registers its own sign-in routes may lack connect/disconnect: then there is nothing to show. --}}
@if ($hubUser && Hub::signInAvailable() && \Illuminate\Support\Facades\Route::has('hub-client.connect') && \Illuminate\Support\Facades\Route::has('hub-client.disconnect'))
    <section class="hub-account">
        @if (HubAccounts::isConnected($hubUser))
            <p class="hub-account__state">{{ __('hub-client::messages.connected_as') }}</p>
            @if (HubAccounts::hasLocalPassword($hubUser))
                <form method="POST" action="{{ route('hub-client.disconnect') }}">
                    @csrf
                    @isset($return)
                        <input type="hidden" name="return" value="{{ $return }}">
                    @endisset
                    <button type="submit" class="hub-account__disconnect">{{ __('hub-client::messages.disconnect') }}</button>
                </form>
                <p class="hub-account__note">{{ __('hub-client::messages.disconnect_hint') }}</p>
            @else
                <p class="hub-account__hint">{{ __('hub-client::messages.needs_password') }}</p>
                @isset($setPasswordUrl)
                    <a class="hub-account__set-password" href="{{ $setPasswordUrl }}">{{ __('hub-client::messages.set_password') }}</a>
                @endisset
            @endif
        @else
            <p class="hub-account__state">{{ __('hub-client::messages.not_connected_yet') }}</p>
            <a class="hub-account__connect" href="{{ route('hub-client.connect', isset($return) ? ['return' => $return] : []) }}">{{ __('hub-client::messages.connect') }}</a>
        @endif
    </section>
@endif
