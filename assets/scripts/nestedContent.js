// Elementliste im Backend: Kindelemente einer Gruppe (.nested-records, Kiwi\Contao\CmxBundle\NestedContent) per
// Drag & Drop am Griff (.nested-records__handle) oder mit den Pfeiltasten auf dem Griff umsortieren.
// Natives HTML-Drag-and-drop, nur innerhalb derselben Gruppe. Gespeichert wird wie in Contaos
// Sortierung (act=cut, mode=1 nach dem Vorgänger, mode=2 an erster Stelle), aber über die
// Kindelement-Ansicht der Gruppe (data-sort-url), damit die Elemente in der Gruppe bleiben.
(() => {
  if (window.cmxNestedSortable) {
    return;
  }

  window.cmxNestedSortable = true;

  // „In das Element einfügen“ (Kopieren/Verschieben, mode=3 in ein Inhaltselement) rendert Contao an den
  // Elementen der Liste, daher fehlt dort nested=<Tiefe> (siehe NestedContentRenderingTrait::markActionLinks).
  // Das eingefügte Element liegt immer eine Ebene unter der Liste (Kindelemente haben keine Einfüge-Buttons);
  // mit nested=1 führen „Zurück“ und die Weiterleitung danach wieder in diese Liste statt in die Gruppe.
  // Capture-Phase, damit die Adresse vor Turbos Formularversand angepasst ist.
  document.addEventListener('submit', (event) => {
    const form = event.target;
    const action = form.getAttribute('action');

    if (!action) {
      return;
    }

    const url = new URL(action, window.location.href);
    const params = url.searchParams;

    if (
      !['copy', 'cut', 'copyAll', 'cutAll'].includes(params.get('act'))
      || '3' !== params.get('mode')
      || 'tl_content' !== params.get('ptable')
      || params.has('nested')
    ) {
      return;
    }

    params.set('nested', '1');
    form.setAttribute('action', url.toString());
  }, true);

  let dragged = null;
  let startIndex = -1;

  const records = (list) => [...list.children].filter((el) => el.classList.contains('nested-records__record'));

  const requestToken = () =>
    document.querySelector('[data-contao--sortable-request-token-value]')?.dataset.contaoSortableRequestTokenValue
    ?? window.Contao?.request_token
    ?? '';

  const save = (record) => {
    const list = record.parentElement;
    const previous = records(list)[records(list).indexOf(record) - 1];
    const url = new URL(list.dataset.sortUrl, window.location.href);

    url.searchParams.set('act', 'cut');
    url.searchParams.set('id', record.dataset.id);
    url.searchParams.set('rt', requestToken());

    if (previous) {
      url.searchParams.set('pid', previous.dataset.id);
      url.searchParams.set('mode', '1');
    } else {
      url.searchParams.set('pid', list.dataset.pid);
      url.searchParams.set('mode', '2');
    }

    fetch(url, { redirect: 'manual' });
  };

  // erst am Griff wird der Eintrag ziehbar (sonst ließe sich Text in der Vorschau nicht markieren)
  document.addEventListener('pointerdown', (event) => {
    const handle = event.target.closest('.nested-records__handle');

    if (handle) {
      handle.closest('.nested-records__record').draggable = true;
    }
  });

  document.addEventListener('dragstart', (event) => {
    const record = event.target.closest?.('.nested-records__record');

    if (!record || !record.draggable) {
      return;
    }

    // nicht an Contaos Sortierung der äußeren Liste weitergeben
    event.stopPropagation();
    dragged = record;
    startIndex = records(record.parentElement).indexOf(record);
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', record.dataset.id);
    requestAnimationFrame(() => record.classList.add('nested-records__record--dragging'));
  }, true);

  document.addEventListener('dragover', (event) => {
    if (!dragged) {
      return;
    }

    const list = dragged.parentElement;
    const over = event.target.closest('.nested-records__record');

    // nur innerhalb derselben Gruppe
    if (!over || over === dragged || over.parentElement !== list) {
      return;
    }

    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';

    const box = over.getBoundingClientRect();
    over[event.clientY < box.top + box.height / 2 ? 'before' : 'after'](dragged);
  });

  document.addEventListener('drop', (event) => {
    if (dragged) {
      event.preventDefault();
    }
  });

  document.addEventListener('dragend', () => {
    if (!dragged) {
      return;
    }

    const record = dragged;
    dragged = null;
    record.draggable = false;
    record.classList.remove('nested-records__record--dragging');

    if (records(record.parentElement).indexOf(record) !== startIndex) {
      save(record);
    }
  });

  // Tastatur: Pfeil hoch/runter auf dem Griff
  document.addEventListener('keydown', (event) => {
    const handle = event.target.closest?.('.nested-records__handle');

    if (!handle || !['ArrowUp', 'ArrowDown'].includes(event.key)) {
      return;
    }

    event.preventDefault();
    event.stopPropagation();

    const record = handle.closest('.nested-records__record');
    const sibling = event.key === 'ArrowUp' ? record.previousElementSibling : record.nextElementSibling;

    if (!sibling?.classList.contains('nested-records__record')) {
      return;
    }

    sibling[event.key === 'ArrowUp' ? 'before' : 'after'](record);
    save(record);
    handle.focus();
  }, true);

  // Strg-/Cmd-Klick (Touch/Stift: Doppeltipp) öffnet einen Eintrag über Contaos deeplink-Controller. Der
  // lässt den Klick weiterlaufen, also öffnen ihn auch alle umgebenden Gruppen, und die äußerste gewinnt.
  // Den Klick deshalb am innersten Kindelement anhalten – aber nur bei diesen Zeigerklicks: Tastatur-
  // und Skriptklicks (pointerType leer) laufen normal weiter, sonst schlösse z. B. das Bedienmenü (Klick
  // aufs Dokument) nicht mehr. Der Listener wird erst hier in der Capture-Phase angehängt; er läuft noch
  // in diesem Klick, weil der Eintrag im Pfad liegt.
  document.addEventListener('click', (event) => {
    const primaryKey = /^(Mac|iPhone|iPad)/.test(navigator.platform) ? 'metaKey' : 'ctrlKey';

    const opensRecord = event[primaryKey] || 'touch' === event.pointerType || 'pen' === event.pointerType;

    if (!opensRecord || event.target.closest('a, button')) {
      return;
    }

    event.target
      .closest('.nested-records__record > .inside')
      ?.addEventListener('click', (e) => e.stopPropagation(), { once: true });
  }, true);

  // Mehrfachauswahl: Die Checkboxen der Kindelemente laufen nicht über Contaos check-all-Controller, damit
  // „Alle auswählen“ und die Bereichsauswahl der Liste nur die direkten Elemente nehmen. Der Klick auf die
  // Zeile schaltet die eigene Checkbox; Shift-Klick wählt wie bei Contao (Zustand des Startelements) einen
  // Bereich, aber nur unter den Geschwistern derselben Gruppe. Capture-Phase und angehalten, damit der
  // Klick nicht die Zeile der umgebenden Gruppe umschaltet.
  let rangeStart = null;

  const checkbox = (inside) => inside.querySelector(':scope > .tl_content_right > .nested-records__checkbox');

  document.addEventListener('click', (event) => {
    const inside = event.target.closest?.('.nested-records__record > .inside');
    const input = inside && checkbox(inside);

    if (!input || input.disabled || event.target.closest('a, button')) {
      return;
    }

    event.stopPropagation();

    if (event.target !== input) {
      input.checked = !input.checked;
    }

    const list = inside.parentElement.parentElement;

    if (event.shiftKey && rangeStart?.isConnected && rangeStart.closest('.nested-records') === list) {
      const inputs = records(list).map((record) => checkbox(record.querySelector(':scope > .inside')));
      const [from, to] = [inputs.indexOf(rangeStart), inputs.indexOf(input)].sort((a, b) => a - b);

      for (const el of inputs.slice(from, to + 1)) {
        el.checked = rangeStart.checked;
      }
    }

    rangeStart = input;
  }, true);
})();
