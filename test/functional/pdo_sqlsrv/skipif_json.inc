<?php
// Set $jsonRequirement before including this file:
//   'server' - the server supports the json type
//   'native' - the ODBC driver also describes json columns as the native json type
//   'text'   - the server supports json but the ODBC driver describes it as a character type
if (!extension_loaded("pdo_sqlsrv")) {
    die("skip Extension not loaded");
}

require_once("MsCommon_mid-refactor.inc");

try {
    $conn = connect('', array(), PDO::ERRMODE_EXCEPTION, true);
} catch (Exception $e) {
    $conn = null;
}
if (!$conn) {
    die("skip Could not connect during SKIPIF.");
}

try {
    $conn->exec("CREATE TABLE #skipif_json (j json)");
} catch (PDOException $e) {
    die("skip The server does not support the json type.");
}
if ($jsonRequirement !== 'server') {
    $stmt = $conn->query("SELECT j FROM #skipif_json");
    $nativeJson = ($stmt->getColumnMeta(0)['sqlsrv:decl_type'] === 'json');
    unset($stmt);
}
unset($conn);

if ($jsonRequirement === 'native' && !$nativeJson) {
    die("skip The ODBC driver does not report the native json type.");
}
if ($jsonRequirement === 'text' && $nativeJson) {
    die("skip The ODBC driver reports the native json type.");
}
?>
