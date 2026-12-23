--TEST--
TVP metadata reports a column omitted by the server catalog instead of shifting later columns
--DESCRIPTION--
SQL Server 2025 omits vector columns from exact-name table-type catalog results. The driver
must not bind later columns into the omitted ordinal.
--SKIPIF--
<?php
require('skipif.inc');
require_once('MsCommon.inc');
$conn = connect();
$stmt = sqlsrv_query($conn, "SELECT COUNT(*) FROM sys.types WHERE name = 'vector' AND is_user_defined = 0");
$row = $stmt ? sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC) : false;
if (!$row || (int)$row[0] !== 1) {
    die('skip The vector data type requires SQL Server 2025 or later');
}
?>
--FILE--
<?php
require_once('MsCommon.inc');

function checkedQuery($conn, $sql, $params = array())
{
    $stmt = sqlsrv_query($conn, $sql, $params);
    if ($stmt === false) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    return $stmt;
}

$conn = connect();
$gap = 'srvTvpGap' . getmypid();
$plain = 'srvTvpGapPlain' . getmypid();
sqlsrv_free_stmt(checkedQuery($conn, "CREATE TYPE dbo.[$gap] AS TABLE (id int NOT NULL, v vector(3) NULL, label nvarchar(10) NULL)"));
sqlsrv_free_stmt(checkedQuery($conn, "CREATE TYPE dbo.[$plain] AS TABLE (id int NOT NULL, label nvarchar(10) NULL)"));
try {
    foreach (array('populated' => array(array(1, null, 'one')), 'empty' => array()) as $name => $rows) {
        $stmt = sqlsrv_query($conn, 'SELECT id, label FROM ?', array(array(array($gap => $rows))));
        if ($stmt !== false) {
            throw new RuntimeException("$name TVP unexpectedly succeeded");
        }
        $error = sqlsrv_errors()[0];
        echo "$name: {$error['SQLSTATE']} {$error['code']} {$error['message']}\n";
    }
    $stmt = checkedQuery($conn, 'SELECT id, label FROM ? ORDER BY id', array(array(array($plain => array(array(2, 'two'))))));
    var_dump(sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC) === array(2, 'two'));
    sqlsrv_free_stmt($stmt);
} finally {
    sqlsrv_free_stmt(checkedQuery($conn, "DROP TYPE dbo.[$gap]"));
    sqlsrv_free_stmt(checkedQuery($conn, "DROP TYPE dbo.[$plain]"));
    sqlsrv_close($conn);
}
?>
--EXPECT--
populated: IMSSP -137 Metadata for column 2 of Table-Valued Param 1 is unavailable. The server catalog does not describe its type.
empty: IMSSP -137 Metadata for column 2 of Table-Valued Param 1 is unavailable. The server catalog does not describe its type.
bool(true)
