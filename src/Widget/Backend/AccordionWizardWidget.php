<?php

declare(strict_types=1);

namespace Kiwi\Contao\CmxBundle\Widget\Backend;

use Contao\Backend;
use Contao\BackendTemplate;
use Contao\Config;
use Contao\DC_Table;
use Contao\Input;
use Contao\Image;
use Contao\StringUtil;
use Contao\System;
use Contao\Widget;

/**
 * Accordion wizard: a list of entries shown as an accordion. The toggler of an entry shows a copy of
 * one of its fields (updated while typing); all fields, including that one, are in the content that
 * expands below it – similar to the MultiColumnWizard, but as an accordion. Entries can be added, deleted and
 * sorted (drag handle, or the arrow keys on the handle). Stored as a serialized list of entries
 * ['<field>' => value, …]; entries without any value are dropped.
 *
 * DCA (inputType "accordionWizard"):
 *   'eval' => [
 *       'togglerField' => 'question',             // field shown in the toggler (default: the first field)
 *       'toggleField' => 'published',             // optional: eye in the header to show/hide an entry
 *       'accordionFields' => [                    // the fields of an entry, like DCA fields
 *           'question' => ['label' => ['Frage'], 'inputType' => 'text', 'eval' => ['mandatory' => true]],
 *           'answer' => ['label' => ['Antwort'], 'inputType' => 'textarea', 'eval' => ['rte' => 'tinyMCE']],
 *       ],
 *   ]
 *
 * With "toggleField", every entry gets an eye button in its header; the entry then stores '1' (visible)
 * or '' (hidden) under that key. Entries without the key count as visible, so it can be added later.
 * The key does not count as content: an entry with nothing but the toggle is still empty.
 * In the edit view of a saved record, the eye saves right away (Ajax, AccordionWizardVisibilityListener);
 * for new or changed entries it is saved with the form.
 *
 * Every field is a regular back end widget ($GLOBALS['BE_FFL'][inputType]) with its own validation;
 * "rte" on a textarea attaches the editor (be_<rte> template) like Contao does for normal fields.
 * Entries added in the browser are copies of the first entry with emptied values; editors copy the
 * TinyMCE config of the first entry (Contao 5.5+). That is why there is always at least one entry.
 * Supported in added entries: simple widgets (text, textarea with/without rte, select, checkbox) –
 * widgets with their own JavaScript (pickers, choices) only work in saved entries.
 */
class AccordionWizardWidget extends Widget
{
    protected $blnSubmitInput = true;

    protected $strTemplate = 'be_widget';

    /**
     * Values of the last validation, per entry and field (to render invalid input again)
     *
     * @var list<array<string, Widget>>
     */
    private array $validatedWidgets = [];

    /**
     * Visibility of the entries of the last validation (see $validatedWidgets)
     *
     * @var list<string>
     */
    private array $validatedVisibility = [];

    public function generate(): string
    {
        $fields = $this->getAccordionFields();
        $toggler = $this->getTogglerField($fields);

        $entries = $this->validatedWidgets
            ? array_map(static fn (array $widgets): array => array_map(static fn (Widget $w): mixed => $w->value, $widgets), $this->validatedWidgets)
            : array_values(array_filter(StringUtil::deserialize($this->varValue, true), \is_array(...)));

        if ($this->validatedWidgets && '' !== ($toggleField = $this->getToggleField())) {
            foreach ($entries as $i => &$entry) {
                $entry[$toggleField] = $this->validatedVisibility[$i] ?? '1';
            }

            unset($entry);
        }

        // always one entry to edit (and to copy for new entries)
        if ([] === $entries) {
            $entries[] = [];
        }

        $html = '<div class="cmx-accordion-wizard" id="ctrl_'.$this->strId.'"'.($this->canSaveVisibility() ? ' data-visibility-field="'.StringUtil::specialchars($this->strField).'"' : '').' data-cmx-accordion-wizard data-name="'.$this->strName.'" data-id="'.$this->strId.'" data-toggler="'.StringUtil::specialchars($toggler).'" data-empty-label="'.$this->lang('cmxAccordionEmpty', 'New entry').'">';
        $html .= '<input type="hidden" name="'.$this->strName.'" value="">';
        $html .= '<ol class="cmx-accordion-wizard__items">';

        foreach ($entries as $index => $entry) {
            $html .= $this->renderEntry($index, $entry, $fields, $toggler, 1 === \count($entries) && $this->isEmptyEntry($entry));
        }

        $html .= '</ol>';
        $html .= '<button type="button" class="tl_submit cmx-accordion-wizard__add" data-cmx-accordion-add>'.$this->lang('cmxAccordionAdd', 'Add entry').'</button>';

        return $html.'</div>';
    }

