<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Loader;

use MaikSchneider\TcaApi\Tca\RecordTypeFields;

/**
 * Boot-time validator derivation from TCA.
 *
 * Runs once at definition-load time inside {@see ApiDefinitionLoader::load()}.
 * The derived result is baked into the cached ApiDefinition via cache.core,
 * sharing the same lifecycle as filter pre-resolution.
 *
 * Uses $GLOBALS['TCA'] directly — it is fully populated before load() is ever
 * called, whereas TcaSchemaFactory compilation may not have occurred yet at
 * that early boot point.
 *
 * Derivation is strictly gap-fill: when a validator of the same type already
 * exists in the raw column config, the TCA-derived one is skipped for that type.
 * The `required` flag is only injected when the key is completely absent from
 * the raw column config (checked via array_key_exists, not truthiness — so an
 * explicit `'required' => false` is honored).
 *
 * Per-column opt-out: set `'tcaValidation' => false` in the raw column config.
 *
 * For columns absent from the raw config (default-mode write resources that
 * declare no `columns` key at all), validators are NOT stub-injected here.
 * Consumers that need TCA-derived constraints for undeclared columns — namely
 * {@see \MaikSchneider\TcaApi\Validation\FieldValidator} and
 * {@see \MaikSchneider\TcaApi\OpenApi\OpenApiSchemasBuilder} — call the public
 * static helpers {@see deriveValidatorsForColumn()} and {@see isTcaColumnRequired()}
 * on-demand. TCA reads are in-memory array lookups so the cost is negligible.
 */
final class TcaValidatorDeriver
{
    public function deriveForConfig(string $table, array $rawConfig): array
    {
        if ($table === '') {
            return $rawConfig;
        }

        $tcaColumns = $GLOBALS['TCA'][$table]['columns'] ?? [];
        if (!\is_array($tcaColumns) || $tcaColumns === []) {
            return $rawConfig;
        }

        foreach ($rawConfig['columns'] ?? [] as $columnName => $columnRaw) {
            if (!\is_array($columnRaw) || !\is_array($tcaColumns[$columnName] ?? null)) {
                continue;
            }
            $rawConfig['columns'][$columnName] = self::deriveColumn($table, $columnName, $columnRaw);
        }

        return $rawConfig;
    }

    /**
     * The declared columns of $rawConfig derived per record type, for each type
     * whose columnsOverrides touch them — the overrides of $columns that
     * {@see \MaikSchneider\TcaApi\Configuration\ApiDefinition::fromArray()}
     * applies to that type's column map.
     *
     * @return array<string, array<string, array<string, mixed>>> raw column configs by record type and column
     */
    public function deriveRecordTypeColumns(string $table, array $rawConfig): array
    {
        $types = $GLOBALS['TCA'][$table]['types'] ?? [];
        if ($table === '' || !\is_array($types)) {
            return [];
        }

        $recordTypeColumns = [];
        foreach ($rawConfig['columns'] ?? [] as $columnName => $columnRaw) {
            if (!\is_array($columnRaw) || !\is_array($GLOBALS['TCA'][$table]['columns'][$columnName] ?? null)) {
                continue;
            }
            // Without a type, a select accepts the items of every type, so a type
            // without overrides of its own may still derive narrower validators.
            $withoutType = self::deriveColumn($table, $columnName, $columnRaw);
            foreach ($types as $recordType => $typeConfig) {
                $forType = self::deriveColumn($table, $columnName, $columnRaw, (string)$recordType);
                if (\is_array($typeConfig['columnsOverrides'][$columnName] ?? null) || $forType !== $withoutType) {
                    $recordTypeColumns[(string)$recordType][$columnName] = $forType;
                }
            }
        }

        return $recordTypeColumns;
    }

    /**
     * Gap-fills one declared column config with the validators and required flag
     * of its TCA column, with $recordType's columnsOverrides applied when given.
     *
     * @return array<string, mixed>
     */
    private static function deriveColumn(string $table, string $column, array $columnRaw, ?string $recordType = null): array
    {
        if (($columnRaw['tcaValidation'] ?? true) === false) {
            return $columnRaw;
        }

        $existingTypes = array_column($columnRaw['validators'] ?? [], 'type');
        foreach (self::deriveValidatorsForColumn($table, $column, $recordType) as $derived) {
            if (!\in_array($derived['type'], $existingTypes, true)) {
                $columnRaw['validators'][] = $derived;
            }
        }

        if (!\array_key_exists('required', $columnRaw) && (RecordTypeFields::columnDefinition($table, $column, $recordType)['config']['required'] ?? false)) {
            $columnRaw['required'] = true;
        }

        return $columnRaw;
    }

