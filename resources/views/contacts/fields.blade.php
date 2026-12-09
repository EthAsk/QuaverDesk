@foreach (['name' => ['Name', 'text'], 'company' => ['Company', 'text'], 'phone' => ['Phone', 'tel'], 'mobile' => ['Mobile', 'tel'], 'other_phone' => ['Other phone', 'tel'], 'email' => ['Email', 'email']] as $field => [$label, $type])
    <div class="field">
        <label for="contact_{{ $field }}">{{ $label }}</label>
        <input id="contact_{{ $field }}" type="{{ $type }}" name="{{ $field }}" value="{{ old($field, $contact?->{$field}) }}" autocomplete="off" @required($field === 'name')>
        @error($field)<div class="error">{{ $message }}</div>@enderror
    </div>
@endforeach
<div class="field">
    <label for="contact_notes">Notes</label>
    <textarea id="contact_notes" name="notes" rows="3">{{ old('notes', $contact?->notes) }}</textarea>
    @error('notes')<div class="error">{{ $message }}</div>@enderror
</div>
