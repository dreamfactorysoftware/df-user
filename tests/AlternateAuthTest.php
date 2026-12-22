<?php

use DreamFactory\Core\User\Components\AlternateAuth;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Testing\TestServiceRequest;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;

class AlternateAuthTest extends \DreamFactory\Core\Testing\TestCase
{
    public $serviceId = null;

    public function setUp(): void
    {
        parent::setUp();

        User::updateOrCreate(
            ['email' => 'admin@test.com'],
            [
                'name'         => 'DF Admin',
                'first_name'   => 'DF',
                'last_name'    => 'Admin',
                'password'     => 'Dream123!',
                'is_sys_admin' => true,
                'is_active'    => true
            ]
        );
        DB::statement(
            'CREATE TABLE IF NOT EXISTS df_unit_test.alt_auth_user (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(255) NOT NULL UNIQUE,
                password VARCHAR(255) NOT NULL,
                is_sys_admin TINYINT(1) NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1
            )'
        );
        DB::statement('DELETE FROM df_unit_test.alt_auth_user WHERE email = ?', ['admin@test.com']);
        DB::statement(
            'INSERT INTO df_unit_test.alt_auth_user (email, password, is_sys_admin, is_active) VALUES (?, ?, ?, ?)',
            ['admin@test.com', password_hash('Dream123!', PASSWORD_BCRYPT), 1, 1]
        );

        // Authenticate as sys admin so RBAC doesn't block service access
        Session::authenticate(['email' => 'admin@test.com', 'password' => 'Dream123!']);

        $data = [
            'name'        => 'mysql',
            'type'        => 'mysql',
            'label'       => 'mysql',
            'description' => 'Mysql test db service',
            'is_active'   => 1,
            'config'      => [
                'host'          => env('ALT_AUTH_DB_HOST', 'localhost'),
                'database'      => env('SQLDB_DATABASE', 'df_unit_test'),
                'username'      => env('ALT_AUTH_DB_USERNAME', 'homestead'),
                'password'      => env('ALT_AUTH_DB_PASSWORD', 'secret'),
                'cache_enabled' => false
            ]
        ];

