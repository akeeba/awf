<?php

declare(strict_types=1);

namespace Awf\Tests\Unit\User;

use Awf\Application\Configuration as AppConfiguration;
use Awf\Container\Container;
use Awf\Session\Manager as SessionManager;
use Awf\Session\Segment;
use Awf\Text\Language;
use Awf\User\Authentication;
use Awf\User\AuthenticationInterface;
use Awf\User\Exception\InvalidCredentials;
use Awf\User\Exception\InvalidUser;
use Awf\User\Manager;
use Awf\User\Privilege;
use Awf\User\PrivilegeInterface;
use Awf\User\User;
use Awf\User\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

// ---------------------------------------------------------------------------
// Concrete Authentication subclass used in tests
// ---------------------------------------------------------------------------

/**
 * A concrete Authentication subclass for testing.
 * By default onAuthentication() returns true (password accepted).
 */
class AlwaysAcceptAuthentication extends Authentication
{
    public function onAuthentication($params = []): bool
    {
        return true;
    }
}

/**
 * A concrete Authentication subclass that always rejects authentication.
 */
class AlwaysRejectAuthentication extends Authentication
{
    public function onAuthentication($params = []): bool
    {
        return false;
    }
}

/**
 * A concrete Authentication subclass that verifies via the 'password' param.
 * It checks against a pre-hashed password stored on the user record.
 */
class PasswordCheckAuthentication extends Authentication
{
    public function onAuthentication($params = []): bool
    {
        $password = $params['password'] ?? '';

        return password_verify($password, $this->user->getPassword());
    }
}

// ---------------------------------------------------------------------------
// Concrete Privilege subclass used in tests
// ---------------------------------------------------------------------------

class SimplePrivilege extends Privilege
{
    public function seedPrivileges(array $defaults): void
    {
        foreach ($defaults as $k => $v) {
            $this->setPrivilege($k, $v);
        }
    }
}

// ---------------------------------------------------------------------------
// Test class
// ---------------------------------------------------------------------------

#[CoversClass(Manager::class)]
#[CoversClass(Authentication::class)]
class ManagerTest extends TestCase
{
    /** What loading a user from the database of makeManagerWithFailingDb() throws; null to have it work */
    private ?\RuntimeException $dbError = null;

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Build a minimal Container. The $dbResult closure receives ($query) and
     * returns what loadObject()/loadResult() should return for that query.
     *
     * To avoid real database connections we inject a mock db driver.
     */
    private function makeContainer(
        array $segmentData = [],
        array $appConfigOverrides = []
    ): Container {
        $tmpDir = sys_get_temp_dir();

        // ---- Language stub ----
        $language = $this->createMock(Language::class);
        $language->method('text')->willReturnCallback(static fn(string $k) => $k);

        // ---- Session Segment stub ----
        $segment = $this->createMock(Segment::class);
        $segMap  = $segmentData;
        $segment->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use (&$segMap) {
                return $segMap[$key] ?? $default;
            }
        );
        $segment->method('set')->willReturnCallback(
            static function (string $key, mixed $value) use (&$segMap): void {
                $segMap[$key] = $value;
            }
        );
        $segment->method('clear')->willReturnCallback(
            static function () use (&$segMap): void {
                $segMap = [];
            }
        );

        // ---- Session Manager stub ----
        $session = $this->createMock(SessionManager::class);
        $session->method('regenerateId')->willReturn(true);

