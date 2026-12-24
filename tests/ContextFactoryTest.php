<?php

declare(strict_types=1);

namespace Componenta\Interceptor\Serialization\Tests;

use Componenta\Config\Config;
use Componenta\Config\ConfigKey;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\CallableExecutorInterface;
use Componenta\DI\ContainerFactory;
use Componenta\DI\FactoryInterface;
use Componenta\Interceptor\AttributeInterceptor;
use Componenta\Interceptor\CallableContext;
use Componenta\Interceptor\CallableContextInterface;
use Componenta\Interceptor\ContextHandlerInterface;
use Componenta\Interceptor\InterceptingExecutor;
use Componenta\Interceptor\Serialization\Attribute\Serialize;
use Componenta\Interceptor\Serialization\SerializeInterceptor;
use InvalidArgumentException;
use PHPUnit\Framework\MockObject\Runtime\PropertyHook;
use RuntimeException;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;

final class ContextFactorySerializer implements SerializerInterface
{
    public array $calls = [];

    public function serialize(mixed $data, string $format, array $context = []): string
    {
        $this->calls[] = [$data, $format, $context];
        return 'encoded';
    }

    public function deserialize(mixed $data, string $type, string $format, array $context = []): never
    {
        throw new \LogicException('Deserialization is outside this interceptor.');
    }
}

function contextFactoryResult(mixed $value): ContextHandlerInterface
{
    return new class($value) implements ContextHandlerInterface {
        public function __construct(private mixed $value) {}
        public function handle(CallableContextInterface $context): mixed { return $this->value; }
    };
}

it('builds context after successful continuation and serializes its exact selected data', function (): void {
    $serializer = new ContextFactorySerializer();
    $result = (object) ['id' => 7];
    $invocation = new CallableContext(static fn (): mixed => null);
    $observed = [];
    $handler = new class($result, $observed) implements ContextHandlerInterface {
        public function __construct(private object $result, private array &$observed) {}
        public function handle(CallableContextInterface $context): mixed
        {
            $this->observed[] = 'handler';
            return $this->result;
        }
    };
    $interceptor = new SerializeInterceptor($serializer, format: 'custom', context: ['groups' => ['base']], contextFactory:
        static function (mixed $data, CallableContextInterface $context) use (&$observed, $serializer): array {
            $observed[] = [$data, $context, $serializer->calls];
            return ['groups' => ['detail']];
        },
    );

    expect($interceptor->intercept($invocation, $handler))->toBe('encoded')
        ->and($observed)->toBe(['handler', [$result, $invocation, []]])
        ->and($serializer->calls)->toBe([[$result, 'custom', ['groups' => ['detail']]]]);
});

it('merges computed overrides after attribute and returned context without recursive merging', function (): void {
    $serializer = new ContextFactorySerializer();
    $data = (object) ['id' => 3];
    $seen = null;
    $interceptor = new SerializeInterceptor($serializer, context: [
        'base' => true, 'groups' => ['base'], 'nested' => ['base' => true], 'nullable' => 'old',
    ], contextFactory: static function (mixed $result) use (&$seen): array {
        $seen = $result;
        return ['groups' => ['callback'], 'nested' => ['callback' => true], 'nullable' => null];
    });

    $interceptor->intercept(new CallableContext(static fn (): mixed => null), contextFactoryResult([
        Serialize::ATTR_DATA => $data,
        Serialize::ATTR_CONTEXT => ['groups' => ['returned'], 'returned' => true],
    ]));

    expect($seen)->toBe($data)
        ->and($serializer->calls)->toBe([[$data, 'json', [
            'base' => true, 'groups' => ['callback'], 'nested' => ['callback' => true], 'nullable' => null, 'returned' => true,
        ]]]);
});

it('preserves parameter mapping as a base for explicit callback overrides', function (): void {
    $serializer = new ContextFactorySerializer();
    $context = new CallableContext(static fn (object $query): mixed => null, ['query' => (object) ['includeDrafts' => true]]);
    $interceptor = new SerializeInterceptor($serializer, context: [
        'query' => 'includeDrafts', Serialize::ATTR_MAP => ['includeDrafts' => 'include_drafts'],
    ], contextFactory: static fn (): array => ['include_author' => true]);

    $interceptor->intercept($context, contextFactoryResult('data'));

    expect($serializer->calls)->toBe([['data', 'json', ['include_drafts' => true, 'include_author' => true]]]);
});

