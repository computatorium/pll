# Prisoner Lending Library

This directory contains the source code, SQL schema, and data for a web application for a books-to-prisoners library.

It uses PDO for database access and the Open Library API to retrieve book information from ISBNs.

# Usage

To use the application, you will need a MariaDB or MySQL database accessible to an Apache web server with PHP 8.2 or later. The local XAMPP installation uses MariaDB 10.4.28.

Run `db/schema.sql` to drop and recreate the `pll` database, then run `db/seed.sql` to populate it with sample data.

Then, configure the database connection in `app/config.php` (or leave it default for XAMPP) and ensure that the web server is configured to serve the `app/public` directory as the document root.
.htaccess should (fingers crossed) work. Drag all of 'app/' into the 'htdocs' or a folder of Apache/XAMPP and go to 'https://localhost/[folder' and set it up
