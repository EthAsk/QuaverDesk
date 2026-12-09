<?php

namespace App\Support;

use App\Models\Contact;
use RuntimeException;

/** Reads contacts from a CSV file: our own export, or Outlook's or Google Contacts'. */
class ContactCsv
{
    public const MAX_ROWS = 5000;

    public const HEADINGS = ['Name', 'Company', 'Phone', 'Mobile', 'Other phone', 'Email', 'Notes'];

    /** Headings (lower case) for each column; the first one with a value wins. */
    private const COLUMNS = [
        'name' => ['name', 'full name', 'display name', 'file as'],
        'first' => ['first name', 'given name'],
        'middle' => ['middle name', 'additional name'],
        'last' => ['last name', 'family name', 'surname'],
        'company' => ['company', 'organization name', 'organization 1 - name', 'organisation'],
        'email' => ['email', 'e-mail address', 'e-mail 1 - value', 'email address'],
        'notes' => ['notes'],
    ];

    private const PHONES = [
        'phone' => ['phone', 'business phone', 'company main phone', 'home phone', 'primary phone'],
        'mobile' => ['mobile', 'mobile phone'],
        'other_phone' => ['other phone', 'business phone 2', 'home phone 2'],
    ];

    /**
     * @return array{contacts: list<array<string, string|null>>, skipped: int} skipped: rows without a name and a full number
     *
     * @throws RuntimeException with a message for the person importing
     */
    public static function read(string $path): array
    {
        $text = (string) file_get_contents($path);
        // Outlook on Windows saves in the Windows code page.
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $text);
        rewind($stream);

        $headings = array_map(fn ($h) => mb_strtolower(trim((string) $h)), fgetcsv($stream, escape: '') ?: []);
        if (! array_intersect($headings, [...self::COLUMNS['name'], ...self::COLUMNS['first'], ...self::COLUMNS['last'], ...self::COLUMNS['company']])) {
            throw new RuntimeException('The first line needs column headings, including Name (or First name and Last name).');
        }

        $contacts = [];
        $skipped = 0;
        $rows = 0;
        while (($cells = fgetcsv($stream, escape: '')) !== false) {
            if ($cells === [null]) {
                continue; // blank line
            }
            if (++$rows > self::MAX_ROWS) {
                throw new RuntimeException('That file has more than '.number_format(self::MAX_ROWS).' contacts. Split it into smaller files.');
            }
            $row = [];
            foreach ($headings as $i => $heading) {
                $row[$heading] = trim((string) ($cells[$i] ?? ''));
            }
            ($contact = self::contact($row)) ? $contacts[] = $contact : $skipped++;
        }

        return ['contacts' => $contacts, 'skipped' => $skipped];
    }

    /** @param array<string, string> $row */
    private static function contact(array $row): ?array
    {
        $get = function (array $headings) use ($row): string {
            foreach ($headings as $heading) {
                if (($row[$heading] ?? '') !== '') {
                    // Take off the apostrophe our export puts before anything a spreadsheet would run.
                    return preg_replace("/^'(?=[=+\\-@])/", '', $row[$heading]);
                }
            }

            return '';
        };

        $company = $get(self::COLUMNS['company']);
        $name = $get(self::COLUMNS['name'])
            ?: trim(preg_replace('/\s+/', ' ', $get(self::COLUMNS['first']).' '.$get(self::COLUMNS['middle']).' '.$get(self::COLUMNS['last'])))
            ?: $company;

        $contact = ['name' => mb_substr($name, 0, 100), 'company' => mb_substr($company, 0, 100) ?: null,
            'phone' => null, 'mobile' => null, 'other_phone' => null];

        // Named columns first.
        foreach (self::PHONES as $column => $headings) {
            foreach ($headings as $heading) {
                if ($contact[$column] === null) {
                    $contact[$column] = Contact::normalise(explode(' ::: ', $row[$heading] ?? '')[0]);
                }
            }
        }
        // Google: "Phone 1 - Label" and "Phone 1 - Value", several numbers in a cell split by " ::: ".
        for ($i = 1; $i <= 5; $i++) {
            $label = mb_strtolower($row["phone {$i} - label"] ?? $row["phone {$i} - type"] ?? '');
            foreach (explode(' ::: ', $row["phone {$i} - value"] ?? '') as $value) {
                $number = Contact::normalise($value);
                if ($number === null || in_array($number, $contact, true)) {
                    continue;
                }
                foreach ([str_contains($label, 'mobile') ? 'mobile' : 'phone', 'phone', 'mobile', 'other_phone'] as $column) {
                    if ($contact[$column] === null) {
                        $contact[$column] = $number;
                        break;
                    }
                }
            }
        }

        if ($contact['name'] === '' || ! ($contact['phone'] || $contact['mobile'] || $contact['other_phone'])) {
            return null;
        }

        $email = $get(self::COLUMNS['email']);
        $contact['email'] = filter_var($email, FILTER_VALIDATE_EMAIL) && mb_strlen($email) <= 190 ? $email : null;
        $contact['notes'] = mb_substr($get(self::COLUMNS['notes']), 0, 1000) ?: null;

        return $contact;
    }
}
