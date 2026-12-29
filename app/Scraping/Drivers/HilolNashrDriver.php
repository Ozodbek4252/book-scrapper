<?php

declare(strict_types=1);

namespace App\Scraping\Drivers;

use App\Scraping\Contracts\SourceDriver;
use App\Scraping\DTO\RawBook;
use App\Scraping\Html;
use App\Scraping\Http\Fetcher;
use DOMXPath;
use Generator;
use Throwable;

/**
 * hilolnashr.uz, a publisher's storefront that also carries many other
 * imprints.
 *
 * Every book is listed under /books, twenty to a page, so discovery walks
 * those pages up to the last number the pagination links to.
 *
 * A book page carries a schema.org block for title, author, publisher, ISBN,
 * cover, price and stock. Year, pages and cover type are only printed inside
 * the description, whose markup arrives in the page's embedded state.
 */
final readonly class HilolNashrDriver implements SourceDriver
{
    public const KEY = 'hilolnashr_uz';

    private const BASE_URL = 'https://hilolnashr.uz';

    private const LIST_URL = 'https://hilolnashr.uz/books';

    private const BOOK_LINK_PATTERN = '#href="/books/([^"?\#/]+)"#';

    private const PAGE_LINK_PATTERN = '#href="/books\?page=(\d+)"#';

    private const STATE_PATTERN = '#<script id="ng-state" type="application/json">(.*?)</script>#s';

    /** "Others": what the site prints when a book has no named author. */
    private const NO_AUTHOR = 'Бошқалар';

    private const XPATH_JSON_LD = '//script[@type="application/ld+json"]';

    /**
     * Labels as the site prints them, in Uzbek Cyrillic. The colon sits
     * inside the closing </b> on some pages and outside it on others, so the
     * pattern this builds allows either.
     */
    private const LABEL_PUBLISHER = 'Нашриёт';

    private const LABEL_YEAR = 'Сана';

    private const LABEL_PAGES = 'Ҳажми';

    private const LABEL_COVER = 'Муқоваси';

    public function __construct(private Fetcher $fetcher) {}

    public function key(): string
    {
        return self::KEY;
    }

    /**
     * A page that fails to load fails the whole walk, so a run is never
     * reported complete with part of the catalogue missing.
     *
     * @return Generator<int, string>
     */
    public function discover(): Generator
    {
        $seen = [];
        $lastPage = 1;

        for ($page = 1; $page <= $lastPage; $page++) {
            $html = $this->fetcher->get(self::LIST_URL.($page > 1 ? '?page='.$page : ''))->body;

            preg_match_all(self::PAGE_LINK_PATTERN, $html, $pages);
            $lastPage = max([$lastPage, ...array_map(intval(...), $pages[1])]);

            preg_match_all(self::BOOK_LINK_PATTERN, $html, $books);

            foreach ($books[1] as $slug) {
                if (isset($seen[$slug])) {
                    continue;
                }

                $seen[$slug] = true;

                yield self::LIST_URL.'/'.$slug;
            }
        }
    }

    public function fetch(string $url): ?RawBook
    {
        return $this->parse($url, $this->fetcher->get($url)->body);
    }

    /**
     * Read one saved page, so parser tests need no network.
     */
    public function parse(string $url, string $html): ?RawBook
    {
        $xpath = Html::xpath($html);
        $product = $this->productJsonLd($xpath);

        if ($product === []) {
            return null;
        }

        // The shop sells more than books; the ISBN is the one field that
        // tells them apart.
        $isbn = trim((string) ($product['isbn'] ?? ''));

        if ($isbn === '') {
            return null;
        }

        $description = $this->descriptionHtml($url, $html);
        $offer = is_array($product['offers'] ?? null) ? $product['offers'] : [];
        $brand = is_array($product['brand'] ?? null) ? $product['brand'] : [];
        $author = is_array($product['author'] ?? null) ? $product['author'] : [];
        $images = (array) ($product['image'] ?? []);

        return new RawBook(
            sourceKey: self::KEY,
            url: $url,
            externalId: isset($product['mpn']) ? (string) $product['mpn'] : null,
            title: isset($product['name']) ? (string) $product['name'] : null,
            authors: isset($author['name']) && $author['name'] !== self::NO_AUTHOR ? [(string) $author['name']] : [],
            publisher: $brand['name'] ?? $this->label($description, self::LABEL_PUBLISHER),
            isbn: $isbn,
            publishedYear: self::firstYear($this->label($description, self::LABEL_YEAR)),
            pages: self::firstNumber($this->label($description, self::LABEL_PAGES)),
            description: isset($product['description']) ? (string) $product['description'] : null,
            coverUrl: isset($images[0]) ? (string) $images[0] : null,
            price: isset($offer['price']) ? (string) $offer['price'] : null,
            inStock: isset($offer['availability'])
                ? str_contains((string) $offer['availability'], 'InStock')
                : null,
            payload: [
                'description' => $description,
                'json_ld' => $product,
                'cover_type' => $this->label($description, self::LABEL_COVER),
            ],
        );
    }

    /**
     * "624 бет" -> "624". Nothing here should ever need a second number.
     */
    private static function firstNumber(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return preg_match('/\d+/u', $value, $match) === 1 ? $match[0] : null;
    }

    /**
     * "2025 йил" -> "2025".
     */
    private static function firstYear(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return preg_match('/\d{4}/u', $value, $match) === 1 ? $match[0] : null;
    }

    /**
     * One value out of the free text block, keyed on the bold label the
     * site prints before it. The colon lands inside or outside the bold tag
     * depending on the page, so both are matched, and the value runs to the
     * next tag rather than a fixed length.
     */
    private function label(string $descriptionHtml, string $label): ?string
    {
        $pattern = '/<(b|strong)>\s*(?:<br\s*\/?>\s*)*'.preg_quote($label, '/').'\s*:?\s*(?:&nbsp;)?\s*<\/\1>\s*(?:&nbsp;)?\s*([^<]+)/u';

        if (preg_match($pattern, $descriptionHtml, $match) !== 1) {
            return null;
        }

        $value = Html::text(str_replace('&nbsp;', ' ', $match[2]));

        return $value === '' ? null : $value;
    }

    /**
     * The description's own markup, kept as HTML rather than text because
     * label() matches against its bold tags. It sits in the page's embedded
     * state, beside the slug of the book it describes; the state also holds
     * related books, so the slug has to match.
     */
    private function descriptionHtml(string $url, string $html): string
    {
        if (preg_match(self::STATE_PATTERN, $html, $match) !== 1) {
            return '';
        }

        $state = json_decode($match[1], true);
        $slug = basename((string) parse_url($url, PHP_URL_PATH));

        return is_array($state) ? $this->findDescription($state, $slug) ?? '' : '';
    }

    /**
     * @param  array<array-key, mixed>  $node
     */
    private function findDescription(array $node, string $slug): ?string
    {
        if (($node['slug'] ?? null) === $slug && is_string($node['description'] ?? null)) {
            return $node['description'];
        }

        foreach ($node as $child) {
            $found = is_array($child) ? $this->findDescription($child, $slug) : null;

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The product entry of the page's schema.org graph.
     *
     * @return array<string, mixed>
     */
    private function productJsonLd(DOMXPath $xpath): array
    {
        foreach ($xpath->query(self::XPATH_JSON_LD) ?: [] as $script) {
            try {
                $decoded = json_decode(trim($script->textContent), true, flags: JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                continue;
            }

            foreach (is_array($decoded['@graph'] ?? null) ? $decoded['@graph'] : [] as $item) {
                if (is_array($item) && in_array('Product', (array) ($item['@type'] ?? []), true)) {
                    return $item;
                }
            }
        }

        return [];
    }
}
