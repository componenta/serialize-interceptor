<?php

declare(strict_types=1);

namespace Componenta\Interceptor\Serialization;

use Closure;
use Componenta\Interceptor\CallableContextInterface;
use Componenta\Interceptor\ContextHandlerInterface;
use Componenta\Interceptor\InterceptorInterface;
use Componenta\Interceptor\Serialization\Attribute\Serialize;
use InvalidArgumentException;
use PropertyHookType;
use ReflectionParameter;
use ReflectionProperty;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class SerializeInterceptor implements InterceptorInterface
{
    /** @internal Keep Serialize::ATTR_MAP available here without autoloading the attribute before capture. */
    public const string PROPERTY_MAP_KEY = '__serialize_map';

    /** @var array<string, mixed> */
    private array $context;
    /** @var array<array-key, string> */
    private array $aliases;

    /**
     * Calls $contextFactory($selectedData, $entryContext), when provided, after
     * the continuation and return-wrapper processing. It must return an array
     * with string keys. The data parameter may declare the selected data type;
     * PHP validates that type at invocation.
     *
     * @param array<string, mixed> $context Static serializer context or dynamic parameter-to-property map.
     * @param Closure|null $contextFactory
     */
    public function __construct(
        private SerializerInterface $serializer,
        private string $format = 'json',
        array $context = [],
        private ?Closure $contextFactory = null,
    ) {
        $aliases = [];
        if (array_key_exists(self::PROPERTY_MAP_KEY, $context)) {
            $map = $context[self::PROPERTY_MAP_KEY];
            if (!is_array($map)) {
                throw new InvalidArgumentException('The serializer context property map must be an array.');
            }
            // Property names such as "1" are valid sources even when PHP stores the key as an integer.
            foreach ($map as $property => $alias) {
                $aliases[$property] = self::optionKey($alias, (string) $property);
            }
            unset($context[self::PROPERTY_MAP_KEY]);
        }
        $this->aliases = $aliases;
        $this->context = $this->validateContext($context, 'Static');
    }

    public function intercept(
        CallableContextInterface $context,
        ContextHandlerInterface $handler,
    ): string {
        $result = $handler->handle($context);
        $serializerContext = $this->resolveContext($context);

        if (is_array($result) && array_key_exists(Serialize::ATTR_DATA, $result)) {
            if (array_key_exists(Serialize::ATTR_CONTEXT, $result)) {
                $serializerContext = [
                    ...$serializerContext,
                    ...$this->validateContext($result[Serialize::ATTR_CONTEXT], 'Returned'),
                ];
            }
            $result = $result[Serialize::ATTR_DATA];
        }

        if ($this->contextFactory !== null) {
            // Reassigning callback input slots must not replace the selected data.
            // Nested objects and reference-bearing values retain native sharing.
            $callbackData = $result;
            $callbackContext = $context;
            $serializerContext = [
                ...$serializerContext,
                ...$this->validateContext(($this->contextFactory)($callbackData, $callbackContext), 'Computed'),
            ];
        }

        return $this->serializer->serialize($result, $this->format, $serializerContext);
    }

    /** @return array<string, mixed> */
    private function validateContext(mixed $value, string $origin): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException($origin . ' serializer context must be an array with string keys.');
        }
        $context = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new InvalidArgumentException($origin . ' serializer context must have string keys.');
            }
            $context[$key] = $item;
        }
        return $context;
    }

    /** @return array<string, mixed> */
    private function resolveContext(CallableContextInterface $context): array
    {
        if ($this->context === []) {
            return [];
        }

        $parametersByName = null;
        $resolved = [];

        foreach ($this->context as $key => $value) {
            $isPropertyName = is_string($value);
            if ($isPropertyName) {
                $parametersByName ??= $this->getParametersByName($context);
            }
            if ($isPropertyName && isset($parametersByName[$key])) {
                $parameter = $parametersByName[$key];
                $param = self::mappedParameter($context, $parameter);

                if (!is_object($param) || !property_exists($param, $value)) {
                    throw new InvalidArgumentException(sprintf(
                        '#[Serialize] context references property "%s" on parameter "%s", but %s.',
                        $value,
                        $key,
                        is_object($param)
                            ? 'the property does not exist on ' . $param::class
                            : 'the parameter is not an object (got ' . get_debug_type($param) . ')',
                    ));
                }

                if (!self::isReadable($param, $value)) {
                    throw new InvalidArgumentException(sprintf(
                        '#[Serialize] property "%s" on parameter "%s" must be a publicly readable instance property.',
                        $value,
                        $key,
                    ));
                }

                $contextKey = $this->aliases[$value] ?? self::optionKey($value, $key);
                $resolved[$contextKey] = $param->$value;
                continue;
            }

            $resolved[$key] = $value;
        }

        return $resolved;
    }

    private static function mappedParameter(CallableContextInterface $context, ReflectionParameter $parameter): mixed
    {
        $name = $parameter->getName();
        $position = $parameter->getPosition();
        static $missing = new \stdClass();
        $value = $context->getParameter($name, $missing);
        if ($value === $missing && !$context->prepared) {
            $value = $context->getParameter($position, $missing);
        }
        if ($value !== $missing) {
            return $value;
        }

        if ($context->prepared && $parameter->isVariadic()) {
            // Fill omitted fixed slots on a temporary context so reading the
            // native vector cannot construct their default objects again.
            for ($i = 0; $i < $position; ++$i) {
                if ($context->getParameter($i, $missing) === $missing) {
                    $context = $context->withParameter($i, null);
                }
            }
            // PHP binds integer keys in insertion order, regardless of their value.
            $index = 0;
            foreach ($context->invocationArguments() as $key => $item) {
                if (is_int($key) && $index++ === $position) {
                    return $item;
                }
            }
        }

        throw new InvalidArgumentException(sprintf(
            '#[Serialize] context references parameter "%s" (position %d) which was not resolved.',
            $name,
            $position,
        ));
    }

    private static function optionKey(mixed $value, string $source): string
    {
        // PHP converts integer-like names to integer array keys.
        if (!is_string($value) || array_key_first([$value => true]) !== $value) {
            throw new InvalidArgumentException(sprintf('Expected a string serializer context key for "%s".', $source));
        }

        return $value;
    }

    private static function isReadable(object $object, string $name): bool
    {
        $property = new ReflectionProperty($object, $name);
        if (!$property->isPublic() || $property->isStatic()) {
            return false;
        }
        if ($property->hasHook(PropertyHookType::Get)) {
            return true;
        }

        return !$property->isVirtual() && ($property->isLazy($object) || $property->isInitialized($object));
    }

    /**
     * @return array<string, ReflectionParameter>
     */
    private function getParametersByName(CallableContextInterface $context): array
    {
        $map = [];

        foreach ($context->reflector?->getParameters() ?? [] as $param) {
            $map[$param->getName()] = $param;
        }

        return $map;
    }
}
