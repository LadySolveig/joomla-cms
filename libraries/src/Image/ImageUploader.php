<?php

/**
 * Joomla! Content Management System
 *
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\CMS\Image;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Event\Model\BeforeSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\Helper\MediaHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Utility\Utility;
use Joomla\Event\DispatcherInterface;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Path;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Service for the image uploads of the form field "imageupload".
 *
 * An image is stored in a temporary folder first and moved to its place when the form is saved.
 *
 * @since  __DEPLOY_VERSION__
 */
class ImageUploader
{
    /**
     * The event dispatcher.
     *
     * @var    DispatcherInterface
     * @since  __DEPLOY_VERSION__
     */
    private DispatcherInterface $dispatcher;

    /**
     * Constructor.
     *
     * @param   DispatcherInterface  $dispatcher  The event dispatcher.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(DispatcherInterface $dispatcher)
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * The name of the folder for temporary uploads, inside the upload folder.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const TEMP_FOLDER = 'temp';

    /**
     * Get the upload ID of the current session, used as name of the temporary file.
     *
     * Random, so the temporary files of other users cannot be guessed or overwritten.
     *
     * @param   string   $context  The context of the upload, e.g. com_contact.contact.image.
     * @param   boolean  $create   Create a new upload ID if none exists.
     *
     * @return  string  The upload ID, an empty string if none exists and none is created.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getUploadId(string $context, bool $create = true): string
    {
        $app      = Factory::getApplication();
        $uploadId = (string) $app->getUserState($this->getStateKey($context), '');

        if (preg_match('/^upload_[a-f0-9]{32}$/', $uploadId)) {
            return $uploadId;
        }

        if (!$create) {
            return '';
        }

        $uploadId = 'upload_' . bin2hex(random_bytes(16));
        $app->setUserState($this->getStateKey($context), $uploadId);

        return $uploadId;
    }

    /**
     * Reset the upload ID, the next upload gets a new one.
     *
     * @param   string  $context  The context of the upload.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function resetUploadId(string $context): void
    {
        Factory::getApplication()->setUserState($this->getStateKey($context), null);
    }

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
     * Store an uploaded image as temporary file {folder}/temp/{upload ID}.{extension} of the current session.
     *
     * Triggers onContentBeforeSave and onContentAfterSave with the context com_media.file, like an upload in the
     * media manager, so plugins (e.g. resizing) work for these images too.
     *
     * @param   array    $file     The uploaded file (keys name, type, tmp_name, error, size).
     * @param   string   $folder   The upload folder, see getUploadFolder().
     * @param   string   $context  The context of the upload.
     * @param   integer  $maxSize  The maximum file size in bytes, see getMaxUploadSize().
     *
     * @return  array  Keys "path" (relative to the site root), "url", "width" and "height".
     *
     * @since   __DEPLOY_VERSION__
     *
     * @throws  \RuntimeException  On an invalid file (code 400) or a failed write (code 500).
     */
    public function storeTempImage(array $file, string $folder, string $context, int $maxSize): array
    {
        // One file only, no arrays
        if (!\is_string($file['name'] ?? null) || !\is_string($file['tmp_name'] ?? null)) {
            throw new \RuntimeException(Text::_('JLIB_MEDIA_ERROR_UPLOAD_INPUT'), 400);
        }

        $error   = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $tmpName = $file['tmp_name'];
        $sizeMsg = Text::sprintf('JLIB_FORM_FIELD_IMAGEUPLOAD_ERROR_FILESIZE', HTMLHelper::_('number.bytes', $maxSize));

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new \RuntimeException($sizeMsg, 400);
        }

        if ($error !== UPLOAD_ERR_OK || $tmpName === '' || !is_uploaded_file($tmpName)) {
            throw new \RuntimeException(Text::_('JLIB_MEDIA_ERROR_UPLOAD_INPUT'), 400);
        }

        $size = (int) filesize($tmpName);

        if ($size > $maxSize) {
            throw new \RuntimeException($sizeMsg, 400);
        }

        $formatMsg = Text::_('JLIB_FORM_FIELD_IMAGEUPLOAD_ERROR_FORMAT');
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

        if (!\in_array($extension, $this->getImageExtensions(), true)) {
            throw new \RuntimeException($formatMsg, 400);
        }

        // Must be a real image, the extension is not enough
        $imageInfo = @getimagesize($tmpName);

        if (!$imageInfo || !str_starts_with((string) ($imageInfo['mime'] ?? ''), 'image/')) {
            throw new \RuntimeException($formatMsg, 400);
        }

        $name = $this->getUploadId($context) . '.' . $extension;

        // The checks of the media manager (extensions, MIME type, size), with the name the file gets
        if (!(new MediaHelper())->canUpload(['name' => $name, 'tmp_name' => $tmpName, 'size' => $size])) {
            throw new \RuntimeException($formatMsg, 400);
        }

        // No code in the content
        $descriptor = ['name' => $name, 'type' => (string) $imageInfo['mime'], 'tmp_name' => $tmpName, 'error' => $error, 'size' => $size];

        if (!InputFilter::isSafeFile($descriptor)) {
            throw new \RuntimeException($formatMsg, 400);
        }

        // The file as the media manager describes it, e.g. adapter local-images and path /contacts/temp
        $root              = trim(ComponentHelper::getParams('com_media')->get('image_path', 'images'), '/');
        $object            = new \stdClass();
        $object->adapter   = 'local-' . $root;
        $object->name      = $name;
        $object->path      = substr($folder, \strlen($root)) . '/' . self::TEMP_FOLDER;
        $object->data      = (string) file_get_contents($tmpName);
        $object->extension = $extension;

