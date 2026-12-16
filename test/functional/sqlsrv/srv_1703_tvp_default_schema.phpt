--TEST--
Omitted TVP schemas use an impersonated caller's custom default schema
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php
require('skipif.inc');
require_once('MsCommon.inc');
$conn = connect();
$stmt = sqlsrv_query($conn, "SELECT HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'CONTROL')");
if ($stmt === false) {
    die(print_r(sqlsrv_errors(), true));
}
$row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC);
if ($row === false || $row === null) {
    die(print_r(sqlsrv_errors(), true));
}
sqlsrv_free_stmt($stmt);
sqlsrv_close($conn);
if ((int)$row[0] !== 1) {
    die('skip Database CONTROL permission is required to create and impersonate a test user');
}
?>
--FILE--
<?php
require_once('MsCommon.inc');

function query1703($conn, $sql)
{
    $stmt = sqlsrv_query($conn, $sql);
    if ($stmt === false) {
        throw new RuntimeException(print_r(sqlsrv_errors(), true));
    }
    return $stmt;
}

$conn = connect();
$schema = 'srv1703default' . getmypid();
$type = 'srv1703type' . getmypid();
$user = 'srv1703user' . getmypid();
sqlsrv_free_stmt(query1703($conn, "CREATE SCHEMA [$schema]"));
try {
    sqlsrv_free_stmt(query1703($conn, "CREATE TYPE dbo.[$type] AS TABLE (dbo_id int)"));
    sqlsrv_free_stmt(query1703($conn, "CREATE TYPE [$schema].[$type] AS TABLE (custom_id int, custom_label nvarchar(20))"));
    sqlsrv_free_stmt(query1703($conn, "CREATE USER [$user] WITHOUT LOGIN WITH DEFAULT_SCHEMA = [$schema]"));
    try {
        foreach (array('dbo', $schema) as $typeSchema) {
            sqlsrv_free_stmt(query1703($conn, "GRANT EXECUTE, REFERENCES ON TYPE::[$typeSchema].[$type] TO [$user]"));
        }
        sqlsrv_free_stmt(query1703($conn, "EXECUTE AS USER = '$user'"));
        try {
            $identity = query1703($conn, "SELECT USER_NAME(), SCHEMA_NAME(), HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'CONTROL')");
            $row = sqlsrv_fetch_array($identity, SQLSRV_FETCH_NUMERIC);
            sqlsrv_free_stmt($identity);
            if ($row === false || $row === null || $row[0] !== $user || $row[1] !== $schema || (int)$row[2] !== 0) {
                throw new RuntimeException('Unexpected impersonated identity or default schema');
            }
            $tvp = array($type => array());
            $stmt = sqlsrv_prepare($conn, 'SELECT * FROM ? ORDER BY 1', array(array(&$tvp)));
            if ($stmt === false) {
                throw new RuntimeException(print_r(sqlsrv_errors(), true));
            }
            try {
                foreach (array(array(), array(array(17, 'custom value')), array()) as $rows) {
                    $tvp[$type] = $rows;
                    if (!sqlsrv_execute($stmt)) {
                        throw new RuntimeException(print_r(sqlsrv_errors(), true));
                    }
                    $metadata = sqlsrv_field_metadata($stmt);
                    if ($metadata === false || array_column($metadata, 'Name') !== array('custom_id', 'custom_label')) {
                        throw new RuntimeException('Omitted schema did not select the caller default');
                    }
                    $actual = array();
                    while (($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_NUMERIC)) !== null) {
                        if ($row === false) {
                            throw new RuntimeException(print_r(sqlsrv_errors(), true));
                        }
                        $actual[] = $row;
                    }
                    if ($actual !== $rows) {
                        throw new RuntimeException('Custom-schema TVP values changed');
                    }
                    while (($next = sqlsrv_next_result($stmt)) === true) {
                    }
                    if ($next === false) {
                        throw new RuntimeException(print_r(sqlsrv_errors(), true));
                    }
                }
            } finally {
                sqlsrv_free_stmt($stmt);
            }
        } finally {
            sqlsrv_free_stmt(query1703($conn, 'REVERT'));
        }
    } finally {
        sqlsrv_free_stmt(query1703($conn, "DROP USER [$user]"));
    }
} finally {
    sqlsrv_free_stmt(query1703($conn, "IF TYPE_ID('$schema.$type') IS NOT NULL DROP TYPE [$schema].[$type]"));
    sqlsrv_free_stmt(query1703($conn, "IF TYPE_ID('dbo.$type') IS NOT NULL DROP TYPE dbo.[$type]"));
    sqlsrv_free_stmt(query1703($conn, "DROP SCHEMA [$schema]"));
    sqlsrv_close($conn);
}
echo "Custom default schema selected for empty and populated TVPs\n";
?>
--EXPECT--
Custom default schema selected for empty and populated TVPs
