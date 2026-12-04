<?php

declare(strict_types=1);

namespace Kiwi\Contao\CmxBundle\NestedContent;

use Contao\CoreBundle\DataContainer\DataContainerOperationsBuilder;
use Contao\CoreBundle\DataContainer\RecordLabel;
use Contao\CoreBundle\EventListener\DataContainer\ContentElementViewListener;
use Contao\CoreBundle\Fragment\FragmentCompositor;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DC_Table;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Wie NestedContentViewListener, für Contao 6: Der Core-Listener braucht dort Twig und liefert ein
 * RecordLabel statt eines Arrays. Wird nur geladen, wenn es RecordLabel gibt (siehe ContaoManager\Plugin).
 */
class RecordLabelNestedContentViewListener extends ContentElementViewListener
{
    use NestedContentRenderingTrait;

    private readonly TranslatorInterface $labels;

    public function __construct(
        ContaoFramework $framework,
        TranslatorInterface $translator,
        Environment $twig,
        private readonly Connection $connection,
        private readonly FragmentCompositor $compositor,
        private readonly DataContainerOperationsBuilder $operationsBuilder,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
        parent::__construct($framework, $translator, $twig);

        $this->labels = $translator;
    }

    public function generateLabel(array $row, string $label, DC_Table $dc): RecordLabel
    {
        $result = parent::generateLabel($row, $label, $dc);

        // nur die Raster-Ansicht liefert eine Vorschau
        if (null === $result->htmlPreview) {
            return $result;
        }

        $children = $this->renderNestedChildren($row, $dc);

        if (null !== $children) {
            $result->htmlPreview = $children;
        }

        return $result;
    }

    private function getChildLabelParts(array $row, DC_Table $dc): array
    {
        $label = $this->generateLabel($row, '', $dc);

        return [
            $label->htmlLabel ?? StringUtil::specialchars($label->label),
            $label->htmlPreview ?? '',
            $label->state ?? '',
        ];
    }
}
