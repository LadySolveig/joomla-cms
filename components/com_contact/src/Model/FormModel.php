<?php

/**
 * @package     Joomla.Site
 * @subpackage  com_contact
 *
 * @copyright   (C) 2020 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Component\Contact\Site\Model;

use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Helper\MediaHelper;
use Joomla\CMS\Helper\TagsHelper;
use Joomla\CMS\Image\ImageUploader;
use Joomla\CMS\Language\Associations;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Media\MediaGrants;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Path;
use Joomla\Registry\Registry;
use Joomla\Utilities\ArrayHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Contact Component Contact Model
 *
 * @since  4.0.0
 */
class FormModel extends \Joomla\Component\Contact\Administrator\Model\ContactModel
{
    /**
     * The default directory for uploaded contact images, inside the image path of the media manager.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const IMAGE_UPLOAD_DIRECTORY = 'contacts';

    /**
     * The context of the image uploads, it separates them from the uploads of other forms.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const IMAGE_UPLOAD_CONTEXT = 'com_contact.contact.image';

    /**
     * Model typeAlias string. Used for version history.
     *
     * @var    string
     *
     * @since  4.0.0
     */
    public $typeAlias = 'com_contact.contact';

    /**
     * Name of the form
     *
     * @var    string
     *
     * @since  4.0.0
     */
    protected $formName = 'form';

    /**
     * Method to get the row form.
     *
     * @param   array    $data      Data for the form.
     * @param   boolean  $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return  Form|boolean  A Form object, false on failure
     *
     * @since   4.0.0
     */
    public function getForm($data = [], $loadData = true)
    {
        $form = parent::getForm($data, $loadData);

        // Prevent messing with article language and category when editing existing contact with associations
        if ($id = $this->getState('contact.id') && Associations::isEnabled()) {
            $associations = Associations::getAssociations('com_contact', '#__contact_details', 'com_contact.item', $id);

            // Make fields read only
            if (!empty($associations)) {
                $form->setFieldAttribute('language', 'readonly', 'true');
                $form->setFieldAttribute('language', 'filter', 'unset');
            }
        }

        return $form;
    }

    /**
     * Method to get contact data.
     *
     * @param   integer  $itemId  The id of the contact.
     *
     * @return  \stdClass|false  Contact item data object on success, false on failure.
     *
     * @throws  \Exception
     *
     * @since   4.0.0
     */
    public function getItem($itemId = null)
    {
        $itemId = (int) (!empty($itemId)) ? $itemId : $this->getState('contact.id');

        // Get a row instance.
        $table = $this->getTable();

        // Attempt to load the row.
        try {
            if (!$table->load($itemId)) {
                return false;
            }
        } catch (\Exception $e) {
            Factory::getApplication()->enqueueMessage($e->getMessage());

            return false;
        }

        $properties = $table->getProperties();
        $value      = ArrayHelper::toObject($properties);

        // Convert field to Registry.
        $value->params = new Registry($value->params);

        // Convert the metadata field to an array.
        $registry        = new Registry($value->metadata);
        $value->metadata = $registry->toArray();

        if ($itemId) {
            $value->tags = new TagsHelper();
            $value->tags->getTagIds($value->id, 'com_contact.contact');
            $value->metadata['tags'] = $value->tags;
        }

        return $value;
    }

    /**
     * Get the return URL.
     *
     * @return  string  The return URL.
     *
     * @since   4.0.0
     */
    public function getReturnPage()
    {
        return base64_encode($this->getState('return_page', ''));
    }

    /**
     * Method to save the form data.
     *
     * @param   array  $data  The form data.
     *
     * @return  boolean  True on success.
     *
     * @since   4.0.0
     *
     * @throws  \Exception
     */
    public function save($data)
    {
        // Associations are not edited in frontend ATM so we have to inherit them
        if (
            Associations::isEnabled() && !empty($data['id'])
            && $associations = Associations::getAssociations('com_contact', '#__contact_details', 'com_contact.item', $data['id'])
        ) {
            foreach ($associations as $tag => $associated) {
                $associations[$tag] = (int) $associated->id;
            }

            $data['associations'] = $associations;
        }

        $uploader = Factory::getContainer()->get(ImageUploader::class);
        $folder   = $this->getImageUploadFolder();
        $previous = null;

        // Without access to the media manager the image stays, is removed or is the upload of this session
        if ($folder !== null && \array_key_exists('image', $data) && $this->useImageUpload()) {
            $table = $this->getTable();
            $table->load((int) ($data['id'] ?? 0));

            $stored = (string) $table->image;
            $image  = (string) $data['image'];

            if ($image !== '' && $image !== $stored) {
                $name  = ApplicationHelper::stringURLSafe((string) ($data['alias'] ?? '') ?: (string) ($data['name'] ?? '')) ?: 'contact';
                $moved = $this->moveUploadedImage($image, $folder, $name . '-' . bin2hex(random_bytes(4)));

                if ($moved === null) {
                    Factory::getApplication()->enqueueMessage(Text::_('COM_CONTACT_ERROR_CONTACT_IMAGE_NOT_SAVED'), 'error');
                }

                $image = $moved === null ? $stored : $uploader->getMediaFieldValue($moved);
            }

            $data['image'] = $image;
            $previous      = $image !== $stored ? $stored : null;
        }

        if (!parent::save($data)) {
            return false;
        }

        // Only after a successful save, the stored image must not point to a deleted file
        if ($previous) {
            $this->deleteUploadedImage($previous, $folder, (int) $this->getState($this->getName() . '.id'));
        }

        // Uploads of this session that were not used
        $this->removeUploadedImages();

        return true;
    }

