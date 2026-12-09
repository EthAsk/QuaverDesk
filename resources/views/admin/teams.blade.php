@extends('layouts.app')
@section('title', 'Microsoft Teams')
@section('content')
    <div class="page-head">
        <h1>Microsoft Teams</h1>
        <p class="muted">Show people as busy in Teams while they're on a phone call, keep queue calls away from people in a Teams meeting, and post missed calls and voicemails to a Teams channel.</p>
    </div>

    @error('test')<div class="flash bad">{{ $message }}</div>@enderror

    <form method="POST" action="{{ route('admin.teams.update') }}">
        @csrf @method('PUT')
        <div class="card">
            <h2>Presence</h2>
            <ol class="small">
                <li>In the Microsoft Entra admin centre: App registrations → New registration (any name, this organisation only, no redirect address).</li>
                <li>API permissions → Add a permission → Microsoft Graph → <strong>Application permissions</strong>: <code>Presence.ReadWrite.All</code>, <code>Presence.Read.All</code> and <code>User.Read.All</code>. Then <em>Grant admin consent</em>.</li>
                <li>Certificates &amp; secrets → New client secret. Copy its <em>Value</em>.</li>
                <li>Paste the IDs from the app's Overview page, and the secret, here.</li>
            </ol>
            <div class="grid">
                <div class="field">
                    <label for="tenant_id">Directory (tenant) ID</label>
                    <input id="tenant_id" type="text" name="tenant_id" value="{{ old('tenant_id', $options['tenant_id']) }}" autocomplete="off" placeholder="00000000-0000-0000-0000-000000000000">
                    @error('tenant_id')<div class="error">{{ $message }}</div>@enderror
                </div>
                <div class="field">
                    <label for="client_id">Application (client) ID</label>
                    <input id="client_id" type="text" name="client_id" value="{{ old('client_id', $options['client_id']) }}" autocomplete="off" placeholder="00000000-0000-0000-0000-000000000000">
                    @error('client_id')<div class="error">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="field">
                <label for="secret">Client secret {!! $hasSecret ? '<span class="pill">Saved</span>' : '' !!}</label>
                <input id="secret" type="password" name="secret" autocomplete="off" placeholder="{{ $hasSecret ? 'Leave blank to keep the saved secret' : '' }}">
                <div class="small muted">Microsoft's secrets expire (two years at most). Put the date in your calendar: presence stops when it does.</div>
            </div>
            <label class="check"><input type="checkbox" name="show_busy" value="1" @checked(old('show_busy', $options['show_busy']))> <span>Show people as <strong>Busy, in a call</strong> in Teams while they're on a phone call here</span></label>
            <label class="check"><input type="checkbox" name="skip_in_meeting" value="1" @checked(old('skip_in_meeting', $options['skip_in_meeting']))> <span>Pass people by in queues and ring groups while they're in a Teams call or meeting, presenting, or on do not disturb in Teams. Calls made straight to them still ring.</span></label>
            <p class="small muted">People are matched by email address: the one they have here must be their Microsoft 365 address or sign-in name. Presence is checked a few times a minute, so it can be a few seconds behind.</p>
        </div>

        <div class="card">
            <h2>Missed calls and voicemails in a channel</h2>
            <ol class="small">
                <li>In Teams, on the channel or chat: ⋯ → Workflows → <em>Send webhook alerts to a channel</em> (the trigger is "When a Teams webhook request is received").</li>
                <li>Finish the workflow and copy the address it gives you.</li>
                <li>Paste it here.</li>
            </ol>
            <div class="field">
                <label for="webhook">Workflow address {!! $hasWebhook ? '<span class="pill">Saved</span>' : '' !!}</label>
                <input id="webhook" type="password" name="webhook" autocomplete="off" placeholder="{{ $hasWebhook ? 'Leave blank to keep the saved address' : 'https://…' }}">
                @error('webhook')<div class="error">{{ $message }}</div>@enderror
            </div>
            <label class="check"><input type="checkbox" name="notify_missed" value="1" @checked(old('notify_missed', $options['notify_missed']))> Post missed incoming calls, with a button to call back</label>
            <label class="check"><input type="checkbox" name="notify_voicemail" value="1" @checked(old('notify_voicemail', $options['notify_voicemail']))> Post new voicemails, with a link to listen (people need to sign in here to open it)</label>
            <p class="small muted">Anyone in that channel sees the callers' numbers. Choose a channel that only the right people are in.</p>
        </div>

        <button class="btn" type="submit">Save</button>
    </form>

    <div class="row" style="margin-top:12px">
        <form method="POST" action="{{ route('admin.teams.test') }}">@csrf <button class="btn ghost" type="submit" @disabled(! $hasSecret)>Test presence</button></form>
        <form method="POST" action="{{ route('admin.teams.test-post') }}">@csrf <button class="btn ghost" type="submit" @disabled(! $hasWebhook)>Post a test card</button></form>
        @if ($hasSecret)
            <form method="POST" action="{{ route('admin.teams.forget') }}">@csrf @method('DELETE') <input type="hidden" name="what" value="secret"><button class="btn ghost" type="submit">Remove secret</button></form>
        @endif
        @if ($hasWebhook)
            <form method="POST" action="{{ route('admin.teams.forget') }}">@csrf @method('DELETE') <input type="hidden" name="what" value="webhook"><button class="btn ghost" type="submit">Remove workflow address</button></form>
        @endif
    </div>
@endsection
