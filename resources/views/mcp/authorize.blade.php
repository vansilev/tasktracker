@php
    $redirectHost = parse_url((string) $request->query('redirect_uri'), PHP_URL_HOST);
@endphp

<x-guest-layout>
    <h1 class="text-lg font-semibold text-gray-900 text-center">
        {{ __('mcp_oauth.title', ['client' => $client->name]) }}
    </h1>

    <p class="mt-3 text-sm text-gray-700">
        {{ __('mcp_oauth.body') }}
    </p>

    <div class="mt-4 rounded-lg border border-gray-100 bg-gray-50 px-4 py-3">
        <p class="text-xs text-gray-500">{{ __('mcp_oauth.logged_in') }}</p>
        <p class="text-sm font-medium text-gray-900">{{ $user->email }}</p>
    </div>

    @if (is_string($redirectHost) && $redirectHost !== '')
        <p class="mt-3 text-xs text-gray-500">
            {{ __('mcp_oauth.redirect_host', ['host' => $redirectHost]) }}
        </p>

        @if (in_array($redirectHost, ['localhost', '127.0.0.1', '[::1]'], true))
            <p class="mt-2 text-xs text-gray-700">
                {{ __('mcp_oauth.loopback_warning') }}
            </p>
        @endif
    @endif

    <div class="mt-5 space-y-2">
        <form method="POST" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="state" value="">
            <input type="hidden" name="client_id" value="{{ $client->id }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="w-full inline-flex justify-center items-center px-4 py-2 border border-gray-300 rounded-lg shadow-sm bg-white text-sm font-medium text-gray-700 hover:bg-gray-50">
                {{ __('mcp_oauth.cancel') }}
            </button>
        </form>

        <form method="POST" action="{{ route('passport.authorizations.approve') }}">
            @csrf
            <input type="hidden" name="state" value="">
            <input type="hidden" name="client_id" value="{{ $client->id }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <x-button variant="primary" type="submit" class="w-full justify-center">
                {{ __('mcp_oauth.allow') }}
            </x-button>
        </form>
    </div>
</x-guest-layout>
