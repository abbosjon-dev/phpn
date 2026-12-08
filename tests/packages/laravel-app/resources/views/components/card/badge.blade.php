@aware(['tone' => 'plain'])
<span {{ $attributes->class(['badge', 'badge-accent' => $tone === 'accent']) }}>{{ $slot }}</span>
