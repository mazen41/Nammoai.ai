@extends('panel.layout.app', ['disable_tblr' => true])
@section('title', __('Select a Facebook Page'))
@section('titlebar_actions', '')
@section('titlebar_subtitle', __('Choose which Facebook Page to connect.'))

@section('content')
    <div class="py-10">
        <div class="mx-auto max-w-2xl">
            <h2 class="mb-2 text-xl font-semibold">{{ __('Select a Facebook Page') }}</h2>
            <p class="mb-6 opacity-70">{{ __('Choose which Facebook Page to connect.') }}</p>

            <div class="flex flex-col gap-4">
                @foreach ($pages as $page)
                    <form
                        method="POST"
                        action="{{ route('social-media.oauth.select.facebook.store') }}"
                        class="flex items-center gap-4 rounded-2xl border border-foreground/10 bg-background p-4"
                    >
                        @csrf
                        <input type="hidden" name="page_id" value="{{ $page['id'] }}">

                        @if (! empty($page['picture']))
                            <img
                                class="size-12 shrink-0 rounded-full object-cover"
                                src="{{ $page['picture'] }}"
                                alt="{{ $page['name'] }}"
                                width="48"
                                height="48"
                            >
                        @endif

                        <div class="min-w-0 grow">
                            <p class="mb-0 truncate font-medium">{{ $page['name'] }}</p>
                            @if (! empty($page['username']))
                                <p class="mb-0 truncate text-sm opacity-70">{{ '@' . $page['username'] }}</p>
                            @endif
                            <p class="mb-0 text-sm opacity-70">
                                {{ number_format($page['followers_count'] ?? 0) }} {{ __('Followers') }}
                            </p>
                        </div>

                        <button
                            type="submit"
                            class="shrink-0 rounded-full bg-foreground px-4 py-2 text-sm font-medium text-background"
                        >
                            {{ __('Connect this Page') }}
                        </button>
                    </form>
                @endforeach
            </div>

            <a
                href="{{ route($back_route) }}"
                class="mt-6 inline-block text-sm opacity-70"
            >
                {{ __('Cancel') }}
            </a>
        </div>
    </div>
@endsection
