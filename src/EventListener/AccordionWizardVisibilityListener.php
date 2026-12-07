<?php

declare(strict_types=1);

namespace Kiwi\Contao\CmxBundle\EventListener;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\CoreBundle\Exception\ResponseException;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\DataContainer;
use Contao\DC_Table;
use Contao\StringUtil;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accordion wizard: saves the visibility of one entry right away (eye button, "toggleField").
 *
 * Back end Ajax request to the edit view of the record (POST, with REQUEST_TOKEN):
 * action=cmxAccordionVisibility, field, index (position of the entry in the saved value),
 * value ('1' or '') and check (saved value of the toggler field of that entry, to make sure the
 * entry is still the same). Answers 409 if the entry changed; the widget then keeps the change
 * in the form, so it is saved together with the record.
 */
#[AsHook('executePostActions')]
class AccordionWizardVisibilityListener
{
    public const ACTION = 'cmxAccordionVisibility';

    public function __construct(
        private readonly Connection $connection,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function __invoke(string $action, DataContainer $dc): void
    {
        if (self::ACTION !== $action) {
            return;
        }

        // raw values (Input::post() would encode special characters and break the check)
        $post = $this->requestStack->getCurrentRequest()?->request;
        $table = (string) $dc->table;
        $id = (int) $dc->id;
        $field = (string) $post?->get('field');
        $config = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? null;
        $toggleField = (string) ($config['eval']['toggleField'] ?? '');

        if (!$dc instanceof DC_Table || !$id || 'accordionWizard' !== ($config['inputType'] ?? null) || '' === $toggleField || !preg_match('/^\w+$/', $field)) {
            $this->respond(['error' => 'invalid request'], Response::HTTP_BAD_REQUEST);
        }

        $record = $this->connection->fetchAssociative('SELECT * FROM '.$this->connection->quoteIdentifier($table).' WHERE id = ?', [$id]);

        if (false === $record) {
            $this->respond(['error' => 'not found'], Response::HTTP_NOT_FOUND);
        }

        // the same entries and positions as rendered by the widget
        $entries = array_values(array_filter(StringUtil::deserialize($record[$field] ?? null, true), \is_array(...)));
        $index = (int) $post?->get('index');

        if (!isset($entries[$index]) || !$this->isSameEntry($entries[$index], $config, (string) $post?->get('check'))) {
            $this->respond(['error' => 'entry changed'], Response::HTTP_CONFLICT);
        }

        $entries[$index][$toggleField] = '' === (string) $post?->get('value') ? '' : '1';
        $value = serialize($entries);

        if (
            !$this->security->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, $table.'::'.$field)
            || !$this->security->isGranted(ContaoCorePermissions::DC_PREFIX.$table, new UpdateAction($table, $record, [$field => $value]))
        ) {
            $this->respond(['error' => 'access denied'], Response::HTTP_FORBIDDEN);
        }

        $versions = new Versions($table, $id);
        $versions->initialize();

        $set = [$field => $value];

        if (isset($record['tstamp'])) {
            $set['tstamp'] = time();
        }

        $this->connection->update($table, $set, ['id' => $id]);
        $versions->create();

        $this->respond(['visible' => '1' === $entries[$index][$toggleField]]);
    }

    /**
     * The entry is still the one the editor sees: same value in the toggler field
     */
    private function isSameEntry(array $entry, array $config, string $check): bool
    {
        $fields = array_filter((array) ($config['eval']['accordionFields'] ?? []), \is_array(...));
        $toggler = (string) ($config['eval']['togglerField'] ?? '');
        $toggler = isset($fields[$toggler]) ? $toggler : (string) array_key_first($fields);

        $value = $entry[$toggler] ?? '';
        $value = \is_array($value) ? implode(',', array_filter($value, \is_scalar(...))) : (string) $value;

        return $value === $check;
    }

    private function respond(array $data, int $status = Response::HTTP_OK): never
    {
        throw new ResponseException(new JsonResponse($data, $status));
    }
}
