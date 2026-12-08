@props(['title', 'tone' => 'plain', 'subtitle' => null])
<section {{ $attributes->class(['card', 'card-accent' => $tone === 'accent'])->merge(['role' => 'article']) }}>
    <h3>{{ $title }}@isset($subtitle) <small>({{ $subtitle }})</small>@endisset</h3>
    {{ $slot }}
    @isset($footer)<footer {{ $footer->attributes }}>{{ $footer }}</footer>@endisset
</section>
