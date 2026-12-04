describe('Test that the contact fields plugin', () => {
  let article;

  const createFieldWithContact = (contactData = {}, fieldparams = {}) => {
    let contact;

    return cy.db_createContact({ name: 'Test contact', ...contactData })
      .then((createdContact) => {
        contact = createdContact;

        return cy.db_createField({
          title: 'Test contact field', name: 'test-contact-field', type: 'contact', required: 0, fieldparams: JSON.stringify(fieldparams),
        });
      })
      .then((fieldId) => cy.db_createFieldValue({ field_id: fieldId, item_id: article.id, value: contact.id }))
      .then(() => contact);
  };

  beforeEach(() => {
    cy.db_createArticle({ title: 'Test article' }).then((createdArticle) => {
      article = createdArticle;
    });
  });

  afterEach(() => {
    cy.task('queryDB', "DELETE FROM #__content WHERE title = 'Test article'");
    cy.task('queryDB', "DELETE FROM #__fields WHERE title = 'Test contact field'");
    cy.task('queryDB', "DELETE FROM #__contact_details WHERE name = 'Test contact'");
    cy.db_updateExtensionParameter('show_archived', '0', 'plg_fields_contact');
  });

  it('can create a contact field', () => {
    cy.doAdministratorLogin();
    cy.visit('/administrator/index.php?option=com_fields&task=field.add&context=com_content.article');
    cy.get('#jform_title').clear().type('Test contact field');
    cy.get('#jform_type').select('contact');
    cy.get('#jform_fieldparams_allow_new').should('exist');
    cy.clickToolbarButton('Save & Close');

    cy.checkForSystemMessage('Field saved');
    cy.contains('Test contact field');
  });

  it('can show the select, new, edit and clear buttons in the backend', () => {
    createFieldWithContact().then(() => {
      cy.doAdministratorLogin();
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);

      cy.get('[data-button-action="select"]').should('exist');
      cy.get('[data-button-action="create"]').should('exist');
      cy.get('[data-button-action="edit"]').should('exist');
      cy.get('[data-button-action="clear"]').should('exist');
    });
  });

  it('can hide the new and edit buttons in the backend', () => {
    createFieldWithContact({}, { allow_new: 0, allow_edit: 0 }).then(() => {
      cy.doAdministratorLogin();
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);

      cy.get('[data-button-action="select"]').should('exist');
      cy.get('[data-button-action="create"]').should('not.exist');
      cy.get('[data-button-action="edit"]').should('not.exist');
    });
  });

  it('can hide the edit button for a contact checked out by another user', () => {
    createFieldWithContact({ checked_out: 999999, checked_out_time: '2023-01-01 20:00:00' }).then(() => {
      cy.doAdministratorLogin();
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);

      cy.get('[data-button-action="edit"]').should('not.exist');
      cy.contains('The contact is currently not editable as it is checked out by another user.');
    });
  });

  it('can display a contact in the frontend', () => {
    createFieldWithContact().then(() => {
      cy.visit(`/index.php?option=com_content&view=article&id=${article.id}&catid=${article.catid}`);

      cy.contains('Test contact').should('be.visible');
      cy.contains('a', 'Test contact').should('not.exist');
    });
  });

  it('can link a contact to the contact page in the frontend', () => {
    createFieldWithContact({}, { link_contact: 1 }).then((contact) => {
      cy.visit(`/index.php?option=com_content&view=article&id=${article.id}&catid=${article.catid}`);

      cy.contains('a', 'Test contact').should('have.attr', 'href').and('contain', contact.alias);
    });
  });

  it('does not display an unpublished contact in the frontend', () => {
    createFieldWithContact({ published: 0 }).then(() => {
      cy.visit(`/index.php?option=com_content&view=article&id=${article.id}&catid=${article.catid}`);

      cy.contains('Test contact').should('not.exist');
    });
  });

  it('does not display a trashed contact in the frontend', () => {
    createFieldWithContact({ published: -2 }).then(() => {
      cy.visit(`/index.php?option=com_content&view=article&id=${article.id}&catid=${article.catid}`);

      cy.contains('Test contact').should('not.exist');
    });
  });

  it('does not display an expired contact in the frontend', () => {
    createFieldWithContact({ publish_down: '2020-01-01 00:00:00' }).then(() => {
      cy.visit(`/index.php?option=com_content&view=article&id=${article.id}&catid=${article.catid}`);

      cy.contains('Test contact').should('not.exist');
    });
  });

  it('does not display a contact with a restricted access level in the frontend', () => {
    createFieldWithContact({ access: 3 }).then(() => {
      cy.visit(`/index.php?option=com_content&view=article&id=${article.id}&catid=${article.catid}`);

      cy.contains('Test contact').should('not.exist');
    });
  });

  it('does not display an archived contact in the frontend by default', () => {
    createFieldWithContact({ published: 2 }).then(() => {
      cy.visit(`/index.php?option=com_content&view=article&id=${article.id}&catid=${article.catid}`);

      cy.contains('Test contact').should('not.exist');
    });
  });

  it('can display an archived contact in the frontend when enabled in the field', () => {
    createFieldWithContact({ published: 2 }, { show_archived: 1 }).then(() => {
      cy.visit(`/index.php?option=com_content&view=article&id=${article.id}&catid=${article.catid}`);

      cy.contains('Test contact').should('be.visible');
    });
  });

  it('can display an archived contact in the frontend when enabled in the plugin', () => {
    cy.db_updateExtensionParameter('show_archived', '1', 'plg_fields_contact')
      .then(() => createFieldWithContact({ published: 2 }))
      .then(() => {
        cy.visit(`/index.php?option=com_content&view=article&id=${article.id}&catid=${article.catid}`);

        cy.contains('Test contact').should('be.visible');
      });
  });
});
