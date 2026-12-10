<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Write;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Loader\TcaValidatorDeriver;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * Select values on write must be one of the column's TCA items, or for a
 * foreign_table select the uid of an existing record.
 *
 * Fixture table tx_testselectvalues_item (extension test_select_values):
 *   uid=1 → type a, uid=2 → type b (type b adds the mode item "three")
 * Colors: 1=Red, 2=Blue
 */
final class SelectValueValidationTest extends ApiFunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_select_values',
    ];

    private const SECURITY = [
        'list'   => AccessRole::PUBLIC,
        'show'   => AccessRole::PUBLIC,
        'create' => AccessRole::FE_USER,
        'update' => AccessRole::FE_USER,
        'delete' => AccessRole::FE_USER,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/colors.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/SelectValues/select_values.csv');

        $this->registerResource('select-items', self::config('select-items', 'SelectItem', ['a', 'b']));
    }

    private static function config(string $resourceName, string $resourceType, ?array $recordTypes = null): array
    {
        $general = [
            'table'        => 'tx_testselectvalues_item',
            'resourceName' => $resourceName,
            'resourceType' => $resourceType,
            'operations'   => ['list', 'show', 'create', 'update', 'delete'],
            'storagePid'   => 1,
        ];
        if ($recordTypes !== null) {
            $general['recordTypes'] = $recordTypes;
        }

        return ['general' => $general, 'security' => self::SECURITY];
    }

    private function create(array $data, string $resource = 'select-items'): ResponseInterface
    {
        return $this->executeApiWriteRequestAs('POST', '/_api/' . $resource, 1, $data);
    }

    /**
     * Registers a resource with declared columns the way the loader does, with
     * TCA-derived validators gap-filled per record type. Columns with groups make
     * it an explicit-mode resource.
     */
    private function registerDeclared(string $resourceName, string $resourceType, array $columns, array $recordTypes = ['a', 'b']): void
    {
        $config = self::config($resourceName, $resourceType, $recordTypes);
        $config['columns'] = $columns;
        $deriver = new TcaValidatorDeriver();
        $this->getApiRegistry()->register($resourceName, ApiDefinition::fromArray(
            $deriver->deriveForConfig('tx_testselectvalues_item', $config),
            [],
            $deriver->deriveRecordTypeColumns('tx_testselectvalues_item', $config),
        ));
    }

    /**
     * @return list<array{0: string, 1: string}> [propertyPath, code] pairs
     */
    private function violations(ResponseInterface $response): array
    {
        self::assertSame(422, $response->getStatusCode(), (string)$response->getBody());

        return array_map(
            static fn (array $violation): array => [(string)$violation['propertyPath'], (string)$violation['code']],
            array_values($this->decodeResponseBody($response)['violations']),
        );
    }

    private function storedRow(ResponseInterface $response): array
    {
        self::assertSame(201, $response->getStatusCode(), (string)$response->getBody());

        return $this->row((int)$this->decodeResponseBody($response)['uid']);
    }

    private function row(int $uid): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable('tx_testselectvalues_item')
            ->select(['*'], 'tx_testselectvalues_item', ['uid' => $uid])->fetchAssociative();
        self::assertIsArray($row);

        return $row;
    }

    // ── Static items ──────────────────────────────────────────────────────────

    #[Test]
    public function staticValueOutsideTheItemsReturns422(): void
    {
        self::assertSame(
            [['mode', 'INVALID_VALUE'], ['level', 'INVALID_VALUE']],
            $this->violations($this->create(['item_type' => 'a', 'mode' => 'bogus', 'level' => 3])),
        );
    }

    #[Test]
    public function valuesOfTheItemsAreStored(): void
    {
        $row = $this->storedRow($this->create([
            'item_type' => 'a',
            'mode'      => 'two',
            'level'     => '2',
            'flags'     => ['x', 'z'],
            'color'     => 2,
            'colors'    => [1, '/_api/colors/2'],
            'dynamic'   => 'added-by-items-proc-func',
        ]));

        self::assertSame(
            ['two', 2, 'x,z', 2, 'added-by-items-proc-func'],
            [$row['mode'], (int)$row['level'], $row['flags'], (int)$row['color'], $row['dynamic']],
        );
    }

    #[Test]
    public function emptyValuesStayAllowed(): void
    {
        $row = $this->storedRow($this->create([
            'item_type' => 'a',
            'mode'      => '',
            'flags'     => [],
            'color'     => 0,
            'colors'    => [],
        ]));

        self::assertSame(['', '', 0], [$row['mode'], $row['flags'], (int)$row['color']]);
    }

    #[Test]
    public function everyItemOfAMultiValueSelectIsChecked(): void
    {
        self::assertSame([['flags', 'INVALID_VALUE']], $this->violations($this->create(['item_type' => 'a', 'flags' => ['x', 'bogus']])));
        self::assertSame([['flags', 'INVALID_VALUE']], $this->violations($this->create(['item_type' => 'a', 'flags' => 'x,bogus'])));
    }

    #[Test]
    public function itemsOfTheRecordTypeApply(): void
    {
        self::assertSame('three', $this->storedRow($this->create(['item_type' => 'b', 'mode' => 'three']))['mode']);
        self::assertSame([['mode', 'INVALID_VALUE']], $this->violations($this->create(['item_type' => 'a', 'mode' => 'three'])));
    }

    #[Test]
    public function updatesCheckTheItemsOfTheRecordsType(): void
    {
        self::assertSame(
            [['mode', 'INVALID_VALUE']],
            $this->violations($this->executeApiWriteRequestAs('PATCH', '/_api/select-items/1', 1, ['mode' => 'three'])),
        );
        self::assertSame(
            [['mode', 'INVALID_VALUE']],
            $this->violations($this->executeApiWriteRequestAs('PATCH', '/_api/select-items/2', 1, ['mode' => 'four'])),
        );
        self::assertSame(200, $this->executeApiWriteRequestAs('PATCH', '/_api/select-items/2', 1, ['mode' => 'three'])->getStatusCode());
    }

    #[Test]
    public function typeFieldKeepsTheRecordTypeCheck(): void
    {
        self::assertSame([['item_type', 'INVALID_RECORD_TYPE']], $this->violations($this->create(['item_type' => 'zzz'])));
    }

    #[Test]
    public function typeFieldOfAResourceWithoutRecordTypesIsCheckedAgainstItsItems(): void
    {
        $this->registerResource('select-items-any', self::config('select-items-any', 'SelectItemAny'));

        self::assertSame([['item_type', 'INVALID_VALUE']], $this->violations($this->create(['item_type' => 'zzz'], 'select-items-any')));
    }

    #[Test]
    public function withoutRecordTypesTheItemsOfAnyTypeApply(): void
    {
        $this->registerResource('select-items-any', self::config('select-items-any', 'SelectItemAny'));

        self::assertSame('three', $this->storedRow($this->create(['item_type' => 'a', 'mode' => 'three'], 'select-items-any'))['mode']);
        self::assertSame([['mode', 'INVALID_VALUE']], $this->violations($this->create(['item_type' => 'a', 'mode' => 'four'], 'select-items-any')));
    }

    #[Test]
    public function declaredColumnsCheckTheItemsOfTheRecordsType(): void
    {
        $this->registerDeclared('declared-default', 'DeclaredDefault', ['mode' => []]);

        self::assertSame('three', $this->storedRow($this->create(['item_type' => 'b', 'mode' => 'three'], 'declared-default'))['mode']);
        self::assertSame([['mode', 'INVALID_VALUE']], $this->violations($this->create(['item_type' => 'a', 'mode' => 'three'], 'declared-default')));
    }

    #[Test]
    public function explicitColumnsAcceptTheItemsOfAnyType(): void
    {
        // Explicit writes share one column map for records of every type.
        $this->registerDeclared('declared-explicit', 'DeclaredExplicit', [
            'item_type' => ['groups' => ['show', 'create', 'update']],
            'mode'      => ['groups' => ['show', 'create', 'update']],
        ]);

        self::assertSame('three', $this->storedRow($this->create(['item_type' => 'a', 'mode' => 'three'], 'declared-explicit'))['mode']);
        self::assertSame([['mode', 'INVALID_VALUE']], $this->violations($this->create(['item_type' => 'a', 'mode' => 'four'], 'declared-explicit')));
    }

    #[Test]
    public function tcaValidationFalseSkipsTheCheck(): void
    {
        $this->registerDeclared('unchecked', 'Unchecked', ['mode' => ['tcaValidation' => false]]);

        self::assertSame('bogus', $this->storedRow($this->create(['item_type' => 'a', 'mode' => 'bogus'], 'unchecked'))['mode']);
    }

    // ── OpenAPI ───────────────────────────────────────────────────────────────

    #[Test]
    public function writeSchemaListsTheItemsOfSingleValueSelects(): void
    {
        $properties = $this->decodeResponseBody($this->executeApiRequest('/_api/openapi.json'))['components']['schemas']['SelectItemWrite']['properties'];

        self::assertSame(['a', 'b'], $properties['item_type']['enum']);
        self::assertSame(['', 'one', 'two', 'three'], $properties['mode']['enum']);
        self::assertSame(['1', '2', ''], $properties['level']['enum']);
        foreach (['flags', 'color', 'colors', 'parent_item', 'dynamic'] as $column) {
            self::assertArrayNotHasKey('enum', $properties[$column], $column);
        }
    }

    #[Test]
    public function writeSchemaEnumFollowsTheDeclaredType(): void
    {
        $this->registerDeclared('typed', 'Typed', [
            'level' => ['type' => 'integer'],
            'mode'  => ['type' => 'integer'],
        ]);
        $this->registerDeclared('typed-other', 'TypedOther', [
            'level' => ['type' => 'number'],
            'mode'  => ['type' => 'boolean'],
        ]);
        $schemas = $this->decodeResponseBody($this->executeApiRequest('/_api/openapi.json'))['components']['schemas'];

        self::assertSame([1, 2], $schemas['TypedWrite']['properties']['level']['enum']);
        self::assertArrayNotHasKey('enum', $schemas['TypedWrite']['properties']['mode']);
        self::assertArrayNotHasKey('enum', $schemas['TypedOtherWrite']['properties']['level']);
        self::assertArrayNotHasKey('enum', $schemas['TypedOtherWrite']['properties']['mode']);
    }

    // ── foreign_table ─────────────────────────────────────────────────────────

    #[Test]
    public function uidOfAMissingForeignRecordReturns422(): void
    {
        self::assertSame(
            [['color', 'INVALID_VALUE'], ['colors', 'INVALID_VALUE']],
            $this->violations($this->create(['item_type' => 'a', 'color' => 999, 'colors' => [1, 998]])),
        );
        self::assertSame(
            [['color', 'INVALID_VALUE']],
            $this->violations($this->create(['item_type' => 'a', 'color' => '/_api/colors/999'])),
        );
    }

    #[Test]
    public function uidOfAHiddenForeignRecordIsAccepted(): void
    {
        $this->getConnectionPool()->getConnectionForTable('tx_myext_domain_model_color')
            ->insert('tx_myext_domain_model_color', ['uid' => 3, 'pid' => 1, 'name' => 'Hidden', 'hidden' => 1]);

        self::assertSame(3, (int)$this->storedRow($this->create(['item_type' => 'a', 'color' => 3]))['color']);
    }

    #[Test]
    public function uidOfAMissingForeignRecordOnAnExplicitResourceReturns422(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles.csv');

        self::assertSame(
            [['color_id', 'INVALID_VALUE']],
            $this->violations($this->executeApiWriteRequestAs('POST', '/_api/articles', 1, ['title' => 'Probe', 'color_id' => 999])),
        );
    }

    // ── Nested writes ─────────────────────────────────────────────────────────

    #[Test]
    public function nestedRecordsAreChecked(): void
    {
        self::assertSame(
            [['parent_item.mode', 'INVALID_VALUE'], ['parent_item.color', 'INVALID_VALUE']],
            $this->violations($this->create([
                'item_type'   => 'a',
                'parent_item' => ['item_type' => 'a', 'mode' => 'bogus', 'color' => 999],
            ])),
        );
    }

    #[Test]
    public function nestedRecordWithValidValuesIsCreated(): void
    {
        $row = $this->storedRow($this->create([
            'item_type'   => 'a',
            'parent_item' => ['item_type' => 'b', 'mode' => 'three', 'color' => 1],
        ]));

        $parent = $this->row((int)$row['parent_item']);
        self::assertSame(['three', 1], [$parent['mode'], (int)$parent['color']]);
    }
}
