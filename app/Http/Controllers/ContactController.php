<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Support\ContactCsv;
use App\Support\Reports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The address book: the company's contacts (admins manage them) and each person's own. */
class ContactController extends Controller
{
    public function index(Request $request): View
    {
        $term = trim((string) $request->query('q'));
        $query = Contact::query()->visibleTo($request->user())->orderBy('name');
        if ($term !== '') {
            $query->matching($term);
        }

        return view('contacts.index', ['contacts' => $query->paginate(50)->withQueryString(), 'term' => $term]);
    }

    public function store(Request $request): RedirectResponse
    {
        $contact = new Contact($this->validated($request));
        $contact->user_id = $this->owner($request);
        $contact->save();

        return redirect()->route('contacts')->with('status', "{$contact->name} added.");
    }

    public function edit(Request $request, Contact $contact): View
    {
        $this->authorise($request, $contact);

        return view('contacts.edit', ['contact' => $contact]);
    }

    public function update(Request $request, Contact $contact): RedirectResponse
    {
        $this->authorise($request, $contact);
        $contact->update($this->validated($request));

        return redirect()->route('contacts')->with('status', "{$contact->name} saved.");
    }

    public function destroy(Request $request, Contact $contact): RedirectResponse
    {
        $this->authorise($request, $contact);
        $contact->delete();

        return redirect()->route('contacts')->with('status', "{$contact->name} removed.");
    }

    public function import(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:2048', 'extensions:csv,txt']]);
        $owner = $this->owner($request);

        try {
            ['contacts' => $rows, 'skipped' => $skipped] = ContactCsv::read($request->file('file')->getRealPath());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        // Importing the same file again adds nothing.
        $key = fn (array $c) => mb_strtolower($c['name']).'|'.$c['phone'].'|'.$c['mobile'].'|'.$c['other_phone'];
        $have = Contact::query()->where('user_id', $owner)->get()->mapWithKeys(fn (Contact $c) => [$key($c->toArray() + ['phone' => null, 'mobile' => null, 'other_phone' => null]) => true])->all();

        $added = 0;
        DB::transaction(function () use ($rows, $owner, $key, &$have, &$added, &$skipped) {
            foreach ($rows as $row) {
                if (isset($have[$key($row)])) {
                    $skipped++;

                    continue;
                }
                $contact = new Contact($row);
                $contact->user_id = $owner;
                $contact->save();
                $have[$key($row)] = true;
                $added++;
            }
        });

        return redirect()->route('contacts')->with('status', "{$added} contacts imported."
            .($skipped ? " {$skipped} left out: already there, or without a name and a full phone number." : ''));
    }

    /** Everything this person can see, as CSV. */
    public function export(Request $request): StreamedResponse
    {
        $user = $request->user();

        return response()->streamDownload(function () use ($user) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ContactCsv::HEADINGS, escape: '');
            foreach (Contact::query()->visibleTo($user)->lazyById() as $c) {
                fputcsv($out, array_map([Reports::class, 'cell'], [$c->name, $c->company, $c->phone, $c->mobile, $c->other_phone, $c->email, $c->notes]), escape: '');
            }
            fclose($out);
        }, 'contacts.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** For the phone: ?q= searches, ?number= says who is calling. */
    public function search(Request $request): JsonResponse
    {
        $user = $request->user();
        if (($number = (string) $request->query('number')) !== '') {
            return response()->json(['name' => Contact::namesFor([$number], $user)[$number] ?? null]);
        }

        $query = Contact::query()->visibleTo($user)->orderBy('name')->limit(20);
        if (($term = trim((string) $request->query('q'))) !== '') {
            $query->matching($term);
        }

        return response()->json(['contacts' => $query->get()->map(fn (Contact $c) => [
            'name' => $c->name, 'company' => $c->company, 'numbers' => $c->numbers(),
        ])]);
    }

    /** Whose list a new contact goes on: null for the company's, which only admins can add to. */
    private function owner(Request $request): ?int
    {
        if (! $request->boolean('company_list')) {
            return $request->user()->id;
        }
        abort_unless($request->user()->isAdmin(), 403);

        return null;
    }

    /** Someone else's private contact doesn't exist as far as you're concerned; the company's are admins' to change. */
    private function authorise(Request $request, Contact $contact): void
    {
        abort_if($contact->user_id !== null && $contact->user_id !== $request->user()->id, 404);
        abort_unless($contact->editableBy($request->user()), 403);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'company' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'other_phone' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $errors = [];
        foreach (array_keys(Contact::NUMBERS) as $field) {
            $typed = $data[$field] ?? null;
            $data[$field] = Contact::normalise($typed);
            if ($typed !== null && $data[$field] === null) {
                $errors[$field] = 'Enter the full number, with its area code (or + and the country code).';
            }
        }
        if (! $errors && ! array_filter(array_intersect_key($data, Contact::NUMBERS))) {
            $errors['phone'] = 'Add at least one phone number.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $data;
    }
}