    public function validate(): void
    {
        $fields = $this->getAccordionFields();
        $posted = $this->getPost($this->strName);
        $entries = [];
        $toggleField = $this->getToggleField();
        $this->validatedWidgets = [];
        $this->validatedVisibility = [];

        foreach (\is_array($posted) ? array_keys($posted) : [] as $key) {
            if (!\is_array($posted[$key])) {
                continue;
            }

            $widgets = [];
            $entry = [];

            foreach ($fields as $name => $config) {
                $widget = $this->createFieldWidget($key, $name, $config, null);

                if (null === $widget) {
                    continue;
                }

                $widget->validate();
                $widgets[$name] = $widget;
                $entry[$name] = $widget->value;
            }

            // entries without any value are dropped (also no mandatory errors for them)
            if ($this->isEmptyEntry($entry)) {
                continue;
            }

            $position = \count($entries) + 1;

            foreach ($widgets as $widget) {
                if ($widget->hasErrors()) {
                    $this->addError(\sprintf('%s %d, %s: %s', $this->lang('cmxAccordionEntry', 'Entry'), $position, $widget->label, $widget->getErrorAsString()));
                }
            }

            if ('' !== $toggleField) {
                $entry[$toggleField] = '' === (string) ($posted[$key][$toggleField] ?? '1') ? '' : '1';
                $this->validatedVisibility[] = $entry[$toggleField];
            }

            $this->validatedWidgets[] = $widgets;
            $entries[] = $entry;
        }

        if ($this->mandatory && [] === $entries) {
            $this->addError(\sprintf($GLOBALS['TL_LANG']['ERR']['mandatory'], $this->strLabel));
        }

        $this->varValue = $entries;

        // keep the posted input for the form only if it has to be shown again
        if (!$this->hasErrors()) {
            $this->validatedWidgets = [];
            $this->validatedVisibility = [];
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, array> $fields
     */
    private function renderEntry(int|string $index, array $entry, array $fields, string $toggler, bool $open): string
    {
        $bodyId = 'ctrl_'.$this->strId.'_'.$index.'_body';
        $summary = '';
        $bodyHtml = '';
        $editors = '';

        foreach ($fields as $name => $config) {
            $widget = $this->validatedWidgets[$index][$name] ?? $this->createFieldWidget($index, $name, $config, $entry[$name] ?? null);

            if (null === $widget) {
                continue;
            }

            // entries with errors are shown open
            if ($widget->hasErrors()) {
                $open = true;
            }

            // the toggler shows a copy of the value of the toggler field (updated while typing)
            if ($name === $toggler) {
                $summary = $this->summaryText($widget, $config);
            }

            $bodyHtml .= '<div class="cmx-accordion-wizard__field widget">'.$widget->parse().$this->help($widget).'</div>';

            if (str_starts_with((string) ($config['eval']['rte'] ?? ''), 'tiny')) {
                $editors .= $this->renderEditor('ctrl_'.$widget->id, (string) $config['eval']['rte']);
            }
        }

        // saved value of the toggler field: the Ajax request checks that the entry is still the same
        $check = '';

        if ($this->canSaveVisibility()) {
            $value = $entry[$toggler] ?? '';
            $value = \is_array($value) ? implode(',', array_filter($value, \is_scalar(...))) : (string) $value;
            $check = ' data-visibility-check="'.StringUtil::specialchars($value).'"';
        }

        return '<li class="cmx-accordion-wizard__item'.($this->isVisible($entry) ? '' : ' is-invisible').'" data-cmx-accordion-item data-index="'.StringUtil::specialchars((string) $index).'"'.$check.'>'
            .'<div class="cmx-accordion-wizard__header">'
            .'<button type="button" class="cmx-accordion-wizard__handle" title="'.$this->lang('cmxAccordionMove', 'Drag to move (or use the arrow keys)').'" data-cmx-accordion-handle>'.Image::getHtml('drag.svg').'</button>'
            .'<button type="button" class="cmx-accordion-wizard__toggle" aria-expanded="'.($open ? 'true' : 'false').'" aria-controls="'.$bodyId.'" title="'.$this->lang('cmxAccordionToggle', 'Show/hide').'" data-cmx-accordion-toggle>'
            .'<span class="cmx-accordion-wizard__summary'.('' === $summary ? ' is-empty' : '').'" data-cmx-accordion-summary>'.('' !== $summary ? StringUtil::specialchars($summary) : $this->lang('cmxAccordionEmpty', 'New entry')).'</span>'
            .'</button>'
            .$this->renderVisibility($index, $entry)
            .'<button type="button" class="cmx-accordion-wizard__delete" title="'.$this->lang('cmxAccordionDelete', 'Delete').'" data-cmx-accordion-delete>'.Image::getHtml('delete.svg').'</button>'
            .'</div>'
            .'<div class="cmx-accordion-wizard__body" id="'.$bodyId.'"'.($open ? '' : ' hidden').' data-cmx-accordion-body>'
            .$bodyHtml.$editors
            .'</div>'
            .'</li>';
    }

    /**
     * Plain text of the toggler field for the header: the value without markup, for selects the
     * label of the selected option
     */
    private function summaryText(Widget $widget, array $config): string
    {
        $value = $widget->value;

        if (\is_array($value)) {
            $value = implode(', ', array_filter($value, \is_scalar(...)));
        }

        $value = (string) $value;

        if ('' !== $value && \is_array($widget->options)) {
            foreach ($widget->options as $option) {
                if (\is_array($option) && (string) ($option['value'] ?? '') === $value) {
                    $value = (string) ($option['label'] ?? $value);
                    break;
                }
            }
        }

        return trim(preg_replace('/\s+/', ' ', strip_tags(StringUtil::decodeEntities($value))));
    }

    /**
     * Help text below a field, as Contao adds it to normal fields (DataContainer::help()):
     * the description (label[1]) if help texts are enabled and the field has no errors
     */
    private function help(Widget $widget): string
    {
        if (!$widget->description || $widget->hasErrors() || !Config::get('showHelp')) {
            return '';
        }

        return '<p class="tl_help tl_tip">'.$widget->description.'</p>';
    }

    /**
     * A regular back end widget for one field of an entry, named <field>[<entry>][<sub field>].
     */
    private function createFieldWidget(int|string $index, string $name, array $config, mixed $value): Widget|null
    {
        $class = $GLOBALS['BE_FFL'][$config['inputType'] ?? ''] ?? null;

        if (!$class || !class_exists($class)) {
            return null;
        }

        $config['eval'] ??= [];

        // the editor is attached by this widget, not by the sub widget
        $attributes = $class::getAttributesFromDca($config, $this->strName.'['.$index.']['.$name.']', $value, $name, $this->strTable, $this->objDca);
        $attributes['id'] = $this->strId.'_'.$index.'_'.$name;

        /** @var Widget $widget */
        $widget = new $class($attributes);

        return $widget;
    }

    /**
     * The same editor setup as Contao uses for "rte" fields (DataContainer::row()), for one textarea.
     */
    private function renderEditor(string $selector, string $rte): string
    {
        [$file, $type] = explode('|', $rte, 2) + [null, null];

        $fileBrowserTypes = [];
        $pickerBuilder = System::getContainer()->get('contao.picker.builder');

        foreach (['file' => 'image', 'link' => 'file'] as $context => $fileBrowserType) {
            if ($pickerBuilder->supportsContext($context)) {
                $fileBrowserTypes[] = $fileBrowserType;
            }
        }

        $template = new BackendTemplate('be_'.$file);
        $template->selector = $selector;
        $template->type = $type;
        $template->fileBrowserTypes = implode(' ', $fileBrowserTypes);
        $template->source = $this->strTable.'.'.($this->objDca?->id ?? 0);
        $template->readonly = (bool) $this->readonly;
        $template->theme = Backend::getTheme();
        $template->enableAce = $GLOBALS['TL_CONFIG']['useCE'] ?? false;
        $template->aceType = Backend::getAceType($type);
        $template->enableTinyMce = $GLOBALS['TL_CONFIG']['useRTE'] ?? false;
        $template->tinyMceLanguage = Backend::getTinyMceLanguage();

        return $template->parse();
    }

    /**
     * @return array<string, array>
     */
    private function getAccordionFields(): array
    {
        $fields = $this->accordionFields;

        return \is_array($fields) ? array_filter($fields, \is_array(...)) : [];
    }

    /**
     * @param array<string, array> $fields
     */
    private function getTogglerField(array $fields): string
    {
        $toggler = (string) $this->togglerField;

        return isset($fields[$toggler]) ? $toggler : (string) array_key_first($fields);
    }

    private function getToggleField(): string
    {
        return (string) $this->toggleField;
    }

    /**
     * The eye saves right away: edit view of a saved record, entries as saved (not re-rendered input)
     */
    private function canSaveVisibility(): bool
    {
        return '' !== $this->getToggleField()
            && !$this->validatedWidgets
            && $this->objDca instanceof DC_Table
            && $this->objDca->id
            && 'edit' === Input::get('act');
    }

    private function isVisible(array $entry): bool
    {
        $toggleField = $this->getToggleField();

        return '' === $toggleField || '' !== (string) ($entry[$toggleField] ?? '1');
    }

    /**
     * Eye button and hidden input for the visibility of an entry (only with "toggleField")
     */
    private function renderVisibility(int|string $index, array $entry): string
    {
        $toggleField = $this->getToggleField();

        if ('' === $toggleField) {
            return '';
        }

        $visible = $this->isVisible($entry);
        $title = $this->lang('cmxAccordionVisibility', 'Show/hide entry');

        return '<input type="hidden" name="'.$this->strName.'['.$index.']['.StringUtil::specialchars($toggleField).']" value="'.($visible ? '1' : '').'" data-cmx-accordion-visibility-input>'
            .'<button type="button" class="cmx-accordion-wizard__visibility" aria-pressed="'.($visible ? 'true' : 'false').'" title="'.$title.'"'
            .' data-cmx-accordion-visibility>'
            // both icons (each with its light and dark variant), the JS only switches which one is shown
            .'<span class="cmx-accordion-wizard__icon" data-cmx-accordion-icon="visible"'.($visible ? '' : ' hidden').'>'.Image::getHtml('visible.svg', $title).'</span>'
            .'<span class="cmx-accordion-wizard__icon" data-cmx-accordion-icon="invisible"'.($visible ? ' hidden' : '').'>'.Image::getHtml('invisible.svg', $title).'</span>'
            .'</button>';
    }

    private function isEmptyEntry(array $entry): bool
    {
        $toggleField = $this->getToggleField();

        if ('' !== $toggleField) {
            unset($entry[$toggleField]);
        }

        foreach ($entry as $value) {
            $value = \is_array($value) ? implode('', array_map(strval(...), array_filter($value, \is_scalar(...)))) : (string) $value;

            if ('' !== trim(strip_tags(StringUtil::decodeEntities($value)))) {
                return false;
            }
        }

        return true;
    }

    private function lang(string $key, string $fallback): string
    {
        return StringUtil::specialchars((string) ($GLOBALS['TL_LANG']['MSC'][$key] ?? $fallback));
    }
}
