<?php

declare(strict_types=1);

namespace Componenta\Interceptor\Serialization;

use Closure;
use Componenta\Interceptor\CallableContextInterface;
use Componenta\Interceptor\ContextHandlerInterface;
use Componenta\Interceptor\InterceptorInterface;
use Componenta\Interceptor\Serialization\Attribute\Serialize;
use InvalidArgumentException;
use ReflectionParameter;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class SerializeInterceptor implements InterceptorInterface
{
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
        private array $context = [],
        private ?Closure $contextFactory = null,
    ) {
    }

    public function intercept(
        CallableContextInterface $context,
        ContextHandlerInterface $handler,
    ): string {
        $result = $handler->handle($context);
        $serializerContext = $this->resolveContext($context);

        if (is_array($result) && array_key_exists(Serialize::ATTR_DATA, $result)) {
            $serializerContext = [
                ...$serializerContext,
                ...$this->validateContext($result[Serialize::ATTR_CONTEXT] ?? [], 'Returned'),
            ];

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
        /** @var array<string, string> $map */
        $map = $this->context[Serialize::ATTR_MAP] ?? [];
        $resolved = [];

        foreach ($this->context as $key => $value) {
            if ($key === Serialize::ATTR_MAP) {
                continue;
            }

            $isPropertyName = is_string($value);
            if ($isPropertyName) {
                $parametersByName ??= $this->getParametersByName($context);
            }
            if ($isPropertyName && isset($parametersByName[$key])) {
                $parameter = $parametersByName[$key];
                static $unresolved = new \stdClass();
                if ($context->prepared && !$parameter->isVariadic()) {
                    $param = $context->getParameter($key, $unresolved);
                } else {
                    $parameters = $context->parameters;
                    $parameterKey = array_key_exists($key, $parameters) ? $key : $parameter->getPosition();
                    $param = array_key_exists($parameterKey, $parameters) ? $parameters[$parameterKey] : $unresolved;
                }

                if ($param === $unresolved) {
                    throw new InvalidArgumentException(sprintf(
                        '#[Serialize] context references parameter "%s" (position %d) which was not resolved.',
                        $key,
                        $parameter->getPosition(),
                    ));
                }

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

                $contextKey = $map[$value] ?? $value;
                $resolved[$contextKey] = $param->$value;
                continue;
            }

            $resolved[$key] = $value;
        }

        return $resolved;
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
