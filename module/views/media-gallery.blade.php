@extends('layouts.simple')

@push('head')
    <link rel="stylesheet" href="{{ url('/media/assets/css') }}?v={{ $cssVersion }}">
    <script defer nonce="{{ $cspNonce }}" src="{{ url('/media/assets/js') }}?v={{ $jsVersion }}"></script>
@endpush

@section('body')
    <div id="ig-gallery" data-base="{{ url('/media') }}" data-csrf="{{ csrf_token() }}" data-actor="{{ json_encode($actor, JSON_THROW_ON_ERROR) }}"
         @if($actor['admin']) data-settings-url="{{ route('media-gallery.settings') }}" @endif>
        <noscript>Enable JavaScript to browse the media gallery.</noscript>
    </div>
@stop
