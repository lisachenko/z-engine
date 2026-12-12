<?php

/**
 * Z-Engine framework
 *
 * @copyright Copyright 2019, Lisachenko Alexander <lisachenko.it@gmail.com>
 *
 * This source file is subject to the license that is bundled
 * with this source code in the file LICENSE.
 *
 */
declare(strict_types=1);

namespace ZEngine\Reflection;

use FFI\CData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZEngine\Core;
use ZEngine\Type\ObjectEntry;
use ZEngine\Type\StringEntry;

class ReflectionValueTest extends TestCase
{
    #[DataProvider('valueTypeProvider')]
    public function testConstructorWorks(mixed $value, int $expectedType): void
    {
        $refValue = new ReflectionValue($value);
        $type     = $refValue->getType() & 0xFF;

        $this->assertSame($expectedType, $type);
    }

    #[DataProvider('valueProvider')]
    public function testGetNativeValue(mixed $value): void
    {
        // This prevents optimization of opcodes and $value variable GC
        static $currentValue;
        $currentValue = $value;
        $argument     = Core::$executor->getExecutionState()->getArgument(0);
        $argument->getNativeValue($returnedValue);
        $this->assertSame($currentValue, $returnedValue);
    }

    /**
     * @return list<array{mixed}>
     */
    public static function valueProvider(): array
    {
        return [
            [1],
            [1.0],
            ['Test'],
            [new \stdClass()],
            [[1, 2, 3]],
        ];
    }

    #[DataProvider('valueTypeProvider')]
    public function testGetType(mixed $value, int $expectedType): void
    {
        $argument         = Core::$executor->getExecutionState()->getArgument(0);
        $argType          = ($argument->getType() & 0xFF); // Use only low byte to get type name
        $expectedTypeName = ReflectionValue::name($expectedType);
        $argTypeName      = ReflectionValue::name($argType);
        $this->assertSame(
            $expectedType,
            $argType,
            'Expect type to be ' . $expectedTypeName . ', but ' . $argTypeName . ' given.',
        );
    }

    /**
     * @return list<array{mixed, int}>
     */
    public static function valueTypeProvider(): array
    {
        // Note: live resources are intentionally NOT yielded here - a data
        // provider is evaluated once up front and PHPUnit cannot carry an open
        // resource through to the test intact. Resources are covered by the
        // dedicated tests below, which open them inline.
        return [
            [1, ReflectionValue::IS_LONG],
            [1.0, ReflectionValue::IS_DOUBLE],
            ['Test', ReflectionValue::IS_STRING],
            [new \stdClass(), ReflectionValue::IS_OBJECT],
            [[1, 2, 3], ReflectionValue::IS_ARRAY],
            [null, ReflectionValue::IS_NULL],
            [false, ReflectionValue::IS_FALSE],
            [true, ReflectionValue::IS_TRUE],
        ];
    }

    public function testConstructorDetectsResourceType(): void
    {
        $resource = fopen(__FILE__, 'r');
        try {
            $refValue = new ReflectionValue($resource);
            $this->assertSame(ReflectionValue::IS_RESOURCE, $refValue->getType() & 0xFF);
        } finally {
            fclose($resource);
        }
    }

    public function testGetTypeDetectsResourceArgument(): void
    {
        $resource = fopen(__FILE__, 'r');
        try {
            $this->assertResourceArgumentType($resource);
        } finally {
            fclose($resource);
        }
    }

    /**
     * The frame argument inspection needs the value passed as a real argument
     */
    private function assertResourceArgumentType(mixed $value): void
    {
        $argument = Core::$executor->getExecutionState()->getArgument(0);
        $this->assertSame(ReflectionValue::IS_RESOURCE, $argument->getType() & 0xFF);
    }

    public function testGetRawClass(): void
    {
        $classEntry = Core::$executor->classTable->find(strtolower(self::class));
        $rawClass   = $classEntry->getRawClass();
        $this->assertInstanceOf(CData::class, $rawClass);

        // Let's check the name from this structure
        $className = StringEntry::fromCData($rawClass->name);
        $this->assertSame(self::class, $className->getStringValue());
    }