        $service = Service::create($data);
        $this->serviceId = $service->id;
    }

    public function tearDown(): void
    {
        Service::whereId($this->serviceId)->delete();
        DB::statement('DELETE FROM df_unit_test.alt_auth_user WHERE email = ?', ['admin@test.com']);
        User::whereEmail('admin@test.com')->delete();

        parent::tearDown();
    }

    public function testGenerateFilter()
    {
        $table = 'df_unit_test.user ';
        $usernameField = 'email';
        $passwordField = ' password';
        $emailField = 'email';
        $otherFields = 'is_sys_admin, last_name';
        $filters = 'is_active= true,is_smart=1 , is_big=false';

        $auth = new AlternateAuth($this->serviceId, $table, $usernameField, $passwordField, $emailField);
        $auth->setOtherFields($otherFields);
        $auth->setFilters($filters);

        $this->assertEquals('mysql', $this->getNonPublicProperty($auth, 'service'));
        $this->assertEquals('df_unit_test.user', $this->getNonPublicProperty($auth, 'table'));

        $request = new TestServiceRequest(
            'POST', [], [], ['email' => 'admin@test.com', 'password' => 'Dream123!', 'is_sys_admin' => true]
        );
        $filterString = $this->invokeMethod($auth, 'generateFilter', [$request]);
        $this->assertEquals(
            '((is_active = :alt_auth_0) AND (is_smart = :alt_auth_1) AND (is_big = :alt_auth_2) AND ' .
            '(email = :alt_auth_3) AND (is_sys_admin = :alt_auth_4) AND (last_name = :alt_auth_5))',
            $filterString
        );
        $this->assertEquals(
            [
                ':alt_auth_0' => 1,
                ':alt_auth_1' => '1',
                ':alt_auth_2' => 0,
                ':alt_auth_3' => 'admin@test.com',
                ':alt_auth_4' => 1,
                ':alt_auth_5' => '',
            ],
            $this->getNonPublicProperty($auth, 'filterParams')
        );
    }

    public function testHandleLoginSuccess()
    {
        $table = 'alt_auth_user';
        $usernameField = 'email';
        $passwordField = ' password';
        $emailField = 'email';
        $otherFields = 'is_sys_admin';
        $filters = 'is_active=true';

        $auth = new AlternateAuth($this->serviceId, $table, $usernameField, $passwordField, $emailField);
        $auth->setOtherFields($otherFields);
        $auth->setFilters($filters);
        $request = new TestServiceRequest(
            'POST', [], [], ['email' => 'admin@test.com', 'password' => 'Dream123!', 'is_sys_admin' => true]
        );
        \DreamFactory\Core\Utility\Session::put('app.id', 1);
        $result = $auth->handleLogin($request);
        $this->assertTrue(isset($result['session_token']));
        $this->assertEquals('admin@test.com', $result['email']);
    }

    public function testHandleLoginSuccess2()
    {
        $table = 'alt_auth_user';
        $usernameField = 'email';
        $passwordField = ' password';
        $emailField = 'email';
        $otherFields = 'is_sys_admin';
        $filters = null;

        $auth = new AlternateAuth($this->serviceId, $table, $usernameField, $passwordField, $emailField);
        $auth->setOtherFields($otherFields);
        $auth->setFilters($filters);
        $request = new TestServiceRequest(
            'POST', [], [], ['email' => 'admin@test.com', 'password' => 'Dream123!', 'is_sys_admin' => true]
        );
        \DreamFactory\Core\Utility\Session::put('app.id', 1);
        $result = $auth->handleLogin($request);
        $this->assertTrue(isset($result['session_token']));
        $this->assertEquals('admin@test.com', $result['email']);
    }

    public function testHandleLoginFailure1()
    {
        $table = 'alt_auth_user';
        $usernameField = 'email';
        $passwordField = ' password';
        $emailField = 'email';
        $otherFields = 'is_sys_admin';
        $filters = 'is_active=true';

        $auth = new AlternateAuth($this->serviceId, $table, $usernameField, $passwordField, $emailField);
        $auth->setOtherFields($otherFields);
        $auth->setFilters($filters);
        $request = new TestServiceRequest(
            'POST', [], [], ['email' => 'admin@test.com', 'password' => 'Dream123!1', 'is_sys_admin' => true]
        );
        \DreamFactory\Core\Utility\Session::put('app.id', 1);
        $this->expectException(\DreamFactory\Core\Exceptions\UnauthorizedException::class);
        $this->expectExceptionMessage('Invalid credential supplied');
        $auth->handleLogin($request);
    }

    public function testHandleLoginFailure2()
    {
        $table = 'alt_auth_user';
        $usernameField = 'email';
        $passwordField = ' password';
        $emailField = 'email_address';
        $otherFields = 'is_sys_admin';
        $filters = 'is_active=true';

        $auth = new AlternateAuth($this->serviceId, $table, $usernameField, $passwordField, $emailField);
        $auth->setOtherFields($otherFields);
        $auth->setFilters($filters);
        $request = new TestServiceRequest(
            'POST', [], [], ['email' => 'admin@test.com', 'password' => 'Dream123!', 'is_sys_admin' => true]
        );
        \DreamFactory\Core\Utility\Session::put('app.id', 1);
        $this->expectException(\DreamFactory\Core\Exceptions\InternalServerErrorException::class);
        $this->expectExceptionMessage('Failed to retrieve alternate user\'s email address using field email_address');
        $auth->handleLogin($request);
    }

    public function testHandleLoginFailure3()
    {
        $table = 'alt_auth_user';
        $usernameField = 'email';
        $passwordField = ' password';
        $emailField = 'email';
        $otherFields = 'is_sys_admin';
        $filters = 'is_active=true';

        $auth = new AlternateAuth($this->serviceId, $table, $usernameField, $passwordField, $emailField);
        $auth->setOtherFields($otherFields);
        $auth->setFilters($filters);
        $request = new TestServiceRequest(
            'POST', [], [], ['email' => 'admin@test.com', 'password' => 'Dream123!', 'is_sys_admin' => false]
        );
        \DreamFactory\Core\Utility\Session::put('app.id', 1);
        $this->expectException(\DreamFactory\Core\Exceptions\UnauthorizedException::class);
        $this->expectExceptionMessage('Invalid credential supplied');
        print_r($auth->handleLogin($request));
    }

    public function testHandleLoginFailure4()
    {
        $table = 'user123';
        $usernameField = 'email';
        $passwordField = ' password';
        $emailField = 'email';
        $otherFields = 'is_sys_admin';
        $filters = 'is_active=true';

        $auth = new AlternateAuth($this->serviceId, $table, $usernameField, $passwordField, $emailField);
        $auth->setOtherFields($otherFields);
        $auth->setFilters($filters);
        $request = new TestServiceRequest(
            'POST', [], [], ['email' => 'admin@test.com', 'password' => 'Dream123!', 'is_sys_admin' => false]
        );
        \DreamFactory\Core\Utility\Session::put('app.id', 1);
        $this->expectException(\DreamFactory\Core\Exceptions\RestException::class);
        $auth->handleLogin($request);
    }

    public function testHandleLoginFailure5()
    {
        $table = 'alt_auth_user';
        $usernameField = 'email';
        $passwordField = ' password';
        $emailField = 'email';
        $otherFields = 'is_sys_admin';
        $filters = 'is_active=true';

        $auth = new AlternateAuth($this->serviceId, $table, $usernameField, $passwordField, $emailField);
        $auth->setOtherFields($otherFields);
        $auth->setFilters($filters);
        $request = new TestServiceRequest(
            'POST', [], [], ['email' => 'admin@test.com', 'password' => 'Dream123!']
        );
        \DreamFactory\Core\Utility\Session::put('app.id', 1);
        $this->expectException(\DreamFactory\Core\Exceptions\UnauthorizedException::class);
        $this->expectExceptionMessage('Invalid credential supplied');
        $auth->handleLogin($request);
    }

    public function testSetService1()
    {
        $this->expectException(\DreamFactory\Core\Exceptions\InternalServerErrorException::class);
        $this->expectExceptionMessage('No alternate db service found with id -9999');
        new AlternateAuth(-9999, 'user', 'email', 'password', 'email');
    }

    public function testSetService2()
    {
        $this->expectException(\DreamFactory\Core\Exceptions\InternalServerErrorException::class);
        $this->expectExceptionMessage('No service id provided');
        new AlternateAuth('', 'user', 'email', 'password', 'email');
    }

    public function testSetTable()
    {
        $this->expectException(\DreamFactory\Core\Exceptions\InternalServerErrorException::class);
        $this->expectExceptionMessage('No table name provided');
        new AlternateAuth($this->serviceId, '', 'email', 'password', 'email');
    }

    public function testSetUsernameField()
    {
        $this->expectException(\DreamFactory\Core\Exceptions\InternalServerErrorException::class);
        $this->expectExceptionMessage('No username field provided');
        new AlternateAuth($this->serviceId, 'user', ' ', 'password', 'email');
    }

    public function testSetPasswordField()
    {
        $this->expectException(\DreamFactory\Core\Exceptions\InternalServerErrorException::class);
        $this->expectExceptionMessage('No password field provided');
        new AlternateAuth($this->serviceId, 'user', 'email', null, 'email');
    }

    public function testSetEmailField()
    {
        $this->expectException(\DreamFactory\Core\Exceptions\InternalServerErrorException::class);
        $this->expectExceptionMessage('No email field provided');
        new AlternateAuth($this->serviceId, 'user', 'email', 'password', 0);
    }
}
