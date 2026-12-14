<?php

function sendSms($phone, $message)
{
    $storageDirectory = dirname(__DIR__) . '/storage';

    if (!is_dir($storageDirectory)) {
        if (!mkdir($storageDirectory, 0755, true)) {
            error_log('Unable to create storage directory.');
            return false;
        }
    }

    $logFile = $storageDirectory . '/otp.log';

    $logEntry =
        "Date: " . gmdate('Y-m-d H:i:s') . " UTC\n" .
        "Phone: " . $phone . "\n" .
        "Message: " . $message . "\n" .
        "------------------------------\n";

    $result = file_put_contents(
        $logFile,
        $logEntry,
        FILE_APPEND | LOCK_EX
    );

    return $result !== false;
}