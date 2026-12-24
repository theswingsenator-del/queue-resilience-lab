-- Runs once on first start of the mysql container.
-- The "app" database is created by MYSQL_DATABASE; tests use a separate "testing" database.
CREATE DATABASE IF NOT EXISTS `testing` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON `testing`.* TO 'app'@'%';
FLUSH PRIVILEGES;
