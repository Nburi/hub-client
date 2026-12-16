{{--
    "Mit nothing-to-do anmelden" – for the login and registration pages. Renders nothing when no hub is
    configured, so nobody sees a button (or a word about HUB_URL) that can't work.

    Use:  include 'hub-client::sign-in'
--}}
@if (\NothingToDo\HubClient\Facades\Hub::signInAvailable())
    <a class="hub-sign-in" href="{{ route('hub-client.redirect') }}">{{ __('hub-client::messages.sign_in') }}</a>
@endif
