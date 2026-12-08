<div {{ $attributes->merge(['class' => 'alert alert-' . $type, 'role' => 'alert']) }}>
    <span class="icon">{{ $icon() }}</span>
    <div>@if ($title)<strong>{{ $title }}:</strong> @endif{{ $slot }}@if ($isLoud('warning')) (please read)@endif</div>
    @if ($dismissible)<button type="button" aria-label="Close">&times;</button>@endif
</div>
