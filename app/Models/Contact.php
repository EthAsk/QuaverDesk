<?php

namespace App\Models;

use App\Domain\Telephony\Dialplan;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Someone in the address book. Company contacts (no user_id) are for everyone
 * and name incoming callers; the rest belong to one person and only they see
 * them. user_id is set in code, never from a form.
 */
class Contact extends Model
{
    use BelongsToTenant;

    /** The number columns and what each is called on screen. */
    public const NUMBERS = ['phone' => 'Phone', 'mobile' => 'Mobile', 'other_phone' => 'Other'];

    protected $fillable = ['name', 'company', 'email', 'phone', 'mobile', 'other_phone', 'notes'];

    /** How a typed number is stored (+44…), or null if it isn't a full phone number. */
    public static function normalise(?string $number): ?string
    {
        return Dialplan::numberFromCarrierAddress(ltrim(trim((string) $number), "'"));
    }

    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('user_id')->orWhere('user_id', $user->id));
    }

    /** Name, company, email or part of a number. */
    public function scopeMatching(Builder $query, string $term): void
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
        // "0114 496" finds +44114496…
        $digits = preg_match('/^[\d\s()+.-]+$/', $term) ? ltrim(preg_replace('/\D/', '', $term), '0') : '';

        $query->where(function (Builder $q) use ($like, $digits) {
            foreach (['name', 'company', 'email'] as $column) {
                $q->orWhereRaw("lower({$column}) like ? escape '\\'", [$like]);
            }
            if (strlen($digits) >= 3) {
                foreach (array_keys(self::NUMBERS) as $column) {
                    $q->orWhere($column, 'like', "%{$digits}%");
                }
            }
        });
    }

    public function editableBy(User $user): bool
    {
        return $this->user_id === null ? $user->isAdmin() : $this->user_id === $user->id;
    }

    /** @return array<string, string> label => number, for those filled in */
    public function numbers(): array
    {
        $numbers = [];
        foreach (self::NUMBERS as $column => $label) {
            if ($this->{$column}) {
                $numbers[$label] = $this->{$column};
            }
        }

        return $numbers;
    }

    /** The company contact's name for a caller. Private contacts are never used: other people's phones ring too. */
    public static function companyNameFor(?string $from): ?string
    {
        $number = self::normalise($from);

        return $number === null ? null : self::withNumbers([$number])->whereNull('user_id')->orderBy('name')->value('name');
    }

    /**
     * Names for a list of numbers, as this person knows them (their own contact wins over the company's).
     *
     * @param  iterable<string|null>  $numbers  as stored on calls
     * @return array<string, string> number as given => name
     */
    public static function namesFor(iterable $numbers, User $user): array
    {
        $wanted = [];
        foreach ($numbers as $given) {
            if (($number = self::normalise($given)) !== null) {
                $wanted[$given] = $number;
            }
        }
        if ($wanted === []) {
            return [];
        }

        $known = [];
        // Company contacts first, so the person's own overwrite them.
        $contacts = self::withNumbers(array_values($wanted))->visibleTo($user)->get()->sortBy(fn (self $c) => $c->user_id === null ? 0 : 1);
        foreach ($contacts as $contact) {
            foreach ($contact->numbers() as $number) {
                $known[$number] = $contact->name;
            }
        }

        return array_filter(array_map(fn (string $number) => $known[$number] ?? null, $wanted));
    }

    /** @param list<string> $numbers */
    private static function withNumbers(array $numbers): Builder
    {
        return self::query()->where(function (Builder $q) use ($numbers) {
            foreach (array_keys(self::NUMBERS) as $column) {
                $q->orWhereIn($column, $numbers);
            }
        });
    }
}
