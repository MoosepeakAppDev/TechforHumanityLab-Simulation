# Deployment Notes

This folder contains starter deployment assets for a Linux + Apache + PHP + MySQL environment such as Virtualmin.

## Files
- virtualmin-apache.conf: example Apache vhost configuration
- install.sh: copies the project into a target directory for deployment

## Recommended server setup
- Ubuntu or Debian-based Linux server
- Apache or Nginx with PHP 8.x
- MySQL 8.x
- Virtualmin for domain and DNS management

## Deployment checklist
1. Upload the project contents to your site document root.
2. Create the database and user from the SQL in the project README.
3. Enable URL rewriting and PHP support.
4. Ensure the web server can read the project files.
