<?php

/**
 * Joomla! Content Management System
 *
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\CMS\Form\Field;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Image\ImageUploader;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Form field to upload one image, for users without access to the media manager.
 *
 * The image is sent to the URL of the attribute "uploadurl". The extension that uses the field checks the
 * permissions there, stores the image with ImageUploader::storeTempImage() and moves it when the form is saved.
 *
 * @since  __DEPLOY_VERSION__
 */
class ImageuploadField extends FormField
{
    /**
     * The form field type.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    protected $type = 'Imageupload';

    /**
     * Name of the layout being used to render the field
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    protected $layout = 'joomla.form.field.imageupload';

    /**
     * The URL the image is sent to.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    protected $uploadUrl = '';

    /**
     * The maximum file size in bytes.
     *
     * @var    integer
     * @since  __DEPLOY_VERSION__
     */
    protected $maxSize = 0;

    /**
     * Method to attach a Form object to the field.
     *
     * @param   \SimpleXMLElement  $element  The SimpleXMLElement object representing the `<field>` tag for the form field object.
     * @param   mixed              $value    The form field value to validate.
     * @param   string             $group    The field name group control value.
     *
     * @return  boolean  True on success.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function setup(\SimpleXMLElement $element, $value, $group = null)
    {
        $result = parent::setup($element, $value, $group);

        if ($result) {
            $this->uploadUrl = (string) $this->element['uploadurl'];
            $this->maxSize   = Factory::getContainer()->get(ImageUploader::class)->getMaxUploadSize((int) $this->element['maxsize']);
        }

        return $result;
    }

    /**
     * Method to get the data to be passed to the layout for rendering.
     *
     * @return  array
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function getLayoutData()
    {
        $data = parent::getLayoutData();

        $data['uploadUrl']    = $this->uploadUrl;
        $data['maxSize']      = $this->maxSize;
        $data['maxSizeLabel'] = HTMLHelper::_('number.bytes', $this->maxSize);
        $data['imagesExt']    = Factory::getContainer()->get(ImageUploader::class)->getImageExtensions();

        return $data;
    }
}
