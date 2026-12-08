# SIRMS

SIRMS (School Incident Reporting and Management System) is a responsive PHP/MySQL web application for reporting incidents, viewing hotspot locations, managing reports, and coordinating emergency SOS alerts.

## Features

- Role-based accounts: Student, Faculty, Resident, School Authority, and System Administrator
- Incident submission with categories, text details, and map pins
- Incident status updates and audit history
- Emergency SOS alerts with live responder location tracking
- Authority dashboards, alert polling, and report hotspots
- Password hashing, CSRF checks, HTML escaping, and prepared SQL statements

## Requirements

- PHP 8.1 or newer
- MySQL 8 or MariaDB 10.4+
- Apache with mod_rewrite not required
- HTTPS is recommended, especially for browser geolocation
- A modern browser with JavaScript enabled

## Installation

1. Copy the project into an Apache web directory, such as `C:\xampp\htdocs\sirms`.
2. Create an empty MySQL database.
3. Import [`schema.sql`](schema.sql) in phpMyAdmin.
4. Update [`db_credentials.php`](db_credentials.php) with the database host, name, user, and password.
5. Optionally update [`maps_config.php`](maps_config.php) for the default campus coordinates.
6. Open the application in the browser and create or seed the initial accounts.

For an existing database, run the SQL files in `sql/` in order:

1. `migrate_add_map.sql`
2. `migrate_add_sos.sql`
3. `migrate_add_responders.sql`
4. `migrate_add_live_location.sql`

Run each migration only once. Back up the database before migrations.

## Database Configuration

[`db_credentials.php`](db_credentials.php) defines `DB_HOST`, `DB_NAME`, `DB_USER`, and `DB_PASS`. Use least-privilege database credentials and never commit production passwords.

## Access Roles

- **Student / Faculty / Resident:** submit incidents, track personal reports, send SOS alerts, and view personal history.
- **School Authority:** manage report statuses, respond to SOS alerts, and review report history.
- **System Administrator:** create accounts, assign roles, reset passwords, and inspect activity logs.

## Map and Location Behavior

The application uses Leaflet with OpenStreetMap and Esri imagery layers. Browser geolocation is only available in a secure context or on localhost. Users can always move a pin manually. SOS live locations are visible only to authorized responders and expire after the alert closes or after the live-location age exceeds 10 minutes.

## Key Files

- `config.php` - session bootstrap, database connection, authorization, CSRF, and shared HTML helpers
- `schema.sql` - complete initial database schema
- `sql/` - incremental migrations for existing installations
- `index.php` / `register.php` - authentication
- `submit.php` / `my_reports.php` - incident submission and tracking
- `dashboard.php` / `manage.php` - report review workflow
- `sos.php` / `alerts.php` / `alerts_feed.php` - emergency alert workflow
- `assets/` - CSS and browser-side JavaScript

## Development Checks

Lint every PHP file:

```powershell
Get-ChildItem -Filter *.php -Recurse | ForEach-Object { php -l $_.FullName }
```

Use a local or staging database before testing account or report mutations. Never test emergency alerts against production responders.
