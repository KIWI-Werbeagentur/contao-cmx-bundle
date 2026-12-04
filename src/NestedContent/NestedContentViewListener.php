<?php

declare(strict_types=1);

namespace Kiwi\Contao\CmxBundle\NestedContent;

use Contao\CoreBundle\DataContainer\DataContainerOperationsBuilder;
use Contao\CoreBundle\EventListener\DataContainer\ContentElementViewListener;
use Contao\CoreBundle\Fragment\FragmentCompositor;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DC_Table;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Elementliste im Backend (Ansicht als Raster): Bei Elementen, die Kindelemente haben können, steht
 * statt der Frontend-Vorschau eine Liste der Kindelemente – jedes mit Typ, eigener Bedienleiste
 * (dieselben Operationen wie in der Liste, mit Rechteprüfung) und eigener Vorschau. Verschachtelte
 * Gruppen werden rekursiv genauso dargestellt.
 * Die Reihenfolge lässt sich per Drag & Drop am Griff ändern (assets/scripts/nestedContent.js): gespeichert
 * wird über die Kindelement-Ansicht der Gruppe (ptable=tl_content), damit die Elemente in der Gruppe bleiben.
 */
class NestedContentViewListener extends ContentElementViewListener
{
    use NestedContentRenderingTrait;

    private readonly TranslatorInterface $labels;

    public function __construct(
        ContaoFramework $framework,
        TranslatorInterface $translator,
        private readonly Connection $connection,
        private readonly FragmentCompositor $compositor,
        private readonly DataContainerOperationsBuilder $operationsBuilder,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
        parent::__construct($framework, $translator);

        $this->labels = $translator;
    }

    public function generateLabel(array $row, string $label, DC_Table $dc): array|string
    {
        $result = parent::generateLabel($row, $label, $dc);

        // nur die Raster-Ansicht liefert ein Array mit Vorschau
        if (!\is_array($result)) {
            return $result;
        }

        $children = $this->renderNestedChildren($row, $dc);

        if (null !== $children) {
            $result[1] = $children;
        }

        return $result;
    }

    private function getChildLabelParts(array $row, DC_Table $dc): array
    {
        return (array) $this->generateLabel($row, '', $dc) + ['', '', ''];
    }
}
