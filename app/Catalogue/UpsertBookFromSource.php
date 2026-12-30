<?php

declare(strict_types=1);

namespace App\Catalogue;

use App\Enums\TrustLevel;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookSource;
use App\Models\Publisher;
use App\Scraping\DTO\RawBook;
use Illuminate\Support\Facades\DB;

use function App\Support\book_fingerprint;
use function App\Support\normalize_author_name;
use function App\Support\normalize_isbn;
use function App\Support\normalize_title;
use function App\Support\split_author_name;
use function App\Support\strip_title_noise;
use function App\Support\to_cyrillic;
use function App\Support\to_latin;

/**
 * Folds one scraped page into the canonical catalogue.
 *
 * The canonical record is never edited in place from a single source. Each
 * source keeps its own row with its raw payload, and the book is rebuilt from
 * all of them, highest trust first. That way a later scrape from a publisher
 * cannot be undone by an earlier one from a shop, and re-running the
 * normalization layer over stored payloads fixes history without any network.
 */
final readonly class UpsertBookFromSource
{
    /**
     * @return array{book: Book, created: bool}
     */
    public function handle(RawBook $raw, TrustLevel $trust): array
    {
        return DB::transaction(function () use ($raw, $trust): array {
            $book = $this->resolveBook($raw);
            $created = $book->wasRecentlyCreated;

            $this->applyTo($book, $raw, $trust);

            return ['book' => $book->refresh(), 'created' => $created];
        });
    }

    /**
     * Fold a record into one particular book.
     *
     * Used when the book is already known and must not be re-resolved — an
     * approved correction to a specific record, where a mistyped ISBN in the
     * payload should not silently move the change onto a different book.
     */
    public function applyTo(Book $book, RawBook $raw, TrustLevel $trust): void
    {
        DB::transaction(function () use ($book, $raw, $trust): void {
            $this->recordSource($book, $raw);
            $this->rebuild($book->fresh(['sources']) ?? $book, $trust);
        });
    }

    /**
     * Find the book this record describes, or start one.
     *
     * A valid ISBN-13 is still the primary key. The fingerprint is the bridge
     * between sources: most Uzbek shops publish no ISBN, so without it their
     * records would sit beside the same book from a source that did have one
     * instead of enriching it.
     *
     * Both directions are handled. A record with an ISBN adopts a matching
     * ISBN-less book already stored, and a record without one attaches to a
     * book that has an ISBN.
     */
    private function resolveBook(RawBook $raw): Book
    {
        $isbn13 = normalize_isbn($raw->isbn);
        $title = strip_title_noise((string) $raw->title);
        $fingerprint = book_fingerprint(
            $title,
            $raw->authors[0] ?? null,
            self::year($raw->publishedYear),
        );

        if ($isbn13 !== null) {
            $book = Book::where('isbn13', $isbn13)->first();

            if ($book !== null) {
                return $book;
            }

            // The same book may already be here from a source with no ISBN.
            // Adopt it rather than starting a duplicate.
            $orphan = Book::whereNull('isbn13')->where('fingerprint', $fingerprint)->first();

            if ($orphan !== null) {
                $orphan->forceFill(['isbn13' => $isbn13])->save();

                return $orphan;
            }

            return Book::create([
                'isbn13' => $isbn13,
                'fingerprint' => $fingerprint,
                'title' => self::clamp($title),
                'title_normalized' => self::clamp(normalize_title($title)),
            ]);
        }

        // No ISBN: the fingerprint is all there is. A book already stored with
        // an ISBN is a valid match, and the better record to enrich.
        return Book::firstOrCreate(
            ['fingerprint' => $fingerprint],
            ['title' => self::clamp($title), 'title_normalized' => self::clamp(normalize_title($title))],
        );
    }

    private function recordSource(Book $book, RawBook $raw): void
    {
        BookSource::updateOrCreate(
            [
                'source_key' => $raw->sourceKey,
                'external_id' => $raw->externalId ?? $raw->url,
            ],
            [
                'book_id' => $book->id,
                'url' => $raw->url,
                'raw_payload' => $raw->toArray(),
                'price' => self::decimal($raw->price),
                'in_stock' => $raw->inStock,
                'scraped_at' => now(),
            ],
        );
    }

    /**
     * Rebuild every canonical field from the sources, most trusted first.
     *
     * Fields a human locked are left exactly as they are.
     */
    private function rebuild(Book $book, TrustLevel $fallbackTrust): void
    {
        $sources = $book->sources
            ->sortByDesc(fn (BookSource $source): int => $source->trustLevel()->value)
            ->values();

        /** @var array<int, RawBook> $records */
        $records = $sources
            ->map(fn (BookSource $source): RawBook => RawBook::fromArray($source->raw_payload ?? []))
            ->all();

        $title = strip_title_noise((string) $this->firstValue($records, fn (RawBook $r) => $r->title));
        $authorNames = $this->firstValue($records, fn (RawBook $r) => $r->authors === [] ? null : $r->authors) ?? [];
        $publisherName = $this->firstValue($records, fn (RawBook $r) => $r->publisher);

        $attributes = array_filter([
            'title' => $title === '' ? null : self::clamp($title),
            'title_latin' => $title === '' ? null : self::clamp(to_latin($title)),
            'title_cyrillic' => $title === '' ? null : self::clamp(to_cyrillic($title)),
            'title_normalized' => $title === '' ? null : self::clamp(normalize_title($title)),
            'subtitle' => self::clamp($this->firstValue($records, fn (RawBook $r) => $r->subtitle)),
            'published_year' => self::year($this->firstValue($records, fn (RawBook $r) => $r->publishedYear)),
            'pages' => self::digits($this->firstValue($records, fn (RawBook $r) => $r->pages)),
            'language' => self::clamp($this->firstValue($records, fn (RawBook $r) => $r->language), 64),
            'description' => $this->firstValue($records, fn (RawBook $r) => $r->description),
            'cover_url' => self::clamp($this->firstValue($records, fn (RawBook $r) => $r->coverUrl), 2048),
            'cover_path' => self::clamp($this->firstValue($records, fn (RawBook $r) => $r->coverPath), 2048),
            'isbn13' => $this->claimableIsbn($book, normalize_isbn($this->firstValue($records, fn (RawBook $r) => $r->isbn))),
            'publisher_id' => $publisherName === null ? null : $this->publisherFor($publisherName)->id,
        ], static fn (mixed $value): bool => $value !== null);

        $writable = array_filter(
            $attributes,
            static fn (string $field): bool => ! $book->isLocked($field),
            ARRAY_FILTER_USE_KEY,
        );

        $book->fill($writable)->save();

        if ($authorNames !== [] && ! $book->isLocked('authors')) {
            $this->syncAuthors($book, $authorNames);
        }
    }

    /**
     * An ISBN this book is allowed to take.
     *
     * A source can be wrong about an ISBN, and an approved correction can
     * carry a typo. Letting that through would either collide with the unique
     * index or quietly move another book's identity onto this one, so an ISBN
     * that already belongs to somebody else is refused and the book keeps what
     * it had.
     */
    private function claimableIsbn(Book $book, ?string $isbn13): ?string
    {
        if ($isbn13 === null || $isbn13 === $book->isbn13) {
            return $isbn13;
        }

        $takenByAnother = Book::where('isbn13', $isbn13)
            ->whereKeyNot($book->getKey())
            ->exists();

        return $takenByAnother ? $book->isbn13 : $isbn13;
    }

    /**
     * The first non-null value any source offers, in trust order.
     *
     * @param  array<int, RawBook>  $records
     */
    private function firstValue(array $records, callable $pick): mixed
    {
        foreach ($records as $record) {
            $value = $pick($record);

            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function publisherFor(string $name): Publisher
    {
        $latin = to_latin($name);

        return Publisher::firstOrCreate(
            ['name_normalized' => self::clamp(normalize_title($name))],
            [
                'name' => self::clamp($name),
                'name_latin' => self::clamp($latin),
                'name_cyrillic' => self::clamp(to_cyrillic($name)),
            ],
        );
    }

    /**
     * @param  array<int, string>  $names
     */
    private function syncAuthors(Book $book, array $names): void
    {
        $pivot = [];

        foreach (array_values($names) as $position => $name) {
            $parts = split_author_name($name);
            $latin = to_latin($name);

            $author = Author::firstOrCreate(
                ['full_name_normalized' => self::clamp(normalize_author_name($name))],
                [
                    'full_name' => self::clamp($name),
                    'full_name_latin' => self::clamp($latin),
                    'full_name_cyrillic' => self::clamp(to_cyrillic($name)),
                    'given_name' => self::clamp($parts['given']),
                    'family_name' => self::clamp($parts['family']),
                ],
            );

            $pivot[$author->id] = ['position' => $position];
        }

        $book->authors()->sync($pivot);
    }

    /**
     * Sites write the year as "2021", "2021-yil" or inside a sentence.
     */
    private static function year(?string $value): ?int
    {
        if ($value === null || preg_match('/(1[5-9]\d{2}|20\d{2})/', $value, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }

    /**
     * "336", "336 bet" and "336 стр." all mean 336.
     */
    private static function digits(?string $value): ?int
    {
        if ($value === null || preg_match('/(\d+)/', $value, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }

    /**
     * Keep a value inside its column.
     *
     * Sites print whatever they like in these fields, and transliteration can
     * lengthen a string on top of that. Losing the tail of one odd value beats
     * losing the whole book, and the full text is kept on the source row.
     */
    private static function clamp(?string $value, int $length = 255): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_strlen($value) <= $length ? $value : mb_substr($value, 0, $length);
    }

    private static function decimal(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = preg_replace('/[^\d.]/', '', $value);

        return $clean === '' || $clean === null ? null : $clean;
    }
}
