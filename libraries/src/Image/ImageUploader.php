<?php

/**
 * Joomla! Content Management System
 *
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\CMS\Image;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Utility\Utility;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Service for the image uploads of the form field "imageupload".
 *
 * The field uploads through the media API with a grant, see \Joomla\CMS\Media\MediaGrants. This service
 * only holds the settings of the upload and the value the media field would store.
 *
 * @since  __DEPLOY_VERSION__
 */
class ImageUploader
{
    /**
     * The name of the folder for temporary uploads, inside the upload folder.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const TEMP_FOLDER = 'temp';

    /**
     * Get the upload folder for a directory inside the image path of the media manager.
     *
     * @param   string  $directory  The directory relative to the image path, e.g. contacts, or a value of the media field
     *                              for directories, e.g. local-images:/contacts.
     *
     * @return  string|null  The folder relative to the site root, e.g. images/contacts, null if invalid.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getUploadFolder(string $directory): ?string
    {
        $root = trim(ComponentHelper::getParams('com_media')->get('image_path', 'images'), '/');

        // A value of the media field for directories, e.g. local-images:/contacts
        if (str_contains($directory, ':')) {
            [$adapter, $directory] = explode(':', $directory, 2);

            if ($adapter !== 'local-' . $root) {
                return null;
            }
        }

        $segments = explode('/', $root . '/' . trim(str_replace('\\', '/', $directory), '/'));

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || !preg_match('/^[\w\-. ]+$/u', $segment)) {
                return null;
            }
        }

        return implode('/', $segments);
    }

    /**
     * Returns the adapter of the media manager for the image folder, e.g. local-images.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getAdapter(): string
    {
        return 'local-' . trim(ComponentHelper::getParams('com_media')->get('image_path', 'images'), '/');
    }

    /**
     * Returns the path of an upload folder below the root of the adapter, e.g. /contacts for images/contacts.
     *
     * @param   string  $folder  The upload folder relative to the site root, see getUploadFolder()
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getAdapterPath(string $folder): string
    {
        return substr($folder, \strlen(trim(ComponentHelper::getParams('com_media')->get('image_path', 'images'), '/')));
    }

    /**
     * Get the allowed image extensions, as configured in the media manager.
     *
     * @return  string[]  The lower case image extensions.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getImageExtensions(): array
    {
        $extensions = ComponentHelper::getParams('com_media')->get('image_extensions', 'bmp,gif,jpg,jpeg,png,webp,avif');
        $extensions = array_map('strtolower', array_map('trim', explode(',', $extensions)));

        // No SVG: it may contain scripts
        return array_values(array_diff(array_filter($extensions, 'strlen'), ['svg']));
    }

    /**
     * Get the maximum upload size in bytes: the minimum of the field, media manager and PHP limits.
     *
     * @param   integer  $fieldMaxSize  The maximum size of the field in bytes, 0 for none.
     *
     * @return  integer  The maximum upload size in bytes.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getMaxUploadSize(int $fieldMaxSize = 0): int
    {
        $sizes = [(int) Utility::getMaxUploadSize($fieldMaxSize > 0 ? (string) $fieldMaxSize : null)];

        // Media manager limit in MB, 0 = none
        $mediaMaxSize = (int) ComponentHelper::getParams('com_media')->get('upload_maxsize', 10);

        if ($mediaMaxSize > 0) {
            $sizes[] = $mediaMaxSize * 1024 * 1024;
        }

        return min($sizes);
    }

    /**
     * Get the value for an image as the media field stores it, with its media path, width and height.
     *
     * @param   string  $path  The path relative to the site root, inside the image path of the media manager.
     *
     * @return  string  E.g. images/contacts/jane.jpg#joomlaImage://local-images/contacts/jane.jpg?width=300&height=200
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getMediaFieldValue(string $path): string
    {
        $root = trim(ComponentHelper::getParams('com_media')->get('image_path', 'images'), '/');

        if (!str_starts_with($path, $root . '/')) {
            return $path;
        }

        [$width, $height] = @getimagesize(JPATH_ROOT . '/' . $path) ?: [0, 0];

        return $path . '#joomlaImage://local-' . $root . substr($path, \strlen($root)) . '?width=' . (int) $width . '&height=' . (int) $height;
    }
}
