<nav>@foreach (['home', 'about'] as $item)<a @class(['on' => $item === $active])>{{ ucfirst($item) }}</a>@endforeach</nav>
