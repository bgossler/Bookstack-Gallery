@extends('layouts.simple')

@push('head')
    <link rel="stylesheet" href="{{ url('/media/assets/css') }}?v={{ $cssVersion }}">
    <script defer nonce="{{ $cspNonce }}" src="{{ url('/media/assets/js') }}?v={{ $jsVersion }}"></script>
@endpush

@section('body')
    <div class="container medium" style="max-width: 980px">
        @include('settings.parts.navbar', ['selected' => 'gallery'])
        <div class="card auto-height">
            <div class="ig-settings-heading px-l py-m">
                <h1 class="list-heading m-none">Gallery settings</h1>
            </div>
            <div id="ig-gallery" data-mode="settings" data-base="{{ url('/media') }}"
                 data-csrf="{{ csrf_token() }}" data-actor="{{ json_encode($actor, JSON_THROW_ON_ERROR) }}">
                <noscript>Enable JavaScript to edit gallery settings.</noscript>
            </div>
        </div>
    </div>
@stop
