'use strict';

function initializeAppraisal() {
  if (!window.CheftUploader) {
    document.addEventListener('cheft:uploader-ready', initializeAppraisal, {once: true});
    return;
  }
  if (document.documentElement.dataset.appraisalInitialized) return;
  document.documentElement.dataset.appraisalInitialized = 'true';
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

  // Attachments travel with the message; the core owns selection and cards.
  document.querySelectorAll('[data-correspondence-form]').forEach(form => {
    const root = form.querySelector('[data-cheft-uploader]');
    const input = form.querySelector('[data-correspondence-input]');
    if (!root || !input || !window.CheftUploader || typeof DataTransfer === 'undefined') return;
    const files = new Map();
    const config = JSON.parse(root.dataset.config);
    config.form = form;
    config.allowCancel = false;
    const uploader = window.CheftUploader.mount(root, config, {
      async upload(file, {key}) {
        files.set(key, file);
        return {id: key, name: file.name, size: file.size, mime: file.type};
      },
      async remove(item) { files.delete(item.id); }
    });
    input.hidden = true;
    root.addEventListener('cheft:upload-change', () => {
      const transfer = new DataTransfer();
      uploader.values().forEach(item => {
        const file = files.get(item.id);
        if (file) transfer.items.add(file);
      });
      input.files = transfer.files;
    });
  });

  // File selection, cards and upload states are rendered by the Cheft core.
  const section = document.querySelector('[data-images]');
  if (!section || !window.CheftUploader) return;

  const cards = [...section.querySelectorAll('[data-image-card]')];
  const caseForm = document.getElementById('ap-case-form');
  const completion = section.querySelector('[data-image-completion]');
  const maximum = Number(section.dataset.maxFiles);
  const instances = new Map();
  const errorMessages = {
    401: t('js_upload_session_expired'), 403: t('js_upload_forbidden'),
    404: t('js_upload_case_missing'), 409: t('js_upload_case_locked'),
    413: t('js_upload_request_large'), 419: t('js_upload_session_expired'),
    429: t('js_upload_rate_limit'),
    failed: t('js_operation_failed'), network: t('js_network_error'), timeout: t('js_upload_timeout'),
  };
  const send = options => CheftUploader.request({csrfToken: csrf(), errorMessages, ...options});
  const reserved = () => [...instances.values()].reduce((sum, instance) => sum + instance.items.length, 0);

  function updateCounts() {
    let complete = 0, required = 0;
    const full = reserved() >= maximum;
    for (const [card, instance] of instances) {
      const count = instance.items.filter(item => item.persisted).length;
      card.classList.toggle('has-images', count > 0);
      card.querySelector('[data-image-count]').textContent = count
        ? card.dataset.countTemplate.replaceAll(':count', String(count)) : card.dataset.emptyText;
      const badge = card.querySelector('[data-image-completed]');
      if (badge) badge.hidden = !count;
      if (count) card.classList.remove('is-missing');
      if (card.dataset.required === 'true') { required++; if (count) complete++; }
      instance.choose.disabled = full || instance.items.length >= instance.config.maxFiles;
      instance.choose.textContent = instance.t.choose;
      if (full) instance.prompt.textContent = instance.t.fullHint;
      else instance.prompt.textContent = instance.items.length ? instance.t.more : instance.t.drop;
    }
    if (completion) completion.textContent = section.dataset.completionTemplate
      .replaceAll(':count', String(complete)).replaceAll(':total', String(required));
  }

  function syncPrimary(id) {
    for (const instance of instances.values()) instance.markPrimary(id);
  }

  for (const card of cards) {
    const root = card.querySelector('[data-cheft-uploader]');
    if (!root) continue;
    const config = JSON.parse(root.dataset.config);
    config.form = caseForm;
    config.allowCancel = false;
    config.canAdd = () => reserved() >= maximum ? t('image_limit_reached', {count: maximum}) : '';
    const adapter = {
      async upload(file, {signal, onProgress}) {
        const body = new FormData();
        body.append('image', file);
        body.append('category', card.dataset.imageCard);
        const result = await send({url: section.dataset.upload, body, signal, onProgress});
        if (!result?.id) throw new Error(t('js_invalid_server_response'));
        return {
          id: result.id, name: result.name, size: result.bytes ?? file.size,
          mime: result.mime ?? file.type, url: result.url, previewUrl: result.thumbnail,
          primary: result.is_primary,
          data: {deleteUrl: result.delete, primaryUrl: result.primary},
        };
      },
      async remove(item, {signal}) {
        if (!confirm(t('js_delete_image_confirm'))) return false;
        const result = await send({url: item.data.deleteUrl, method: 'DELETE', signal});
        if (!result?.ok) throw new Error(t('js_operation_failed'));
        syncPrimary(result.primary_id);
      },
    };
    if (card.dataset.imageCard === 'front') {
      adapter.primary = async (item, {signal}) => {
        const result = await send({url: item.data.primaryUrl, signal});
        if (!result?.ok) throw new Error(t('js_operation_failed'));
        syncPrimary(result.primary_id);
      };
    }
    instances.set(card, CheftUploader.mount(root, config, adapter));
  }

  section.addEventListener('cheft:upload-state', updateCounts);
  section.addEventListener('cheft:upload-change', updateCounts);
  caseForm?.addEventListener('submit', event => {
    if (event.defaultPrevented || event.submitter?.value !== 'submit') return;
    let firstMissing = null;
    for (const [card, instance] of instances) {
      const missing = card.dataset.required === 'true' && instance.values().length === 0;
      card.classList.toggle('is-missing', missing);
      if (missing) { instance.showError(card.dataset.missingText); firstMissing ??= instance; }
    }
    if (firstMissing) {
      event.preventDefault();
      firstMissing.root.scrollIntoView({block: 'center'});
      firstMissing.notice.focus({preventScroll: true});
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