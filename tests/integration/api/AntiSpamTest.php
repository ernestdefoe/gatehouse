<?php

namespace ErnestDefoe\Gatehouse\Tests\integration\api;

use ErnestDefoe\Gatehouse\Standing;
use Flarum\Extend;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Guest;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * Guests, and accounts still being created, were never held and never make Gatehouse throw.
 *
 * fof/anti-spam asks can() about a member while they sign up, before they have an id. With
 * a confirmed email (a social login) that reached Standing::key(null): anti-spam's detectors
 * caught the TypeError, so the username was never checked, and a 500 wherever nothing caught it.
 */
class AntiSpamTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-approval', 'flarum-flags', 'fof-anti-spam', 'ernestdefoe-gatehouse');
        // A browser carries a CSRF token; a test request as a guest has none.
        $this->extend((new Extend\Csrf())->exemptRoute('users.create'));
        $this->setting('ernestdefoe-gatehouse.enabled', '1');
        $this->setting('fof-anti-spam.content-filter.blocked_words', 'spammer');
        $this->setting('fof-anti-spam.content-filter.spam_threshold', 1);
        // One sign-up per address a minute would stop the second one here.
        $this->setting('fof-anti-spam.registrationThrottleSeconds', 0);
    }

    #[Test]
    public function an_account_being_created_was_never_held(): void
    {
        $this->app();
        $standing = $this->app()->getContainer()->make(Standing::class);

        $new = new User();
        $new->is_email_confirmed = true;

        foreach ([$new, new Guest()] as $user) {
            $this->assertNull($standing->of($user));
            $this->assertFalse($standing->locksOut($user));
            $this->assertFalse($user->can('discussion.hide'));
        }
    }

    #[Test]
    public function a_social_sign_up_with_a_confirmed_email_is_checked_by_anti_spam(): void
    {
        $this->app();

        $this->assertSame(422, $this->register('spammer', 'spam@machine.local')->getStatusCode());
        $this->assertSame(0, $this->database()->table('users')->where('username', 'spammer')->count());

        $response = $this->register('newcomer', 'fine@machine.local');
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_guest_signs_up_with_anti_spam_installed(): void
    {
        $send = fn (string $username, string $email) => $this->send($this->request('POST', '/api/users', [
            'json' => ['data' => ['type' => 'users', 'attributes' => ['username' => $username, 'email' => $email, 'password' => 'a-long-password']]],
        ]));

        $this->assertSame(422, $send('spammer', 's@machine.local')->getStatusCode());
        $this->assertSame(201, $send('visitor', 'v@machine.local')->getStatusCode());
    }

    /** Sign up through a provider: its email confirms the account before it is saved. */
    private function register(string $username, string $email): ResponseInterface
    {
        $token = RegistrationToken::generate('test', $username, ['email' => $email], []);
        $token->save();

        return $this->send($this->request('POST', '/api/users', [
            'json' => ['data' => ['type' => 'users', 'attributes' => ['username' => $username, 'token' => $token->token]]],
        ]));
    }
}
