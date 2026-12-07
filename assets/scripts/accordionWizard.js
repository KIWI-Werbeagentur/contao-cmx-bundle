import '../styles/accordionWizard.scss';

/*
 * Accordion wizard (AccordionWizardWidget): entries with any number of fields (defined in the DCA)
 * that expand below a toggler; the toggler shows a copy of one of the fields (data-toggler), updated
 * while typing. Toggle, add, delete and sort entries – sorting by drag and drop on the handle
 * (native HTML drag and drop; while dragging only a drop line is shown, the entry is moved once on
 * drop, so the editors are not recreated all the time) or with the arrow keys on the handle.
 * With "toggleField" (DCA), an eye button in the header shows/hides an entry: it switches the value of
 * a hidden input ('1' or '') and the icon. New entries are visible. In the edit view of a saved record
 * (data-visibility-field on the wizard), saved entries (data-visibility-check) are saved right away by a
 * back end Ajax request; if that fails, the change stays in the form and is saved with it.
 * Event delegation on the document, so it works after Turbo navigations and for entries added later.
 *
 * New entries are copies of the first entry with emptied fields; names and IDs are switched to the
 * new index via their prefix (<field>[<index>]…, ctrl_<field>_<index>_…).
 * Editors (Contao 5.5+): textareas with an editor carry the expando "tinymceConfig" and the
 * Stimulus controller "contao--tinymce" (set by the be_tinyMCE template). New entries copy the
 * config of the matching textarea of the first entry; moving an entry saves the editor content
 * first, the controller then recreates the editor at the new position.
 */

const selectors = {
    wizard: '[data-cmx-accordion-wizard]',
    item: '[data-cmx-accordion-item]',
    body: '[data-cmx-accordion-body]',
    toggle: '[data-cmx-accordion-toggle]',
    summary: '[data-cmx-accordion-summary]',
    fields: 'input:not([type="hidden"]), textarea, select',
};

const items = (wizard) => [...wizard.querySelectorAll(selectors.item)];

