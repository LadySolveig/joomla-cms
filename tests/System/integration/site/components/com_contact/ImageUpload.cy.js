describe('Test in frontend that the contact form', () => {
  let contactRules;
  let contact;

  const openForm = () => {
    cy.doFrontendLogin('test', 'test', false);
    cy.visit(`/index.php?option=com_contact&task=contact.edit&id=${contact.id}`);
  };

  const getImage = () => cy.task('queryDB', `SELECT image FROM #__contact_details WHERE id = ${contact.id}`).then((rows) => rows[0].image);

  const setRules = (rules) => cy.api_setAssetRules('com_contact', rules);

  before(() => {
    cy.task('queryDB', "SELECT rules FROM #__assets WHERE name = 'com_contact'").then((rows) => {
      contactRules = rows[0].rules;
    });
  });

  beforeEach(() => {
    cy.db_createUser({ username: 'test' })
      .then((id) => cy.db_createContact({ name: 'Image upload test', alias: 'image-upload-test', created_by: id }))
      .then((created) => {
        contact = created;
      });
  });

  afterEach(() => {
    cy.then(() => cy.task('queryDB', `UPDATE #__assets SET rules = '${contactRules}' WHERE name = 'com_contact'`));
    cy.task('deleteRelativePath', 'images/contacts');
  });

  it('can show the media field without the permission to upload contact images', () => {
    setRules({ 'core.edit.own': { 2: 1 }, 'core.upload.image': null });
    openForm();

    cy.get('joomla-field-media').should('exist');
    cy.get('joomla-field-imageupload').should('not.exist');
  });

  it('can upload an image with the permission to upload contact images', () => {
    setRules({ 'core.edit.own': { 2: 1 }, 'core.upload.image': { 2: 1 } });
    openForm();

    cy.get('joomla-field-media').should('not.exist');
    cy.get('joomla-field-imageupload input[type="file"]').selectFile('tests/System/fixtures/com_media/test-image-1.jpg', { force: true });
    cy.get('joomla-field-imageupload input[type="hidden"]').should('have.attr', 'value').and('match', /^images\/contacts\/temp\/upload_[a-f0-9]{32}\.jpg$/);
    cy.get('joomla-field-imageupload .field-imageupload-preview').should('have.attr', 'src').and('contain', 'images/contacts/temp/upload_');
    cy.get('.mb-2 > .btn-primary').click();

    cy.checkForSystemMessage('Item saved.');
    getImage().should('match', /^images\/contacts\/image-upload-test-[a-f0-9]{8}\.jpg#joomlaImage:\/\/local-images\/contacts\/image-upload-test-[a-f0-9]{8}\.jpg\?width=\d+&height=\d+$/);
  });

  it('can remove the image', () => {
    setRules({ 'core.edit.own': { 2: 1 }, 'core.upload.image': { 2: 1 } });
    cy.task('queryDB', `UPDATE #__contact_details SET image = 'images/powered_by.png' WHERE id = ${contact.id}`);
    openForm();

    cy.get('joomla-field-imageupload [data-action="clear"]').click();
    cy.get('.mb-2 > .btn-primary').click();

    cy.checkForSystemMessage('Item saved.');
    getImage().should('equal', '');
  });

  it('does not delete a removed image that was not uploaded with the form', () => {
    setRules({ 'core.edit.own': { 2: 1 }, 'core.upload.image': { 2: 1 } });
    cy.task('writeRelativeFile', { path: 'images/contacts/selected.jpg', content: '1' });
    cy.task('queryDB', `UPDATE #__contact_details SET image = 'images/contacts/selected.jpg' WHERE id = ${contact.id}`);
    openForm();

    cy.get('joomla-field-imageupload [data-action="clear"]').click();
    cy.get('.mb-2 > .btn-primary').click();

    cy.checkForSystemMessage('Item saved.');
    getImage().should('equal', '');
    cy.readFile(`${Cypress.expose('cmsPath')}/images/contacts/selected.jpg`).should('equal', '1');
  });

  it('does not save an image that was not uploaded with the form', () => {
    setRules({ 'core.edit.own': { 2: 1 }, 'core.upload.image': { 2: 1 } });
    openForm();

    cy.get('joomla-field-imageupload input[type="hidden"]').invoke('val', 'images/joomla_black.png');
    cy.get('.mb-2 > .btn-primary').click();

    cy.checkForSystemMessage('The uploaded image could not be saved.');
    getImage().should('equal', '');
  });

  it('does not accept a file that is not an image', () => {
    setRules({ 'core.edit.own': { 2: 1 }, 'core.upload.image': { 2: 1 } });
    openForm();

    cy.get('joomla-field-imageupload input[type="file"]').selectFile({
      contents: Cypress.Buffer.from('<?php echo 1;'), fileName: 'test.jpg', mimeType: 'image/jpeg',
    }, { force: true });

    cy.get('joomla-field-imageupload .field-imageupload-error').should('contain', 'This file is not an allowed image.');
    cy.get('joomla-field-imageupload input[type="hidden"]').should('have.value', '');
  });

  it('does not accept an upload without the permission to upload contact images', () => {
    setRules({ 'core.edit.own': { 2: 1 }, 'core.upload.image': null });
    openForm();

    cy.get('#adminForm input[type="hidden"][value="1"]').last()
      .invoke('attr', 'name')
      .then((token) => {
        const data = new FormData();

        data.append(token, '1');
        data.append('image', new Blob(['test'], { type: 'image/jpeg' }), 'test.jpg');

        cy.request({
          method: 'POST',
          url: `/index.php?option=com_contact&task=contact.upload&format=json&id=${contact.id}`,
          body: data,
          failOnStatusCode: false,
        }).its('status').should('equal', 403);
      });
  });
});
