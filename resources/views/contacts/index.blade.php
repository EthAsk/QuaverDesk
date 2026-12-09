@extends('layouts.app')
@section('title', 'Contacts')
@section('content')
    @php($admin = auth()->user()->isAdmin())
    <div class="page-head">
        <h1>Contacts</h1>
        <p class="muted">
            The company's contacts are for everyone, and their names show when they call{{ $admin ? '' : '. An admin manages them' }}.
            Your own contacts are only visible to you.
        </p>
    </div>

    <div class="card">
        <form method="GET" action="{{ route('contacts') }}" class="row" role="search" style="margin-bottom:12px">
            <input type="text" name="q" value="{{ $term }}" aria-label="Search contacts" placeholder="Name, company, email or number" style="max-width:340px">
            <button type="submit" class="btn ghost">Search</button>
            @if ($term !== '')<a href="{{ route('contacts') }}">Show all</a>@endif
        </form>

        @if ($contacts->isEmpty())
            <p class="muted">{{ $term !== '' ? 'No contacts match.' : 'No contacts yet. Add one below, or import a file.' }}</p>
        @else
            <table>
                <thead>
                <tr><th>Name</th><th>Numbers</th><th>Email</th><th>List</th><th><span class="sr-only">Edit</span></th></tr>
                </thead>
                <tbody>
                @foreach ($contacts as $contact)
                    <tr>
                        <td>{{ $contact->name }}@if ($contact->company)<div class="small muted">{{ $contact->company }}</div>@endif</td>
                        <td>
                            @foreach ($contact->numbers() as $label => $number)
                                <div class="row"><span class="small muted">{{ $label }}</span> {{ $number }}
                                    <button type="button" class="btn ghost small" data-dial="{{ $number }}">Call</button></div>
                            @endforeach
                        </td>
                        <td>@if ($contact->email)<a href="mailto:{{ $contact->email }}">{{ $contact->email }}</a>@endif</td>
                        <td><span class="pill">{{ $contact->user_id === null ? 'Company' : 'Only me' }}</span></td>
                        <td>@if ($contact->editableBy(auth()->user()))<a href="{{ route('contacts.edit', $contact) }}">Edit</a>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <div style="margin-top:12px">{{ $contacts->links('pagination::simple-default') }}</div>
        @endif
    </div>

    <div class="grid" style="align-items:start">
        <div class="card">
            <h2>Add a contact</h2>
            <form method="POST" action="{{ route('contacts.store') }}">
                @csrf
                @include('contacts.fields', ['contact' => null])
                @if ($admin)
                    <label class="check"><input type="checkbox" name="company_list" value="1" @checked(old('company_list', true))> <span>For everyone in the company</span></label>
                @endif
                <button type="submit" class="btn">Add contact</button>
            </form>
        </div>

        <div class="card">
            <h2>Import and export</h2>
            <p class="muted small">Import a CSV file exported from Outlook or Google Contacts, or any file with the headings
                {{ implode(', ', \App\Support\ContactCsv::HEADINGS) }}.</p>
            <form method="POST" action="{{ route('contacts.import') }}" enctype="multipart/form-data">
                @csrf
                <div class="field">
                    <label for="contact_file">CSV file</label>
                    <input id="contact_file" type="file" name="file" accept=".csv,text/csv" required>
                    @error('file')<div class="error">{{ $message }}</div>@enderror
                </div>
                @if ($admin)
                    <label class="check"><input type="checkbox" name="company_list" value="1" checked> <span>For everyone in the company</span></label>
                @endif
                <button type="submit" class="btn">Import</button>
            </form>
            <p style="margin-top:16px"><a href="{{ route('contacts.export') }}" data-turbo="false">Export contacts as CSV</a></p>
        </div>
    </div>
@endsection