it('renames a numeric property to a string serializer option', function (): void {
    $serializer = new ContextFactorySerializer();
    $context = new CallableContext(static fn (object $query): null => null, [(object) ['1' => 'value']]);
    $interceptor = new SerializeInterceptor($serializer, context: [
        'query' => '1',
        Serialize::ATTR_MAP => ['1' => 'first'],
    ]);

    $interceptor->intercept($context, contextFactoryResult('data'));

    expect($serializer->calls)->toBe([['data', 'json', ['first' => 'value']]]);
});

it('rejects invalid static serializer keys and property aliases', function (array $options): void {
    $serializer = new ContextFactorySerializer();
    $context = new CallableContext(static fn (object $query): null => null, [(object) ['flags' => 7]]);

    expect(static function () use ($serializer, $context, $options): void {
        $interceptor = new SerializeInterceptor($serializer, context: ['query' => 'flags', ...$options]);
        $interceptor->intercept($context, contextFactoryResult('data'));
    })->toThrow(InvalidArgumentException::class, 'serializer context')
        ->and($serializer->calls)->toBe([]);
})->with([
    'integer option key' => [[1 => 'ignored']],
    'non-array map' => [[Serialize::ATTR_MAP => 'flags']],
    'integer alias' => [[Serialize::ATTR_MAP => ['flags' => 1]]],
    'alias normalized by PHP to an integer' => [[Serialize::ATTR_MAP => ['flags' => '1']]],
    'null alias' => [[Serialize::ATTR_MAP => ['flags' => null]]],
]);

it('does not compute serializer context or serialize when the continuation throws', function (): void {
    $serializer = new ContextFactorySerializer();
    $failure = new RuntimeException('handler');
    $called = false;
    $interceptor = new SerializeInterceptor($serializer, contextFactory: static function () use (&$called): array {
        $called = true;
        return [];
    });
    $handler = new class($failure) implements ContextHandlerInterface {
        public function __construct(private RuntimeException $failure) {}
        public function handle(CallableContextInterface $context): never { throw $this->failure; }
    };

    try {
        $interceptor->intercept(new CallableContext(static fn (): mixed => null), $handler);
        test()->fail('The handler failure must propagate.');
    } catch (RuntimeException $actual) {
        expect($actual)->toBe($failure)->and($called)->toBeFalse()->and($serializer->calls)->toBe([]);
    }
});

it('preserves callback failure identity and does not call the serializer', function (): void {
    $serializer = new ContextFactorySerializer();
    $failure = new RuntimeException('context');
    $interceptor = new SerializeInterceptor($serializer, contextFactory: static function () use ($failure): never { throw $failure; });

    try {
        $interceptor->intercept(new CallableContext(static fn (): mixed => null), contextFactoryResult('value'));
        test()->fail('The callback failure must propagate.');
    } catch (RuntimeException $actual) {
        expect($actual)->toBe($failure)->and($serializer->calls)->toBe([]);
    }
});

it('rejects invalid computed context before serialization', function (mixed $invalid): void {
    $serializer = new ContextFactorySerializer();
    $interceptor = new SerializeInterceptor($serializer, contextFactory: static fn (): mixed => $invalid);

    expect(fn () => $interceptor->intercept(new CallableContext(static fn (): mixed => null), contextFactoryResult('value')))
        ->toThrow(InvalidArgumentException::class, 'serializer context')
        ->and($serializer->calls)->toBe([]);
})->with(['null' => [null], 'string' => ['invalid'], 'integer keys' => [['invalid']], 'mixed keys' => [['valid' => 1, 2 => 3]]]);

it('isolates callback input reassignment while preserving nested object identity', function (): void {
    $serializer = new ContextFactorySerializer();
    $shared = (object) ['count' => 0];
    $original = ['shared' => $shared];
    $context = new CallableContext(static fn (): mixed => null);
    $interceptor = new SerializeInterceptor($serializer, contextFactory: static function (mixed &$data, CallableContextInterface &$invocation): array {
        ++$data['shared']->count;
        $data = 'replacement';
        $invocation = $invocation->withAttribute('replacement', true);
        return [];
    });

    $interceptor->intercept($context, contextFactoryResult($original));

    expect($serializer->calls)->toBe([[$original, 'json', []]])
        ->and($shared->count)->toBe(1)
        ->and($context->getAttribute('replacement'))->toBeNull();
});