    /**
     * Derive validator configs from TCA for a single column. Returns the same
     * shape the boot-time deriver injects into declared columns. Returns an
     * empty list when no constraints apply or the table/column is not in TCA.
     * With $recordType, the type's columnsOverrides apply.
     *
     * @return list<array<string, mixed>>
     */
    public static function deriveValidatorsForColumn(string $table, string $column, ?string $recordType = null): array
    {
        $tcaConfig = RecordTypeFields::columnDefinition($table, $column, $recordType)['config'] ?? null;
        if (!\is_array($tcaConfig)) {
            return [];
        }

        $validators = self::deriveValidatorsForType((string)($tcaConfig['type'] ?? ''), $tcaConfig);

        if (($tcaConfig['type'] ?? '') === 'select') {
            $configs = [$tcaConfig];
            // A record of any type may be written, so accept what any type allows.
            if ($recordType === null) {
                foreach (array_keys(\is_array($GLOBALS['TCA'][$table]['types'] ?? null) ? $GLOBALS['TCA'][$table]['types'] : []) as $type) {
                    $configs[] = RecordTypeFields::columnDefinition($table, $column, (string)$type)['config'] ?? [];
                }
            }
            $selectItems = self::deriveSelectItems($configs);
            if ($selectItems !== null) {
                $validators[] = $selectItems;
            }
        }

        return $validators;
    }

    /**
     * Returns true when the TCA column declares the v13+ required flag.
     * The flag lives inside the column's `config` array, sibling to `type`/`max`.
     * With $recordType, the type's columnsOverrides apply.
     */
    public static function isTcaColumnRequired(string $table, string $column, ?string $recordType = null): bool
    {
        return (RecordTypeFields::columnDefinition($table, $column, $recordType)['config']['required'] ?? false) === true;
    }

    /**
     * @param array<string, mixed> $tcaConfig The inner TCA 'config' array for the column
     * @return list<array<string, mixed>>
     */
    private static function deriveValidatorsForType(string $tcaType, array $tcaConfig): array
    {
        $validators = [];

        switch ($tcaType) {
            case 'input':
            case 'text':
                if (isset($tcaConfig['max']) && (int)$tcaConfig['max'] > 0) {
                    $validators[] = ['type' => 'maxLength', 'max' => (int)$tcaConfig['max']];
                }
                break;

            case 'number':
                $range = $tcaConfig['range'] ?? [];
                if (\is_array($range)) {
                    $isDecimal = ($tcaConfig['format'] ?? '') === 'decimal';
                    if (\array_key_exists('lower', $range)) {
                        $bound = $isDecimal ? (float)$range['lower'] : (int)$range['lower'];
                        $validators[] = ['type' => 'minValue', 'min' => $bound];
                    }
                    if (\array_key_exists('upper', $range)) {
                        $bound = $isDecimal ? (float)$range['upper'] : (int)$range['upper'];
                        $validators[] = ['type' => 'maxValue', 'max' => $bound];
                    }
                }
                break;

            case 'group':
            case 'inline':
            case 'file':
            case 'category':
                if (isset($tcaConfig['maxitems'])) {
                    $validators[] = ['type' => 'maxItems', 'max' => (int)$tcaConfig['maxitems']];
                }
                if (isset($tcaConfig['minitems']) && (int)$tcaConfig['minitems'] > 0) {
                    $validators[] = ['type' => 'minItems', 'min' => (int)$tcaConfig['minitems']];
                }
                break;
        }

        return $validators;
    }

    /**
     * The values a select accepts: its static items, and on a foreign_table select
     * any uid of that table. Items added at runtime (itemsProcFunc, itemsProcessors,
     * fileFolderConfig) can't be known here, and allowNonIdValues accepts any value,
     * so such columns get no check.
     *
     * @param list<mixed> $tcaConfigs the column's config, and those of the record types it may be written as
     * @return array<string, mixed>|null
     */
    private static function deriveSelectItems(array $tcaConfigs): ?array
    {
        $values = [];
        foreach ($tcaConfigs as $tcaConfig) {
            if (!\is_array($tcaConfig)
                || ($tcaConfig['itemsProcFunc'] ?? '') !== ''
                || ($tcaConfig['itemsProcessors'] ?? []) !== []
                || ($tcaConfig['fileFolderConfig']['folder'] ?? '') !== ''
                || ($tcaConfig['allowNonIdValues'] ?? false)
            ) {
                return null;
            }
            foreach (\is_array($tcaConfig['items'] ?? null) ? $tcaConfig['items'] : [] as $item) {
                $value = \is_array($item) ? ($item['value'] ?? null) : null;
                if ((\is_int($value) || \is_string($value)) && $value !== '--div--' && !\in_array((string)$value, $values, true)) {
                    $values[] = (string)$value;
                }
            }
        }

        $foreignTable = $tcaConfigs[0]['foreign_table'] ?? '';
        if (!\is_string($foreignTable) || $foreignTable === '') {
            if ($values === []) {
                return null;
            }

            return ['type' => 'selectItems', 'values' => $values];
        }

        return ['type' => 'selectItems', 'values' => $values, 'foreignTable' => $foreignTable];
    }
}
