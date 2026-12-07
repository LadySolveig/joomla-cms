/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

if (!window.Joomla) {
  throw new Error('Joomla API is not properly initiated');
}

/**
 * Translate a language string and replace its %s placeholders
 *
 * @param  {String}    key   The language key
 * @param  {String[]}  args  The values for the placeholders
 *
 * @return {String}
 */
const sprintf = (key, ...args) => {
  let index = 0;

  return Joomla.Text._(key, key).replace(/%s/g, () => {
    const value = args[index] ?? '';
    index += 1;
    return value;
  });
};

/**
 * Uploads one image to the URL of the attribute upload-url as soon as it is selected or dropped.
 * The path the server answers with becomes the value of the field.
 */
class JoomlaFieldImageUpload extends HTMLElement {
  static get observedAttributes() {
    return ['image-src', 'file-name', 'error'];
  }

  constructor() {
    super();

    // Track the current object URL for cleanup
    this.objectUrl = null;

    this.onChange = this.onChange.bind(this);
    this.onDrop = this.onDrop.bind(this);
    this.onDragOver = this.onDragOver.bind(this);
    this.onDragLeave = this.onDragLeave.bind(this);
    this.onClick = this.onClick.bind(this);
  }

  get maxSize() { return parseInt(this.getAttribute('max-size'), 10) || 0; }

  get extensions() {
    return (this.getAttribute('extensions') || '')
      .split(',')
      .map((extension) => extension.trim().toLowerCase())
      .filter((extension) => extension !== '');
  }

  connectedCallback() {
    this.input = this.querySelector('input[type=hidden]');
    this.fileInput = this.querySelector('input[type=file]');
    this.img = this.querySelector('.field-imageupload-preview');
    this.nameInput = this.querySelector('.field-imageupload-name');
    this.errorElement = this.querySelector('.field-imageupload-error');
    this.progress = this.querySelector('.field-imageupload-progress');

    if (this.hasAttribute('disabled')) {
      return;
    }

    if (!this.input || !this.fileInput || !this.img || !this.nameInput) {
      throw new Error('Misconfiguration...');
    }

    // Source and file name of the image in the hidden input
    this.currentImageSrc = this.getAttribute('image-src') || '';
    this.currentName = this.nameInput.value;

    this.addEventListener('change', this.onChange);
    this.addEventListener('drop', this.onDrop);
    this.addEventListener('dragover', this.onDragOver);
    this.addEventListener('dragleave', this.onDragLeave);
    this.addEventListener('click', this.onClick);
  }

  disconnectedCallback() {
    this.revokeObjectUrl();
    this.removeEventListener('change', this.onChange);
    this.removeEventListener('drop', this.onDrop);
    this.removeEventListener('dragover', this.onDragOver);
    this.removeEventListener('dragleave', this.onDragLeave);
    this.removeEventListener('click', this.onClick);
  }

  attributeChangedCallback(name, oldValue, newValue) {
    switch (name) {
      case 'image-src':
        if (!this.img) {
          break;
        }

        if (newValue) {
          this.img.setAttribute('src', newValue);
        } else {
          this.img.removeAttribute('src');
        }
        break;
      case 'file-name':
        if (this.nameInput) {
          this.nameInput.value = newValue || '';
        }
        break;
      case 'error':
        if (this.errorElement) {
          this.errorElement.textContent = newValue || '';
        }
        break;
      default:
        break;
    }
  }

  onChange(event) {
    if (!event.target.matches('input[type="file"]')) {
      return;
    }

    this.setAttribute('error', '');

    const [file] = event.target.files;

    if (file && this.validate(file)) {
      this.upload(file);
    }
  }

  onDrop(event) {
    // Prevent the browser from opening the file
    event.preventDefault();

    this.classList.remove('drag-over');
    this.setAttribute('error', '');

    const [file] = event.dataTransfer?.files || [];

    if (file && this.validate(file)) {
      this.upload(file);
    }
  }

  onDragOver(event) {
    // Prevent the browser from opening the file
    event.preventDefault();

    this.classList.add('drag-over');
  }

  onDragLeave(event) {
    if (!this.contains(event.relatedTarget)) {
      this.classList.remove('drag-over');
    }
  }

  onClick(event) {
    if (event.target.closest('[data-action="select"]')) {
      this.fileInput.click();
    } else if (event.target.closest('[data-action="clear"]')) {
      this.clear();
    }
  }

  /**
   * Emit the event joomla-field-imageupload
   *
   * @param  {Object}  detail  The details to pass along with the event
   */
  emit(detail = {}) {
    return this.dispatchEvent(new CustomEvent('joomla-field-imageupload', {
      bubbles: true,
      cancelable: false,
      detail,
    }));
  }

  /**
   * Set the preview image, the attribute is removed if empty (styles depend on it)
   *
   * @param  {String}  src  The image source
   */
  setImageSrc(src) {
    if (src) {
      this.setAttribute('image-src', src);
    } else {
      this.removeAttribute('image-src');
    }
  }

  showError(message) {
    this.emit({ error: message });
    this.revokeObjectUrl();
    this.setAttribute('error', message);

    // Restore the image of the hidden input
    this.setAttribute('file-name', this.currentName);
    this.setImageSrc(this.currentImageSrc);
    this.fileInput.value = '';
  }