    /**
     * Moves an image that was uploaded with the grant of this form from the temporary folder to the upload folder.
     *
     * @param   string  $value   The path of the uploaded image relative to the site root.
     * @param   string  $folder  The upload folder relative to the site root.
     * @param   string  $name    The new file name without extension.
     *
     * @return  string|null  The new path relative to the site root, null if the image was not uploaded with the grant.
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function moveUploadedImage(string $value, string $folder, string $name): ?string
    {
        $uploader  = Factory::getContainer()->get(ImageUploader::class);
        $grants    = $this->getMediaGrants();
        $grantId   = $grants->getIdByContext(self::IMAGE_UPLOAD_CONTEXT);
        $adapter   = $uploader->getAdapter();
        $source    = $uploader->getAdapterPath($value);
        $name      = File::makeSafe($name);
        $extension = strtolower(pathinfo($value, PATHINFO_EXTENSION));

        // Only a file the media API stored for this grant, and only a real image
        if (
            $name === '' || !$grants->allowsFile($grantId, 'read', $adapter, $source)
            || !\in_array($extension, $uploader->getImageExtensions(), true)
            || !@getimagesize(JPATH_ROOT . '/' . $value)
        ) {
            return null;
        }

        try {
            $this->getMediaModel()->move($adapter, $source, $uploader->getAdapterPath($folder) . '/' . $name . '.' . $extension, false);
        } catch (\Exception) {
            return null;
        }

        $grants->removeFile($grantId, $source);

        return $folder . '/' . $name . '.' . $extension;
    }

    /**
     * Gets the grants of the current user for the media API.
     *
     * @return  MediaGrants
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function getMediaGrants(): MediaGrants
    {
        return new MediaGrants(Factory::getApplication()->getSession(), (int) $this->getCurrentUser()->id);
    }

    /**
     * Gets the model of the media API.
     *
     * @return  \Joomla\Component\Media\Administrator\Model\ApiModel
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function getMediaModel()
    {
        return Factory::getApplication()->bootComponent('com_media')->getMVCFactory()->createModel('Api', 'Administrator', ['ignore_request' => true]);
    }

    /**
     * Removes the temporary image uploads of the current session and revokes the grant they were uploaded with.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function removeUploadedImages(): void
    {
        $grants  = $this->getMediaGrants();
        $grantId = $grants->getIdByContext(self::IMAGE_UPLOAD_CONTEXT);
        $grant   = $grants->get($grantId);

        if ($grant === null) {
            return;
        }

        foreach ($grant['files'] as $path) {
            try {
                $this->getMediaModel()->delete($grant['adapter'], $path);
            } catch (\Exception) {
                // Best effort, a leftover file in the temporary folder is not an error
            }
        }

        $grants->revoke($grantId);
    }

    /**
     * Gets the folder for uploaded contact images from the options of the component.
     *
     * @return  string|null  The folder relative to the site root, e.g. images/contacts, null if invalid.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getImageUploadFolder(): ?string
    {
        $uploader  = Factory::getContainer()->get(ImageUploader::class);
        $directory = trim((string) ComponentHelper::getParams('com_contact')->get('upload_directory', ''));
        $folder    = $directory !== '' ? $uploader->getUploadFolder($directory) : null;

        // Not set, the image folder itself or a folder of another adapter: the default folder
        return $folder ?? $uploader->getUploadFolder(self::IMAGE_UPLOAD_DIRECTORY);
    }

    /**
     * Checks if the user uploads the image with the upload field instead of selecting it in the media manager.
     *
     * @return  boolean  True without access to the media manager and with the permission to upload contact images.
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function useImageUpload(): bool
    {
        $user = $this->getCurrentUser();

        return !$user->guest
            && !$user->authorise('core.manage', 'com_media')
            && !$user->authorise('core.create', 'com_media')
            && $user->authorise('core.upload.image', 'com_contact');
    }

    /**
     * Deletes a replaced image, if it lies in the upload folder, was named on save and no other contact uses it.
     *
     * @param   string   $image   The value of the replaced image.
     * @param   string   $folder  The upload folder.
     * @param   integer  $pk      The ID of the saved contact.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function deleteUploadedImage(string $image, string $folder, int $pk): void
    {
        $path = MediaHelper::getCleanMediaFieldValue($image);

        // Directly in the upload folder only
        if (!str_starts_with($path, $folder . '/') || str_contains(substr($path, \strlen($folder) + 1), '/') || str_contains($path, '..')) {
            return;
        }

        // Only files named on save, e.g. jane-doe-1a2b3c4d.jpg: an image selected in the media manager stays
        if (!preg_match('/-[a-f0-9]{8}\.[a-z0-9]+$/', $path)) {
            return;
        }

        $db    = $this->getDatabase();
        $like  = $db->escape($path, true) . '%';
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__contact_details'))
            ->where($db->quoteName('id') . ' != :id')
            ->where($db->quoteName('image') . ' LIKE :image')
            ->bind(':id', $pk, ParameterType::INTEGER)
            ->bind(':image', $like);

        try {
            if ((int) $db->setQuery($query)->loadResult() > 0) {
                return;
            }

            $file = Path::check(JPATH_ROOT . '/' . $path, JPATH_ROOT);

            if (is_file($file) && !is_link($file)) {
                File::delete($file);
            }
        } catch (\Exception) {
            // The new image is stored, a leftover file is not an error
        }
    }

    /**
     * Method to auto-populate the model state.
     *
     * Note. Calling getState in this method will result in recursion.
     *
     * @return  void
     *
     * @since   4.0.0
     *
     * @throws  \Exception
     */
    protected function populateState()
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        // Load state from the request.
        $pk = $input->getInt('id');
        $this->setState('contact.id', $pk);

