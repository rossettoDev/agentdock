/**
 * @file
 * Turns the comment form into a conversation composer.
 *
 * The select fields stay in the form. Typing @ fills the mention select,
 * Responder fills the reply select, and Enter posts without leaving the page.
 */

(function (Drupal, once) {

  'use strict';

  /**
   * Binds each composer once.
   */
  Drupal.behaviors.abUiChat = {
    attach: function (context) {
      once('ab-ui-chat', 'form.ab-chat-composer', context).forEach(bindComposer);
      once('ab-ui-chat-thread', '[data-ab-chat-thread]', context).forEach(function (thread) {
        if (!thread.hasAttribute('data-ab-chat-placed')) {
          thread.scrollTop = thread.scrollHeight;
        }
      });
      once('ab-ui-chat-reply', 'html', context).forEach(function () {
        document.addEventListener('click', onReplyClick);
      });
    },
  };

  /**
   * Wires one compose form.
   */
  function bindComposer(form) {
    const body = form.querySelector('[name="body"]');
    const mentions = form.querySelector('[name="mentions[]"]');
    const advanced = form.querySelector('.ab-chat-advanced');
    if (!body) {
      return;
    }
    if (advanced) {
      advanced.hidden = true;
    }
    const popup = document.createElement('div');
    popup.className = 'ab-chat-suggest';
    popup.hidden = true;
    popup.setAttribute('role', 'listbox');
    form.appendChild(popup);
    let active = 0;

    body.addEventListener('input', function () {
      resize(body);
      syncMentions(mentions, body.value);
      active = 0;
      renderSuggest(popup, mentions, queryAt(body), active);
    });
    body.addEventListener('keydown', function (event) {
      if (popup.hidden) {
        if (event.key === 'Enter' && !event.shiftKey) {
          event.preventDefault();
          submitComposer(form);
        }
        return;
      }
      const items = popup.querySelectorAll('[data-mention]');
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        if (items.length === 0) {
          return;
        }
        active = event.key === 'ArrowDown'
          ? (active + 1) % items.length
          : (active - 1 + items.length) % items.length;
        renderSuggest(popup, mentions, queryAt(body), active);
        return;
      }
      if (event.key === 'Enter' || event.key === 'Tab') {
        event.preventDefault();
        chooseMention(form, body, mentions, items[active] || items[0]);
        popup.hidden = true;
        return;
      }
      if (event.key === 'Escape') {
        popup.hidden = true;
        event.stopPropagation();
      }
    });
    popup.addEventListener('mousedown', function (event) {
      const item = event.target.closest('[data-mention]');
      if (!item) {
        return;
      }
      event.preventDefault();
      chooseMention(form, body, mentions, item);
      popup.hidden = true;
    });
    form.addEventListener('submit', function (event) {
      if (form.getAttribute('data-ab-sending') === 'true') {
        event.preventDefault();
        return;
      }
      if (!window.fetch || !window.DOMParser) {
        return;
      }
      event.preventDefault();
      postComposer(form, event.submitter);
    });
    resize(body);
  }

  /**
   * Opens the reply chip from a message in the same screen.
   */
  function onReplyClick(event) {
    const button = event.target.closest('.ab-chat-reply');
    if (!button) {
      return;
    }
    const scope = button.closest('.ab-board-panel, .ab-conversation, .ab-task-view') || document;
    const form = scope.querySelector('form.ab-chat-composer');
    if (!form) {
      return;
    }
    applyReply(form, button.getAttribute('data-reply') || '');
  }

  /**
   * Selects a stored message and shows who is being answered.
   */
  function applyReply(form, uuid) {
    const select = form.querySelector('[name="reply_to"]');
    if (!select || uuid === '') {
      return;
    }
    const option = Array.from(select.options).find(function (item) {
      return item.value === uuid;
    });
    if (!option) {
      return;
    }
    const label = option.textContent.trim();
    select.value = uuid;
    let chip = form.querySelector('.ab-chat-reply-chip');
    if (!chip) {
      chip = document.createElement('p');
      chip.className = 'ab-chat-reply-chip';
      const bodyItem = form.querySelector('.form-item-body');
      form.insertBefore(chip, bodyItem || null);
    }
    chip.replaceChildren();
    const text = document.createElement('span');
    text.textContent = label === '' ? Drupal.t('Respondendo a uma mensagem') : Drupal.t('Respondendo a @label', { '@label': label });
    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.className = 'ab-chat-reply-cancel';
    cancel.textContent = Drupal.t('Cancelar');
    cancel.addEventListener('click', function () {
      select.value = '';
      chip.hidden = true;
    });
    chip.hidden = false;
    chip.append(text, cancel);
    const body = form.querySelector('[name="body"]');
    if (body) {
      body.focus();
    }
  }

  /**
   * Reads the @ fragment immediately before the caret.
   */
  function queryAt(textarea) {
    const cursor = textarea.selectionStart;
    const before = textarea.value.slice(0, cursor);
    const match = before.match(/(^|\s)@([^\n@]*)$/);
    if (!match) {
      return null;
    }
    return {
      query: match[2],
      start: cursor - match[2].length - 1,
      cursor: cursor,
    };
  }

  /**
   * Name shown after the Pessoa or Agente prefix.
   */
  function personName(option) {
    return option.textContent.replace(/^(Pessoa|Agente):\s*/, '').trim();
  }

  /**
   * Keeps the mention select aligned with @names still in the text.
   */
  function syncMentions(mentions, value) {
    if (!mentions) {
      return;
    }
    const options = Array.from(mentions.options).filter(function (option) {
      return option.value !== '';
    });
    options.sort(function (left, right) {
      return personName(right).length - personName(left).length;
    });
    options.forEach(function (option) {
      const name = personName(option);
      option.selected = name !== '' && value.indexOf('@' + name) !== -1;
    });
  }

  /**
   * Lists people and agents that match the current @ fragment.
   */
  function renderSuggest(popup, mentions, query, active) {
    popup.replaceChildren();
    if (!mentions || !query) {
      popup.hidden = true;
      return;
    }
    const needle = query.query.toLowerCase();
    const matches = Array.from(mentions.options).filter(function (option) {
      return option.value !== '' && personName(option).toLowerCase().indexOf(needle) !== -1;
    });
    if (matches.length === 0) {
      popup.hidden = true;
      return;
    }
    matches.forEach(function (option, index) {
      const item = document.createElement('button');
      item.type = 'button';
      item.className = 'ab-chat-suggest__item';
      item.setAttribute('role', 'option');
      item.setAttribute('data-mention', option.value);
      item.textContent = option.textContent.trim();
      if (index === active) {
        item.classList.add('is-active');
      }
      popup.appendChild(item);
    });
    popup.hidden = false;
  }

  /**
   * Inserts the chosen @name and marks that recipient.
   */
  function chooseMention(form, body, mentions, item) {
    if (!item || !mentions) {
      return;
    }
    const option = Array.from(mentions.options).find(function (candidate) {
      return candidate.value === item.getAttribute('data-mention');
    });
    const found = queryAt(body);
    if (!option || !found) {
      return;
    }
    const name = personName(option);
    const value = body.value;
    body.value = value.slice(0, found.start) + '@' + name + ' ' + value.slice(found.cursor);
    option.selected = true;
    const caret = found.start + name.length + 2;
    body.setSelectionRange(caret, caret);
    body.focus();
    resize(body);
    syncMentions(mentions, body.value);
  }

  /**
   * Grows the field with the draft, up to a few lines.
   */
  function resize(body) {
    body.style.height = 'auto';
    body.style.height = Math.min(body.scrollHeight, 140) + 'px';
  }

  /**
   * Asks the form to submit through the fetch handler.
   */
  function submitComposer(form) {
    if (typeof form.requestSubmit === 'function') {
      form.requestSubmit();
      return;
    }
    const button = form.querySelector('[type="submit"]');
    if (button) {
      button.click();
    }
  }

  /**
   * Posts the comment and swaps the thread and the composer in place.
   */
  function postComposer(form, submitter) {
    const data = new FormData(form);
    if (submitter && submitter.name && !data.has(submitter.name)) {
      data.append(submitter.name, submitter.value);
    }
    const button = form.querySelector('[type="submit"]');
    form.setAttribute('data-ab-sending', 'true');
    form.setAttribute('aria-busy', 'true');
    if (button) {
      button.disabled = true;
    }
    window.fetch(form.action, {
      method: 'POST',
      body: data,
      credentials: 'same-origin',
      headers: { Accept: 'text/html' },
    }).then(function (response) {
      return response.text().then(function (html) {
        return { html: html, url: response.url };
      });
    }).then(function (result) {
      const parsed = new DOMParser().parseFromString(result.html, 'text/html');
      const fresh = parsed.getElementById(form.id);
      if (!fresh) {
        window.location.assign(result.url || window.location.href);
        return;
      }
      swapStatus(parsed);
      swapRegions(parsed, '[data-ab-sync="messages"]');
      Drupal.detachBehaviors(form);
      const imported = document.importNode(fresh, true);
      form.replaceWith(imported);
      Drupal.attachBehaviors(imported);
      const field = imported.querySelector('[name="body"]');
      if (field) {
        field.focus();
      }
    }).catch(function () {
      form.removeAttribute('data-ab-sending');
      form.removeAttribute('aria-busy');
      if (button) {
        button.disabled = false;
      }
    });
  }

  /**
   * Replaces each synced message region and stays on the latest line.
   */
  function swapRegions(parsed, selector) {
    const current = document.querySelectorAll(selector);
    const fresh = parsed.querySelectorAll(selector);
    current.forEach(function (node, index) {
      const next = fresh[index];
      if (!next || !node.parentNode) {
        return;
      }
      Drupal.detachBehaviors(node.parentNode);
      const imported = document.importNode(next, true);
      node.replaceWith(imported);
      const thread = imported.matches('[data-ab-chat-thread]')
        ? imported
        : imported.querySelector('[data-ab-chat-thread]');
      if (thread) {
        thread.scrollTop = thread.scrollHeight;
        thread.setAttribute('data-ab-chat-placed', 'true');
      }
      Drupal.attachBehaviors(imported.parentNode || imported);
    });
  }

  /**
   * Shows the status the full page would have shown after the post.
   */
  function swapStatus(parsed) {
    const current = document.getElementById('block-agent-board-messages');
    const fresh = parsed.getElementById('block-agent-board-messages');
    if (!current || !fresh) {
      return;
    }
    current.replaceWith(document.importNode(fresh, true));
  }

})(Drupal, once);
