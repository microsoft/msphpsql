<?php
// Set $jsonRequirement before including this file:
//   'server' - the server supports the json type
//   'native' - the ODBC driver also describes json columns as SQLSRV_SQLTYPE_JSON
//   'text'   - the server supports json but the ODBC driver describes it as a character type
if (!extension_loaded("sqlsrv")) {
    die("skip Extension not loaded");
}

require_once("MsCommon.inc");

$conn = connect(array(), false);
if ($conn === false) {
    die("skip Could not connect during SKIPIF.");
}

$stmt = sqlsrv_query($conn, "CREATE TABLE #skipif_json (j json)");
if ($stmt !== false) {
    $stmt = sqlsrv_query($conn, "SELECT j FROM #skipif_json");
}
if ($stmt === false) {
    die("skip The server does not support the json type.");
}
$meta = sqlsrv_field_metadata($stmt);
$nativeJson = ($meta[0]['Type'] === SQLSRV_SQLTYPE_JSON);
sqlsrv_free_stmt($stmt);
sqlsrv_close($conn);

if ($jsonRequirement === 'native' && !$nativeJson) {
    die("skip The ODBC driver does not report the native json type.");
}
if ($jsonRequirement === 'text' && $nativeJson) {
    die("skip The ODBC driver reports the native json type.");
}
?>
