{{-- Render BookStack's original navigation so core permissions, labels and new tabs remain intact. --}}
@php
    $original = resource_path('views/settings/parts/navbar.blade.php');
    $navbar = is_file($original) ? view()->file($original, ['selected' => $selected ?? ''])->render() : '';
    $end = strrpos($navbar, '</nav>');
    $selected = $selected ?? '';
    if ($end === false) {
        $navbar .= '<nav></nav>';
        $end = strrpos($navbar, '</nav>');
    }
@endphp
@if($end !== false && (\BookStackGallery\Media\Gallery::canManageSettings() || ($selected === 'gallery' && ($actor['admin'] ?? false))) && \Illuminate\Support\Facades\Route::has('media-gallery.settings'))
    {!! substr($navbar, 0, $end) !!}
        <a href="{{ route('media-gallery.settings') }}" @if($selected === 'gallery') class="active" aria-current="page" @endif>@icon('images')Gallery</a>
    {!! substr($navbar, $end) !!}
@else
    {!! $navbar !!}
@endif
