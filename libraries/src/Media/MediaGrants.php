<?php

/**
 * Joomla! Content Management System
 *
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\CMS\Media;

use Joomla\Session\SessionInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Grants for the media API, issued by an extension after its own permission check and kept in the session.
 *
 * A grant allows the current user to create files in one folder of one adapter and to change or delete
 * the files created with it, without access to the media manager.
 *
 * @since  __DEPLOY_VERSION__
 */
class MediaGrants
{
    /**
     * The session key of the grants.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    private const SESSION_KEY = 'media.grants';

    /**
     * The session.
     *
     * @var    SessionInterface
     * @since  __DEPLOY_VERSION__
     */
    private $session;

    /**
     * The id of the current user.
     *
     * @var    integer
     * @since  __DEPLOY_VERSION__
     */
    private $userId;

    /**
     * Constructor.
     *
     * @param   SessionInterface  $session  The session
     * @param   integer           $userId   The id of the current user
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(SessionInterface $session, int $userId)
    {
        $this->session = $session;
        $this->userId  = $userId;
    }

    /**
     * Issues a grant, or renews the grant of the same context, adapter and folder.
     *
     * Options: actions (create, edit, delete; default create), extensions (allowed file extensions, empty for
     * all the media manager allows), maxsize (bytes, 0 for the limit of the media manager), lifetime (seconds).
     *
     * @param   string  $context  The context of the grant, e.g. com_contact.contact.image
     * @param   string  $adapter  The adapter, e.g. local-images
     * @param   string  $folder   The folder below the root of the adapter, e.g. /contacts/temp
     * @param   array   $options  The options
     *
     * @return  string  The id of the grant, empty for guests and invalid folders
     *
     * @since   __DEPLOY_VERSION__
     */
    public function issue(string $context, string $adapter, string $folder, array $options = []): string
    {
        $folder = $this->cleanPath($folder);

        if ($this->userId < 1 || $adapter === '' || $folder === null) {
            return '';
        }

        $grants = $this->load();
        $id     = '';

        foreach ($grants as $key => $grant) {
            if ($grant['context'] === $context && $grant['adapter'] === $adapter && $grant['folder'] === $folder) {
                $id = $key;

                break;
            }
        }

        if ($id === '') {
            $id          = bin2hex(random_bytes(16));
            $grants[$id] = ['context' => $context, 'adapter' => $adapter, 'folder' => $folder, 'files' => []];
        }

        $grants[$id]['user']       = $this->userId;
        $grants[$id]['actions']    = array_values(array_intersect(['create', 'edit', 'delete'], $options['actions'] ?? ['create']));
        $grants[$id]['extensions'] = array_map('strtolower', array_values($options['extensions'] ?? []));
        $grants[$id]['maxsize']    = max(0, (int) ($options['maxsize'] ?? 0));
        $grants[$id]['expires']    = time() + max(60, (int) ($options['lifetime'] ?? 3600));

        $this->session->set(self::SESSION_KEY, $grants);

        return $id;
    }

    /**
     * Returns a grant of the current user that has not expired.
     *
     * @param   string  $id  The id of the grant
     *
     * @return  array|null
     *
     * @since   __DEPLOY_VERSION__
     */
    public function get(string $id): ?array
    {
        if ($id === '' || $this->userId < 1) {
            return null;
        }

        return $this->load()[$id] ?? null;
    }

    /**
     * Returns the id of the grant of a context.
     *
     * @param   string  $context  The context of the grant
     *
     * @return  string  The id, empty if there is no grant
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getIdByContext(string $context): string
    {
        foreach ($this->load() as $id => $grant) {
            if ($grant['context'] === $context) {
                return (string) $id;
            }
        }

        return '';
    }

    /**
     * Checks if a grant allows to create a file.
     *
     * @param   string   $id       The id of the grant
     * @param   string   $adapter  The adapter
     * @param   string   $folder   The folder of the new file
     * @param   string   $name     The name of the new file
     * @param   integer  $size     The size of the new file in bytes
     *
     * @return  boolean
     *
     * @since   __DEPLOY_VERSION__
     */
    public function allowsCreate(string $id, string $adapter, string $folder, string $name, int $size): bool
    {
        $grant = $this->get($id);

        if (
            $grant === null || !\in_array('create', $grant['actions'], true) || $grant['adapter'] !== $adapter
            || $grant['folder'] !== $this->cleanPath($folder) || $name === '' || preg_match('#[/\\\\]#', $name)
        ) {
            return false;
        }

        if ($grant['extensions'] && !\in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $grant['extensions'], true)) {
            return false;
        }

        return $grant['maxsize'] === 0 || $size <= $grant['maxsize'];
    }

    /**
     * Checks if a grant allows an action on a file that was created with it.
     *
     * @param   string  $id       The id of the grant
     * @param   string  $action   The action: read, edit or delete; read is always allowed for the own files
     * @param   string  $adapter  The adapter
     * @param   string  $path     The path of the file
     *
     * @return  boolean
     *
     * @since   __DEPLOY_VERSION__
     */
    public function allowsFile(string $id, string $action, string $adapter, string $path): bool
    {
        $grant = $this->get($id);

        return $grant !== null && $grant['adapter'] === $adapter
            && ($action === 'read' || \in_array($action, $grant['actions'], true))
            && \in_array($this->cleanPath($path), $grant['files'], true);
    }

    /**
     * Records a file that was created with a grant.
     *
     * @param   string  $id    The id of the grant
     * @param   string  $path  The path of the file
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function addFile(string $id, string $path): void
    {
        $grants = $this->load();
        $path   = $this->cleanPath($path);

        if (!isset($grants[$id]) || $path === null || \in_array($path, $grants[$id]['files'], true)) {
            return;
        }

        $grants[$id]['files'][] = $path;

        $this->session->set(self::SESSION_KEY, $grants);
    }

    /**
     * Removes a file from a grant.
     *
     * @param   string  $id    The id of the grant
     * @param   string  $path  The path of the file
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function removeFile(string $id, string $path): void
    {
        $grants = $this->load();

        if (!isset($grants[$id])) {
            return;
        }

        $grants[$id]['files'] = array_values(array_diff($grants[$id]['files'], [$this->cleanPath($path)]));

        $this->session->set(self::SESSION_KEY, $grants);
    }

    /**
     * Revokes a grant.
     *
     * @param   string  $id  The id of the grant
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function revoke(string $id): void
    {
        $grants = $this->load();

        unset($grants[$id]);

        $this->session->set(self::SESSION_KEY, $grants);
    }

    /**
     * Loads the grants of the current user that have not expired.
     *
     * @return  array[]
     *
     * @since   __DEPLOY_VERSION__
     */
    private function load(): array
    {
        $grants = [];

        foreach ((array) $this->session->get(self::SESSION_KEY, []) as $id => $grant) {
            if (\is_array($grant) && ($grant['user'] ?? 0) === $this->userId && ($grant['expires'] ?? 0) >= time()) {
                $grants[(string) $id] = $grant;
            }
        }

        return $grants;
    }

    /**
     * Normalises a path below the root of an adapter.
     *
     * @param   string  $path  The path
     *
     * @return  string|null  The path with a leading slash, null if it leaves the root
     *
     * @since   __DEPLOY_VERSION__
     */
    private function cleanPath(string $path): ?string
    {
        $segments = array_filter(explode('/', str_replace('\\', '/', $path)), 'strlen');

        if (!$segments || array_intersect($segments, ['.', '..'])) {
            return null;
        }

        return '/' . implode('/', $segments);
    }
}
