<?php

declare(strict_types=1);

namespace Nimbus\Tests\Auth;

use Nimbus\Auth\AuthUser;
use Nimbus\Auth\AuthUserProvider;
use Nimbus\Auth\OAuth\SocialIdentity;
use Nimbus\Http\HttpException;
use Nimbus\Notifications\Notification;
use Nimbus\Tests\Fixtures\ReferenceSocialUsers;
use Nimbus\Tests\Fixtures\SocialAccounts;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/** The resolver the social login docs show: no account is taken over through an e-mail claim. */
#[CoversNothing]
final class ReferenceSocialUsersTest extends TestCase
{
    /** @var array<string, array{email: string|null, verified: bool}> */
    private array $users = [];

    /** @var array<string, string> */
    private array $links = [];

    private ReferenceSocialUsers $resolver;

    protected function setUp(): void
    {
        $this->users = ['ada' => ['email' => 'ada@example.com', 'verified' => true]];
        $this->links = [];
        $this->resolver = new ReferenceSocialUsers(
            $this->userProvider(),
            $this->accounts(),
            ['google' => ['*'], 'microsoft' => ['corp.example']],
        );
    }

    public function testAnUnverifiedEmailClaimDoesNotEnterTheAccountThatOwnsTheAddress(): void
    {
        $this->assertRefused(new SocialIdentity('google', 'g-attacker', 'ada@example.com', 'Ada', false, []));
    }

    public function testAVerifiedEmailFromAProviderNotTrustedForTheDomainDoesNotEnter(): void
    {
        // Entra ID (nOAuth): the tenant owner sets the address and can mark it verified.
        $this->assertRefused(new SocialIdentity('microsoft', 'm-attacker', 'ada@example.com', 'Ada', true, []));
        // A provider absent from the list vouches for no domain.
        $this->assertRefused(new SocialIdentity('github', 'gh-attacker', 'ada@example.com', 'Ada', true, []));
    }

    public function testAnAccountWhoseOwnAddressIsUnverifiedIsNotJoined(): void
    {
        // Someone registered the address without proving it (account pre-hijacking).
        $this->users['squatted'] = ['email' => 'bob@example.com', 'verified' => false];

        $this->assertRefused(new SocialIdentity('google', 'g-bob', 'bob@example.com', 'Bob', true, []));
    }

    public function testAVerifiedEmailFromATrustedProviderJoinsTheAccountAndLinksTheIdentity(): void
    {
        $identity = new SocialIdentity('google', 'g-ada', 'ada@example.com', 'Ada', true, []);

        self::assertSame('ada', $this->resolver->resolve($identity));
        self::assertSame(['google:g-ada' => 'ada'], $this->links);

        // Later logins go by the provider's account id, whatever e-mail it reports.
        $renamed = new SocialIdentity('google', 'g-ada', 'ada@elsewhere.example', 'Ada', false, []);
        self::assertSame('ada', $this->resolver->resolve($renamed));
        self::assertCount(1, $this->users);

        $domain = new SocialIdentity('microsoft', 'm-carol', 'carol@corp.example', 'Carol', true, []);
        $this->users['carol'] = ['email' => 'carol@corp.example', 'verified' => true];
        self::assertSame('carol', $this->resolver->resolve($domain));

        // E-mail domains are case-insensitive: a trusted domain in upper case still vouches.
        $upper = new SocialIdentity('microsoft', 'm-dave', 'Dave@CORP.Example', 'Dave', true, []);
        $this->users['dave'] = ['email' => 'dave@corp.example', 'verified' => true];
        self::assertSame('dave', $this->resolver->resolve($upper));
    }

    public function testANewAccountKeepsOnlyAnAddressTheProviderVouchesFor(): void
    {
        $unverified = $this->resolver->resolve(new SocialIdentity('google', 'g-1', 'eve@example.com', 'Eve', false, []));
        $vouched = $this->resolver->resolve(new SocialIdentity('google', 'g-2', 'dan@example.com', 'Dan', true, []));

        self::assertSame(['email' => null, 'verified' => false], $this->users[$unverified]);
        self::assertSame(['email' => 'dan@example.com', 'verified' => true], $this->users[$vouched]);
        self::assertSame(['google:g-1' => $unverified, 'google:g-2' => $vouched], $this->links);
    }

    private function assertRefused(SocialIdentity $identity): void
    {
        $users = $this->users;
        try {
            $this->resolver->resolve($identity);
            self::fail('The identity must not enter the account that owns the address.');
        } catch (HttpException $error) {
            self::assertSame(409, $error->status);
        }
        self::assertSame([], $this->links);
        self::assertSame($users, $this->users);
    }

    private function userProvider(): AuthUserProvider
    {
        return new class ($this->users) implements AuthUserProvider {
            /** @param array<string, array{email: string|null, verified: bool}> $users */
            public function __construct(private array &$users)
            {
            }

            public function findById(string $identifier): ?AuthUser
            {
                $user = $this->users[$identifier] ?? null;

                return $user === null ? null : self::user($identifier, $user['verified']);
            }

            public function findByEmail(string $email): ?AuthUser
            {
                foreach ($this->users as $id => $user) {
                    if ($user['email'] !== null && strcasecmp($user['email'], $email) === 0) {
                        return self::user($id, $user['verified']);
                    }
                }

                return null;
            }

            public function updatePassword(AuthUser $user, string $passwordHash): void
            {
            }

            public function markEmailAsVerified(AuthUser $user): void
            {
            }

            private static function user(string $id, bool $verified): AuthUser
            {
                return new readonly class ($id, $verified) implements AuthUser {
                    public function __construct(private string $id, private bool $verified)
                    {
                    }

                    public function authIdentifier(): string
                    {
                        return $this->id;
                    }

                    public function hasVerifiedEmail(): bool
                    {
                        return $this->verified;
                    }

                    public function routeNotificationFor(string $channel, Notification $notification): mixed
                    {
                        return null;
                    }

                    public function notifiableKey(): string
                    {
                        return $this->id;
                    }

                    public function notifiableType(): string
                    {
                        return 'user';
                    }
                };
            }
        };
    }

    private function accounts(): SocialAccounts
    {
        return new class ($this->users, $this->links) implements SocialAccounts {
            /**
             * @param array<string, array{email: string|null, verified: bool}> $users
             * @param array<string, string> $links
             */
            public function __construct(private array &$users, private array &$links)
            {
            }

            public function linkedUser(string $provider, string $providerId): ?string
            {
                return $this->links[$provider . ':' . $providerId] ?? null;
            }

            public function link(string $provider, string $providerId, string $userId): void
            {
                $this->links[$provider . ':' . $providerId] = $userId;
            }

            public function createUser(SocialIdentity $identity, ?string $email): string
            {
                $id = 'user-' . (count($this->users) + 1);
                $this->users[$id] = ['email' => $email, 'verified' => $email !== null];

                return $id;
            }
        };
    }
}
