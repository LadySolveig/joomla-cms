<?php

/**
 * @package     Joomla.UnitTest
 * @subpackage  Media
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Libraries\Cms\Media;

use Joomla\CMS\Media\MediaGrants;
use Joomla\Session\SessionInterface;
use Joomla\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Test class for MediaGrants.
 *
 * @package     Joomla.UnitTest
 * @subpackage  Media
 *
 * @since       __DEPLOY_VERSION__
 */
#[TestDox('The MediaGrants')]
class MediaGrantsTest extends UnitTestCase
{
    /**
     * The data of the session stub.
     *
     * @var    array
     * @since  __DEPLOY_VERSION__
     */
    private $data = [];

    /**
     * Resets the data of the session stub.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->data = [];
    }

    /**
     * Folders no grant is issued for.
     *
     * @return  array
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function invalidFolderProvider(): array
    {
        return [
            'empty'             => [''],
            'root'              => ['/'],
            'parent folder'     => ['/contacts/../..'],
            'current folder'    => ['/contacts/./temp'],
            'parent, backslash' => ['contacts\\..\\temp'],
        ];
    }

    /**
     * Requests to create a file that a grant for local-images:/contacts/temp, jpg and png up to 1000 bytes refuses.
     *
     * @return  array
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function refusedCreateProvider(): array
    {
        return [
            'other adapter'     => ['local-files', '/contacts/temp', 'a.jpg', 10],
            'parent folder'     => ['local-images', '/contacts', 'a.jpg', 10],
            'sub folder'        => ['local-images', '/contacts/temp/sub', 'a.jpg', 10],
            'folder with dots'  => ['local-images', '/contacts/temp/..', 'a.jpg', 10],
            'empty name'        => ['local-images', '/contacts/temp', '', 10],
            'path in the name'  => ['local-images', '/contacts/temp', '../a.jpg', 10],
            'backslash in name' => ['local-images', '/contacts/temp', 'sub\\a.jpg', 10],
            'other extension'   => ['local-images', '/contacts/temp', 'a.php', 10],
            'double extension'  => ['local-images', '/contacts/temp', 'a.jpg.php', 10],
            'no extension'      => ['local-images', '/contacts/temp', 'jpg', 10],
            'too large'         => ['local-images', '/contacts/temp', 'a.jpg', 1001],
        ];
    }

    /**
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('issue a grant with the given limits')]
    public function testIssue(): void
    {
        $grants = $this->createGrants(42);
        $id     = $this->issue($grants);
        $grant  = $grants->get($id);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $id);
        $this->assertSame('com_contact.contact.image', $grant['context']);
        $this->assertSame('local-images', $grant['adapter']);
        $this->assertSame('/contacts/temp', $grant['folder']);
        $this->assertSame(['create', 'delete'], $grant['actions']);
        $this->assertSame(['jpg', 'png'], $grant['extensions']);
        $this->assertSame(1000, $grant['maxsize']);
        $this->assertSame([], $grant['files']);
        $this->assertSame($id, $grants->getIdByContext('com_contact.contact.image'));
    }

    /**
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('only grant create and ignore unknown actions by default')]
    public function testIssueDefaultActions(): void
    {
        $grants = $this->createGrants(42);

        $this->assertSame(['create'], $grants->get($grants->issue('com_example.item', 'local-images', '/a'))['actions']);
        $this->assertSame(
            ['edit'],
            $grants->get($grants->issue('com_example.other', 'local-images', '/b', ['actions' => ['edit', 'move', 'read']]))['actions']
        );
    }

    /**
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('do not issue a grant to a guest')]
    public function testIssueGuest(): void
    {
        $grants = $this->createGrants(0);

        $this->assertSame('', $this->issue($grants));
        $this->assertSame([], $this->data);
    }

    /**
     * @param   string  $folder  The folder
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('invalidFolderProvider')]
    #[TestDox('do not issue a grant for an invalid folder')]
    public function testIssueInvalidFolder(string $folder): void
    {
        $grants = $this->createGrants(42);

        $this->assertSame('', $grants->issue('com_example.item', 'local-images', $folder));
        $this->assertSame('', $grants->issue('com_example.item', '', '/contacts/temp'));
        $this->assertSame([], $this->data);
    }

    /**
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('renew the grant of the same context, adapter and folder and keep its files')]
    public function testIssueRenews(): void
    {
        $grants = $this->createGrants(42);
        $id     = $this->issue($grants);

        $grants->addFile($id, '/contacts/temp/a.jpg');

        $this->assertSame($id, $grants->issue('com_contact.contact.image', 'local-images', 'contacts/temp/', ['actions' => ['create']]));
        $this->assertSame(['create'], $grants->get($id)['actions']);
        $this->assertSame(['/contacts/temp/a.jpg'], $grants->get($id)['files']);
        $this->assertNotSame($id, $grants->issue('com_contact.contact.image', 'local-images', '/contacts/other'));
    }

    /**
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('allow to create a file within the limits of the grant')]
    public function testAllowsCreate(): void
    {
        $grants = $this->createGrants(42);
        $id     = $this->issue($grants);

        $this->assertTrue($grants->allowsCreate($id, 'local-images', '/contacts/temp', 'a.jpg', 1000));
        $this->assertTrue($grants->allowsCreate($id, 'local-images', 'contacts/temp/', 'A.PNG', 1));
    }

    /**
     * @param   string   $adapter  The adapter
     * @param   string   $folder   The folder
     * @param   string   $name     The file name
     * @param   integer  $size     The size
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('refusedCreateProvider')]
    #[TestDox('do not allow to create a file outside the limits of the grant')]
    public function testAllowsCreateRefused(string $adapter, string $folder, string $name, int $size): void
    {
        $grants = $this->createGrants(42);

        $this->assertFalse($grants->allowsCreate($this->issue($grants), $adapter, $folder, $name, $size));
    }

    /**
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('do not allow to create a file without the action create or without a grant')]
    public function testAllowsCreateWithoutAction(): void
    {
        $grants = $this->createGrants(42);
        $id     = $grants->issue('com_example.item', 'local-images', '/contacts/temp', ['actions' => ['delete']]);

        $this->assertFalse($grants->allowsCreate($id, 'local-images', '/contacts/temp', 'a.jpg', 10));
        $this->assertFalse($grants->allowsCreate('', 'local-images', '/contacts/temp', 'a.jpg', 10));
        $this->assertFalse($grants->allowsCreate('unknown', 'local-images', '/contacts/temp', 'a.jpg', 10));
    }

    /**
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('only allow the granted actions on the files created with the grant')]
    public function testAllowsFile(): void
    {
        $grants = $this->createGrants(42);
        $id     = $this->issue($grants);

        $this->assertFalse($grants->allowsFile($id, 'read', 'local-images', '/contacts/temp/a.jpg'));

        $grants->addFile($id, '/contacts/temp/a.jpg');

        $this->assertTrue($grants->allowsFile($id, 'read', 'local-images', '/contacts/temp/a.jpg'));
        $this->assertTrue($grants->allowsFile($id, 'delete', 'local-images', 'contacts/temp/a.jpg'));
        $this->assertFalse($grants->allowsFile($id, 'edit', 'local-images', '/contacts/temp/a.jpg'));
        $this->assertFalse($grants->allowsFile($id, 'read', 'local-files', '/contacts/temp/a.jpg'));
        $this->assertFalse($grants->allowsFile($id, 'read', 'local-images', '/contacts/temp/b.jpg'));
        $this->assertFalse($grants->allowsFile($id, 'read', 'local-images', '/contacts/temp'));

        $grants->removeFile($id, '/contacts/temp/a.jpg');

        $this->assertFalse($grants->allowsFile($id, 'read', 'local-images', '/contacts/temp/a.jpg'));
    }

    /**
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('do not give the grant to another user of the same session')]
    public function testOtherUser(): void
    {
        $grants = $this->createGrants(42);
        $id     = $this->issue($grants);

        $grants->addFile($id, '/contacts/temp/a.jpg');

        $other = $this->createGrants(43);

        $this->assertNull($other->get($id));
        $this->assertSame('', $other->getIdByContext('com_contact.contact.image'));
        $this->assertFalse($other->allowsCreate($id, 'local-images', '/contacts/temp', 'a.jpg', 10));
        $this->assertFalse($other->allowsFile($id, 'read', 'local-images', '/contacts/temp/a.jpg'));
        $this->assertNull($this->createGrants(0)->get($id));
    }

    /**
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('ignore an expired grant')]
    public function testExpired(): void
    {
        $grants = $this->createGrants(42);
        $id     = $this->issue($grants);

        $this->data['media.grants'][$id]['expires'] = time() - 1;

        $this->assertNull($grants->get($id));
        $this->assertFalse($grants->allowsCreate($id, 'local-images', '/contacts/temp', 'a.jpg', 10));
    }

    /**
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[TestDox('revoke a grant')]
    public function testRevoke(): void
    {
        $grants = $this->createGrants(42);
        $id     = $this->issue($grants);

        $grants->revoke($id);

        $this->assertNull($grants->get($id));
        $this->assertSame('', $grants->getIdByContext('com_contact.contact.image'));
    }

    /**
     * Issues the grant used by most tests.
     *
     * @param   MediaGrants  $grants  The grants
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private function issue(MediaGrants $grants): string
    {
        return $grants->issue(
            'com_contact.contact.image',
            'local-images',
            '/contacts/temp',
            ['actions' => ['create', 'delete'], 'extensions' => ['JPG', 'png'], 'maxsize' => 1000]
        );
    }

    /**
     * Creates the grants of a user on the session stub shared by a test.
     *
     * @param   integer  $userId  The id of the user
     *
     * @return  MediaGrants
     *
     * @since   __DEPLOY_VERSION__
     */
    private function createGrants(int $userId): MediaGrants
    {
        $session = $this->createStub(SessionInterface::class);
        $session->method('get')->willReturnCallback(fn ($name, $default = null) => $this->data[$name] ?? $default);
        $session->method('set')->willReturnCallback(function ($name, $value = null) {
            $this->data[$name] = $value;

            return null;
        });

        return new MediaGrants($session, $userId);
    }
}
