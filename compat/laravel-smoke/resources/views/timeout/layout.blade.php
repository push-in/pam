<html><body><main>@yield('content')</main>
@if ($spin)
@php
    // a heavy part of the layout (a sidebar, a report) that keeps the CPU
    $spins = 0;
    while ($spins >= 0) {
        $spins = ($spins + 1) & 0x3fffffff;
    }
@endphp
@endif
</body></html>
