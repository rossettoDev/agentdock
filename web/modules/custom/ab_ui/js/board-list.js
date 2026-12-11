/**
 * @file
 * Filters and sorts the board cards already printed on the page.
 */

(function (Drupal, once) {

  'use strict';

  /**
   * Writes the visible total without removing the server text for no-JS.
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
    const cards = Array.from(root.querySelectorAll('[data-ab-board]'));
    const list = root.querySelector('[data-ab-board-items]');
    const search = root.querySelector('[data-ab-board-search]');
    const sort = root.querySelector('[data-ab-board-sort]');
    const count = root.querySelector('[data-ab-board-count]');
    const empty = root.querySelector('[data-ab-board-empty]');
    const pressed = root.querySelector('[data-ab-board-filter][aria-pressed="true"]');
    const filter = pressed ? pressed.getAttribute('data-ab-board-filter') : 'all';
    const query = search && typeof search.value === 'string'
      ? search.value.trim().toLocaleLowerCase()
      : '';
    const visible = [];
    cards.forEach(function (card) {
      const archived = card.getAttribute('data-archived') === '1';
      const haystack = (card.getAttribute('data-search') || '').toLocaleLowerCase();
      const tabOk = filter === 'all'
        || (filter === 'active' && !archived)
        || (filter === 'archived' && archived);
      const textOk = query === '' || haystack.indexOf(query) !== -1;
      const show = tabOk && textOk;
      card.hidden = !show;
      if (show) {
        visible.push(card);
      }
    });
    const mode = sort ? sort.value : 'name';
    visible.sort(function (left, right) {
      if (mode === 'changed') {
        return Number(right.getAttribute('data-changed')) - Number(left.getAttribute('data-changed'));
      }
      return (left.getAttribute('data-name') || '').localeCompare(right.getAttribute('data-name') || '', 'pt');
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
    }
    if (empty) {
      empty.hidden = visible.length !== 0;
    }
  }

  Drupal.behaviors.abBoardList = {
    attach: function (context) {
      once('ab-board-list', '[data-ab-board-list]', context).forEach(function (root) {
        root.addEventListener('input', function (event) {
          if (event.target && event.target.matches('[data-ab-board-search]')) {
            apply(root);
          }
        });
        root.addEventListener('change', function (event) {
          if (event.target && event.target.matches('[data-ab-board-sort]')) {
            apply(root);
          }
        });
        root.addEventListener('click', function (event) {
          const tab = event.target && event.target.closest
            ? event.target.closest('[data-ab-board-filter]')
            : null;
          if (!tab || !root.contains(tab)) {
            return;
          }
          root.querySelectorAll('[data-ab-board-filter]').forEach(function (button) {
            button.setAttribute('aria-pressed', button === tab ? 'true' : 'false');
          });
          apply(root);
        });
      });
    },
  };

})(Drupal, once);
