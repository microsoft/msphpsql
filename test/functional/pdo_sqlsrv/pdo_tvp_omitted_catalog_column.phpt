--TEST--
PDO TVP metadata reports a column omitted by the server catalog instead of shifting later columns
--DESCRIPTION--
SQL Server 2025 omits vector columns from exact-name table-type catalog results. The driver
must not bind later columns into the omitted ordinal, nor send a TVP without a trailing
omitted column, whether the TVP is populated or empty and whether its schema is given.
--SKIPIF--
<?php
require('skipif.inc');
require_once('MsCommon.inc');
$conn = connect();
$count = $conn->query("SELECT COUNT(*) FROM sys.types WHERE name = 'vector' AND is_user_defined = 0")->fetchColumn();
if ((int)$count !== 1) {
    die('skip The vector data type requires SQL Server 2025 or later');
}
?>
--FILE--
<?php
require_once('MsCommon.inc');

$conn = connect();
$gap = 'pdoTvpGap' . getmypid();
$plain = 'pdoTvpGapPlain' . getmypid();
$tail = 'pdoTvpGapTail' . getmypid();
$conn->exec("CREATE TYPE dbo.[$gap] AS TABLE (id int NOT NULL, v vector(3) NULL, label nvarchar(10) NULL)");
$conn->exec("CREATE TYPE dbo.[$tail] AS TABLE (id int NOT NULL, label nvarchar(10) NULL, v vector(3) NULL)");
$conn->exec("CREATE TYPE dbo.[$plain] AS TABLE (id int NOT NULL, label nvarchar(10) NULL)");
try {
    $cases = array('middle' => array($gap, array(array(1, null, 'one'))), 'trailing' => array($tail, array(array(1, 'one', null))));
    foreach ($cases as $position => $case) {
        list($type, $populated) = $case;
        foreach (array('schema omitted' => null, 'schema dbo' => 'dbo') as $schemaLabel => $schema) {
            foreach (array('populated' => $populated, 'empty' => array()) as $name => $rows) {
                $tvp = $schema === null ? array($type => $rows) : array($type => $rows, $schema);
                $stmt = $conn->prepare('SELECT id, label FROM ?');
                $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
                try {
                    $stmt->execute();
                    throw new RuntimeException("$position $schemaLabel $name TVP unexpectedly succeeded");
                } catch (PDOException $e) {
                    echo "$position $schemaLabel $name: {$e->errorInfo[0]} {$e->errorInfo[1]} {$e->errorInfo[2]}\n";
                }
            }
        }
    }
    $tvp = array($plain => array(array(2, 'two')));
    $stmt = $conn->prepare('SELECT id, label FROM ? ORDER BY id');
    $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
    $stmt->execute();
    var_dump($stmt->fetchAll(PDO::FETCH_NUM) == array(array(2, 'two')));
} finally {
    unset($stmt);
    $conn->exec("DROP TYPE dbo.[$gap]");
    $conn->exec("DROP TYPE dbo.[$tail]");
    $conn->exec("DROP TYPE dbo.[$plain]");
    unset($conn);
}
?>
--EXPECT--
middle schema omitted populated: IMSSP -116 Metadata for column 2 of Table-Valued Param 1 is unavailable. The server catalog does not describe its type.
middle schema omitted empty: IMSSP -116 Metadata for column 2 of Table-Valued Param 1 is unavailable. The server catalog does not describe its type.
middle schema dbo populated: IMSSP -116 Metadata for column 2 of Table-Valued Param 1 is unavailable. The server catalog does not describe its type.
middle schema dbo empty: IMSSP -116 Metadata for column 2 of Table-Valued Param 1 is unavailable. The server catalog does not describe its type.
trailing schema omitted populated: IMSSP -116 Metadata for column 3 of Table-Valued Param 1 is unavailable. The server catalog does not describe its type.
trailing schema omitted empty: IMSSP -116 Metadata for column 3 of Table-Valued Param 1 is unavailable. The server catalog does not describe its type.
trailing schema dbo populated: IMSSP -116 Metadata for column 3 of Table-Valued Param 1 is unavailable. The server catalog does not describe its type.
trailing schema dbo empty: IMSSP -116 Metadata for column 3 of Table-Valued Param 1 is unavailable. The server catalog does not describe its type.
bool(true)
