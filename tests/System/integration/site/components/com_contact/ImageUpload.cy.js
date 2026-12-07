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
    cy.get('joomla-field-imageupload input[type="hidden"]').should('have.attr', 'value').and('match', /^images\/contacts\/temp\/upload-\d+-[a-z0-9]+\.jpg$/);
    cy.get('joomla-field-imageupload .field-imageupload-preview').should('have.attr', 'src').and('contain', 'images/contacts/temp/upload-');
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

    cy.get('joomla-field-imageupload .field-imageupload-error').should('be.visible').and('not.be.empty');
    cy.get('joomla-field-imageupload input[type="hidden"]').should('have.value', '');
  });

  it('does not accept an upload without the permission to upload contact images', () => {
    setRules({ 'core.edit.own': { 2: 1 }, 'core.upload.image': null });
    openForm();

    // No upload field, so no grant for the media API
    cy.window().then((win) => {
      cy.request({
        method: 'POST',
        url: '/index.php?option=com_media&task=api.files&format=json&path=local-images:/contacts/temp',
        headers: { 'X-CSRF-Token': win.Joomla.getOptions('csrf.token') },
        body: { name: 'test.jpg', content: 'dGVzdA==' },
        failOnStatusCode: false,
      }).its('status').should('equal', 403);
    });
  });

  it('does not give access to other folders or to the list of files with the grant of the form', () => {
    setRules({ 'core.edit.own': { 2: 1 }, 'core.upload.image': { 2: 1 } });
    openForm();

    cy.get('joomla-field-imageupload').then(($field) => {
      const token = $field.attr('csrf-token');
      const grant = new URL($field.attr('upload-url')).searchParams.get('grant');

      expect(grant).to.match(/^[a-f0-9]{32}$/);

      // Upload outside of the folder of the grant
      cy.request({
        method: 'POST',
        url: `/index.php?option=com_media&task=api.files&format=json&grant=${grant}&path=local-images:/`,
        headers: { 'X-CSRF-Token': token },
        body: { name: 'test.jpg', content: 'dGVzdA==' },
        failOnStatusCode: false,
      }).its('status').should('equal', 403);

      // List the files of the folder of the grant
      cy.request({
        url: `/index.php?option=com_media&task=api.files&format=json&grant=${grant}&path=local-images:/contacts/temp`,
        failOnStatusCode: false,
      }).its('status').should('equal', 403);

      // Delete a file that was not uploaded with the grant
      cy.request({
        method: 'DELETE',
        url: `/index.php?option=com_media&task=api.files&format=json&grant=${grant}&path=local-images:/joomla_black.png`,
        headers: { 'X-CSRF-Token': token },
        failOnStatusCode: false,
      }).its('status').should('equal', 403);
    });
  });
});
