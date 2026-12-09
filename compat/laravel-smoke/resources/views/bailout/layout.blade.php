<main>@yield('content')</main>
@php
    // Leaves through exit() once the page's content is in (push-in/pam-team#361):
    // the view factory every request shares keeps this page's sections.
    if ($exitAfterContent) {
        exit(0);
    }
@endphp
