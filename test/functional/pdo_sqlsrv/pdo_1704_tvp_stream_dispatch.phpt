--TEST--
PDO automatic TVP dispatch preserves scalar neighbors and multi-packet stream values
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
require_once('MsCommon.inc');
$conn = connect();
$type = 'pdo_1704_dispatch_ids';
$conn->exec("IF TYPE_ID('$type') IS NOT NULL DROP TYPE [$type]");
$conn->exec("CREATE TYPE $type AS TABLE(id int)");
try {
    $tvp = [$type => [[7], [9]]];
    $payload = str_repeat('stream1704-', 2000);
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $payload);
    rewind($stream);
    $stmt = $conn->prepare(
        'SELECT id, CAST(? AS varchar(max)) AS payload, CAST(? AS int) AS neighbor FROM ? ORDER BY id');
    $stmt->bindParam(1, $stream, PDO::PARAM_LOB);
    $neighbor = 17;
    $stmt->bindParam(2, $neighbor, PDO::PARAM_INT);
    $stmt->bindParam(3, $tvp, PDO::PARAM_LOB);
    foreach ([0, 1, 2] as $pass) {
        $tvp = [$type => [[$pass + 7], [$pass + 9]]];
        $neighbor = 17 + $pass;
        rewind($stream);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($result as &$row) {
            $row['id'] = (int) $row['id'];
            $row['neighbor'] = (int) $row['neighbor'];
        }
        unset($row);
        var_dump($result === [['id' => $pass + 7, 'payload' => $payload, 'neighbor' => $neighbor],
            ['id' => $pass + 9, 'payload' => $payload, 'neighbor' => $neighbor]]);
        $stmt->closeCursor();
    }
    unset($stmt);
    fclose($stream);
} finally {
    unset($stmt);
    $conn->exec("DROP TYPE [$type]");
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
