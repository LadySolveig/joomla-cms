<?php

/**
 * @package     Joomla.Site
 * @subpackage  Layout
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Helper\MediaHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

extract($displayData);

/**
 * Layout variables
 * -----------------
 * @var   boolean   $autofocus      Is autofocus enabled?
 * @var   string    $class          Classes for the input.
 * @var   string    $dataAttribute  Miscellaneous data attributes preprocessed for HTML output
 * @var   boolean   $disabled       Is this field disabled?
 * @var   string    $id             DOM id of the field.
 * @var   string    $name           Name of the input field.
 * @var   boolean   $readonly       Is this field read only?
 * @var   boolean   $required       Is this field required?
 * @var   string    $value          Value attribute of the field.
 * @var   string    $uploadUrl      The URL the image is sent to.
 * @var   integer   $maxSize        The maximum file size in bytes.
 * @var   string    $maxSizeLabel   The formatted maximum file size.
 * @var   string[]  $imagesExt      The allowed image extensions.
 */

/** @var \Joomla\CMS\WebAsset\WebAssetManager $wa */
$wa = Factory::getApplication()->getDocument()->getWebAssetManager();
$wa->useStyle('webcomponent.field-imageupload')
    ->useScript('webcomponent.field-imageupload');

Text::script('JLIB_FORM_FIELD_IMAGEUPLOAD_ERROR_FILESIZE');
Text::script('JLIB_FORM_FIELD_IMAGEUPLOAD_ERROR_FORMAT');
Text::script('JLIB_FORM_FIELD_IMAGEUPLOAD_ERROR_UPLOAD');

$value     = (string) $value;
$disabled  = $disabled || $readonly || $uploadUrl === '';
$imageSrc  = '';
$imagePath = ltrim(MediaHelper::getCleanMediaFieldValue($value), '/');

// Only local images inside the site root are previewed
if ($imagePath !== '' && !str_contains($imagePath, '..') && !preg_match('#^[a-z][a-z0-9+.\-]*:|^//#i', $imagePath) && is_file(JPATH_ROOT . '/' . $imagePath)) {
    $imageSrc = Uri::root() . $imagePath;
}

$accept = '.' . implode(',.', $imagesExt);
?>
<joomla-field-imageupload
    upload-url="<?php echo $this->escape($uploadUrl); ?>"
    csrf-token="<?php echo Session::getFormToken(); ?>"
    max-size="<?php echo (int) $maxSize; ?>"
    max-size-label="<?php echo $this->escape($maxSizeLabel); ?>"
    extensions="<?php echo $this->escape(implode(',', $imagesExt)); ?>"
    <?php echo $imageSrc !== '' ? 'image-src="' . $this->escape($imageSrc) . '"' : ''; ?>
    <?php echo $disabled ? 'disabled' : ''; ?>>
    <div class="field-imageupload-wrapper">
        <div class="field-imageupload-file">
            <input type="file"
                id="<?php echo $id; ?>"
                accept="<?php echo $this->escape($accept); ?>"
                class="form-control<?php echo !empty($class) ? ' ' . $this->escape($class) : ''; ?>"
                aria-describedby="<?php echo $id; ?>-size"
                <?php echo $disabled ? ' disabled' : ''; ?>
                <?php echo $autofocus ? ' autofocus' : ''; ?>
                <?php echo $dataAttribute; ?>
                <?php // Required only if no image is set ?>
                <?php echo $required && $value === '' ? ' required' : ''; ?>>
            <?php if (!$disabled) : ?>
                <label for="<?php echo $id; ?>">
                    <?php echo Text::_('JLIB_FORM_FIELD_IMAGEUPLOAD_DESCRIPTION'); ?>
                </label>
            <?php elseif ($imageSrc === '') : ?>
                <span><?php echo Text::_('JLIB_FORM_MEDIA_PREVIEW_EMPTY'); ?></span>
            <?php endif; ?>
        </div>

        <progress class="field-imageupload-progress" max="100" value="0"></progress>

        <img<?php echo $imageSrc !== '' ? ' src="' . $this->escape($imageSrc) . '"' : ''; ?> alt="" class="field-imageupload-preview">

        <?php if (!$disabled) : ?>
            <button type="button" class="btn btn-danger" data-action="clear">
                <span class="icon-times" aria-hidden="true"></span>
                <span class="visually-hidden"><?php echo Text::_('JLIB_FORM_BUTTON_CLEAR'); ?></span>
            </button>
        <?php endif; ?>
    </div>
    <?php if (!$disabled) : ?>
        <div class="form-text" id="<?php echo $id; ?>-size">
            <?php echo Text::sprintf('JGLOBAL_MAXIMUM_UPLOAD_SIZE_LIMIT', $this->escape($maxSizeLabel)); ?>
        </div>
    <?php endif; ?>
    <div class="field-imageupload-error alert alert-danger mt-3" role="alert"></div>
    <div class="field-imageupload-name alert alert-success mt-3"></div>
    <input type="hidden" name="<?php echo $name; ?>" value="<?php echo $this->escape($value); ?>"<?php echo $disabled ? ' disabled' : ''; ?>>
</joomla-field-imageupload>
