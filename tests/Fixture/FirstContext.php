<?php

declare(strict_types=1);

use Componenta\Interceptor\CallableContext;
use Componenta\Interceptor\Serialization\Attribute\Serialize;
use Componenta\Interceptor\Serialization\SerializeInterceptor;

require dirname(__DIR__) . '/bootstrap.php';
require __DIR__ . '/Serialization.php';

class_exists(SerializeInterceptor::class);
if (class_exists(Serialize::class, false)) {
    throw new LogicException('The first-use scenario requires an unloaded Serialize attribute.');
}
$serializer = new RecordingSerializer();
$groups = ['initial'];
$alias = 'public_flag';
$loader = static function (string $class) use (&$groups, &$alias): void {
    if ($class === Serialize::class) {
        $groups = ['autoload'];
        $alias = 'autoload_flag';
    }
};
spl_autoload_register($loader, prepend: true);
try {
    // Referring to Serialize::ATTR_MAP here would load the attribute before the constructor.
    $interceptor = new SerializeInterceptor($serializer, context: [
        'groups' => &$groups,
        'query' => 'flag',
        '__serialize_map' => ['flag' => &$alias],
    ]);
} finally {
    spl_autoload_unregister($loader);
}
$alias = 'later_flag';
$groups = ['later'];
$context = new CallableContext(static fn (object $query): null => null, [(object) ['flag' => true]]);
echo $interceptor->intercept($context, new FixedResultHandler(7));
