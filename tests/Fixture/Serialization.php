<?php

declare(strict_types=1);

use Componenta\Interceptor\CallableContextInterface;
use Componenta\Interceptor\ContextHandlerInterface;
use Symfony\Component\Serializer\SerializerInterface;

final class RecordingSerializer implements SerializerInterface
{
    public mixed $data = null;
    public string $format = '';
    public array $context = [];

    public function serialize(mixed $data, string $format, array $context = []): string
    {
        $this->data = $data;
        $this->format = $format;
        $this->context = $context;

        return json_encode(['data' => $data, 'context' => $context], JSON_THROW_ON_ERROR);
    }

    public function deserialize(mixed $data, string $type, string $format, array $context = []): mixed
    {
        return null;
    }
}

final readonly class FixedResultHandler implements ContextHandlerInterface
{
    public function __construct(private mixed $result) {}

    public function handle(CallableContextInterface $context): mixed
    {
        return $this->result;
    }
}
