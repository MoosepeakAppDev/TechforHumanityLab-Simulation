# Setup Guide

## 1. Server requirements
- Linux server
- Apache or Nginx
- PHP 8.x
- MySQL 8.x
- Virtualmin recommended for domain and SSL management

## 2. Create the database
Run the SQL below in MySQL:

```sql
CREATE DATABASE simulation_platform CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'sim_user'@'localhost' IDENTIFIED BY 'sim_password';
GRANT ALL PRIVILEGES ON simulation_platform.* TO 'sim_user'@'localhost';
FLUSH PRIVILEGES;
```

## 3. Create the tables
Use the schema from the main README file.

## 4. Upload the project
Copy the project files into the document root for your Virtualmin site.

## 5. Configure the web server
Make sure:
- PHP is enabled
- Apache mod_rewrite is enabled
- the site root points to the project directory

## 6. Create the first admin account
Use `install.php` to create the first administrator account with a strong unique password. After installation, remove or block access to `install.php`.

## 7. Test the site
Open the domain in a browser and verify:
- login works
- reports can be submitted
- news and injects can be posted by the admin
- the map and timeline pages load
- incident images upload to `assets/uploads/map-injects`

## 8. Production hardening
- Keep `includes/installed_config.php` and `.installed` out of version control and outside downloadable backups.
- Leave `ALLOW_DEMO_SEED` disabled in production.
- Disable public registration after the class roster is loaded.
- Provide a unique temporary password when creating or importing roster accounts; never use a shared starter password.
- Verify HTTPS, PHP error display settings, upload-folder permissions, and the deployment validation checklist before live use.
