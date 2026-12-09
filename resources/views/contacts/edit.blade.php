@extends('layouts.app')
@section('title', 'Edit contact')
@section('content')
    <div class="page-head">
        <h1>{{ $contact->name }}</h1>
        <p class="muted">{{ $contact->user_id === null ? "On the company's list." : 'Only you can see this contact.' }}
            <a href="{{ route('contacts') }}">Back to contacts</a></p>
    </div>

    <div class="card" style="max-width:520px">
        <form method="POST" action="{{ route('contacts.update', $contact) }}">
            @csrf
            @method('PUT')
            @include('contacts.fields')
            <button type="submit" class="btn">Save</button>
        </form>
        <form method="POST" action="{{ route('contacts.destroy', $contact) }}" data-confirm="Remove {{ $contact->name }}?" style="margin-top:12px">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn ghost">Remove contact</button>
        </form>
    </div>
@endsection
