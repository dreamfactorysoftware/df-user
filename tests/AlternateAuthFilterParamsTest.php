<?php

use DreamFactory\Core\Exceptions\UnauthorizedException;
use DreamFactory\Core\Facades\ServiceManager;
use DreamFactory\Core\Testing\TestServiceRequest;
use DreamFactory\Core\User\Components\AlternateAuth;

class AlternateAuthFilterParamsTest extends \DreamFactory\Core\Testing\TestCase
{
    /** @var object Stand-in for the service manager, records the lookup request */
    protected $services;

    protected function makeAuth($otherFields = null, $filters = null)
    {
        $this->services = new class {
            public $response;
            public $query = [];

            public function getServiceNameById($id)
            {
                return 'altdb';
            }

            public function handleRequest($service, $verb, $resource, $query = [])
            {
                $this->query = $query;

                return $this->response;
            }
        };
        ServiceManager::swap($this->services);

        $auth = new AlternateAuth(7, 'members', 'username', 'password', 'email');
        $auth->setOtherFields($otherFields);
        $auth->setFilters($filters);

        return $auth;
    }

    protected function respondWith($status, $content)
    {
        $this->services->response = new class($status, $content) {
            public function __construct(private $status, private $content)
            {
            }

            public function getStatusCode()
            {
                return $this->status;
            }

            public function getContent()
            {
                return $this->content;
            }
        };
    }

    protected function login(AlternateAuth $auth, array $payload)
    {
        $request = new TestServiceRequest('POST', [], [], $payload);
        $filter = $this->invokeMethod($auth, 'generateFilter', [$request]);

        return $this->invokeMethod($auth, 'getRemoteUser', [$filter]);
    }

    public function testFilterUsesNamedParameters()
    {
        $auth = $this->makeAuth('is_sys_admin, last_name', 'is_active= true,is_big=false');
        $request = new TestServiceRequest(
            'POST', [], [], ['username' => ' alice ', 'password' => 'pw', 'is_sys_admin' => true]
        );

        $filter = $this->invokeMethod($auth, 'generateFilter', [$request]);

        $this->assertEquals(
            '((is_active = :alt_auth_0) AND (is_big = :alt_auth_1) AND (username = :alt_auth_2) AND ' .
            '(is_sys_admin = :alt_auth_3) AND (last_name = :alt_auth_4))',
            $filter
        );
        $this->assertSame(
            [':alt_auth_0' => 1, ':alt_auth_1' => 0, ':alt_auth_2' => 'alice', ':alt_auth_3' => 1, ':alt_auth_4' => ''],
            $this->getNonPublicProperty($auth, 'filterParams')
        );
    }

    public static function operatorUsernames()
    {
        return [
            'double pipe'      => ['nobody || email LIKE a%'],
            'double ampersand' => ['nobody && id = 1'],
            'xor'              => ['nobody XOR id > 0'],
            'nor'              => ['nobody NOR id > 0'],
            'comparison'       => ['nobody > a'],
        ];
    }

    /**
     * @dataProvider operatorUsernames
     */
    public function testOperatorCharactersStayInTheBoundValue($username)
    {
        $auth = $this->makeAuth();
        $this->respondWith(200, ['resource' => []]);

        try {
            $this->login($auth, ['username' => $username, 'password' => 'pw']);
            $this->fail('Lookup with no matching record must not succeed.');
        } catch (UnauthorizedException $e) {
            $this->assertEquals('Invalid credential supplied.', $e->getMessage());
        }

        $this->assertEquals('(username = :alt_auth_0)', $this->services->query['filter']);
        $this->assertSame([':alt_auth_0' => $username], $this->services->query['params']);
    }

    public function testSingleRecordIsReturned()
    {
        $auth = $this->makeAuth();
        $this->respondWith(200, ['resource' => [['username' => 'alice', 'email' => 'alice@example.com']]]);

        $user = $this->login($auth, ['username' => 'alice', 'password' => 'pw']);

        $this->assertEquals('alice@example.com', $user['email']);
    }

    public static function lookupOutcomes()
    {
        return [
            'no record'       => [200, ['resource' => []]],
            'several records' => [200, ['resource' => [['id' => 1], ['id' => 2]]]],
            'service error'   => [400, ['error' => ['message' => 'Invalid or unparsable field in filter request.']]],
            'server error'    => [500, ['error' => ['message' => 'Server error']]],
        ];
    }

    /**
     * @dataProvider lookupOutcomes
     */
    public function testLookupOutcomesShareOneResponse($status, $content)
    {
        $auth = $this->makeAuth();
        $this->respondWith($status, $content);

        $this->expectException(UnauthorizedException::class);
        $this->expectExceptionMessage('Invalid credential supplied.');
        $this->login($auth, ['username' => 'alice', 'password' => 'pw']);
    }

    public function testNonScalarValueIsRejected()
    {
        $auth = $this->makeAuth('tenant');

        $this->expectException(UnauthorizedException::class);
        $this->expectExceptionMessage('Invalid credential supplied.');
        $this->login($auth, ['username' => 'alice', 'password' => 'pw', 'tenant' => ['a', 'b']]);
    }

    public function testNonScalarUsernameIsRejected()
    {
        $auth = $this->makeAuth();

        $this->expectException(UnauthorizedException::class);
        $this->expectExceptionMessage('Invalid credential supplied.');
        $this->login($auth, ['username' => ['alice'], 'password' => 'pw']);
    }
}
