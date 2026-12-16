{{--
    App switcher: the hub dashboard and the person's other apps. Unstyled on purpose – every app has
    its own design. Renders nothing when there is no hub, the person isn't connected to it, or the hub
    can't be asked right now.

    Use:  include 'hub-client::family-apps' (the signed-in user), or pass ['user' => $user].

    Classes: hub-family, hub-family__dashboard, hub-family__list, hub-family__item (+ is-current),
    hub-family__initial. Each item sets --hub-accent and --hub-accent-dark (contrast-checked by the hub).
--}}
@php($familyApps = \NothingToDo\HubClient\Facades\Hub::familyApps($user ?? null))
@if ($familyApps !== [])
    <nav class="hub-family" aria-label="{{ __('hub-client::messages.family_label') }}">
        <a class="hub-family__dashboard" href="{{ \NothingToDo\HubClient\Facades\Hub::dashboardUrl() }}">{{ __('hub-client::messages.dashboard') }}</a>
        <ul class="hub-family__list">
            @foreach ($familyApps as $familyApp)
                <li class="hub-family__item{{ $familyApp['current'] ? ' is-current' : '' }}"
                    @if ($familyApp['accent']) style="--hub-accent: {{ $familyApp['accent'] }}; --hub-accent-dark: {{ $familyApp['accent_dark'] ?? $familyApp['accent'] }}" @endif>
                    <a href="{{ $familyApp['start_url'] }}" @if ($familyApp['current']) aria-current="page" @endif>
                        @if ($familyApp['icon_url'])
                            <img src="{{ $familyApp['icon_url'] }}" alt="" width="20" height="20" loading="lazy">
                        @else
                            <span class="hub-family__initial" aria-hidden="true">{{ mb_strtoupper(mb_substr($familyApp['short_name'] ?? $familyApp['name'], 0, 1)) }}</span>
                        @endif
                        <span>{{ $familyApp['short_name'] ?? $familyApp['name'] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
@endif
