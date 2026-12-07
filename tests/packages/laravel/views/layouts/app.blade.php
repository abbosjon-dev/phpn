<html>
<head><title>@yield('title', 'Default')</title></head>
<body>
@include('partials.nav', ['active' => $page])
<main>@yield('content')</main>
@stack('scripts')
</body>
</html>
