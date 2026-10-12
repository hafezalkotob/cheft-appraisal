'use strict';

function initializeAppraisal() {
  const translationElement = document.getElementById(
    'appraisal-translations'
  );

  let translations = {};

  if (translationElement) {
    try {
      translations = JSON.parse(translationElement.textContent);
    } catch (error) {
      console.error('Appraisal translations could not be read.', error);
    }
  }

  function t(key, replacements = {}) {
    let text = String(translations[key] ?? key);

    for (const [name, value] of Object.entries(replacements)) {
      text = text.replaceAll(`:${name}`, String(value));
    }

    return text;
  }

  const csrf = () => (
    document.querySelector('input[name="_token"]')?.value
    ?? document.querySelector('meta[name="csrf-token"]')?.content
    ?? ''
  );

  // Expert review

  const reviewForm = document.getElementById('ap-review-form');
  let reviewDirty = false;

  reviewForm?.addEventListener('input', () => {
    reviewDirty = true;
  });

  reviewForm?.addEventListener('change', () => {
    reviewDirty = true;
  });

  document.querySelector('[data-requires-saved]')
    ?.addEventListener('click', event => {
      if (reviewDirty) {
        event.preventDefault();
        alert(t('js_save_review_first'));
      }
    });

  document.querySelector('[data-copy-declared]')
    ?.addEventListener('click', event => {
      event.preventDefault();

      if (!confirm(t('js_copy_declaration_confirm'))) {
        return;
      }

      const source = document.getElementById(
        event.currentTarget.dataset.copyDeclared
      );

      if (!source || !reviewForm) {
        return;
      }

      let values;

      try {
        values = JSON.parse(source.textContent);
      } catch (error) {
        console.error('Appraisal declaration could not be read.', error);
        return;
      }

      reviewForm.querySelectorAll('[name^="fields["]')
        .forEach(input => {
          const key = input.name.slice(7, -1);
          input.value = values[key] ?? '';
        });

      reviewDirty = true;
    });

  document.querySelectorAll('[data-print]').forEach(button => {
    button.addEventListener('click', () => window.print());
  });

  // Money inputs

  function normalizeMoneyDigits(value) {
    return value.replace(/[۰-۹٠-٩]/g, digit => {
      const persian = '۰۱۲۳۴۵۶۷۸۹';
      const arabic = '٠١٢٣٤٥٦٧٨٩';
      const index = persian.indexOf(digit);

      return String(
        index >= 0 ? index : arabic.indexOf(digit)
      );
    });
  }

  function formatMoneyInput(input) {
    const original = normalizeMoneyDigits(input.value);
    const cursor = input.selectionStart ?? original.length;

    const digitsBeforeCursor = original
      .slice(0, cursor)
      .replace(/[^0-9]/g, '')
      .length;

    const digits = original.replace(/[^0-9]/g, '');

    const formatted = digits.replace(
      /\B(?=(\d{3})+(?!\d))/g,
      ','
    );

    input.value = formatted;

    if (
      document.activeElement !== input
      || !['text', 'search', 'tel', 'url', 'password'].includes(input.type)
    ) {
      return;
    }

    let position = 0;
    let seenDigits = 0;

    while (
      position < formatted.length
      && seenDigits < digitsBeforeCursor
    ) {
      if (/[0-9]/.test(formatted[position])) {
        seenDigits++;
      }

      position++;
    }

    input.setSelectionRange(position, position);
  }

  document.querySelectorAll('[data-money-input]')
    .forEach(input => {
      formatMoneyInput(input);

      input.addEventListener('input', event => {
        if (!event.isComposing) {
          formatMoneyInput(input);
        }
      });

      input.addEventListener('compositionend', () => {
        formatMoneyInput(input);
      });
    });

  // Required field markers

  document.querySelectorAll(
    '#ap-case-form label[for^="declared-"]'
  ).forEach(label => {
    if (label.querySelector('.ap-required-mark')) {
      return;
    }

    const walker = document.createTreeWalker(
      label,
      NodeFilter.SHOW_TEXT
    );

    let node;

    while ((node = walker.nextNode())) {
      if (!/\*\s*$/.test(node.textContent)) {
        continue;
      }

      node.textContent = node.textContent.replace(/\*\s*$/, '');

      const star = document.createElement('span');
      star.className = 'ap-required-mark';
      star.textContent = '*';
      star.setAttribute('aria-hidden', 'true');

      node.parentNode.insertBefore(star, node.nextSibling);
      break;
    }
  });

  document.querySelectorAll('form[data-confirm]')
    .forEach(form => {
      form.addEventListener('submit', event => {
        if (!confirm(form.dataset.confirm)) {
          event.preventDefault();
        }
      });
    });

  // Correspondence attachments

  document.querySelectorAll('[data-correspondence-form]')
    .forEach(form => {
      const zone = form.querySelector('[data-correspondence-drop]');
      const input = form.querySelector('[data-correspondence-input]');
      const list = form.querySelector('[data-correspondence-files]');
      const error = form.querySelector('[data-correspondence-error]');

      let selectedFiles = [];

      function synchronizeFiles() {
        const transfer = new DataTransfer();

        for (const file of selectedFiles) {
          transfer.items.add(file);
        }

        input.files = transfer.files;
        list.replaceChildren();

        selectedFiles.forEach((file, index) => {
          const item = document.createElement('li');

          const name = document.createElement('span');
          name.textContent = file.name;
          name.title = file.name;
          name.className = 'ap-corr-file-name';

          const remove = document.createElement('button');
          remove.type = 'button';
          remove.className = 'ap-corr-remove-file';
          remove.textContent = form.dataset.removeText;
          remove.setAttribute(
            'aria-label',
            `${form.dataset.removeText}: ${file.name}`
          );

          remove.addEventListener('click', () => {
            selectedFiles.splice(index, 1);
            error.textContent = '';
            synchronizeFiles();
          });

          item.append(name, remove);
          list.append(item);
        });
      }

      function addFiles(files) {
        const messages = [];

        for (const file of files) {
          const duplicate = selectedFiles.some(existing => (
            existing.name === file.name
            && existing.size === file.size
            && existing.lastModified === file.lastModified
          ));

          if (duplicate) {
            continue;
          }

          if (file.size > 10 * 1024 * 1024) {
            messages.push(
              form.dataset.sizeText.replaceAll(':name', file.name)
            );
            continue;
          }

          if (selectedFiles.length >= 5) {
            messages.push(form.dataset.limitText);
            break;
          }

          selectedFiles.push(file);
        }

        synchronizeFiles();
        error.textContent = messages.join(' — ');
      }

      zone.addEventListener('click', event => {
        if (event.target !== input) {
          input.click();
        }
      });

      zone.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          input.click();
        }
      });

      zone.addEventListener('dragover', event => {
        event.preventDefault();
        zone.classList.add('is-over');
      });

      zone.addEventListener('dragleave', () => {
        zone.classList.remove('is-over');
      });

      zone.addEventListener('drop', event => {
        event.preventDefault();
        zone.classList.remove('is-over');
        addFiles([...event.dataTransfer.files]);
      });

      input.addEventListener('change', () => {
        addFiles([...input.files]);
      });
    });

  // Image upload cards

  const section = document.querySelector('[data-images]');

  if (!section) {
    return;
  }

  const cards = [...section.querySelectorAll('[data-image-card]')];
  const caseForm = document.getElementById('ap-case-form');
  const completion = section.querySelector('[data-image-completion]');

  if (!section.querySelector('[data-dropzone]')) {
    return;
  }

  let busy = false;
  const previousDisabled = new Map();
  const failedFiles = new Map();

  function lock(value) {
    busy = value;
    section.setAttribute('aria-busy', String(value));

    section.querySelectorAll('[data-dropzone]').forEach(zone => {
      zone.setAttribute('aria-disabled', String(value));
    });

    if (value) {
      const controls = [
        ...section.querySelectorAll('button, input[type="file"]'),
        ...(caseForm?.querySelectorAll(
          'button[type="submit"], input[type="submit"]'
        ) ?? []),
      ];

      for (const control of controls) {
        previousDisabled.set(control, control.disabled);
        control.disabled = true;
      }
    } else {
      for (const [control, disabled] of previousDisabled) {
        control.disabled = disabled;
      }

      previousDisabled.clear();
    }
  }

  function updateCounts() {
    let completed = 0;
    let required = 0;

    for (const card of cards) {
      const count = card.querySelector('[data-gallery]').children.length;
      const hasImages = count > 0;

      card.classList.toggle('has-images', hasImages);

      card.querySelector('[data-image-count]').textContent = hasImages
        ? card.dataset.countTemplate.replaceAll(':count', String(count))
        : card.dataset.emptyText;

      const uploadLabel = card.querySelector('[data-upload-label]');

      if (uploadLabel) {
        uploadLabel.textContent = hasImages
          ? card.dataset.moreText
          : card.dataset.chooseText;
      }

      const completedBadge = card.querySelector('[data-image-completed]');

      if (completedBadge) {
        completedBadge.hidden = !hasImages;
      }

      if (hasImages) {
        card.classList.remove('is-missing');
      }

      if (card.dataset.required === 'true') {
        required++;

        if (hasImages) {
          completed++;
        }
      }
    }

    completion.textContent = section.dataset.completionTemplate
      .replaceAll(':count', String(completed))
      .replaceAll(':total', String(required));
  }

  function upload(file, category, progress) {
    return new Promise((resolve, reject) => {
      const xhr = new XMLHttpRequest();
      const data = new FormData();

      data.append('image', file);
      data.append('category', category);

      xhr.open('POST', section.dataset.upload);
      xhr.setRequestHeader('X-CSRF-TOKEN', csrf());
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.timeout = 120000;

      xhr.upload.onprogress = event => {
        if (event.lengthComputable && progress) {
          progress.value = Math.round(
            event.loaded / event.total * 100
          );
        }
      };

      xhr.onload = () => {
        let result = null;

        try {
          result = JSON.parse(xhr.responseText);
        } catch {
          // Some server errors return HTML instead of JSON.
        }

        if (xhr.status >= 200 && xhr.status < 300) {
          if (!result || !result.id) {
            reject(new Error(t('js_invalid_server_response')));
            return;
          }

          resolve(result);
          return;
        }

        const statusMessages = {
          401: 'js_upload_session_expired',
          403: 'js_upload_forbidden',
          404: 'js_upload_case_missing',
          409: 'js_upload_case_locked',
          413: 'js_upload_request_large',
          419: 'js_upload_session_expired',
          429: 'js_upload_rate_limit',
        };

        if (statusMessages[xhr.status]) {
          reject(new Error(t(statusMessages[xhr.status])));
          return;
        }

        if (xhr.status >= 500) {
          reject(new Error(t('js_upload_server_error')));
          return;
        }

        const errors = Object.values(result?.errors ?? {})
          .flat()
          .filter(message => typeof message === 'string')
          .join(' — ');

        reject(new Error(
          errors
          || result?.message
          || `${t('js_upload_failed')} (HTTP ${xhr.status})`
        ));
      };

      xhr.onerror = () => {
        reject(new Error(t('js_network_error')));
      };

      xhr.ontimeout = () => {
        reject(new Error(t('js_upload_timeout')));
      };

      xhr.onabort = () => {
        reject(new Error(t('js_upload_aborted')));
      };

      xhr.send(data);
    });
  }

  function appendMedia(card, result) {
    const figure = document.createElement('figure');
    figure.className = 'ap-photo-card';
    figure.dataset.media = result.id;
    figure.classList.toggle('is-primary', Boolean(result.is_primary));

    figure.innerHTML = `
    <a class="ap-photo-preview" target="_blank" rel="noopener">
      <img loading="lazy">
    </a>
    <figcaption></figcaption>
    <div class="ap-photo-actions"></div>
  `;

    const link = figure.querySelector('a');
    link.href = result.url;

    const image = figure.querySelector('img');
    image.src = result.thumbnail;
    image.alt = result.name;

    const fileName = document.createElement('span');
    fileName.className = 'ap-image-name';
    fileName.textContent = result.name;
    fileName.title = result.name;
    figure.querySelector('figcaption').append(fileName);

    if (result.is_primary) {
      const badge = document.createElement('span');
      badge.className = 'ap-photo-primary';
      badge.textContent = t('primary_image');
      link.append(badge);
    }

    const actions = figure.querySelector('.ap-photo-actions');

    if (
      card.dataset.imageCard === 'front'
      && !result.is_primary
    ) {
      const primaryButton = document.createElement('button');
      primaryButton.type = 'button';
      primaryButton.className = 'ap-photo-action';
      primaryButton.textContent = card.dataset.primaryText;
      primaryButton.dataset.imageAction = 'primary';
      primaryButton.dataset.url = result.primary;
      actions.append(primaryButton);
    }

    const deleteButton = document.createElement('button');
    deleteButton.type = 'button';
    deleteButton.className = 'ap-photo-action ap-photo-action-danger';
    deleteButton.dataset.imageAction = 'delete';
    deleteButton.dataset.url = result.delete;
    deleteButton.setAttribute(
      'aria-label',
      `${t('delete_image')}: ${result.name}`
    );

    deleteButton.innerHTML = `
    <svg
      viewBox="0 0 24 24"
      width="15"
      height="15"
      fill="none"
      stroke="currentColor"
      stroke-width="1.7"
      stroke-linecap="round"
      stroke-linejoin="round"
      aria-hidden="true"
    >
      <path d="M3 6h18M9 6V4h6v2M5 6l1 14h12l1-14M10 10v6M14 10v6"></path>
    </svg>
  `;

    const deleteText = document.createElement('span');
    deleteText.textContent = t('delete_image');
    deleteButton.append(deleteText);

    actions.append(deleteButton);
    card.querySelector('[data-gallery]').append(figure);

    updateCounts();
  }

  async function uploadFiles(card, files) {
    if (!files.length || busy) {
      return;
    }

    const status = card.querySelector('[data-upload-status]');
    const progress = card.querySelector('[data-progress]');
    const retry = card.querySelector('[data-retry]');
    const category = card.dataset.imageCard;

    // Retain earlier failures if the user selects additional files.
    const pending = [...new Set([
      ...(failedFiles.get(category) ?? []),
      ...files,
    ])];

    const statusTimers = new WeakMap();

    function setCardStatus(card, message, temporary = false) {
      clearTimeout(statusTimers.get(card));

      const status = card.querySelector('[data-upload-status]');
      status.textContent = message;

      if (temporary) {
        statusTimers.set(card, setTimeout(() => {
          status.textContent = '';
        }, 5000));
      }
    }

    failedFiles.set(category, []);
    retry.hidden = true;
    card.classList.remove('is-missing');

    lock(true);
    progress.hidden = false;

    let succeeded = 0;
    const errors = [];
    const failed = [];

    try {
      for (const file of pending) {
        progress.value = 0;
        setCardStatus(card, t('js_uploading', {
          name: file.name,
        }));

        let result;

        try {
          result = await upload(file, category, progress);
        } catch (error) {
          failed.push(file);
          errors.push(`${file.name}: ${error.message}`);
          continue;
        }

        // An uploaded file is not retried if rendering its preview fails.
        succeeded++;

        try {
          appendMedia(card, result);
        } catch (error) {
          console.error('Appraisal image preview failed.', error);
          errors.push(`${file.name}: ${t('js_refresh_gallery')}`);
        }
      }

      failedFiles.set(category, failed);
      retry.hidden = failed.length === 0;

      let message = t('js_uploaded_count', {
        count: succeeded,
      });

      if (errors.length) {
        message += ` — ${errors.join(' | ')}`;
      }

      setCardStatus(card, message, errors.length === 0);
    } finally {
      progress.hidden = true;
      lock(false);
    }
  }

  for (const card of cards) {
    const zone = card.querySelector('[data-dropzone]');
    const input = card.querySelector('[data-file-input]');
    const retry = card.querySelector('[data-retry]');

    zone.addEventListener('click', event => {
      if (!busy && event.target !== input) {
        input.click();
      }
    });

    zone.addEventListener('keydown', event => {
      if (
        !busy
        && (event.key === 'Enter' || event.key === ' ')
      ) {
        event.preventDefault();
        input.click();
      }
    });

    zone.addEventListener('dragover', event => {
      event.preventDefault();

      if (!busy) {
        zone.classList.add('is-over');
      }
    });

    zone.addEventListener('dragleave', () => {
      zone.classList.remove('is-over');
    });

    zone.addEventListener('drop', event => {
      event.preventDefault();
      zone.classList.remove('is-over');

      if (!busy) {
        void uploadFiles(card, [...event.dataTransfer.files]);
      }
    });

    input.addEventListener('change', () => {
      const files = [...input.files];
      input.value = '';

      if (!busy) {
        void uploadFiles(card, files);
      }
    });

    retry.addEventListener('click', () => {
      void uploadFiles(
        card,
        failedFiles.get(card.dataset.imageCard) ?? []
      );
    });
  }

  section.addEventListener('click', async event => {
    const button = event.target.closest('[data-image-action]');

    if (!button || busy) {
      return;
    }

    const card = button.closest('[data-image-card]');
    const status = card.querySelector('[data-upload-status]');
    const action = button.dataset.imageAction;

    if (
      action === 'delete'
      && !confirm(t('js_delete_image_confirm'))
    ) {
      return;
    }

    lock(true);

    try {
      const response = await fetch(button.dataset.url, {
        method: action === 'delete' ? 'DELETE' : 'POST',
        headers: {
          'X-CSRF-TOKEN': csrf(),
          'Accept': 'application/json',
          'Content-Type': 'application/json',
        },
        body: '{}',
      });

      if (!response.ok) {
        let message = t('js_operation_failed');

        try {
          const result = await response.json();
          message = Object.values(result.errors ?? {})
            .flat()
            .join(' — ')
            || result.message
            || message;
        } catch {
          // Keep the general error message.
        }

        throw new Error(message);
      }

      const page = await fetch(location.href, {
        headers: { 'Accept': 'text/html' },
        cache: 'no-store',
      });

      if (!page.ok) {
        throw new Error(t('js_refresh_gallery'));
      }

      const copy = new DOMParser().parseFromString(
        await page.text(),
        'text/html'
      );

      // Refresh galleries only; preserve form values and open sections.
      for (const item of cards) {
        const category = item.dataset.imageCard;

        const fresh = copy.querySelector(
          `[data-image-card="${category}"] [data-gallery]`
        );

        if (!fresh) {
          throw new Error(t('js_refresh_gallery'));
        }

        item.querySelector('[data-gallery]')
          .replaceChildren(...fresh.children);
      }

      updateCounts();
      setCardStatus(card, t('js_image_saved'), true);
    } catch (error) {
      setCardStatus(card, error.message);
    } finally {
      lock(false);
    }
  });

  caseForm?.addEventListener('submit', event => {
    if (busy) {
      event.preventDefault();
      return;
    }

    // Drafts do not require all image categories.
    if (event.submitter?.value !== 'submit') {
      return;
    }

    let firstMissing = null;

    for (const card of cards) {
      const missing = card.dataset.required === 'true'
        && card.querySelector('[data-gallery]').children.length === 0;

      card.classList.toggle('is-missing', missing);

      if (missing) {
        setCardStatus(card, card.dataset.missingText);

        firstMissing ??= card;
      }
    }

    if (firstMissing) {
      event.preventDefault();
      firstMissing.scrollIntoView({
        block: 'center',
      });
      firstMissing.querySelector('[data-dropzone]').focus({
        preventScroll: true,
      });
    }
  });

  updateCounts();
}

if (document.readyState === 'loading') {
  document.addEventListener(
    'DOMContentLoaded',
    initializeAppraisal,
    { once: true }
  );
} else {
  initializeAppraisal();
}