it('exposes the entry context rather than replacements used inside the continuation', function (): void {
    $serializer = new ContextFactorySerializer();
    $context = new CallableContext(static fn (string $name): string => $name, ['name' => 'entry']);
    $seen = null;
    $interceptor = new SerializeInterceptor($serializer, contextFactory: static function (mixed $data, CallableContextInterface $invocation) use (&$seen): array {
        $seen = $invocation;
        return ['name' => $invocation->getParameter('name')];
    });
    $handler = new class implements ContextHandlerInterface {
        public function handle(CallableContextInterface $context): mixed
        {
            $replacement = $context->withParameters(['name' => 'inner']);
            return ($replacement->getCallable())(...$replacement->invocationArguments());
        }
    };

    $interceptor->intercept($context, $handler);

    expect($seen)->toBe($context)->and($serializer->calls)->toBe([['inner', 'json', ['name' => 'entry']]]);
});

it('recomputes callback context on every call without retaining previous overrides', function (): void {
    $serializer = new ContextFactorySerializer();
    $groups = ['base'];
    $base = ['groups' => &$groups];
    $interceptor = new SerializeInterceptor($serializer, context: $base, contextFactory:
        static fn (mixed $data, CallableContextInterface $context): array => $context->getParameter('context', []),
    );
    $context = new CallableContext(static fn (array $context): mixed => null);

    $interceptor->intercept($context->withParameters(['context' => ['groups' => ['first']]]), contextFactoryResult(1));
    expect($base)->toBe(['groups' => ['base']]);
    $groups = ['external'];
    $interceptor->intercept($context->withParameters(['context' => []]), contextFactoryResult(2));

    expect($base)->toBe(['groups' => ['external']])
        ->and($serializer->calls)->toBe([[1, 'json', ['groups' => ['first']]], [2, 'json', ['groups' => ['base']]]]);
});

it('accepts a public context without reflection for static and callback serializer options', function (): void {
    $target = new class {
        public function __call(string $name, array $arguments): mixed { return null; }
    };
    $context = new CallableContext([$target, 'dynamic']);
    $serializer = new ContextFactorySerializer();
    $interceptor = new SerializeInterceptor($serializer, context: ['groups' => ['base']], contextFactory: static fn (): array => ['extra' => true]);

    $interceptor->intercept($context, contextFactoryResult('value'));

    expect($context->reflector)->toBeNull()
        ->and($serializer->calls)->toBe([['value', 'json', ['groups' => ['base'], 'extra' => true]]]);
});

it('serializes literal options without reading callable reflection', function (): void {
    $context = $this->createMock(CallableContextInterface::class);
    $context->expects($this->never())->method(PropertyHook::get('reflector'));
    $interceptor = new SerializeInterceptor(new Serializer([], [new JsonEncoder()]), context: [
        'json_encode_options' => JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    ]);

    expect($interceptor->intercept($context, contextFactoryResult(['url' => '/items', 'label' => 'тест'])))
        ->toBe('{"url":"/items","label":"тест"}');
});

it('resolves a mapped property through the prepared callable context', function (): void {
    $query = (object) ['flags' => JSON_UNESCAPED_SLASHES];
    $context = $this->createStub(CallableContextInterface::class);
    $context->method(PropertyHook::get('prepared'))->willReturn(true);
    $context->method(PropertyHook::get('parameters'))->willReturn([17 => $query]);
    $context->method(PropertyHook::get('reflector'))->willReturn(
        new \ReflectionFunction(static fn (object $query): array => []),
    );
    $context->method('getParameter')->willReturnCallback(
        static fn (string|int $name, mixed $default = null): mixed => $name === 'query' ? $query : $default,
    );
    $interceptor = new SerializeInterceptor(new Serializer([], [new JsonEncoder()]), context: [
        'query' => 'flags',
        Serialize::ATTR_MAP => ['flags' => 'json_encode_options'],
    ]);

    expect($interceptor->intercept($context, contextFactoryResult(['url' => '/items'])))->toBe('{"url":"/items"}');
});

