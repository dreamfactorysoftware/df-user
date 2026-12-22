<?php

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\TooManyRequestsException;
use DreamFactory\Core\Exceptions\UnauthorizedException;
use DreamFactory\Core\User\Components\AlternateAuth;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Alternate authentication logins count against the login attempt limits (df-core LoginAttemptLimiter),
 * per database service and user name: after the limit, further attempts get 429 before the remote user is
 * looked up or the password is checked.
 *
 * Runs on a bare container (config, array cache, log and request), no application boot.
 */
class AlternateAuthLoginLimitTest extends TestCase
{
    private $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new Repository(['df' => ['login_attempts' => []]]));
        $container->instance(RateLimiter::class, new RateLimiter(new CacheRepository(new ArrayStore())));
        $container->instance('request', Request::create('/api/v2/user/session', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.5']));
        $container->instance('log', new NullLogger());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    /**
     * An authenticator for service "altdb" whose remote table holds one user, "dan", without a database.
     */
    private function authenticator()
    {
        $auth = new class extends AlternateAuth {
            public $lookups = 0;

            public function __construct()
            {
                $this->service = 'altdb';
                $this->usernameField = 'username';
                $this->passwordField = 'password';
                $this->emailField = 'email';
            }

            protected function generateFilter($request)
            {
                return trim($request->input($this->usernameField));
            }

            protected function getRemoteUser($filter)
            {
                $this->lookups++;
                if ($filter !== 'dan') {
                    throw new UnauthorizedException('Invalid user information provided.');
                }

                return ['username' => 'dan', 'email' => 'dan@example.com', 'password' => password_hash('right', PASSWORD_BCRYPT, ['cost' => 4])];
            }
        };

        return $auth;
    }

    private function request($username, $password)
    {
        return new class(['username' => $username, 'password' => $password]) {
            public function __construct(private array $payload)
            {
            }

            public function input($key = null, $default = null)
            {
                return array_key_exists($key, $this->payload) ? $this->payload[$key] : $default;
            }
        };
    }

    public function testFailedLoginsAreLimitedBeforeTheLookup()
    {
        $auth = $this->authenticator();

        for ($i = 0; $i < 5; $i++) {
            try {
                $auth->handleLogin($this->request('dan', 'wrong' . $i));
                $this->fail('expected the login to fail');
            } catch (UnauthorizedException $e) {
                $this->assertSame('Invalid credential supplied.', $e->getMessage());
            }
        }
        $this->assertSame(5, $auth->lookups);

        try {
            $auth->handleLogin($this->request(' DAN ', 'right'));
            $this->fail('expected the login attempt limit');
        } catch (TooManyRequestsException $e) {
            $this->assertSame(429, $e->getStatusCode());
            $this->assertArrayHasKey('Retry-After', $e->getHeaders());
        }
        $this->assertSame(5, $auth->lookups, 'no lookup once the limit is reached');
    }

    public function testUnknownUsersCountToo()
    {
        $auth = $this->authenticator();

        for ($i = 0; $i < 5; $i++) {
            try {
                $auth->handleLogin($this->request('ghost', 'x'));
            } catch (UnauthorizedException $e) {
            }
        }
        $this->expectException(TooManyRequestsException::class);
        $auth->handleLogin($this->request('ghost', 'x'));
    }

    public function testOtherUsersAreNotAffected()
    {
        $auth = $this->authenticator();

        for ($i = 0; $i < 5; $i++) {
            try {
                $auth->handleLogin($this->request('ghost', 'x'));
            } catch (UnauthorizedException $e) {
            }
        }

        // dan is not limited: the check runs (and fails on the wrong password, without a 429).
        $this->expectException(UnauthorizedException::class);
        $this->expectExceptionMessage('Invalid credential supplied.');
        $auth->handleLogin($this->request('dan', 'wrong'));
    }

    public function testUserNamesAndPasswordsMustBeText()
    {
        $auth = $this->authenticator();

        foreach ([[['dan'], 'right'], [['dan', 'x'], 'right'], ['dan', ['right']]] as [$username, $password]) {
            try {
                $auth->handleLogin($this->request($username, $password));
                $this->fail('expected a bad request');
            } catch (BadRequestException $e) {
                $this->assertStringStartsWith('Invalid value for ', $e->getMessage());
            }
        }
        $this->assertSame(0, $auth->lookups, 'nothing is looked up');
    }

    public function testUserNameVariantsShareACounter()
    {
        $auth = $this->authenticator();

        for ($i = 0; $i < 5; $i++) {
            try {
                $auth->handleLogin($this->request('dan', 'wrong' . $i));
            } catch (UnauthorizedException $e) {
            }
        }
        foreach (["d\u{00E1}n", "da\u{0301}n", "dan\u{200B}", "\u{FF44}an"] as $variant) {
            try {
                $auth->handleLogin($this->request($variant, 'right'));
                $this->fail('expected the login attempt limit for ' . $variant);
            } catch (TooManyRequestsException $e) {
            }
        }
        $this->assertSame(5, $auth->lookups);
    }
}
