// Aloha Directory: server search and filters (progressive enhancement; without JS every server is shown).
(function () {
  'use strict';

  var form = document.getElementById('server-filters');
  var list = document.getElementById('server-list');
  if (!form || !list) {
    return;
  }

  var cards = Array.prototype.slice.call(list.querySelectorAll('.server-card'));
  var selects = Array.prototype.slice.call(form.querySelectorAll('select[data-filter]'));
  var search = document.getElementById('filter-search');
  var count = document.getElementById('server-count');
  var noMatch = document.getElementById('no-match');
  var reset = document.getElementById('filter-reset');

  // Lower case and without accents, so "koln" finds "Köln".
  function plain(text) {
    return text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
  }

  // Everything a card shows, including the names of languages and countries.
  var texts = cards.map(function (card) { return plain(card.textContent || ''); });

  function words() {
    return search ? plain(search.value).split(/\s+/).filter(Boolean) : [];
  }

  function matches(card, select) {
    var wanted = select.value;
    if (!wanted) {
      return true;
    }
    var value = card.getAttribute('data-' + select.getAttribute('data-filter')) || '';
    // data-languages holds a space-separated list; the other attributes hold one value.
    return value.split(' ').indexOf(wanted) !== -1;
  }

  function update() {
    var shown = 0;
    var wanted = words();
    cards.forEach(function (card, index) {
      var visible = selects.every(function (select) { return matches(card, select); }) &&
        wanted.every(function (word) { return texts[index].indexOf(word) !== -1; });
      card.hidden = !visible;
      if (visible) {
        shown++;
      }
    });
    if (count) {
      count.textContent = shown + (shown === 1 ? ' server' : ' servers');
    }
    if (noMatch) {
      noMatch.hidden = shown !== 0;
    }
    if (reset) {
      reset.disabled = wanted.length === 0 && selects.every(function (select) { return !select.value; });
    }
  }

  selects.forEach(function (select) {
    select.addEventListener('change', update);
  });
  if (search) {
    search.addEventListener('input', update);
  }
  if (reset) {
    reset.addEventListener('click', function () {
      selects.forEach(function (select) { select.value = ''; });
      if (search) {
        search.value = '';
      }
      update();
      if (search || selects[0]) {
        (search || selects[0]).focus();
      }
    });
  }
  form.addEventListener('submit', function (event) { event.preventDefault(); });

  form.hidden = false;
  update();
})();
