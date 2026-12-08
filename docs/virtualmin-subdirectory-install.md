# Install the platform in a subdirectory on Virtualmin

This guide assumes you want the application available at a URL such as:

- https://example.com/sim

## 1. Prepare the Virtualmin site

1. Log in to Virtualmin.
2. Open the domain you want to use.
3. Create or choose a subdirectory under the site root, for example:
   - /home/youruser/public_html/sim
4. Upload the project files into that folder.

If you prefer to use Apache aliases instead of a normal subdirectory folder, you can also add an Alias in the website configuration:

```apache
Alias /sim /home/youruser/public_html/sim
<Directory /home/youruser/public_html/sim>
    AllowOverride All
    Require all granted
</Directory>
```

## 2. Enable PHP and Apache support

In Virtualmin, confirm the following are enabled:

- PHP 8.x
- Apache
- mod_rewrite (recommended)
- MySQL

## 3. Create the database

Run the following in MySQL:

```sql
CREATE DATABASE simulation_platform CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'sim_user'@'localhost' IDENTIFIED BY 'sim_password';
GRANT ALL PRIVILEGES ON simulation_platform.* TO 'sim_user'@'localhost';
FLUSH PRIVILEGES;
```

Then create the tables from the main setup guide or README.

## 4. Update the configuration

Open `includes/installed_config.php` after installation and confirm the base path:

```php
if (!defined('BASE_URL')) define('BASE_URL', '/sim/');
```

Also update any hard-coded root links in the PHP templates if you want the app to work cleanly under the subdirectory. The most common places are:

- links like href="/public/..."
- form actions like action="/public/..."
- redirects like header('Location: /public/login.php');

For a basic deployment, the easiest approach is to use the subdirectory as the application root and ensure all links and redirects include the /sim/ prefix.

## 5. Create the first admin account

Use `install.php` to create the first administrator account with a strong unique password. After installation, remove or block access to `install.php`.

## 6. Test the deployment

Open the URL in a browser:

- https://example.com/sim/

Verify that:

- the login page loads
- the dashboard appears after login
- reports, chat, news, and map pages work
- the PDF manual downloads correctly

## 7. Optional: use a dedicated subdomain

If you prefer a cleaner URL, you can also install the app under a subdomain such as:

- https://sim.example.com

In that case, set the site root to the subdirectory and keep `BASE_URL` as:

```php
if (!defined('BASE_URL')) define('BASE_URL', '/');
```
