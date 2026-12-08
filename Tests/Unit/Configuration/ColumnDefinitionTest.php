<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Unit\Configuration;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Tests\Unit\Validation\Fixtures\RecordingValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ColumnDefinitionTest extends TestCase
{
    #[Test]
    public function validMinimalConfigCreatesDefinition(): void
    {
        $def = ColumnDefinition::fromArray([]);
        self::assertNull($def->groups);
        self::assertNull($def->type);
        self::assertFalse($def->required);
        self::assertNull($def->embed);
        self::assertNull($def->processor);
        self::assertNull($def->callback);
        self::assertSame([], $def->validators);
    }

    #[Test]
    public function validFullConfigCreatesDefinition(): void
    {
        $def = ColumnDefinition::fromArray([
            'groups' => ['list', 'show'],
            'type' => 'string',
            'required' => true,
            'embed' => true,
            'processor' => 'App\\MyProcessor',
            'resourceName' => 'colors',
            'resourceType' => 'Color',
            'validators' => [['type' => 'maxLength', 'max' => 100]],
            'column' => 'real_column',
            'callback' => ['App\\MyClass', 'myMethod'],
        ]);

        self::assertSame(['list', 'show'], $def->groups);
        self::assertSame('string', $def->type);
        self::assertTrue($def->required);
        self::assertTrue($def->embed);
        self::assertSame('App\\MyProcessor', $def->processor);
        self::assertSame('colors', $def->resourceName);
        self::assertSame('Color', $def->resourceType);
        self::assertCount(1, $def->validators);
        self::assertSame('real_column', $def->column);
        self::assertSame(['App\\MyClass', 'myMethod'], $def->callback);
    }

    #[Test]
    public function embedAsDepthArrayIsAccepted(): void
    {
        $def = ColumnDefinition::fromArray(['embed' => ['depth' => 3]]);
        self::assertSame(['depth' => 3], $def->embed);
        self::assertSame(3, $def->embedDepth());
    }

    #[Test]
    public function embedColumnsWithoutDepthEmbedOneLevel(): void
    {
        $def = ColumnDefinition::fromArray(['embed' => ['columns' => ['title', 'parent']]]);
        self::assertSame(1, $def->embedDepth());
        self::assertSame(['title', 'parent'], $def->embedColumns());
    }

    #[Test]
    public function embedColumnsComposeWithDepth(): void
    {
        $def = ColumnDefinition::fromArray(['embed' => ['depth' => 2, 'columns' => ['title']]]);
        self::assertSame(2, $def->embedDepth());
        self::assertSame(['title'], $def->embedColumns());
    }

    #[Test]
    public function embedWithoutColumnsKeepsEveryColumn(): void
    {
        self::assertSame([], ColumnDefinition::fromArray(['embed' => true])->embedColumns());
        self::assertSame([], ColumnDefinition::fromArray(['embed' => ['depth' => 2]])->embedColumns());
        self::assertSame([], ColumnDefinition::fromArray([])->embedColumns());
    }

    #[Test]
    public function embedAsFalseIsAccepted(): void
    {
        $def = ColumnDefinition::fromArray(['embed' => false]);
        self::assertFalse($def->embed);
        self::assertSame(0, $def->embedDepth());
    }

    #[Test]
    public function groupsWithEmptyArrayTriggersExplicitMode(): void
    {
        $def = ColumnDefinition::fromArray(['groups' => []]);
        self::assertTrue($def->hasGroups());
        self::assertSame([], $def->groups);
    }

    #[Test]
    #[DataProvider('validNestedWriteProvider')]
    public function validNestedWriteConfigIsAccepted(mixed $nestedWrite): void
    {
        $definition = ColumnDefinition::fromArray(['nestedWrite' => $nestedWrite]);

        self::assertSame($nestedWrite, $definition->nestedWrite);
    }

    public static function validNestedWriteProvider(): \Generator
    {
        yield 'access role' => [AccessRole::FE_USER];
        yield 'frontend group tuple' => [[AccessRole::FE_GROUP, [1, 2]]];
        yield 'callable tuple' => [['App\\AccessPolicy', 'canCreate']];
        yield 'api key with scopes' => [[AccessRole::API_KEY, ['articles:write']]];
        yield 'api key without scopes' => [[AccessRole::API_KEY]];
    }

    // ── Invalid inputs ──────────────────────────────────────────────────

    #[Test]
    public function invalidGroupsValueThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('groups');
        ColumnDefinition::fromArray(['groups' => 'list']);
    }

    #[Test]
    public function invalidGroupEntryThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid operation');
        ColumnDefinition::fromArray(['groups' => ['list', 'bogus']]);
    }

    #[Test]
    #[DataProvider('invalidTypeProvider')]
    public function invalidTypeThrows(mixed $type): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('type');
        ColumnDefinition::fromArray(['type' => $type]);
    }

    public static function invalidTypeProvider(): \Generator
    {
        yield 'non-string' => [123];
        yield 'unknown type' => ['blob'];
    }

    #[Test]
    public function invalidRequiredThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('required');
        ColumnDefinition::fromArray(['required' => 'yes']);
    }

    #[Test]
    #[DataProvider('invalidNestedWriteProvider')]
    public function invalidNestedWriteThrows(mixed $nestedWrite): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Column config "nestedWrite"');
        ColumnDefinition::fromArray(['nestedWrite' => $nestedWrite]);
    }

    public static function invalidNestedWriteProvider(): \Generator
    {
        yield 'scalar' => ['FE_USER'];
        yield 'empty tuple' => [[]];
        yield 'api key with scope string' => [[AccessRole::API_KEY, 'articles:write']];
        yield 'api key with invalid scope' => [[AccessRole::API_KEY, ['articles:delete']]];
        yield 'owner tuple' => [[AccessRole::OWNER, []]];
        yield 'backend admin tuple' => [[AccessRole::BE_ADMIN, [7]]];
    }

    #[Test]
    #[DataProvider('invalidEmbedProvider')]
    public function invalidEmbedThrows(mixed $embed): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('embed');
        ColumnDefinition::fromArray(['embed' => $embed]);
    }

    public static function invalidEmbedProvider(): \Generator
    {
        yield 'string' => ['deep'];
        yield 'integer' => [2];
        yield 'array without depth' => [['foo' => 'bar']];
        yield 'non-integer depth' => [['depth' => '2']];
        yield 'empty columns' => [['columns' => []]];
        yield 'columns as string' => [['columns' => 'title']];
        yield 'columns as map' => [['columns' => ['title' => true]]];
        yield 'non-string column' => [['columns' => ['title', 3]]];
        yield 'empty column name' => [['columns' => ['']]];
        yield 'null columns' => [['depth' => 1, 'columns' => null]];
        yield 'null depth' => [['depth' => null, 'columns' => ['title']]];
    }

    #[Test]
    public function invalidProcessorThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('processor');
        ColumnDefinition::fromArray(['processor' => 42]);
    }

    #[Test]
    #[DataProvider('invalidCallbackProvider')]
    public function invalidCallbackThrows(mixed $callback): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('callback');
        ColumnDefinition::fromArray(['callback' => $callback]);
    }

    public static function invalidCallbackProvider(): \Generator
    {
        yield 'string' => ['myFunction'];
        yield 'single-element array' => [['App\\MyClass']];
        yield 'three-element array' => [['App\\MyClass', 'method', 'extra']];
        yield 'non-string class' => [[123, 'method']];
        yield 'non-string method' => [['App\\MyClass', 42]];
    }

    #[Test]
    public function emptyValidatorTypeThrowsNonEmptyStringMessage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a non-empty string');
        ColumnDefinition::fromArray(['validators' => [['type' => '']]]);
    }

    #[Test]
    public function invalidValidatorsNotArrayThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('validators');
        ColumnDefinition::fromArray(['validators' => 'maxLength']);
    }

    #[Test]
    public function invalidValidatorEntryNotArrayThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('validators[0]');
        ColumnDefinition::fromArray(['validators' => ['maxLength']]);
    }

    #[Test]
    public function invalidValidatorTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('validators[0].type');
        ColumnDefinition::fromArray(['validators' => [['type' => 'unknown']]]);
    }

    #[Test]
    public function invalidRegexPatternThrowsAtDefinitionTime(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid regex pattern');
        ColumnDefinition::fromArray([
            'validators' => [['type' => 'regex', 'pattern' => 'not-a-valid-regex']],
        ]);
    }

    #[Test]
    public function invalidRegexPatternMissingThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('validators[0].pattern');
        ColumnDefinition::fromArray([
            'validators' => [['type' => 'regex']],
        ]);
    }

    #[Test]
    public function validRegexPatternDoesNotThrow(): void
    {
        $def = ColumnDefinition::fromArray([
            'validators' => [['type' => 'regex', 'pattern' => '/^[a-z]+$/']],
        ]);
        self::assertCount(1, $def->validators);
    }

    #[Test]
    public function validSelectItemsDoNotThrow(): void
    {
        $def = ColumnDefinition::fromArray([
            'validators' => [['type' => 'selectItems', 'values' => ['one', 2], 'foreignTable' => 'tx_test_color']],
        ]);
        self::assertCount(1, $def->validators);
    }

    #[Test]
    #[DataProvider('invalidSelectItemsProvider')]
    public function invalidSelectItemsThrow(array $validator, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        ColumnDefinition::fromArray(['validators' => [['type' => 'selectItems', ...$validator]]]);
    }

    public static function invalidSelectItemsProvider(): \Generator
    {
        yield 'values missing' => [[], 'validators[0].values'];
        yield 'values not a list' => [['values' => ['a' => 'one']], 'validators[0].values'];
        yield 'value not scalar' => [['values' => [['one']]], 'validators[0].values'];
        yield 'foreignTable empty' => [['values' => [], 'foreignTable' => ''], 'validators[0].foreignTable'];
    }

    #[Test]
    public function customValidatorClassStringIsAccepted(): void
    {
        $def = ColumnDefinition::fromArray([
            'validators' => [['type' => RecordingValidator::class, 'options' => ['x' => 1]]],
        ]);
        self::assertSame(RecordingValidator::class, $def->validators[0]['type']);
    }

    #[Test]
    public function nonExistentValidatorClassThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('validators[0].type');
        ColumnDefinition::fromArray([
            'validators' => [['type' => 'Acme\\Nope\\MissingValidator']],
        ]);
    }

    #[Test]
    public function validatorClassNotImplementingInterfaceThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');
        ColumnDefinition::fromArray([
            'validators' => [['type' => \stdClass::class]],
        ]);
    }

    #[Test]
    public function invalidColumnThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('column');
        ColumnDefinition::fromArray(['column' => 42]);
    }

    #[Test]
    public function invalidResourceNameThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('resourceName');
        ColumnDefinition::fromArray(['resourceName' => 42]);
    }

    #[Test]
    public function invalidResourceTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('resourceType');
        ColumnDefinition::fromArray(['resourceType' => []]);
    }

    // ── route ─────────────────────────────────────────────────────────────

    #[Test]
    public function validRouteConfigCreatesRouteDefinition(): void
    {
        $def = ColumnDefinition::fromArray([
            'route' => [
                'pid'       => 42,
                'extension' => 'News',
                'plugin'    => 'Pi1',
                'arguments' => ['news' => '{uid}'],
            ],
        ]);

        self::assertNotNull($def->route);
        self::assertSame(42, $def->route->pid);
        self::assertSame('News', $def->route->extension);
        self::assertSame('Pi1', $def->route->plugin);
        self::assertSame(['news' => '{uid}'], $def->route->arguments);
    }

    #[Test]
    public function routeDefaultsToNullWhenKeyAbsent(): void
    {
        $def = ColumnDefinition::fromArray([]);
        self::assertNull($def->route);
    }

    #[Test]
    public function nonArrayRouteThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"route" must be an array');
        ColumnDefinition::fromArray(['route' => 'not-an-array']);
    }

    #[Test]
    public function invalidRouteInnerConfigThrowsWithContext(): void
    {
        // RouteDefinition::fromArray rejects missing pid → wrapped with "route" prefix.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Column config "route"');
        $this->expectExceptionMessage('"pid"');
        ColumnDefinition::fromArray(['route' => ['extension' => 'News']]);
    }

    #[Test]
    public function invalidRouteZeroPidThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Column config "route"');
        $this->expectExceptionMessage('"pid"');
        ColumnDefinition::fromArray(['route' => ['pid' => 0]]);
    }

    #[Test]
    public function invalidRouteExtensionWithoutPluginThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Column config "route"');
        $this->expectExceptionMessage('"extension" and "plugin"');
        ColumnDefinition::fromArray([
            'route' => [
                'pid'       => 42,
                'extension' => 'News',
            ],
        ]);
    }

    #[Test]
    public function invalidLinkThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Column config "link"');
        ColumnDefinition::fromArray(['link' => '1:/downloads/']);
    }

    #[Test]
    public function linkIsBuiltFromTheRawArray(): void
    {
        $column = ColumnDefinition::fromArray(['link' => ['folders' => ['1:/downloads']]]);

        self::assertSame(['1:/downloads/'], $column->link?->folders);
    }
}
