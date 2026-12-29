<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BookSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_admin_page_sends_a_guest_to_the_login_page(): void
    {
        $submission = BookSubmission::factory()->create();

        foreach (['/', '/books', '/scrape-runs', '/submissions', "/submissions/{$submission->id}"] as $path) {
            $this->get($path)->assertRedirect(route('login'));
        }
    }

    public function test_a_guest_cannot_decide_a_submission_or_start_a_run(): void
    {
        $submission = BookSubmission::factory()->create();

        $this->post(route('submissions.reject', $submission))->assertRedirect(route('login'));
        $this->post(route('scrape-runs.store'), ['source_key' => 'asaxiy_uz'])->assertRedirect(route('login'));

        $this->assertTrue($submission->fresh()->status->isOpen());
        $this->assertDatabaseCount('scrape_runs', 0);
    }

    public function test_the_login_page_shows_a_form(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('name="email"', false)
            ->assertSee('name="password"', false)
            ->assertDontSee('Scrape runs');
    }

    public function test_the_right_password_signs_in_and_returns_to_the_page_asked_for(): void
    {
        $user = User::factory()->create();
        $this->get(route('books.index'));

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('books.index'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_password_does_not_sign_in(): void
    {
        $user = User::factory()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_repeated_attempts_are_throttled(): void
    {
        $attempt = fn () => $this->post(route('login.store'), ['email' => 'a@example.com', 'password' => 'wrong']);

        foreach (range(1, 5) as $_) {
            $attempt();
        }

        $attempt()->assertTooManyRequests();
    }

    public function test_signing_out_ends_the_session(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_a_decision_is_recorded_against_whoever_is_signed_in(): void
    {
        User::factory()->create();
        $reviewer = User::factory()->create();
        $submission = BookSubmission::factory()->create();

        $this->actingAs($reviewer)->post(route('submissions.reject', $submission));

        $this->assertSame($reviewer->id, $submission->fresh()->reviewed_by);
    }

    public function test_the_admin_command_prints_a_password_that_works(): void
    {
        Artisan::call('admin:create', ['email' => 'admin@example.com']);
        preg_match('/Password: (\S+)/', Artisan::output(), $match);

        $this->assertTrue(Hash::check($match[1] ?? '', User::sole()->password));
    }

    public function test_running_the_admin_command_again_resets_the_password(): void
    {
        Artisan::call('admin:create', ['email' => 'admin@example.com']);
        $first = User::sole()->password;

        Artisan::call('admin:create', ['email' => 'admin@example.com']);

        $this->assertNotSame($first, User::sole()->password);
    }
}
