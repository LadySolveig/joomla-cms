<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  Fields.contact
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\Component\Contact\Site\Helper\RouteHelper;

\defined('_JEXEC') or die;

/**
 * @var \Joomla\Plugin\Fields\Contact\Extension\Contact $this
 * @var \stdClass                                       $field
 * @var \Joomla\Registry\Registry                       $fieldParams
 */

if (!\is_object($field->value) || !isset($field->value->id)) {
    return;
}

$contact = $field->value;
$name    = htmlspecialchars($contact->name, ENT_QUOTES, 'UTF-8');
?>
<?php if ($fieldParams->get('link_contact', 0)) : ?>
    <a href="<?php echo Route::_(RouteHelper::getContactRoute($contact->slug, $contact->catid, $contact->language)); ?>">
        <?php echo $name; ?>
    </a>
<?php else : ?>
    <?php echo $name; ?>
<?php endif; ?>
<?php if ($contact->params->get('isUnpublished')) : ?>
    <span class="badge bg-warning text-light">
        <?php echo Text::_('JUNPUBLISHED'); ?>
    </span>
<?php endif; ?>
