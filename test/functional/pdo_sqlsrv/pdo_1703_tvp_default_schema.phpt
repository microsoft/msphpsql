--TEST--
Omitted TVP schemas use an impersonated caller's custom default schema
--ENV--
PHPT_EXEC=true
--SKIPIF--
<?php
require('skipif.inc');
require_once('MsSetup.inc');
$conn = new PDO("sqlsrv:Server=$server;Database=$databaseName;Encrypt=$encrypt", $uid, $pwd);
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$allowed = $conn->query("SELECT HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'CONTROL')")->fetchColumn();
unset($conn);
if ((int)$allowed !== 1) {
    die('skip Database CONTROL permission is required to create and impersonate a test user');
}
?>
--FILE--
<?php
require_once('MsSetup.inc');
$conn = new PDO("sqlsrv:Server=$server;Database=$databaseName;Encrypt=$encrypt", $uid, $pwd);
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$schema = 'pdo1703default' . getmypid();
$type = 'pdo1703type' . getmypid();
$user = 'pdo1703user' . getmypid();
$conn->exec("CREATE SCHEMA [$schema]");
try {
    $conn->exec("CREATE TYPE dbo.[$type] AS TABLE (dbo_id int)");
    $conn->exec("CREATE TYPE [$schema].[$type] AS TABLE (custom_id int, custom_label nvarchar(20))");
    $conn->exec("CREATE USER [$user] WITHOUT LOGIN WITH DEFAULT_SCHEMA = [$schema]");
    try {
        foreach (array('dbo', $schema) as $typeSchema) {
            $conn->exec("GRANT EXECUTE, REFERENCES ON TYPE::[$typeSchema].[$type] TO [$user]");
        }
        $conn->exec("EXECUTE AS USER = '$user'");
        try {
            $row = $conn->query("SELECT USER_NAME(), SCHEMA_NAME(), HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'CONTROL')")
                ->fetch(PDO::FETCH_NUM);
            if ($row === false || $row[0] !== $user || $row[1] !== $schema || (int)$row[2] !== 0) {
                throw new RuntimeException('Unexpected impersonated identity or default schema');
            }
            $tvp = array($type => array());
            $stmt = $conn->prepare('SELECT * FROM ? ORDER BY 1');
            $stmt->bindParam(1, $tvp, PDO::PARAM_LOB);
            try {
                foreach (array(array(), array(array(17, 'custom value')), array()) as $rows) {
                    $tvp[$type] = $rows;
                    $stmt->execute();
                    $names = array();
                    for ($i = 0; $i < $stmt->columnCount(); $i++) {
                        $names[] = $stmt->getColumnMeta($i)['name'];
                    }
                    if ($names !== array('custom_id', 'custom_label')) {
                        throw new RuntimeException('Omitted schema did not select the caller default');
                    }
                    $stmt->bindColumn(1, $id, PDO::PARAM_INT);
                    $stmt->bindColumn(2, $label, PDO::PARAM_STR);
                    if ($stmt->fetchAll(PDO::FETCH_NUM) !== $rows) {
                        throw new RuntimeException('Custom-schema TVP values changed');
                    }
                    $stmt->closeCursor();
                }
            } finally {
                unset($stmt);
            }
        } finally {
            $conn->exec('REVERT');
        }
    } finally {
        $conn->exec("DROP USER [$user]");
    }
} finally {
    $conn->exec("IF TYPE_ID('$schema.$type') IS NOT NULL DROP TYPE [$schema].[$type]");
    $conn->exec("IF TYPE_ID('dbo.$type') IS NOT NULL DROP TYPE dbo.[$type]");
    $conn->exec("DROP SCHEMA [$schema]");
    unset($conn);
}
echo "Custom default schema selected for empty and populated TVPs\n";
?>
--EXPECT--
Custom default schema selected for empty and populated TVPs
