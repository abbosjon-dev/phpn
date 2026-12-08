@extends('layouts.app')

@section('title', $post->title)

@section('content')
<x-alert type="{{ $post->published_at ? 'info' : 'warning' }}" :title="$post->title" id="post-{{ $post->id }}">
    by {{ $post->user->name }}, {{ $post->published_at?->diffForHumans(\Carbon\Carbon::parse('2024-06-01'), \Carbon\CarbonInterface::DIFF_RELATIVE_TO_OTHER) ?? 'unpublished' }}
</x-alert>
<x-card title="Body" tone="accent">
    {{ $post->body }}
    <x-card.badge>{{ $post->meta->implode(fn ($tags) => implode(', ', $tags)) }}</x-card.badge>
</x-card>
<h2>{{ $post->comments->count() }} {{ \Illuminate\Support\Str::plural('comment', $post->comments->count()) }}</h2>
<ul>
@foreach ($post->comments as $c)
    <li>@php($who = ucfirst($c->author)){{ $who }}: {{ $c->body }}</li>
@endforeach
</ul>
@endsection
