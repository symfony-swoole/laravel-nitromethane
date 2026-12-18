@extends('layouts.page')

@section('title', 'page ' . $name)

@section('content')
@php \Nitromethane\Coroutine\Co::sleep($sleep); @endphp
content {{ $name }} shared {{ $shared ?? '-' }}
@endsection

@push('scripts')
script {{ $name }}
@endpush