        $dispatcher = $this->dispatcher;
        PluginHelper::importPlugin('content', null, true, $dispatcher);
        PluginHelper::importPlugin('media-action', null, true, $dispatcher);

        $result = $dispatcher->dispatch('onContentBeforeSave', new BeforeSaveEvent('onContentBeforeSave', [
            'context' => 'com_media.file',
            'subject' => $object,
            'isNew'   => true,
            'data'    => $object,
        ]))->getArgument('result', []);

        if (\in_array(false, $result, true)) {
            throw new \RuntimeException(Text::_('JLIB_MEDIA_ERROR_UPLOAD_INPUT'), 400);
        }

        $path = $folder . '/' . self::TEMP_FOLDER . '/' . $name;

        try {
            $file = Path::check(JPATH_ROOT . '/' . $path, JPATH_ROOT);

            // Creates the folder
            if (!File::write($file, $object->data)) {
                throw new \RuntimeException(Text::_('JLIB_MEDIA_ERROR_UPLOAD_INPUT'), 500);
            }
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new \RuntimeException(Text::_('JLIB_MEDIA_ERROR_UPLOAD_INPUT'), 500, $e);
        }

        // Plugins may have changed the image
        $imageInfo = @getimagesize($file);

        if (!$imageInfo || !str_starts_with((string) ($imageInfo['mime'] ?? ''), 'image/')) {
            File::delete($file);

            throw new \RuntimeException($formatMsg, 400);
        }

        $dispatcher->dispatch('onContentAfterSave', new AfterSaveEvent('onContentAfterSave', [
            'context' => 'com_media.file',
            'subject' => $object,
            'isNew'   => true,
            'data'    => $object,
        ]));

        // Earlier uploads of the session with another extension
        $this->removeTempImages($folder, $context, $extension);

        return [
            'path'   => $path,
            'url'    => Uri::root() . $path,
            'width'  => (int) $imageInfo[0],
            'height' => (int) $imageInfo[1],
        ];
    }

    /**
     * Get the temporary file of the current session for a field value.
     *
     * The value must equal {folder}/temp/{upload ID}.{extension} exactly, so no other file is ever moved.
     *
     * @param   string  $value    The value of the field.
     * @param   string  $folder   The upload folder, see getUploadFolder().
     * @param   string  $context  The context of the upload.
     *
     * @return  string|null  The absolute path of the temporary file, null if the value is not an upload of the session.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getTempImage(string $value, string $folder, string $context): ?string
    {
        $uploadId = $this->getUploadId($context, false);

        if ($uploadId === '') {
            return null;
        }

        $extension = strtolower(pathinfo($value, PATHINFO_EXTENSION));

        if (
            $value !== $folder . '/' . self::TEMP_FOLDER . '/' . $uploadId . '.' . $extension
            || !\in_array($extension, $this->getImageExtensions(), true)
        ) {
            return null;
        }

        $file = JPATH_ROOT . '/' . $value;

        return is_file($file) && !is_link($file) ? $file : null;
    }

    /**
     * Move the temporary file of the current session into the upload folder.
     *
     * @param   string  $value    The value of the field, see getTempImage().
     * @param   string  $folder   The upload folder, see getUploadFolder().
     * @param   string  $context  The context of the upload.
     * @param   string  $name     The new file name without extension.
     *
     * @return  string|null  The new path relative to the site root, null on failure.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function moveTempImage(string $value, string $folder, string $context, string $name): ?string
    {
        $file = $this->getTempImage($value, $folder, $context);
        $name = File::makeSafe($name);

        if ($file === null || $name === '') {
            return null;
        }

        $path = $folder . '/' . $name . '.' . strtolower(pathinfo($file, PATHINFO_EXTENSION));

        try {
            $destination = Path::check(JPATH_ROOT . '/' . $path, JPATH_ROOT);

            // Never replace a file
            if (file_exists($destination) || !File::move($file, $destination)) {
                return null;
            }
        } catch (\Exception) {
            return null;
        }

        $this->removeTempImages($folder, $context);
        $this->resetUploadId($context);

        return $path;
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

    /**
     * Remove the temporary files of the current session.
     *
     * The names are built from the upload ID and the image extensions, the folder is not searched.
     *
     * @param   string  $folder   The upload folder, see getUploadFolder().
     * @param   string  $context  The context of the upload.
     * @param   string  $keep     The extension of the file to keep, e.g. the one just stored.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function removeTempImages(string $folder, string $context, string $keep = ''): void
    {
        $uploadId = $this->getUploadId($context, false);

        if ($uploadId === '') {
            return;
        }

        foreach ($this->getImageExtensions() as $extension) {
            $file = JPATH_ROOT . '/' . $folder . '/' . self::TEMP_FOLDER . '/' . $uploadId . '.' . $extension;

            if ($extension === $keep || !is_file($file)) {
                continue;
            }

            try {
                File::delete($file);
            } catch (\Exception) {
                // Best effort, the next upload, save or cancel tries again
            }
        }
    }

    /**
     * Get the key of the upload ID in the user state.
     *
     * @param   string  $context  The context of the upload.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private function getStateKey(string $context): string
    {
        return 'joomla.imageupload.' . preg_replace('/[^a-z0-9_.]/i', '', $context);
    }
}
