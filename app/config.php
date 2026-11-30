<?php

// The configuration for connecting to the library database.
// Values are either loaded from environment variables or default to XAMPP's login.
return [
    // Retrieve the DSN from the environment or use the default.
    // The default connects to a local MariaDB/MySQL with a database called pll on XAMPP's port 3306.
    // The option charset=utf8mb4 allows foreign characters and emojis.
    'dsn' => getenv('PLL_DB_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=pll;charset=utf8mb4',

    // Retrieve the username and password from the environment or use XAMPP's 'root' and no password
    'username' => getenv('PLL_DB_USER') ?: 'root',
    'password' => getenv('PLL_DB_PASSWORD') ?: '',
];
