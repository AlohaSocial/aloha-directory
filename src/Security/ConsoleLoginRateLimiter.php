<?php

declare(strict_types=1);

namespace App\Security;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RateLimiter\AbstractRequestRateLimiter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Login throttling for the console.
 *
 * Symfony's login throttling (LoginThrottlingListener) enforces the limits per IP and per account
 * and IP: it consumes them before the credentials are checked and refuses the attempt once one is
 * used up. A successful login clears the account-and-IP counter.
 *
 * The limit per account alone is kept apart, because refusing every attempt once it is used up
 * would let anyone who knows a curator's e-mail address lock the curator out from every address.
 * limitAccount() counts each attempt against it, before the credentials are checked, but only
 * marks the request once it is used up. The sign-in then goes on: with the right password and a
 * valid passkey (or recovery code) the curator gets in, and every failure is reported as
 * AccountThrottledException, whichever part was wrong. So someone with the password learns
 * nothing from further second-factor guesses spread over many addresses. The per-account counter
 * runs out with its window.
 */
#[AsEventListener(event: CheckPassportEvent::class, method: 'limitAccount', priority: 2070)]
final class ConsoleLoginRateLimiter extends AbstractRequestRateLimiter
{
    /** Request attribute set when the per-account limit is used up (read by ConsoleAuthenticator). */
    public const ACCOUNT_THROTTLED = '_console_login_account_throttled';

    private const PER_IP = [50, '15 minutes'];
    private const PER_ACCOUNT_AND_IP = [5, '15 minutes'];
    private const PER_ACCOUNT = [20, '1 hour'];

    private readonly RateLimiterFactory $ip;
    private readonly RateLimiterFactory $accountAndIp;
    private readonly RateLimiterFactory $account;

    public function __construct(
        #[Autowire(service: 'cache.rate_limiter')]
        CacheItemPoolInterface $cache,
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        private readonly string $secret,
        private readonly RequestStack $requests,
    ) {
        $storage = new CacheStorage($cache);
        $factory = static fn (string $id, array $limit): RateLimiterFactory => new RateLimiterFactory(
            ['id' => $id, 'policy' => 'sliding_window', 'limit' => $limit[0], 'interval' => $limit[1]],
            $storage,
        );
        $this->ip = $factory('console_login_ip', self::PER_IP);
        $this->accountAndIp = $factory('console_login_account_ip', self::PER_ACCOUNT_AND_IP);
        $this->account = $factory('console_login_account', self::PER_ACCOUNT);
    }

    public function reset(Request $request): void
    {
        $this->accountAndIp->create($this->hash(self::username($request).'-'.$request->getClientIp()))->reset();
    }

    /**
     * Runs right after Symfony's LoginThrottlingListener (priority 2080), so an attempt refused per
     * IP does not count against the account, and before the credentials are checked, so
     * concurrent attempts are counted too.
     */
    public function limitAccount(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        $request = $this->requests->getMainRequest();
        if (null === $request || !$passport->hasBadge(SecondFactorBadge::class) || !$passport->hasBadge(UserBadge::class)) {
            return;
        }
        /** @var UserBadge $user */
        $user = $passport->getBadge(UserBadge::class);
        if (!$this->account->create($this->hash(self::normalize($user->getUserIdentifier())))->consume()->isAccepted()) {
            $request->attributes->set(self::ACCOUNT_THROTTLED, true);
        }
    }

    /**
     * The limits Symfony's LoginThrottlingListener enforces. The per-account limit is not among
     * them (see limitAccount()).
     *
     * @return list<LimiterInterface>
     */
    protected function getLimiters(Request $request): array
    {
        return [
            $this->ip->create($this->hash((string) $request->getClientIp())),
            $this->accountAndIp->create($this->hash(self::username($request).'-'.$request->getClientIp())),
        ];
    }

    private static function username(Request $request): string
    {
        return self::normalize((string) $request->attributes->get(SecurityRequestAttributes::LAST_USERNAME, ''));
    }

    private static function normalize(string $username): string
    {
        return 1 === preg_match('//u', $username) ? mb_strtolower($username, 'UTF-8') : strtolower($username);
    }

    private function hash(string $data): string
    {
        return hash_hmac('sha256', 'console-login:'.$data, $this->secret);
    }
}