  /**
   * Show the progress of the upload
   *
   * @param  {Number|null}  value  The progress in percent, null hides the bar
   */
  setProgress(value) {
    if (!this.progress) {
      return;
    }

    const bar = this.progress.querySelector('.progress-bar');
    const percent = Math.round(value || 0);

    this.progress.classList.toggle('in-progress', value !== null);
    bar.style.width = `${percent}%`;
    bar.setAttribute('aria-valuenow', percent);
  }

  /**
   * Validate the file before the upload, the server checks it again
   *
   * @param  {File}  file  The file
   *
   * @return {Boolean}
   */
  validate(file) {
    if (this.maxSize > 0 && file.size > this.maxSize) {
      this.showError(sprintf('JLIB_FORM_FIELD_IMAGEUPLOAD_ERROR_FILESIZE', this.getAttribute('max-size-label') || this.maxSize));
      return false;
    }

    const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';

    if (!this.extensions.includes(extension) || (file.type && !file.type.startsWith('image/'))) {
      this.showError(sprintf('JLIB_FORM_FIELD_IMAGEUPLOAD_ERROR_FORMAT'));
      return false;
    }

    return true;
  }

  revokeObjectUrl() {
    if (this.objectUrl) {
      URL.revokeObjectURL(this.objectUrl);
      this.objectUrl = null;
    }
  }

  /**
   * Preview and upload the file
   *
   * @param  {File}  file  The file
   */
  upload(file) {
    this.revokeObjectUrl();
    this.objectUrl = URL.createObjectURL(file);
    this.setAttribute('file-name', file.name);
    this.setImageSrc(this.objectUrl);

    this.request(file)
      .then((data) => {
        // The path relative to the site root, e.g. images/contacts/temp/upload-xyz.jpg
        this.input.value = data.path;
        this.currentImageSrc = data.url || `${Joomla.getOptions('system.paths').rootFull}${data.path}`;
        this.currentName = file.name;
        this.setImageSrc(this.currentImageSrc);
        this.revokeObjectUrl();
        this.emit({ success: data });
      })
      .catch((error) => {
        this.showError(sprintf('JLIB_FORM_FIELD_IMAGEUPLOAD_ERROR_UPLOAD', error?.message || error));
      })
      .finally(() => {
        setTimeout(() => this.setProgress(null), 500);
      });
  }

  /**
   * Read the file as base64 for the media API
   *
   * @param  {File}  file  The file
   *
   * @return {Promise<string>}
   */
  static readFile(file) {
    return new Promise((resolve, reject) => {
      const reader = new FileReader();

      reader.onload = () => resolve(String(reader.result).split(',').pop());
      reader.onerror = () => reject(reader.error);
      reader.readAsDataURL(file);
    });
  }

  /**
   * Send the file to the media API, the upload URL carries the folder and the grant
   *
   * @param  {File}  file  The file
   *
   * @return {Promise}
   */
  request(file) {
    const uploadUrl = this.getAttribute('upload-url');
    const csrfToken = this.getAttribute('csrf-token');

    if (!uploadUrl || !csrfToken) {
      return Promise.reject(new TypeError('Upload is not configured'));
    }

    this.setProgress(0);

    // A new name for each upload, the file gets its final name when the form is saved
    const extension = file.name.split('.').pop().toLowerCase();
    const name = `upload-${Date.now()}-${Math.random().toString(36).slice(2, 10)}.${extension}`;

    const headers = { 'Content-Type': 'application/json' };

    // Joomla.request sends the token itself if the page has it, a second header would be appended to the first
    if (!Joomla.getOptions('csrf.token', '')) {
      headers['X-CSRF-Token'] = csrfToken;
    }

    return JoomlaFieldImageUpload.readFile(file).then((content) => new Promise((resolve, reject) => {
      Joomla.request({
        url: uploadUrl,
        method: 'POST',
        data: JSON.stringify({ name, content }),
        headers,
        onBefore: (xhr) => {
          xhr.upload.onprogress = (event) => {
            if (event.lengthComputable) {
              this.setProgress((event.loaded / event.total) * 100);
            }
          };
          // The file is sent, the bar stays full until the server has answered
          xhr.upload.onload = () => this.setProgress(100);
        },
        onSuccess: (response) => {
          try {
            const json = JSON.parse(response);
            const data = json.data || {};
            const { rootFull } = Joomla.getOptions('system.paths');

            if (!data.url || !data.url.startsWith(rootFull)) {
              reject(new Error(json.message || 'Invalid response'));
              return;
            }

            // The path relative to the site root, as the form stores it
            resolve({
              path: data.url.slice(rootFull.length).split('?')[0],
              url: data.url,
              width: data.width,
              height: data.height,
            });
          } catch (error) {
            reject(error);
          }
        },
        onError: (xhr) => {
          let message = xhr.statusText;

          try {
            message = JSON.parse(xhr.responseText).message || message;
          } catch (error) {
            // Keep the status text
          }

          reject(new Error(message));
        },
      });
    }));
  }

  /**
   * Clear the value and the preview
   */
  clear() {
    this.revokeObjectUrl();
    this.input.value = '';
    this.fileInput.value = '';
    this.currentImageSrc = '';
    this.currentName = '';
    this.setImageSrc('');
    this.setAttribute('file-name', '');
    this.setAttribute('error', '');
  }
}

customElements.define('joomla-field-imageupload', JoomlaFieldImageUpload);
