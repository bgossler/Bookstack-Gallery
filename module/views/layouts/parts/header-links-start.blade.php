@if(user()->hasAppAccess() && \BookStackGallery\Media\Gallery::active())
    <a href="{{ url('/media') }}" @if(request()->is('media')) aria-current="page" @endif>
        <svg class="svg-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" aria-hidden="true" fill="currentColor"><path d="M3 3h18a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Zm1 2v14h16V5Zm1 12 4-5 3 3 4-6 3 8ZM8 7a2 2 0 1 1 0 4 2 2 0 0 1 0-4Z"/></svg>Media
    </a>
@endif