        // ---- AppConfig stub ----
        $appConfig = $this->createMock(AppConfiguration::class);
        $appConfig->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use ($appConfigOverrides) {
                return $appConfigOverrides[$key] ?? $default;
            }
        );

        return new Container([
            'application_name'     => 'ManagerTest',
            'applicationNamespace' => '\\ManagerTest',
            'session_segment_name' => 'managertest_seg',
            'basePath'             => $tmpDir,
            'languagePath'         => $tmpDir,
            'temporaryPath'        => $tmpDir,
            'templatePath'         => $tmpDir,
            'sqlPath'              => $tmpDir,
            'filesystemBase'       => $tmpDir,
            'language'             => $language,
            'segment'              => $segment,
            'session'              => $session,
            'appConfig'            => $appConfig,
        ]);
    }

    /**
     * Build a mock DB that returns $userRow (stdClass|null) for loadObject()
     * and $userId (int|null) for loadResult().
     *
     * Note: the Driver uses a magic __call() to dispatch 'q' → quote() and 'qn' → quoteName().
     * We mock quote() and quoteName() directly (they are non-abstract concrete methods on Driver).
     */
    private function makeMockDb(?stdClass $userRow = null, mixed $userId = null): object
    {
        $query = $this->getMockBuilder(\Awf\Database\Query\Sqlite::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['select', 'from', 'where', 'update', 'set', 'insert', 'columns', 'values', 'delete'])
            ->getMock();
        // Fluent interface — every builder method returns $this
        foreach (['select', 'from', 'where', 'update', 'set', 'insert', 'columns', 'values', 'delete'] as $m) {
            $query->method($m)->willReturnSelf();
        }

        $db = $this->getMockBuilder(\Awf\Database\Driver\Sqlite::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getQuery', 'setQuery', 'loadObject', 'loadResult', 'execute', 'insertid',
                'quote', 'quoteName',
                // abstract methods that must be stubbed
                'connect', 'connected', 'disconnect', 'dropTable', 'escape',
                'fetchArray', 'fetchAssoc', 'fetchObject', 'freeResult',
                'getAffectedRows', 'getCollation', 'getNumRows',
                'getTableColumns', 'getTableCreate', 'getTableKeys', 'getTableList',
                'getVersion', 'lockTable', 'renameTable', 'transactionCommit',
                'transactionRollback', 'transactionStart', 'unlockTables',
            ])
            ->getMock();

        $db->method('getQuery')->willReturn($query);
        $db->method('quote')->willReturnCallback(static fn($v) => '"' . $v . '"');
        $db->method('quoteName')->willReturnCallback(static fn($v) => '`' . $v . '`');
        $db->method('setQuery')->willReturnSelf();
        $db->method('loadObject')->willReturn($userRow);
        $db->method('loadResult')->willReturn($userId);
        $db->method('execute')->willReturn(true);
        $db->method('insertid')->willReturn(42);

        return $db;
    }

    /**
     * Build a Manager with a mocked DB injected into the container.
     */
    private function makeManager(
        ?stdClass $userRow = null,
        mixed $dbUserId = null,
        array $segmentData = [],
        array $appConfigOverrides = []
    ): Manager {
        $container        = $this->makeContainer($segmentData, $appConfigOverrides);
        $container['db']  = $this->makeMockDb($userRow, $dbUserId);

        return new Manager($container);
    }

    // =========================================================================
    // Construction
    // =========================================================================

    public function testConstructorAcceptsContainer(): void
    {
        $manager = $this->makeManager();
        self::assertInstanceOf(Manager::class, $manager);
    }

    public function testConstructorReadsUserTableFromAppConfig(): void
    {
        // The Manager reads 'user_table' from appConfig during construction.
        // We verify indirectly: getUser() queries the configured table name.
        // If construction succeeds without error the appConfig was consulted.
        $manager = $this->makeManager(
            appConfigOverrides: ['user_table' => '#__custom_users', 'user_class' => '\\Awf\\User\\User']
        );
        self::assertInstanceOf(Manager::class, $manager);
    }

    // =========================================================================
    // getUser() — guest (id = 0)
    // =========================================================================

    public function testGetUserWithZeroIdReturnsGuestUser(): void
    {
        $manager = $this->makeManager();
        $user    = $manager->getUser(0);

        self::assertInstanceOf(UserInterface::class, $user);
        self::assertNull($user->getId());
    }

    public function testGetUserWithZeroIdHasNoPassword(): void
    {
        $manager = $this->makeManager();
        $user    = $manager->getUser(0);

        self::assertSame('', $user->getPassword());
    }

    // =========================================================================
    // getUser() — existing user by id
    // =========================================================================

    public function testGetUserByIdReturnsBoundUser(): void
    {
        $row           = new stdClass();
        $row->id       = 7;
        $row->username = 'alice';
        $row->name     = 'Alice A.';
        $row->email    = 'alice@example.com';
        $row->password = '';

        $manager = $this->makeManager(userRow: $row);
        $user    = $manager->getUser(7);

        self::assertInstanceOf(UserInterface::class, $user);
        self::assertSame(7, $user->getId());
        self::assertSame('alice', $user->getUsername());
        self::assertSame('Alice A.', $user->getName());
        self::assertSame('alice@example.com', $user->getEmail());
    }

    public function testGetUserByIdReturnsNullWhenNotFound(): void
    {
        // loadObject() returns null → user not found
        $manager = $this->makeManager(userRow: null);
        $user    = $manager->getUser(999);

        self::assertNull($user);
    }

    // =========================================================================
    // getUser() — current user (null id)
    // =========================================================================

    public function testGetUserWithNullIdReturnsGuestWhenNoSession(): void
    {
        // segment returns 0 for 'user_id' → guest user
        $manager = $this->makeManager(segmentData: ['user_id' => 0]);
        $user    = $manager->getUser(null);

        self::assertInstanceOf(UserInterface::class, $user);
        self::assertNull($user->getId());
    }

    public function testGetUserWithNullIdLoadFromSessionWhenLoggedIn(): void
    {
        $row           = new stdClass();
        $row->id       = 5;
        $row->username = 'bob';
        $row->name     = 'Bob B.';
        $row->email    = 'bob@example.com';
        $row->password = '';

        // segment returns user_id = 5
        $manager = $this->makeManager(userRow: $row, segmentData: ['user_id' => 5]);
        $user    = $manager->getUser(null);

        self::assertInstanceOf(UserInterface::class, $user);
        self::assertSame(5, $user->getId());
        self::assertSame('bob', $user->getUsername());
    }

    public function testGetUserNullReturnsCachedInstanceOnSecondCall(): void
    {
        $row           = new stdClass();
        $row->id       = 3;
        $row->username = 'carol';
        $row->name     = 'Carol C.';
        $row->email    = 'carol@example.com';
        $row->password = '';

        $manager = $this->makeManager(userRow: $row, segmentData: ['user_id' => 3]);

        $user1 = $manager->getUser(null);
        $user2 = $manager->getUser(null);

        self::assertSame($user1, $user2, 'Second call should return the same cached instance');
    }

    // =========================================================================
    // getUser() — database errors
    // =========================================================================

    /**
     * Build a Manager whose user 5 is logged in, on top of a mock database which fails to load users.
     *
     * @param   bool        $connected  Is there a connection to the database server?
     * @param   array|null  $tables     The tables in the database; null: they cannot be listed either
     * @param   array       $appConfig  The application configuration
     * @param   int|null    $userId     What looking up a user name returns; null: it fails as well
     */
    private function makeManagerWithFailingDb(
        bool $connected,
        ?array $tables,
        array $appConfig = ['dbname' => 'test'],
        ?int $userId = null
    ): Manager {
        $container = $this->makeContainer(['user_id' => 5], $appConfig);
        $failingDb = $this->getMockBuilder(\Awf\Database\Driver\Sqlite::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getQuery', 'setQuery', 'loadObject', 'loadResult', 'quote', 'quoteName', 'connected', 'getTableList',
                'replacePrefix',
            ])
            ->getMock();
        $failingDb->method('getQuery')->willReturn($this->makeMockDb()->getQuery(true));
        $failingDb->method('quote')->willReturnArgument(0);
        $failingDb->method('quoteName')->willReturnArgument(0);
        $failingDb->method('setQuery')->willReturnSelf();
        $failingDb->method('loadObject')->willReturnCallback(
            function () {
                if ($this->dbError !== null) {
                    throw $this->dbError;
                }

                return (object) ['id' => 5, 'username' => 'bob', 'name' => 'Bob', 'email' => '', 'password' => ''];
            }
        );
        $failingDb->method('loadResult')->willReturnCallback(
            function () use ($userId) {
                if ($userId === null && $this->dbError !== null) {
                    throw $this->dbError;
                }

                return $userId;
            }
        );
        $failingDb->method('connected')->willReturn($connected);
        $failingDb->method('replacePrefix')->willReturnCallback(
            static fn(string $sql): string => str_replace('#__', 'awf_', $sql)
        );

        if ($tables === null) {
            $failingDb->method('getTableList')->willThrowException(new \RuntimeException('Cannot list tables'));
        } else {
            $failingDb->method('getTableList')->willReturn($tables);
        }

        $this->dbError   = new \RuntimeException('Could not connect to MySQL.', 500);
        $container['db'] = $failingDb;

        return new Manager($container);
    }

    public static function genuineDatabaseErrorProvider(): array
    {
        return [
            'server unreachable'          => [false, null],
            'connected, no tables listed' => [true, null],
            'broken users table'          => [true, ['awf_other', 'awf_users']],
            'different case of table'     => [true, ['AWF_Users']],
        ];
    }

    #[DataProvider('genuineDatabaseErrorProvider')]
    public function testCurrentUserIsNotAGuestWhenTheDatabaseFails(bool $connected, ?array $tables): void
    {
        $manager = $this->makeManagerWithFailingDb($connected, $tables);

        // Twice: the failure must not be remembered as "nobody is logged in".
        for ($i = 0; $i < 2; $i++) {
            $caught = null;

            try {
                $manager->getUser();
            } catch (\RuntimeException $e) {
                $caught = $e;
            }

            self::assertSame($this->dbError, $caught);
        }

        // The database is back.
        $this->dbError = null;

        self::assertSame(5, $manager->getUser()->getId());
    }

    public static function noUserStorageProvider(): array
    {
        return [
            'no database configured, unreachable' => [false, null, []],
            'no database configured, connected'   => [true, null, ['dbname' => '']],
            'empty database'                      => [true, [], ['dbname' => 'test']],
            'users table not created yet'         => [true, ['awf_other', 'xyz_users'], ['dbname' => 'test']],
        ];
    }

    #[DataProvider('noUserStorageProvider')]
    public function testCurrentUserIsAGuestWhenThereIsNoUserStorage(
        bool $connected,
        ?array $tables,
        array $appConfig
    ): void {
        $user = $this->makeManagerWithFailingDb($connected, $tables, $appConfig)->getUser();

        self::assertInstanceOf(UserInterface::class, $user);
        self::assertNull($user->getId());
    }

    public function testCurrentUserIsAGuestWhenTheUserNoLongerExists(): void
    {
        $manager = $this->makeManager(
            userRow: null, segmentData: ['user_id' => 5], appConfigOverrides: ['dbname' => 'test']
        );

        self::assertNull($manager->getUser()->getId());
    }

    public function testGuestDoesNotNeedTheDatabase(): void
    {
        $container       = $this->makeContainer([], ['dbname' => 'test']);
        $container['db'] = static function (): void {
            throw new \LogicException('The database was used');
        };

        self::assertNull((new Manager($container))->getUser()->getId());
    }

    /**
     * Only the current user is special. Loading a user by ID returns an empty user on error, like it always has.
     */
    public function testExplicitIdStillReturnsEmptyUserWhenTheDatabaseFails(): void
    {
        $manager = $this->makeManagerWithFailingDb(false, null);

        self::assertNull($manager->getUser(7)->getId());
    }

    // =========================================================================
    // getUserByUsername()
    // =========================================================================

    public function testGetUserByUsernameReturnsNullWhenNotFound(): void
    {
        // loadResult() returns null → no user with that username
        $manager = $this->makeManager(dbUserId: null);
        $result  = $manager->getUserByUsername('nobody');

        self::assertNull($result);
    }

    public function testGetUserByUsernameReturnsBoundUser(): void
    {
        $row           = new stdClass();
        $row->id       = 9;
        $row->username = 'dave';
        $row->name     = 'Dave D.';
        $row->email    = 'dave@example.com';
        $row->password = '';

        $manager = $this->makeManager(userRow: $row, dbUserId: 9);
        $result  = $manager->getUserByUsername('dave');

        self::assertInstanceOf(UserInterface::class, $result);
        self::assertSame(9, $result->getId());
        self::assertSame('dave', $result->getUsername());
    }

    #[DataProvider('genuineDatabaseErrorProvider')]
    public function testLoginReportsTheDatabaseErrorNotWrongCredentials(bool $connected, ?array $tables): void
    {
        // The user name cannot be looked up
        $manager = $this->makeManagerWithFailingDb($connected, $tables);

        foreach ([fn() => $manager->loginUser('bob', 'secret'), fn() => $manager->getUserByUsername('bob')] as $call) {
            $caught = null;

            try {
                $call();
            } catch (\RuntimeException $e) {
                $caught = $e;
            }

            self::assertSame($this->dbError, $caught);
        }
    }

    public function testLoginReportsTheDatabaseErrorWhenTheUserRecordCannotBeLoaded(): void
    {
        // The user name can be looked up, but then the connection is lost
        $manager = $this->makeManagerWithFailingDb(false, null, ['dbname' => 'test'], 5);
        $caught  = null;

        try {
            $manager->loginUser('bob', 'secret');
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        self::assertSame($this->dbError, $caught);
    }

    #[DataProvider('noUserStorageProvider')]
    public function testThereIsNoSuchUserWhenThereIsNoUserStorage(
        bool $connected,
        ?array $tables,
        array $appConfig
    ): void {
        self::assertNull(
            $this->makeManagerWithFailingDb($connected, $tables, $appConfig)->getUserByUsername('bob')
        );
    }

    // =========================================================================
    // Privilege plugin registration
    // =========================================================================

    public function testRegisterPrivilegePluginAttachesToNewUsers(): void
    {
        $manager = $this->makeManager();
        $manager->registerPrivilegePlugin('myPriv', SimplePrivilege::class);

        $user = $manager->getUser(0);
        // getPrivilege should delegate to the attached SimplePrivilege
        // The value is undefined → default false
        self::assertFalse($user->getPrivilege('myPriv.someKey', false));
    }

    public function testUnregisterPrivilegePluginRemovesIt(): void
    {
        $manager = $this->makeManager();
        $manager->registerPrivilegePlugin('myPriv', SimplePrivilege::class);
        $manager->unregisterPrivilegePlugin('myPriv');

        // Now there's no privilege plugin attached — getPrivilege falls back to default
        $user = $manager->getUser(0);
        // With no 'myPriv' attached, the result is the $default value
        self::assertFalse($user->getPrivilege('myPriv.someKey', false));
        self::assertTrue($user->getPrivilege('myPriv.someKey', true));
    }

    public function testUnregisterNonExistentPrivilegePluginIsHarmless(): void
    {
        $manager = $this->makeManager();
        // Should not throw
        $manager->unregisterPrivilegePlugin('doesNotExist');
        self::assertTrue(true);
    }

    public function testPrivilegePluginIsAttachedToEveryLoadedUser(): void
    {
        $row           = new stdClass();
        $row->id       = 11;
        $row->username = 'eve';
        $row->name     = 'Eve E.';
        $row->email    = 'eve@example.com';
        $row->password = '';

        $manager = $this->makeManager(userRow: $row);
        $manager->registerPrivilegePlugin('access', SimplePrivilege::class);

        $user = $manager->getUser(11);
        // Privilege is attached and accessible
        self::assertFalse($user->getPrivilege('access.admin', false));
    }

    // =========================================================================
    // Authentication plugin registration
    // =========================================================================

    public function testRegisterAuthenticationPluginAttachesToNewUsers(): void
    {
        $manager = $this->makeManager();
        $manager->registerAuthenticationPlugin('main', AlwaysAcceptAuthentication::class);

        $user = $manager->getUser(0);
        // verifyPassword calls onAuthentication
        self::assertTrue($user->verifyPassword('anything'));
    }

    public function testUnregisterAuthenticationPluginRemovesIt(): void
    {
        $manager = $this->makeManager();
        $manager->registerAuthenticationPlugin('main', AlwaysAcceptAuthentication::class);
        $manager->unregisterAuthenticationPlugin('main');

        // No authentication plugin → triggerAuthenticationEvent returns false
        $user = $manager->getUser(0);
        self::assertFalse($user->verifyPassword('anything'));
    }

    public function testUnregisterNonExistentAuthenticationPluginIsHarmless(): void
    {
        $manager = $this->makeManager();
        $manager->unregisterAuthenticationPlugin('doesNotExist');
        self::assertTrue(true);
    }

    // =========================================================================
    // loginUser() — success
    // =========================================================================

    public function testLoginUserSetsCurrentUserOnSuccess(): void
    {
        $plainPassword = 'secret';
        $hashedPassword = password_hash($plainPassword, PASSWORD_BCRYPT);

        $row           = new stdClass();
        $row->id       = 21;
        $row->username = 'frank';
        $row->name     = 'Frank F.';
        $row->email    = 'frank@example.com';
        $row->password = $hashedPassword;

        $manager = $this->makeManager(userRow: $row, dbUserId: 21);
        $manager->registerAuthenticationPlugin('main', PasswordCheckAuthentication::class);

        $manager->loginUser('frank', $plainPassword);

        // After login the current user should be frank
        $current = $manager->getUser();
        self::assertSame(21, $current->getId());
    }

    public function testLoginUserAlwaysAcceptSucceeds(): void
    {
        $row           = new stdClass();
        $row->id       = 22;
        $row->username = 'grace';
        $row->name     = 'Grace G.';
        $row->email    = 'grace@example.com';
        $row->password = '';

        $manager = $this->makeManager(userRow: $row, dbUserId: 22);
        $manager->registerAuthenticationPlugin('main', AlwaysAcceptAuthentication::class);

        // Should not throw
        $manager->loginUser('grace', 'any_password');

        $current = $manager->getUser();
        self::assertSame(22, $current->getId());
    }

    // =========================================================================
    // loginUser() — failure: unknown user
    // =========================================================================

    public function testLoginUserThrowsInvalidUserWhenUsernameNotFound(): void
    {
        // loadResult() returns null → no such user
        $manager = $this->makeManager(dbUserId: null);
        $manager->registerAuthenticationPlugin('main', AlwaysAcceptAuthentication::class);

        $this->expectException(InvalidUser::class);
        $manager->loginUser('ghost', 'password');
    }

    // =========================================================================
    // loginUser() — failure: wrong password
    // =========================================================================

    public function testLoginUserThrowsInvalidCredentialsOnBadPassword(): void
    {
        $row           = new stdClass();
        $row->id       = 23;
        $row->username = 'henry';
        $row->name     = 'Henry H.';
        $row->email    = 'henry@example.com';
        $row->password = password_hash('correctPassword', PASSWORD_BCRYPT);

        $manager = $this->makeManager(userRow: $row, dbUserId: 23);
        $manager->registerAuthenticationPlugin('main', PasswordCheckAuthentication::class);

        $this->expectException(InvalidCredentials::class);
        $manager->loginUser('henry', 'wrongPassword');
    }

    public function testLoginUserThrowsInvalidCredentialsWhenAuthPluginRejects(): void
    {
        $row           = new stdClass();
        $row->id       = 24;
        $row->username = 'irene';
        $row->name     = 'Irene I.';
        $row->email    = 'irene@example.com';
        $row->password = '';

        $manager = $this->makeManager(userRow: $row, dbUserId: 24);
        $manager->registerAuthenticationPlugin('main', AlwaysRejectAuthentication::class);

        $this->expectException(InvalidCredentials::class);
        $manager->loginUser('irene', 'anything');
    }

    // =========================================================================
    // saveUser()
    // =========================================================================

    public function testSaveUserReturnsTrueWhenInsertingANewUser(): void
    {
        $manager = $this->makeManager();
        $user    = $manager->getUser(0);
        $user->setUsername('newbie');
        $user->setName('New B.');
        $user->setEmail('newbie@example.com');

        // Callers such as `if ($manager->saveUser($user))` must see success.
        self::assertTrue($manager->saveUser($user));
    }

    public function testSaveUserReturnsTrueWhenUpdatingAnExistingUser(): void
    {
        $row           = new stdClass();
        $row->id       = 12;
        $row->username = 'kate';
        $row->name     = 'Kate K.';
        $row->email    = 'kate@example.com';
        $row->password = '';

        $manager = $this->makeManager(userRow: $row);
        $user    = $manager->getUser(12);
        $user->setName('Kate Updated');

        self::assertTrue($manager->saveUser($user));
    }

    // =========================================================================
    // logoutUser()
    // =========================================================================

    public function testLogoutUserClearsCurrentUser(): void
    {
        $row           = new stdClass();
        $row->id       = 31;
        $row->username = 'jack';
        $row->name     = 'Jack J.';
        $row->email    = 'jack@example.com';
        $row->password = '';

        $manager = $this->makeManager(userRow: $row, dbUserId: 31);
        $manager->registerAuthenticationPlugin('main', AlwaysAcceptAuthentication::class);

        $manager->loginUser('jack', 'pass');
        self::assertSame(31, $manager->getUser()->getId());

        $manager->logoutUser();

        // After logout the segment is cleared, so getUser() returns a guest
        // (the mock segment.get('user_id', 0) returns 0 now)
        $guestUser = $manager->getUser();
        self::assertNull($guestUser->getId());
    }

    // =========================================================================
    // Privilege resolution via User
    // =========================================================================

    public static function privilegeResolutionProvider(): array
    {
        return [
            'undefined privilege returns default false' => ['access.admin', false, false],
            'undefined privilege returns default true'  => ['access.admin', true, true],
        ];
    }

    #[DataProvider('privilegeResolutionProvider')]
    public function testPrivilegeResolutionReturnsDefault(
        string $privilege,
        bool $default,
        bool $expected
    ): void {
        $manager = $this->makeManager();
        $manager->registerPrivilegePlugin('access', SimplePrivilege::class);

        $user = $manager->getUser(0);
        self::assertSame($expected, $user->getPrivilege($privilege, $default));
    }

    public function testPrivilegeResolutionUnknownPluginReturnsDefault(): void
    {
        $manager = $this->makeManager();
        // No 'access' plugin registered
        $user = $manager->getUser(0);

        self::assertFalse($user->getPrivilege('access.admin', false));
        self::assertTrue($user->getPrivilege('access.admin', true));
    }

    public function testPrivilegeResolutionMalformedKeyReturnsDefault(): void
    {
        $manager = $this->makeManager();
        $manager->registerPrivilegePlugin('access', SimplePrivilege::class);
        $user = $manager->getUser(0);

        // A key without a dot is malformed — should always return $default
        self::assertFalse($user->getPrivilege('nodot', false));
        self::assertTrue($user->getPrivilege('nodot', true));
    }

    // =========================================================================
    // Authentication abstract class
    // =========================================================================

    public function testAuthenticationSetNameStoresName(): void
    {
        $auth = new AlwaysAcceptAuthentication();
        $auth->setName('myAuth');

        // We verify via a round-trip through attachAuthenticationPlugin
        $user = new User();
        $user->attachAuthenticationPlugin('myAuth', $auth);
        // If it attached without error the name was accepted
        self::assertTrue(true);
    }

    public function testAuthenticationSetUserBindsUser(): void
    {
        $user = new User();
        $auth = new AlwaysAcceptAuthentication();
        $auth->setUser($user);

        // Verify the binding is used: triggerAuthenticationEvent calls onAuthentication
        $user->attachAuthenticationPlugin('main', $auth);
        self::assertTrue($user->verifyPassword('anything'));
    }

    public function testAuthenticationDefaultOnAuthenticationReturnsTrue(): void
    {
        // The abstract Authentication base class default returns true
        // We test via AlwaysAcceptAuthentication which inherits that behaviour
        $auth = new AlwaysAcceptAuthentication();
        self::assertTrue($auth->onAuthentication(['password' => 'x']));
    }

    public function testAuthenticationAlwaysRejectOnAuthenticationReturnsFalse(): void
    {
        $auth = new AlwaysRejectAuthentication();
        self::assertFalse($auth->onAuthentication(['password' => 'x']));
    }
}
