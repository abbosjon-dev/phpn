<nav>@foreach (['/' => 'Authors', '/api/posts' => 'Posts API', '/api/stats' => 'Stats'] as $href => $label)<a href="{{ $href }}">{{ $label }}</a>@if (!$loop->last) · @endif @endforeach</nav>
