--TEST--
Microsoft\SqlServer\Json wraps a PHP value without encoding it until string conversion
--SKIPIF--
<?php if (!extension_loaded('sqlsrv') && !extension_loaded('pdo_sqlsrv')) die('skip Neither SQL Server extension is loaded'); ?>
--FILE--
<?php
use Microsoft\SqlServer\Json;

enum Unbacked { case Case; }

$class = new ReflectionClass(Json::class);
$property = $class->getProperty('value');
var_dump($class->isFinal() && $property->isPublic() && $property->isReadOnly() && (string) $property->getType() === 'mixed');

$values = [
    ['map' => ['a' => true], 'nested' => new Json([1, 2])],
    [1, null, "\u{1F642}"],
    (object) [],
    '{"already":"text"}',
    0.1,
    false,
    null,
];
foreach ($values as $value) {
    $json = new Json(value: $value);
    $expected = json_encode($value);
    if (!$json instanceof JsonSerializable || !$json instanceof Stringable ||
        $json->value !== $value || $json->jsonSerialize() !== $value ||
        (string) $json !== $expected || json_encode($json) !== $expected) {
        var_dump($json, $expected);
    }
}
echo "Values compared\n";

$json = new Json(1);
foreach ([
    fn() => $json->value = 2,
    fn() => $json->__construct(3),
    fn() => $json->other = 1,
    fn() => $class->newInstanceWithoutConstructor()->jsonSerialize(),
    fn() => (string) $class->newInstanceWithoutConstructor(),
    fn() => new Json(),
    fn() => $json->jsonSerialize(1),
    fn() => $json->__toString(1),
] as $mutate) {
    try {
        $mutate();
        echo "Unexpected success\n";
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
}
var_dump($json->value);

json_decode('{');
$previous = json_last_error();
echo (string) $json, "\n";
var_dump(json_last_error() === $previous);
$recursive = new stdClass();
$recursive->self = $recursive;
$deep = 1;
for ($i = 0; $i < 513; $i++) {
    $deep = [$deep];
}
foreach ([NAN, "\xB1", fopen('php://memory', 'r'), $recursive, Unbacked::Case, $deep] as $value) {
    try {
        json_encode($value, JSON_THROW_ON_ERROR);
    } catch (JsonException $expected) {
        try {
            echo (string) new Json($value);
        } catch (JsonException $actual) {
            var_dump($actual->getCode() === $expected->getCode() &&
                     $actual->getMessage() === $expected->getMessage() &&
                     json_last_error() === $previous);
        }
    }
    if (is_resource($value)) {
        fclose($value);
    }
}

$exception = new RuntimeException('from jsonSerialize');
$serializable = new class($exception) implements JsonSerializable {
    public function __construct(private RuntimeException $exception) {}
    public function jsonSerialize(): mixed { throw $this->exception; }
};
try {
    echo (string) new Json($serializable);
} catch (RuntimeException $actual) {
    var_dump($actual === $exception && json_last_error() === $previous);
}
?>
--EXPECT--
bool(true)
Values compared
Cannot modify readonly property Microsoft\SqlServer\Json::$value
Cannot modify readonly property Microsoft\SqlServer\Json::$value
Cannot create dynamic property Microsoft\SqlServer\Json::$other
Typed property Microsoft\SqlServer\Json::$value must not be accessed before initialization
Typed property Microsoft\SqlServer\Json::$value must not be accessed before initialization
Microsoft\SqlServer\Json::__construct() expects exactly 1 argument, 0 given
Microsoft\SqlServer\Json::jsonSerialize() expects exactly 0 arguments, 1 given
Microsoft\SqlServer\Json::__toString() expects exactly 0 arguments, 1 given
int(1)
1
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
