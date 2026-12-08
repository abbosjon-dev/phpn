<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>@yield('title') · {{ $appName }}</title>
<style>
body { font: 15px/1.5 system-ui, sans-serif; margin: 0; background: #f6f7f9; color: #1d2433; }
header { background: #1d2433; color: #fff; padding: 14px 32px; display: flex; gap: 24px; align-items: baseline; }
header b { font-size: 18px; } header a { color: #b9c3d6; text-decoration: none; }
main { max-width: 920px; margin: 24px auto; padding: 0 16px; }
.alert { border-radius: 6px; padding: 10px 14px; margin: 0 0 18px; display: flex; gap: 10px; }
.alert-info { background: #e5effd; } .alert-success { background: #e3f6e8; } .alert-warning { background: #fdf1dc; }
.alert .icon { font-weight: bold; width: 20px; height: 20px; border-radius: 50%; background: #fff; text-align: center; }
.grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; }
.card { background: #fff; border: 1px solid #e2e5eb; border-radius: 8px; padding: 14px 16px; }
.card h3 { margin: 0 0 6px; font-size: 16px; } .card footer { color: #6a7385; font-size: 13px; margin-top: 8px; }
.card-accent { border-top: 3px solid #e3542b; }
.badge { display: inline-block; font-size: 12px; padding: 1px 8px; border-radius: 10px; background: #eef0f4; }
.badge-accent { background: #fde4dc; color: #a3361a; }
.stat { margin-right: 14px; } .stat-big b { color: #e3542b; }
table { width: 100%; border-collapse: collapse; background: #fff; } td, th { padding: 8px 10px; border-bottom: 1px solid #eceef2; text-align: left; }
</style>
</head>
<body>
<header><b>{{ $appName }}</b> @include('partials.nav')</header>
<main>
@yield('content')
</main>
@stack('scripts')
</body>
</html>
