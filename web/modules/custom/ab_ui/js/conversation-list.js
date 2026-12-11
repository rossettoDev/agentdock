/**
 * @file
 * Filters and sorts the conversation rows already printed on the page.
 */

(function (Drupal, once) {

  'use strict';

  /**
   * Writes the visible total from the strings printed with the page.
   */
  function showCount(node, total) {
    const template = total === 1
      ? node.getAttribute('data-one')
      : node.getAttribute('data-many');
    node.textContent = (template || '').replace('@count', String(total));
  }

  /**
   * Applies the selected tab, the search text and the sort.
   */
  function apply(root) {
    const cards = Array.from(root.querySelectorAll('[data-ab-conversation]'));
    const list = root.querySelector('[data-ab-conversation-items]');
    const search = root.querySelector('[data-ab-conversation-search]');
    const sort = root.querySelector('[data-ab-conversation-sort]');
    const count = root.querySelector('[data-ab-conversation-count]');
    const empty = root.querySelector('[data-ab-conversation-empty]');
    const pressed = root.querySelector('[data-ab-conversation-filter][aria-pressed="true"]');
    const filter = pressed ? pressed.getAttribute('data-ab-conversation-filter') : 'all';
    const query = search && typeof search.value === 'string'
      ? search.value.trim().toLocaleLowerCase()
      : '';
    const visible = [];
    cards.forEach(function (card) {
      const kind = card.getAttribute('data-kind') || '';
      const haystack = (card.getAttribute('data-search') || '').toLocaleLowerCase();
      const tabOk = filter === 'all' || filter === kind;
      const textOk = query === '' || haystack.indexOf(query) !== -1;
      const show = tabOk && textOk;
      card.hidden = !show;
      if (show) {
        visible.push(card);
      }
    });
    const mode = sort ? sort.value : 'recent';
    visible.sort(function (left, right) {
      if (mode === 'name') {
        return (left.getAttribute('data-name') || '').localeCompare(right.getAttribute('data-name') || '', 'pt');
      }
      return Number(left.getAttribute('data-order')) - Number(right.getAttribute('data-order'));
    });
    if (list) {
      visible.forEach(function (card) {
        list.appendChild(card);
      });
      cards.forEach(function (card) {
        if (card.hidden) {
          list.appendChild(card);
        }
      });
    }
    if (count) {
      showCount(count, visible.length);
      count.hidden = visible.length === 0;
    }
    if (empty) {
      empty.hidden = visible.length !== 0;
    }
  }

  Drupal.behaviors.abConversationList = {
    attach: function (context) {
      once('ab-conversation-list', '[data-ab-conversation-list]', context).forEach(function (root) {
        root.addEventListener('input', function (event) {
          if (event.target && event.target.matches('[data-ab-conversation-search]')) {
            apply(root);
          }
        });
        root.addEventListener('change', function (event) {
          if (event.target && event.target.matches('[data-ab-conversation-sort]')) {
            apply(root);
          }
        });
        root.addEventListener('click', function (event) {
          const tab = event.target && event.target.closest
            ? event.target.closest('[data-ab-conversation-filter]')
            : null;
          if (!tab || !root.contains(tab)) {
            return;
          }
          root.querySelectorAll('[data-ab-conversation-filter]').forEach(function (button) {
            button.setAttribute('aria-pressed', button === tab ? 'true' : 'false');
          });
          apply(root);
        });
      });
    },
  };

})(Drupal, once);
