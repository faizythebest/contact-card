# Contact Card Database

Plain PHP, MySQL, HTML, CSS, and JavaScript contact management application.

## Run with XAMPP

1. Start **Apache** and **MySQL** in the XAMPP control panel.
2. Open `http://localhost/contact-card/`.
3. Confirm the database details in `.env`.
4. On first load, the app creates the `contact_card` database and its tables automatically.
5. The existing sample records are saved to MySQL on that first load.

## Login

The application and its API are protected by a PHP session login. Initial local credentials are:

- Username: `admin`
- Password: `ChangeMe123!`

Change `APP_LOGIN_USER` and `APP_LOGIN_PASSWORD` in `.env` before deployment. You may
instead set `APP_LOGIN_PASSWORD_HASH` to a PHP `password_hash()` value; when present,
the hash is used instead of the plain-text password.

Administrators also have an **Employees & Access** tab. It can authorize employee email
addresses, deactivate or reactivate access, and generate replacement passwords for manual
delivery. Employee passwords are stored only as secure hashes in MySQL.

## Contact imports

Use **Import CSV** for contact spreadsheets and **Import JSON** only for application backup
files. The CSV importer supports quoted fields and maps Record ID, names, DOB, address,
state/region, postal code, phone, email, and create date. Existing people are matched by
email or record ID to avoid duplicate contacts.

The included `.env` uses the default XAMPP credentials: `root` with a blank password.
Change `CONTACT_DB_HOST`, `CONTACT_DB_PORT`, `CONTACT_DB_NAME`, `CONTACT_DB_USER`, or
`CONTACT_DB_PASS` there if your MySQL configuration is different. `.env.example` is a
safe template, while `.env` is ignored by Git.

`index.php` serves the existing interface, `api.php` loads/saves state, and `db.php`
contains the PDO connection and automatic schema setup.