        $this->setState('contact.catid', $input->getInt('catid'));

        $return = $input->get('return', '', 'base64');
        $this->setState('return_page', base64_decode($return));

        // Load the parameters.
        $params = $app->getParams();
        $this->setState('params', $params);

        $this->setState('layout', $input->getString('layout'));
    }

    /**
     * Allows preprocessing of the JForm object.
     *
     * @param   Form    $form   The form object
     * @param   array   $data   The data to be merged into the form object
     * @param   string  $group  The plugin group to be executed
     *
     * @return  void
     *
     * @since   4.0.0
     */
    protected function preprocessForm(Form $form, $data, $group = 'contact')
    {
        if (!Multilanguage::isEnabled()) {
            $form->setFieldAttribute('language', 'type', 'hidden');
            $form->setFieldAttribute('language', 'default', '*');
        }

        if ($form->getField('image') && $this->useImageUpload()) {
            $form->setFieldAttribute('image', 'type', 'imageupload');

            // In MB, the field and the upload take the lower of this and the limits of the media manager and PHP
            $maxSize = (int) round((float) ComponentHelper::getParams('com_contact')->get('upload_maxsize', 0) * 1024 * 1024);

            if ($maxSize > 0) {
                $form->setFieldAttribute('image', 'maxsize', (string) $maxSize);
            }

            $uploader = Factory::getContainer()->get(ImageUploader::class);
            $folder   = $this->getImageUploadFolder();
            $locked   = $form->getFieldAttribute('image', 'disabled', 'false') === 'true' || $form->getFieldAttribute('image', 'readonly', 'false') === 'true';

            // The field uploads through the media API: a grant for the temporary folder, images only, no access to other files
            if ($folder !== null && !$locked) {
                $adapter = $uploader->getAdapter();
                $path    = $uploader->getAdapterPath($folder) . '/' . ImageUploader::TEMP_FOLDER;
                $grantId = $this->getMediaGrants()->issue(
                    self::IMAGE_UPLOAD_CONTEXT,
                    $adapter,
                    $path,
                    ['actions' => ['create', 'delete'], 'extensions' => $uploader->getImageExtensions(), 'maxsize' => $uploader->getMaxUploadSize($maxSize)]
                );

                $form->setFieldAttribute(
                    'image',
                    'uploadurl',
                    Uri::base() . 'index.php?option=com_media&task=api.files&format=json&url=1&grant=' . $grantId . '&path=' . rawurlencode($adapter . ':' . $path)
                );
            }
        }

        parent::preprocessForm($form, $data, $group);
    }

    /**
     * Method to get a table object, load it if necessary.
     *
     * @param   string  $name     The table name. Optional.
     * @param   string  $prefix   The class prefix. Optional.
     * @param   array   $options  Configuration array for model. Optional.
     *
     * @return  bool|Table  A Table object
     *
     * @since   4.0.0

     * @throws  \Exception
     */
    public function getTable($name = 'Contact', $prefix = 'Administrator', $options = [])
    {
        return parent::getTable($name, $prefix, $options);
    }
}
