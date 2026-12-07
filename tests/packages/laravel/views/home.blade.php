@extends('layouts.app')

@section('title', 'Users: ' . count($users))

@section('content')
<h1>{{ $title }}</h1>
{{-- a comment --}}
@if (count($users) > 2)
<p>Many users</p>
@elseif (count($users) === 0)
<p>None</p>
@else
<p>A few</p>
@endif
<ul>
@forelse ($users as $u)
    <li class="{{ $loop->first ? 'first' : '' }}">{{ $loop->iteration }}. {{ $u['name'] }} &lt;{{ $u['email'] }}&gt; {!! $u['admin'] ? '<b>admin</b>' : '' !!}</li>
@empty
    <li>no users</li>
@endforelse
</ul>
@php($total = array_sum(array_column($users, 'age')))
<p>Total age: {{ $total }}, escaped: {{ '<script>' }}</p>
@isset($missing) never @endisset
@unless (false) unless works @endunless
@switch($page)
    @case('home') on home @break
    @default other
@endswitch
@endsection

@push('scripts')
<script src="/app.js"></script>
@endpush
