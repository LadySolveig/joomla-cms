<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  Fields.contact
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Plugin\Fields\Contact\Extension;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Event\CustomFields\PrepareDomEvent;
use Joomla\CMS\Event\CustomFields\PrepareFieldEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Component\Fields\Administrator\Plugin\FieldsPlugin;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Contact Fields Plugin
 *
 * @since  __DEPLOY_VERSION__
 */
final class Contact extends FieldsPlugin implements SubscriberInterface
{
    /**
     * Prepares the field value.
     *
     * @param   PrepareFieldEvent  $event  The event instance.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function prepareField(PrepareFieldEvent $event): void
    {
        $field = $event->getField();

        if (!$this->isTypeSupported($field->type)) {
            return;
        }

        $contactId = (int) ($field->rawvalue ?? 0);

        if (!$contactId) {
            return;
        }

        /** @var \Joomla\CMS\Application\CMSApplication $app */
        $app = $this->getApplication();

        $contactModel = $app->bootComponent('com_contact')
            ->getMVCFactory()
            ->createModel('Contact', 'Site', ['ignore_request' => true]);

        $contactModel->setState('params', clone ComponentHelper::getParams('com_contact'));

        // populateState() is skipped (ignore_request), so repeat its filter: published (1) or archived (2).
        $user = $app->getIdentity();

        if (!$user->authorise('core.edit.state', 'com_contact') && !$user->authorise('core.edit', 'com_contact')) {
            $contactModel->setState('filter.published', 1);
            $contactModel->setState('filter.archived', 2);
        }

        try {
            // getItem() throws when the contact is missing or filtered out.
            $contact = $contactModel->getItem($contactId);
        } catch (\Exception $e) {
            return;
        }

        // Trashed contacts count as deleted, also for editors.
        if (!$contact || $contact->published == -2 || !$contact->params->get('access-view')) {
            return;
        }

        $params = clone $this->params;
        $params->merge($field->fieldparams);

        if (!$params->get('show_archived', 0) && $contact->published == 2) {
            return;
        }

        $currentDate = Factory::getDate()->toSql();

        $isUnpublished = $contact->published == 0
            || ($contact->publish_up !== null && $contact->publish_up > $currentDate)
            || ($contact->publish_down !== null && $contact->publish_down < $currentDate);

        if ($isUnpublished && !$this->canEditContact($contact)) {
            return;
        }

        $contact->params->set('isUnpublished', $isUnpublished);

        $field->value = $contact;

        parent::prepareField($event);
    }

    /**
     * Transforms the field into a DOM XML element and appends it as a child on the given parent.
     *
     * @param   PrepareDomEvent  $event  The event instance.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function prepareDom(PrepareDomEvent $event): void
    {
        $field = $event->getField();

        if (!$this->isTypeSupported($field->type)) {
            return;
        }

        $field->type = 'Modal_Contact';

        // The parent event method discards the created node, so call the inner hook directly.
        $fieldNode = parent::onCustomFieldsPrepareDom($field, $event->getFieldset(), $event->getForm());

        if (!$fieldNode) {
            return;
        }

        /** @var \Joomla\CMS\Application\CMSApplication $app */
        $app  = $this->getApplication();
        $user = $app->getIdentity();

        $params = clone $this->params;
        $params->merge($field->fieldparams);

        // The options only restrict the buttons, they never grant permissions.
        $allowNew  = (bool) $params->get('allow_new', 1);
        $allowEdit = (bool) $params->get('allow_edit', 1);

        $canCreate = $allowNew && $user->authorise('core.create', 'com_contact');
        $canEdit   = $allowEdit && $user->authorise('core.edit', 'com_contact');

        $contactId = (int) ($field->rawvalue ?? 0);

        if ($contactId > 0) {
            /** @var \Joomla\Component\Contact\Administrator\Model\ContactModel $contactModel */
            $contactModel = $app->bootComponent('com_contact')->getMVCFactory()
                ->createModel('Contact', 'Administrator', ['ignore_request' => true]);

            $contact = $contactModel->getItem($contactId);

            if ($contact && $contact->id) {
                $canEdit = $allowEdit && $this->canEditContact($contact);

                // @todo Check out should be done in the core field itself, leave it here until it is fixed.
                $checkedOut = !(\is_null($contact->checked_out) || $contact->checked_out == $user->id);

                if ($canEdit && $checkedOut) {
                    $canEdit = false;
                    $fieldNode->setAttribute('description', Text::_('PLG_FIELDS_CONTACT_CHECKOUT_MISMATCH_DESC'));
                }
            }
        }

        $fieldNode->setAttribute('select', 'true');
        $fieldNode->setAttribute('new', $canCreate ? 'true' : 'false');
        $fieldNode->setAttribute('edit', $canEdit ? 'true' : 'false');
        $fieldNode->setAttribute('clear', 'true');
        $fieldNode->setAttribute('validate', 'exists');
        $fieldNode->setAttribute('exists_table', '#__contact_details');
        $fieldNode->setAttribute('exists_column', 'id');
        $fieldNode->setAttribute('addfieldprefix', 'Joomla\\Component\\Contact\\Administrator\\Field');
    }

    /**
     * Returns the custom fields types.
     *
     * @return  string[][]
     *
     * @since   __DEPLOY_VERSION__
     */
    public function onCustomFieldsGetTypes()
    {
        if (!ComponentHelper::isEnabled('com_contact')) {
            return [];
        }

        return parent::onCustomFieldsGetTypes();
    }

    /**
     * Returns true if the given type is supported by the plugin.
     *
     * @param   string  $type  The type
     *
     * @return  boolean
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function isTypeSupported($type): bool
    {
        if (!ComponentHelper::isEnabled('com_contact')) {
            return false;
        }

        if ($type === 'Modal_Contact') {
            return true;
        }

        return parent::isTypeSupported($type);
    }

    /**
     * Checks whether the current user may edit the contact.
     * Contacts have no assets of their own, so the permissions of the category apply.
     *
     * @param   object  $contact  The contact with catid and created_by.
     *
     * @return  boolean
     *
     * @since   __DEPLOY_VERSION__
     */
    private function canEditContact(object $contact): bool
    {
        $user  = $this->getApplication()->getIdentity();
        $asset = 'com_contact.category.' . (int) $contact->catid;

        if ($user->authorise('core.edit', $asset)) {
            return true;
        }

        return $user->id && $contact->created_by == $user->id && $user->authorise('core.edit.own', $asset);
    }
}
