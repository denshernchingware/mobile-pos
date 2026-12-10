# Local POS demo

The fictional data is intended for first-time testing of the normal local app. The seed command runs only on the project's empty operational SQLite database and refuses to merge sample records into an existing shop. It does not change existing accounts, passwords or configured shop settings. If the shop was unconfigured, it uses fictional Hillside Corner Shop, USD and Africa/Harare.

In PowerShell from the project root, run:

    php artisan pos:seed-demo
    php artisan serve --host=127.0.0.1

Sign in at http://127.0.0.1:8000/admin/login as admin@pos.com with the existing local password. Use the dates printed by the seed command on Owner Dashboard and Period Reports. Daily Summary shows the sale references and PDF receipts.

There are 26 fictional business transactions across two completed days, plus products, suppliers, a demo staff account, journal entries and audit history. Day 1 has 3,735 minor units expected and 3,710 counted (variance -25); Day 2 closes at 4,300 expected and counted. One supplier invoice is fully paid and the other has 4,960 minor units outstanding. Demo staff credentials are not exposed; the owner can test the panel using the normal account.

Before seeding, SQLite creates a consistent database/pre-demo-*.sqlite snapshot (path printed by the command and excluded from Git). Repeating the command after the fixture was created is a no-op. Keep the private backup on this PC. Before testing with real data, stop all processes using the database, verify the named backup and preserve a separate copy of the current database for any changes since seeding. Restore from the verified pre-demo snapshot only if you intend to discard all changes made after the backup; have SQLite's WAL/SHM sidecars handled by a clean shutdown before restoring. Do not restore over newer real records. Never deploy a demo database.

