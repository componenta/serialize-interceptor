<?php

declare(strict_types=1);

namespace Componenta\Interceptor\Serialization\Tests;

use ArrayObject;
use Componenta\Config\ConfigFactory;
use Componenta\Config\ConfigKey;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\Interceptor\AttributeInterceptor;
use Componenta\Interceptor\CallableContext;
use Componenta\Interceptor\CallableContextInterface;
use Componenta\Interceptor\ConfigKey as InterceptorKey;
use Componenta\Interceptor\ConfigProvider;
use Componenta\Interceptor\PipelineInterface;
use Componenta\Interceptor\Serialization\Attribute\Serialize;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;
use WeakReference;

trait SerializesLinks
{
    #[Serialize(contextFactory: self::serializationOptions(...))]
    public function show(object $options): ArrayObject
    {
        return new ArrayObject(['url' => '/a&b']);
    }

    private static function serializationOptions(ArrayObject $result, CallableContextInterface $context): array
    {
        $options = $context->getParameter('options');
        $options->prepared = $context->prepared;
        $options->result = WeakReference::create($result);
        $options->context = WeakReference::create($context);

        return ['json_encode_options' => self::FLAGS | $options->flags];
    }
}

final class EscapedLink
{
    use SerializesLinks;

    private const int FLAGS = JSON_HEX_AMP;
}

final class PlainLink
{
    use SerializesLinks;

    private const int FLAGS = 0;
}

it('keeps trait factories in class scope and releases each prepared result and context', function (): void {
    $composition = (new ConfigFactory())->create(
        new Environment([]),
        new ConfigProvider(),
        static fn (): array => [
            InterceptorKey::HTTP_INTERCEPTORS => [AttributeInterceptor::class],
            ConfigKey::DEPENDENCIES => [
                ConfigKey::SERVICES => [SerializerInterface::class => new Serializer([], [new JsonEncoder()])],
            ],
        ],
    );
    $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
    $pipeline = $container->service(PipelineInterface::class);
    $escaped = new EscapedLink();
    $plain = new PlainLink();

    foreach ([
        [$escaped, true, JSON_UNESCAPED_SLASHES, '{"url":"/a\u0026b"}'],
        [$plain, false, 0, '{"url":"\/a&b"}'],
        [$escaped, false, 0, '{"url":"\/a\u0026b"}'],
        [$plain, true, JSON_UNESCAPED_SLASHES, '{"url":"/a&b"}'],
    ] as [$target, $named, $flags, $expected]) {
        $options = (object) ['flags' => $flags];
        $arguments = $named ? ['options' => $options] : [$options];

        $json = $pipeline->handle(new CallableContext([$target, 'show'], $arguments));
        gc_collect_cycles();

        expect($json)->toBe($expected)
            ->and($options->prepared)->toBeTrue()
            ->and($options->result->get())->toBeNull()
            ->and($options->context->get())->toBeNull();
    }
});
