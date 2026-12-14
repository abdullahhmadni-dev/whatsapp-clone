
<?php

// Database Configuration

$host = "localhost";
$dbname = "whatsapp_clone";
$username = "root";
$password = "";

// Create Database Connection

try {

    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    // Set PDO error mode
    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    // Fetch data as associative arrays
    $pdo->setAttribute(
        PDO::ATTR_DEFAULT_FETCH_MODE,
        PDO::FETCH_ASSOC
    );

} catch (PDOException $e) {

    error_log("Database Connection Error: " . $e->getMessage());

    die("Database connection failed. Please try again later.");

}

?>
