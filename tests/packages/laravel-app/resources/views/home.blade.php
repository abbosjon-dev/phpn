@extends('layouts.app')

@section('title', $title)

@section('content')
@if ($flash)
<x-alert type="success" :dismissible="true">{{ $flash }}</x-alert>
@endif
<x-alert type="info" title="Welcome">
    {{ $users->count() }} authors wrote {{ $users->sum('posts_count') }} notes, read <x-stat label="times" :value="$users->sum('posts_sum_views')" class="inline" />.
</x-alert>

<div class="grid">
@foreach ($users as $user)
    <x-card :title="$user->name" :tone="$user->is_admin ? 'accent' : 'plain'" data-id="{{ $user->id }}" class="author">
        <x-slot:subtitle>{{ $user->city ?? 'somewhere' }}</x-slot>
        <p><x-stat label="notes" :value="$user->posts_count" /> <x-stat label="views" :value="(int)$user->posts_sum_views" /></p>
        <x-card.badge>{{ $user->settings['theme'] }} theme</x-card.badge>
        @if ($user->is_admin)<x-card.badge>admin</x-card.badge>@endif
        <x-slot name="footer">initials {{ $user->initials }} · #{{ $loop->iteration }} of {{ $loop->count }}</x-slot>
    </x-card>
@endforeach
</div>

<h2>Latest notes</h2>
<table>
<tr><th>Title</th><th>Author</th><th>Published</th><th>Views</th></tr>
@forelse ($latest as $post)
<tr><td><a href="/posts/{{ $post->id }}">{{ $post->title }}</a></td><td>{{ $post->user->name }}</td><td>{{ $post->published_at->format('Y-m-d') }}</td><td>@money($post->views)</td></tr>
@empty
<tr><td colspan="4">Nothing yet</td></tr>
@endforelse
</table>
@endsection

@push('scripts')
<script>/* {{ count($latest) }} notes */</script>
@endpush
