# GoogieHost deployment

1. Create a MySQL database and database user in cPanel. Grant the user all privileges on that database.
2. Import `database.sql` into that existing database using phpMyAdmin. This creates tables only; it does not create a database.
3. Copy the contents of `age-of-war-clone-main/dist/` into `public_html/` after building the frontend locally (`npm install && npm run build`).
4. Copy `api.php`, `panel.php`, `install_key.php`, `.htaccess`, `.env.example`, and the `server/` folder into the same `public_html/` directory. Keep `server/data/` writable by PHP but blocked from direct web access.
5. Rename `.env.example` to `.env`; fill in DB_HOST, DB_NAME, DB_USER, DB_PASS and a long random INSTALL_KEY. Never upload `.env` to a public repository.
6. Visit `/install_key.php`, enter INSTALL_KEY and set an admin password (12+ chars). Then visit `/panel.php` and log in.
7. Delete `install_key.php` after successful admin setup. Keep `.htaccess` enabled. Use HTTPS.
8. GoogieHost shared hosting must support PHP 8.1+ with PDO MySQL and sessions. The Vite/React frontend is built locally; Node.js is not required on production hosting.

The PHP backend expects `database.sql` to be imported before player registration. It does not create the database itself.