    public function testGetRawClassResolvesClassAlias(): void
    {
        // class_alias() registers the alias in the class table as IS_ALIAS_PTR, not IS_PTR
        // like a declared class; getRawClass() must resolve it to the original class entry
        $aliasName = __NAMESPACE__ . '\ReflectionValueTestAlias';
        class_alias(self::class, $aliasName);

        $classEntry = Core::$executor->classTable->find(strtolower($aliasName));
        $this->assertNotNull($classEntry);
        $this->assertSame(ReflectionValue::IS_ALIAS_PTR, $classEntry->getType() & 0xFF);

        $rawName = $classEntry->getRawClass()->name;
        $this->assertNotNull($rawName);
        $this->assertSame(self::class, StringEntry::fromCData($rawName)->getStringValue());
    }

    public function testGetRawFunction(): void
    {
        $functionEntry = Core::$executor->functionTable->find('var_dump');
        $rawFunction   = $functionEntry->getRawFunction();
        $this->assertInstanceOf(CData::class, $rawFunction);

        // Let's check the name from this structure
        $functionName = StringEntry::fromCData($rawFunction->function_name);
        $this->assertSame('var_dump', $functionName->getStringValue());
    }

    public function testGetRawValue(): void
    {
        $classEntry = Core::$executor->classTable->find(strtolower(self::class));
        $rawValue   = $classEntry->getRawValue();

        $valueEntry = ReflectionValue::fromValueEntry($rawValue);
        $this->assertEquals(ReflectionValue::IS_PTR, $valueEntry->getType());
    }

    public function testSetNativeValue(): void
    {
        $this->markTestSkipped('Can not construct ReflectionValue by hand now');
    }

    public function testGetRawObject(): void
    {
        $thisValue = Core::$executor->getExecutionState()->getThis();
        $this->assertNotNull($thisValue);
        $rawObject = $thisValue->getRawObject();
        $this->assertInstanceOf(CData::class, $rawObject);

        $object = ObjectEntry::fromCData($rawObject);
        // Check that we have the same object by checking handle
        $this->assertSame(spl_object_id($this), $object->getHandle());
    }

    public function testDereferenceReturnsSameInstanceForPlainValue(): void
    {
        $refValue = new ReflectionValue(100);

        // ZVAL_DEREF on a non-reference is an identity operation...
        $this->assertSame($refValue, $refValue->dereference());
        // ...and stays stable when applied repeatedly
        $this->assertSame($refValue, $refValue->dereference()->dereference());
    }

    public function testDereferenceFollowsReferenceToInnerValue(): void
    {
        $variable = 42;
        $this->assertReferenceArgumentDereferences($variable);
        // The referenced variable is intact after inspection
        $this->assertSame(42, $variable);
    }

    /**
     * The frame argument inspection needs the value passed as a real by-ref argument,
     * which makes the argument slot an IS_REFERENCE zval sharing the caller's variable
     */
    private function assertReferenceArgumentDereferences(mixed &$argument): void
    {
        $refValue = Core::$executor->getExecutionState()->getArgument(0);
        $this->assertSame(ReflectionValue::IS_REFERENCE, $refValue->getBaseType());

        $dereferenced = $refValue->dereference();
        $this->assertNotSame($refValue, $dereferenced);
        $this->assertSame(ReflectionValue::IS_LONG, $dereferenced->getBaseType());

        $dereferenced->getNativeValue($nativeValue);
        $this->assertSame(42, $nativeValue);

        // Calling dereference() twice is stable: the inner value is not a reference,
        // so the second call is an identity operation
        $this->assertSame($dereferenced, $dereferenced->dereference());
    }

    public function testGetRawString(): void
    {
        $value = self::class;
        // Called for its side effect only: rebuilds the frame's symbol table under the hood
        get_defined_vars(); // @phpstan-ignore function.resultUnused

        $symbolTable = Core::$executor->getExecutionState()->getSymbolTable();
        $this->assertNotNull($symbolTable);
        $valueEntry = $symbolTable->find('value');
        $this->assertNotNull($valueEntry);

        // We know that $valueEntry is indirect pointer to string
        $this->assertSame(ReflectionValue::IS_INDIRECT, $valueEntry->getType());
        $rawString = $valueEntry->getIndirectValue()->getRawString();

        $stringEntry = StringEntry::fromCData($rawString);
        $this->assertSame(self::class, $stringEntry->getStringValue());
    }
}