it('binds variadic options after fixed parameters in a custom prepared context', function (): void {
    $prefix = (object) ['flags' => 1];
    $option = (object) ['flags' => 7];
    $slots = [17 => $prefix, 18 => $option];
    $context = $this->createStub(CallableContextInterface::class);
    $context->method(PropertyHook::get('prepared'))->willReturn(true);
    $context->method(PropertyHook::get('parameters'))->willReturn($slots);
    $context->method(PropertyHook::get('reflector'))->willReturn(
        new \ReflectionFunction(static fn (object $prefix, object ...$options): null => null),
    );
    $context->method('getParameter')->willReturnCallback(
        static fn (string|int $key, mixed $default = null): mixed => match ($key) {
            'prefix', 0 => $prefix,
            default => $slots[$key] ?? $default,
        },
    );
    $context->method('invocationArguments')->willReturn($slots);
    $serializer = new ContextFactorySerializer();
    $interceptor = new SerializeInterceptor($serializer, context: ['options' => 'flags']);

    $interceptor->intercept($context, contextFactoryResult('data'));

    expect($serializer->calls)->toBe([['data', 'json', ['flags' => 7]]]);
});

final class SerializerQueryOptions
{
    private int $hidden = 1;
    public static int $shared = 2;
    public int $uninitialized;
    public int $writeOnly { set {} }
    public ?int $optional = null;
    public int $computed { get => $this->hidden + 2; }
}

it('rejects unreadable mapped options before computing or serializing context', function (string $property, array $parameters): void {
    $context = new CallableContext(static fn (?object $query = null): null => null, $parameters);
    $serializer = new ContextFactorySerializer();
    $interceptor = new SerializeInterceptor($serializer, context: ['query' => $property],
        contextFactory: static function (): never {
            throw new \LogicException('Invalid mapping reached the factory.');
        },
    );

    expect(fn () => $interceptor->intercept($context, contextFactoryResult('data')))
        ->toThrow(InvalidArgumentException::class, 'query')
        ->and($serializer->calls)->toBe([]);
})->with([
    'missing argument' => ['flags', []],
    'explicit null argument' => ['flags', [null]],
    'absent property' => ['flags', [new SerializerQueryOptions()]],
    'private property' => ['hidden', [new SerializerQueryOptions()]],
    'static property' => ['shared', [new SerializerQueryOptions()]],
    'uninitialized property' => ['uninitialized', [new SerializerQueryOptions()]],
    'write-only property' => ['writeOnly', [new SerializerQueryOptions()]],
    'property name normalized to an integer key' => ['1', [(object) ['1' => 'flags']]],
]);

it('reads public nullable and computed options', function (string $property, ?int $expected): void {
    $serializer = new ContextFactorySerializer();
    $context = new CallableContext(static fn (object $query): null => null, [new SerializerQueryOptions()]);
    $interceptor = new SerializeInterceptor($serializer, context: ['query' => $property]);

    $interceptor->intercept($context, contextFactoryResult('data'));

    expect($serializer->calls)->toBe([['data', 'json', [$property => $expected]]]);
})->with([['optional', null], ['computed', 3]]);

it('retains the declared variadic mapping in a prepared context', function (bool $named): void {
    $target = new CallableContext(static fn (object ...$options): array => []);
    $options = (object) ['flags' => JSON_UNESCAPED_SLASHES];
    $prepared = $target->withPreparedParameters($named ? ['options' => $options] : [$options]);
    $interceptor = new SerializeInterceptor(new Serializer([], [new JsonEncoder()]), context: [
        'options' => 'flags',
        Serialize::ATTR_MAP => ['flags' => 'json_encode_options'],
    ]);

    expect($interceptor->intercept($prepared, contextFactoryResult(['url' => '/items'])))->toBe('{"url":"/items"}');
})->with(['positional' => false, 'named' => true]);

function serializationPipeline(SerializeInterceptor $interceptor): InterceptingExecutor
{
    $container = (new ContainerFactory())->create(new Config([], new Environment([])), new DependencyDefinitions([]));

    return new InterceptingExecutor($container->get(CallableExecutorInterface::class), $interceptor);
}