// save the visibility of a saved entry right away (back end Ajax request to the edit view);
// only the visibility of this one entry is sent and saved, not the other (unsaved) changes in the form
const saveVisibility = async (wizard, item, visible) => {
    const field = wizard.dataset.visibilityField;
    const check = item.dataset.visibilityCheck;
    const token = wizard.closest('form')?.querySelector('input[name="REQUEST_TOKEN"]')?.value;

    if (!field || check === undefined || !token) {
        return;
    }

    const body = new FormData();
    body.append('action', 'cmxAccordionVisibility');
    body.append('REQUEST_TOKEN', token);
    body.append('field', field);
    body.append('index', item.dataset.index);
    body.append('value', visible ? '1' : '');
    body.append('check', check);

    item.classList.add('is-saving');

    try {
        const response = await fetch(window.location.href, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        item.classList.toggle('is-saved', response.ok);
        setTimeout(() => item.classList.remove('is-saved'), 1000);
    } catch (e) {
        // stays in the form and is saved with it
    } finally {
        item.classList.remove('is-saving');
    }
};

// show/hide an entry (only with "toggleField"): hidden input, eye icon and a class on the entry
const setVisible = (item, visible) => {
    const button = item.querySelector('[data-cmx-accordion-visibility]');
    const input = item.querySelector('[data-cmx-accordion-visibility-input]');

    if (!button || !input) {
        return;
    }

    input.value = visible ? '1' : '';
    button.setAttribute('aria-pressed', visible ? 'true' : 'false');
    item.classList.toggle('is-invisible', !visible);

    // Contao renders every icon twice (light and dark color scheme): switch the wrapper
    button.querySelector('[data-cmx-accordion-icon="visible"]')?.toggleAttribute('hidden', !visible);
    button.querySelector('[data-cmx-accordion-icon="invisible"]')?.toggleAttribute('hidden', visible);
};

const saveEditors = (item) => {
    item.querySelectorAll('textarea').forEach((textarea) => window.tinymce?.get(textarea.id)?.save());
};

const setOpen = (item, open) => {
    item.querySelector(selectors.toggle).setAttribute('aria-expanded', open ? 'true' : 'false');
    item.querySelector(selectors.body).hidden = !open;
};

// the toggler field of an entry: <field>[<index>][<toggler>] (or …[<toggler>][] for multiple values)
const togglerField = (wizard, item) => {
    const toggler = wizard.dataset.toggler;

    return [...item.querySelectorAll(selectors.fields)].find((field) => field.name?.endsWith(`[${toggler}]`) || field.name?.endsWith(`[${toggler}][]`));
};

const plainText = (html) => new DOMParser().parseFromString(html, 'text/html').body.textContent.replace(/\s+/g, ' ').trim();

// copy the value of the toggler field into the toggler
const updateSummary = (wizard, item) => {
    const summary = item.querySelector(selectors.summary);
    const field = togglerField(wizard, item);

    if (!summary || !field) {
        return;
    }

    let text = '';

    if (field.tagName === 'SELECT') {
        text = [...field.selectedOptions].map((option) => option.textContent.trim()).filter(Boolean).join(', ');
    } else if (field.type === 'checkbox' || field.type === 'radio') {
        text = field.checked ? (field.labels?.[0]?.textContent.trim() ?? '') : '';
    } else {
        text = plainText(window.tinymce?.get(field.id)?.getContent() ?? field.value);
    }

    summary.textContent = text || wizard.dataset.emptyLabel || '';
    summary.classList.toggle('is-empty', !text);
};

// empty all fields of an entry (and their editors)
const clearFields = (item) => {
    item.querySelectorAll(selectors.fields).forEach((field) => {
        if (field.type === 'checkbox' || field.type === 'radio') {
            field.checked = false;
        } else if (field.tagName === 'SELECT') {
            [...field.options].forEach((option) => { option.selected = false; });
            field.selectedIndex = field.multiple ? -1 : 0;
        } else {
            field.value = '';
        }

        window.tinymce?.get(field.id)?.setContent('');
    });

    setVisible(item, true);

    item.querySelectorAll('.tl_error').forEach((el) => el.remove());
    item.querySelectorAll('.error').forEach((el) => el.classList.remove('error'));

    const wizard = item.closest(selectors.wizard);

    if (wizard) {
        updateSummary(wizard, item);
    }
};

const addItem = (wizard) => {
    const source = items(wizard)[0];
    const name = wizard.dataset.name;
    const id = wizard.dataset.id;
    const from = source.dataset.index;
    const to = String(Math.max(-1, ...items(wizard).map((item) => Number(item.dataset.index) || 0)) + 1);

    const item = source.cloneNode(true);

    // remove the editor UI and init scripts of the source, keep the plain fields
    item.querySelectorAll('.tox, .tox-tinymce, script').forEach((el) => el.remove());

    // <field>[<from>][…] → <field>[<to>][…], ctrl_<field>_<from>_… → ctrl_<field>_<to>_…
    const namePrefix = `${name}[${from}]`;
    const idPrefix = `ctrl_${id}_${from}_`;

    item.querySelectorAll('[name], [id], [for], [aria-controls]').forEach((el) => {
        if (el.name?.startsWith(namePrefix)) {
            el.name = `${name}[${to}]${el.name.slice(namePrefix.length)}`;
        }

        for (const attr of ['id', 'for', 'aria-controls']) {
            const value = el.getAttribute(attr);

            if (value?.startsWith(idPrefix)) {
                el.setAttribute(attr, `ctrl_${id}_${to}_${value.slice(idPrefix.length)}`);
            }
        }
    });

    item.dataset.index = to;

    // not saved yet: the eye only changes the form
    delete item.dataset.visibilityCheck;

    // editors: the same config as the matching textarea of the source (a copy, the controller sets "target" on it)
    item.querySelectorAll('textarea').forEach((textarea) => {
        textarea.removeAttribute('style');
        textarea.removeAttribute('aria-hidden');
        textarea.removeAttribute('data-controller');

        const sourceTextarea = source.querySelector(`#${CSS.escape(textarea.id.replace(`ctrl_${id}_${to}_`, idPrefix))}`);

        if (sourceTextarea?.tinymceConfig) {
            textarea.tinymceConfig = { ...sourceTextarea.tinymceConfig };
        }
    });

    setOpen(item, true);
    source.parentElement.append(item);
    clearFields(item);

    item.querySelectorAll('textarea').forEach((textarea) => {
        if (textarea.tinymceConfig) {
            textarea.setAttribute('data-controller', 'contao--tinymce');
        }
    });

    (togglerField(wizard, item) ?? item.querySelector(selectors.fields))?.focus();
};

// move an entry before/after another one; the editors are saved first, the Stimulus controller
// recreates them at the new position
const moveItem = (item, target, after) => {
    if (!target || target === item) {
        return;
    }

    saveEditors(item);
    saveEditors(target);

    if (after) {
        target.after(item);
    } else {
        target.before(item);
    }
};

const deleteItem = (wizard, item) => {
    // keep one entry (it is the template for new entries): just empty it
    if (items(wizard).length === 1) {
        clearFields(item);
        return;
    }

    item.remove();
};

document.addEventListener('click', (event) => {
    const wizard = event.target.closest(selectors.wizard);

    if (!wizard) {
        return;
    }

    if (event.target.closest('[data-cmx-accordion-add]')) {
        event.preventDefault();
        addItem(wizard);
        return;
    }

    const item = event.target.closest(selectors.item);

    if (!item) {
        return;
    }

    if (event.target.closest(selectors.toggle)) {
        event.preventDefault();
        setOpen(item, item.querySelector(selectors.body).hidden);
    } else if (event.target.closest('[data-cmx-accordion-visibility]')) {
        event.preventDefault();
        const visible = item.querySelector('[data-cmx-accordion-visibility-input]')?.value === '';
        setVisible(item, visible);
        saveVisibility(wizard, item, visible);
    } else if (event.target.closest('[data-cmx-accordion-delete]')) {
        event.preventDefault();
        deleteItem(wizard, item);
    }
});

// drag and drop: only from the handle (otherwise text in the title could not be selected)
let dragged = null;

const clearDropMarks = (wizard) => {
    wizard?.querySelectorAll('.is-drop-before, .is-drop-after').forEach((el) => el.classList.remove('is-drop-before', 'is-drop-after'));
};

document.addEventListener('pointerdown', (event) => {
    const handle = event.target.closest('[data-cmx-accordion-handle]');

    if (handle) {
        handle.closest(selectors.item).draggable = true;
    }
});

document.addEventListener('dragstart', (event) => {
    const item = event.target.closest?.(selectors.item);

    if (!item?.draggable) {
        return;
    }

    dragged = item;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', '');
    requestAnimationFrame(() => item.classList.add('is-dragging'));
});

document.addEventListener('dragover', (event) => {
    if (!dragged) {
        return;
    }

    const wizard = dragged.closest(selectors.wizard);

    // only within the same wizard (also in the gaps between the entries)
    if (event.target.closest(selectors.wizard) !== wizard) {
        return;
    }

    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    clearDropMarks(wizard);

    // drop position from the pointer: before the first entry whose middle is below it, else after the last
    const list = items(wizard);
    const before = list.find((item) => {
        const box = item.getBoundingClientRect();
        return event.clientY < box.top + box.height / 2;
    });
    const target = before ?? list[list.length - 1];

    // no line where the entry would not move
    if (target === dragged || (before && before.previousElementSibling === dragged) || (!before && target === dragged)) {
        return;
    }

    target.classList.add(before ? 'is-drop-before' : 'is-drop-after');
});

document.addEventListener('drop', (event) => {
    if (!dragged) {
        return;
    }

    event.preventDefault();

    const wizard = dragged.closest(selectors.wizard);
    const target = wizard.querySelector('.is-drop-before, .is-drop-after');

    if (target) {
        moveItem(dragged, target, target.classList.contains('is-drop-after'));
    }

    clearDropMarks(wizard);
});

document.addEventListener('dragend', () => {
    if (!dragged) {
        return;
    }

    clearDropMarks(dragged.closest(selectors.wizard));
    dragged.classList.remove('is-dragging');
    dragged.draggable = false;
    dragged = null;
});

// keyboard: arrow up/down on the handle
document.addEventListener('keydown', (event) => {
    const handle = event.target.closest?.('[data-cmx-accordion-handle]');

    if (!handle || !['ArrowUp', 'ArrowDown'].includes(event.key)) {
        return;
    }

    event.preventDefault();

    const item = handle.closest(selectors.item);
    const up = event.key === 'ArrowUp';

    moveItem(item, up ? item.previousElementSibling : item.nextElementSibling, !up);
    item.querySelector('[data-cmx-accordion-handle]')?.focus();
});

// live copy of the toggler field into the toggler (the TinyMCE controller also dispatches "input")
for (const type of ['input', 'change']) {
    document.addEventListener(type, (event) => {
        const item = event.target.closest?.(selectors.item);
        const wizard = item?.closest(selectors.wizard);

        if (wizard && event.target === togglerField(wizard, item)) {
            updateSummary(wizard, item);
        }
    });
}
