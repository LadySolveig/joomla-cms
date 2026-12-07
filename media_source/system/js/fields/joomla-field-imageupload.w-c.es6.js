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
    this.nameElement = this.querySelector('.field-imageupload-name');
    this.errorElement = this.querySelector('.field-imageupload-error');
    this.progress = this.querySelector('.field-imageupload-progress');

    if (!this.input || !this.fileInput || !this.img) {
      throw new Error('Misconfiguration...');
    }

    // Source of the image in the hidden input
    this.currentImageSrc = this.getAttribute('image-src') || '';

    if (this.hasAttribute('disabled')) {
      return;
    }

    // Show the clear button if an image is set
    this.classList.toggle('file-selected', this.input.value !== '');

    this.addEventListener('change', this.onChange);
    this.addEventListener('drop', this.onDrop);
    this.addEventListener('dragover', this.onDragOver);
    this.addEventListener('click', this.onClick);
  }

  disconnectedCallback() {
    this.revokeObjectUrl();
    this.removeEventListener('change', this.onChange);
    this.removeEventListener('drop', this.onDrop);
    this.removeEventListener('dragover', this.onDragOver);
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
        if (this.nameElement) {
          // textContent: the file name is user input
          this.nameElement.textContent = newValue || '';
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
    if (!event.target.closest('.field-imageupload-file')) {
      return;
    }

    // Prevent the browser from opening the file
    event.preventDefault();

    this.setAttribute('error', '');
    this.setAttribute('file-name', '');

    const [file] = event.dataTransfer?.files || [];

    if (file && this.validate(file)) {
      this.upload(file);
    }
  }

  onDragOver(event) {
    if (event.target.closest('.field-imageupload-file')) {
      // Prevent the browser from opening the file
      event.preventDefault();
    }
  }

  onClick(event) {
    if (event.target.closest('[data-action="clear"]')) {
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
    this.setAttribute('file-name', '');

    // Restore the image of the hidden input
    this.setImageSrc(this.currentImageSrc);
    this.classList.toggle('file-selected', this.input.value !== '');
    this.fileInput.value = '';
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
    this.classList.add('file-selected');

    this.request(file)
      .then((data) => {
        // The path relative to the site root, e.g. images/contacts/temp/upload_xyz.jpg
        this.input.value = data.path;
        this.currentImageSrc = data.url || `${Joomla.getOptions('system.paths').rootFull}${data.path}`;
        this.setImageSrc(this.currentImageSrc);
        this.revokeObjectUrl();
        this.fileInput.removeAttribute('required');
        this.emit({ success: data });
      })
      .catch((error) => {
        this.showError(sprintf('JLIB_FORM_FIELD_IMAGEUPLOAD_ERROR_UPLOAD', error?.message || error));
      })
      .finally(() => {
        if (!this.progress) {
          return;
        }

        setTimeout(() => {
          this.progress.classList.remove('in-progress');
          this.progress.value = 0;
        }, 500);
      });
  }

  /**
   * Send the file to the upload URL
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

    const formData = new FormData();
    formData.append(csrfToken, '1');
    formData.append('image', file, file.name);

    if (this.progress) {
      this.progress.classList.add('in-progress');
      this.progress.value = 0;
    }

    return new Promise((resolve, reject) => {
      Joomla.request({
        url: uploadUrl,
        method: 'POST',
        data: formData,
        onBefore: (xhr) => {
          xhr.upload.onprogress = (event) => {
            if (event.lengthComputable && this.progress) {
              this.progress.value = (event.loaded / event.total) * 100;
            }
          };
        },
        onSuccess: (response) => {
          try {
            const json = JSON.parse(response);
            const data = json.data || json;

            if (!data || !data.path) {
              reject(new Error(json.message || 'Invalid response'));
              return;
            }

            resolve(data);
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
    });
  }

  /**
   * Clear the value and the preview
   */
  clear() {
    this.revokeObjectUrl();
    this.input.value = '';
    this.fileInput.value = '';
    this.currentImageSrc = '';
    this.setImageSrc('');
    this.setAttribute('file-name', '');
    this.setAttribute('error', '');
    this.classList.remove('file-selected');
  }
}

customElements.define('joomla-field-imageupload', JoomlaFieldImageUpload);