it('maps the first remaining positional variadic argument after prepared edits', function (string $edit): void {
    $pipeline = serializationPipeline(new SerializeInterceptor(new Serializer([], [new JsonEncoder()]), context: [
        'options' => 'flags',
        Serialize::ATTR_MAP => ['flags' => 'json_encode_options'],
    ]));
    $first = (object) ['url' => '/first', 'flags' => JSON_UNESCAPED_SLASHES];
    $other = (object) ['url' => '/other', 'flags' => 0];
    $target = new CallableContext(static fn (object ...$options): array => ['url' => $options[0]->url]);
    $prepared = $target->withPreparedParameters([$other, $first]);
    $edited = match ($edit) {
        'removed' => $prepared->withoutParameter(0),
        'reordered' => $prepared->withParameters([4 => $first, 0 => $other]),
    };

    expect($pipeline->handle($edited))->toBe('{"url":"/first"}');
})->with(['removed', 'reordered']);

final class DefaultPrefix
{
    public static int $created = 0;

    public function __construct()
    {
        ++self::$created;
    }
}

it('maps the positional tail without evaluating an omitted default a second time', function (): void {
    $serializer = new ContextFactorySerializer();
    $pipeline = serializationPipeline(new SerializeInterceptor($serializer, context: ['options' => 'flags']));
    $target = new CallableContext(static fn (DefaultPrefix $prefix = new DefaultPrefix(), object ...$options): string => $options[0]->name);
    $first = (object) ['name' => 'first', 'flags' => 7];
    $edited = $target->withPreparedParameters([])->withParameters([-1 => $first, 1 => (object) ['flags' => 9]]);
    $before = DefaultPrefix::$created;

    $pipeline->handle($edited);

    expect($serializer->calls)->toBe([['first', 'json', ['flags' => 7]]])
        ->and(DefaultPrefix::$created - $before)->toBe(1);
});

it('prefers the exact variadic name over a positional value after edits', function (): void {
    $target = new CallableContext(static fn (object ...$options): null => null);
    $prepared = $target->withPreparedParameters([(object) ['flags' => 7]])
        ->withParameter('options', (object) ['flags' => 9]);
    $serializer = new ContextFactorySerializer();
    $interceptor = new SerializeInterceptor($serializer, context: ['options' => 'flags']);

    $interceptor->intercept($prepared, contextFactoryResult('data'));

    expect($serializer->calls)->toBe([['data', 'json', ['flags' => 9]]]);
});

it('uses native argument errors instead of injecting callback suffix dependencies', function (): void {
    $serializer = new ContextFactorySerializer();
    $interceptor = new SerializeInterceptor($serializer, contextFactory: static function (mixed $data, CallableContextInterface $context, \stdClass $service): array { return []; });

    expect(fn () => $interceptor->intercept(new CallableContext(static fn (): mixed => null), contextFactoryResult('value')))
        ->toThrow(\ArgumentCountError::class)
        ->and($serializer->calls)->toBe([]);
});

final class NativeContextFactoryTarget
{
    #[Serialize(contextFactory: self::serializerContext(...))]
    public function show(object $options): array
    {
        return ['url' => '/items'];
    }

    private static function serializerContext(array $result, CallableContextInterface $invocation): array
    {
        return ['json_encode_options' => $invocation->getParameter('options')->flags];
    }
}

it('executes a private native attribute context factory through the real DI and serializer pipeline', function (): void {
    $serializer = new Serializer([], [new JsonEncoder()]);
    $container = (new ContainerFactory())->create(new Config([], new Environment([])), new DependencyDefinitions([
        ConfigKey::SERVICES => [SerializerInterface::class => $serializer],
    ]));
    $pipeline = new InterceptingExecutor(
        $container->get(CallableExecutorInterface::class),
        new AttributeInterceptor($container->get(FactoryInterface::class)),
    );
    $target = new NativeContextFactoryTarget();

    expect($pipeline->call([$target, 'show'], ['options' => (object) ['flags' => JSON_UNESCAPED_SLASHES]]))->toBe('{"url":"/items"}')
        ->and($pipeline->call([$target, 'show'], ['options' => (object) ['flags' => 0]]))->toBe('{"url":"\\/items"}');
});
