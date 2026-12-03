--TEST--
SQLSRV rejects unknown Encrypt strings before attempting a connection
--SKIPIF--
<?php require('skipif.inc'); ?>
--FILE--
<?php
function verifyInvalidEncrypt($options)
{
    $conn = sqlsrv_connect('invalid.invalid', $options + array('LoginTimeout' => 1));
    $errors = sqlsrv_errors(SQLSRV_ERR_ERRORS);
    if ($conn !== false) {
        sqlsrv_close($conn);
        die("Unexpected connection\n");
    }
    if (count($errors ?? array()) !== 1 || $errors[0]['SQLSTATE'] !== 'IMSSP'
        || $errors[0]['code'] !== -1
        || $errors[0]['message'] !== 'Invalid option Encrypt was passed to sqlsrv_connect.') {
        die("Unexpected diagnostic\n");
    }
}
foreach (array('strcit', 'required', '', '2', 'strict;Encrypt=no', "strict\0no", "yes\0no", '{strict}') as $value) {
    verifyInvalidEncrypt(array('Encrypt' => $value));
    verifyInvalidEncrypt(array('Encrypt' => &$value));
}
echo "Invalid Encrypt values rejected\n";
?>
--EXPECT--
Invalid Encrypt values rejected
