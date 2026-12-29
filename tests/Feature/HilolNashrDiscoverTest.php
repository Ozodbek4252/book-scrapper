<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Scraping\Drivers\HilolNashrDriver;
use App\Scraping\Exceptions\FetchFailedException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class HilolNashrDiscoverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Cache::clear();
        Sleep::fake();
        Http::preventStrayRequests();
    }

    private function fakeSite(int $secondPageStatus = 200): void
    {
        // Every listing page links to the last one, and to things that are
        // not books.
        $pagination = '<a href="/books?page=2">2</a><a href="/books?page=3">3</a>'
            .'<a href="/books?category=37">Darslik</a><a href="/cart">Savat</a>';

        Http::fake([
            '*/robots.txt' => Http::response("User-agent: *\nAllow: /"),
            'https://hilolnashr.uz/books' => Http::response(
                $pagination.'<a href="/books/iymon">Iymon</a><a href="/books/iymon">Iymon</a>'
                .'<a href="/books/yolgon">Yolgʻon</a>'
            ),
            'https://hilolnashr.uz/books?page=2' => Http::response(
                $pagination.'<a href="/books/yolgon">Yolgʻon</a><a href="/books/al-kamil-a1">Al Kamil</a>',
                $secondPageStatus,
            ),
            'https://hilolnashr.uz/books?page=3' => Http::response('<a href="/books/islom-tarixi">Islom tarixi</a>'),
        ]);
    }

    public function test_it_yields_every_book_once_from_the_first_page_to_the_last(): void
    {
        $this->fakeSite();

        $urls = iterator_to_array(app(HilolNashrDriver::class)->discover(), false);

        $this->assertSame([
            'https://hilolnashr.uz/books/iymon',
            'https://hilolnashr.uz/books/yolgon',
            'https://hilolnashr.uz/books/al-kamil-a1',
            'https://hilolnashr.uz/books/islom-tarixi',
        ], $urls);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'page=4'));
    }

    public function test_a_failing_listing_page_fails_the_walk_instead_of_cutting_it_short(): void
    {
        $this->fakeSite(secondPageStatus: 500);

        $this->expectException(FetchFailedException::class);

        iterator_to_array(app(HilolNashrDriver::class)->discover(), false);
    }

    public function test_discovery_is_lazy_so_later_pages_are_only_fetched_when_reached(): void
    {
        $this->fakeSite();

        $generator = app(HilolNashrDriver::class)->discover();

        $this->assertSame('https://hilolnashr.uz/books/iymon', $generator->current());
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'page=2'));
    }
}
