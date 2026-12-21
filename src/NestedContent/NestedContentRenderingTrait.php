<?php

declare(strict_types=1);

namespace Kiwi\Contao\CmxBundle\NestedContent;

use Contao\CoreBundle\Fragment\Reference\ContentElementReference;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\DC_Table;
use Contao\Image;
use Contao\StringUtil;

/**
 * Darstellung der Kindelemente für die Elementlisten-Listener von Contao 5.7 (Label als Array) und
 * Contao 6 (RecordLabel). Die Klassen liefern die Abhängigkeiten und lesen das Label eines Kindelements aus.
 */
trait NestedContentRenderingTrait
{
    /**
     * Verschachtelungstiefe der gerade gerenderten Kindelemente, gezählt ab der angezeigten Liste
     * (1 = Kind einer Gruppe der Liste, 2 = Kind einer Gruppe darin, …)
     */
    private int $depth = 0;

    /**
     * Typ, Vorschau und Status eines Kindelements
     *
     * @return array{0: string, 1: string, 2: string}
     */
    abstract private function getChildLabelParts(array $row, DC_Table $dc): array;

    /**
     * Liste der Kindelemente, oder null, wenn das Element keine Kindelemente haben kann oder hat
     */
    private function renderNestedChildren(array $row, DC_Table $dc): string|null
    {
        // nur in der Raster-Ansicht (Artikel, News, …), nicht in der Theme-Liste
        if ('tl_theme' === $dc->parentTable || !$this->supportsNesting((string) ($row['type'] ?? ''))) {
            return null;
        }

        $children = $this->connection->fetchAllAssociative(
            "SELECT * FROM tl_content WHERE ptable='tl_content' AND pid=? ORDER BY sorting",
            [(int) $row['id']],
        );

        if ([] === $children) {
            return null;
        }

        ++$this->depth;

        try {
            return $this->renderChildren($children, (int) $row['id'], $dc);
        } finally {
            --$this->depth;
        }
    }

    private function supportsNesting(string $type): bool
    {
        return '' !== $type && $this->compositor->supportsNesting(ContentElementReference::TAG_NAME.'.'.$type);
    }

    /**
     * @param list<array<string, mixed>> $children
     */
    private function renderChildren(array $children, int $parentId, DC_Table $dc): string
    {
        // Kindelement-Ansicht der Gruppe: dort ist die Gruppe der Elternteil, „an erster Stelle
        // einfügen“ (mode=2) landet also in der Gruppe und nicht im Artikel
        $sortUrl = $this->urlGenerator->generate('contao_backend', [
            'do' => $this->requestStack->getCurrentRequest()?->query->get('do', 'article'),
            'table' => 'tl_content',
            'ptable' => 'tl_content',
            'id' => $parentId,
        ]);

        // In der Mehrfachauswahl zeigt Contao statt der Operationen Checkboxen, die Kindelemente bekommen
        // auch eine. Die Formulare der Operationen (Kopieren, Löschen, …) lägen sonst im Auswahlformular,
        // und das erste </form> würde es vor seinen Buttons beenden. Ohne tl_tree_checkbox und Contaos
        // check-all-Attribute: „Alle auswählen“ und die Bereichsauswahl der Liste nehmen nur die direkten
        // Elemente; Klick und Bereichsauswahl innerhalb einer Gruppe übernimmt nestedContent.js.
        $isSelectMode = 'select' === $this->requestStack->getCurrentRequest()?->query->get('act');

        $html = '<div class="nested-records" data-nested-sortable data-pid="'.$parentId.'" data-sort-url="'.StringUtil::specialchars($sortUrl).'">';

        foreach ($children as $child) {
            [$label, $preview, $state] = $this->getChildLabelParts($child, $dc);
            $id = (int) $child['id'];
            $operations = $isSelectMode
                ? '<input type="checkbox" name="IDS[]" id="ids_'.$id.'" class="nested-records__checkbox" value="'.$id.'">'
                : $this->markActionLinks((string) $this->operationsBuilder->initializeWithButtons('tl_content', $child, $dc));
            $canSort = $this->security->isGranted(ContaoCorePermissions::DC_PREFIX.'tl_content', new UpdateAction('tl_content', $child));

            // eigener Griff (nicht .drag-handle, sonst würde die Sortierung des Artikels die Gruppe greifen)
            $handle = $canSort
                ? '<button type="button" class="nested-records__handle" title="'.StringUtil::specialchars($this->labels->trans('DCA.cut.1', [$id], 'contao_default')).'">'.Image::getHtml('drag.svg').'</button>'
                : '';

            $html .= '<div class="tl_content nested-records__record'.($child['invisible'] ?? false ? ' nested-records__record--invisible' : '').'" data-id="'.$id.'">'
                .'<div class="inside hover-div" data-controller="contao--deeplink contao--operations-menu"'
                .' data-action="contextmenu->contao--operations-menu#open:stop"'
                .' data-contao--operations-menu-record-id-value="'.$id.'"'
                .' data-contao--operations-menu-record-table-value="tl_content"'
                .' data-contao--operations-menu-primary-only-value="false">'
                .'<div class="tl_content_right" data-turbo="true">'.$operations.'</div>'
                .'<div class="cte_type '.StringUtil::specialchars((string) $state).($canSort ? ' draggable' : '').'">'.$handle.'<div>'.$label.'</div></div>'
                .('' !== trim((string) $preview) ? '<div class="cte_content" data-contao--limit-height-target="node"><div class="cte_preview" style="contain:paint">'.$preview.'</div></div>' : '')
                .'</div></div>';
        }

        return $html.'</div>';
    }

    /**
     * Aktions-Links (Bearbeiten, Toggle, …) und -Formulare (Kopieren, Verschieben, Löschen: POST)
     * mit nested=<Tiefe> versehen: „Zurück“ und die Weiterleitung nach der Aktion überspringen so
     * viele Gruppen-Ebenen und führen wieder in diese Übersicht (NestedBackUrlAnalyzer).
     */
    private function markActionLinks(string $html): string
    {
        return (string) preg_replace_callback(
            '/(href|action)="([^"]*[?&;]act=[^"]*)"/',
            fn (array $m): string => $m[1].'="'.$m[2].'&amp;'.NestedBackUrlAnalyzer::QUERY_PARAMETER.'='.$this->depth.'"',
            $html,
        );
    }
}
