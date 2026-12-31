# City Pharmacy

A pharmacy management system built with Laravel for day-to-day retail pharmacy operations. It covers inventory with expiry tracking, point-of-sale billing, purchasing, customer records, and compliance reporting for controlled drugs.

It's built for a single-store setup with an owner and cashier role, not a multi-tenant SaaS, the kind of system a small to mid-sized pharmacy would actually run on.

## What it does

**Inventory**
Medicines are tracked in batches, each with its own batch number, expiry date, cost price and quantity. Stock sold at the counter is deducted first-expiry-first-out (FEFO), so older stock clears before newer stock, and the system always knows which batch a sale came from. That matters when that stock is later returned.

**Point of sale**
A single-screen billing flow where the cashier scans or searches for a medicine, adds it to the cart, and checks out. Before a sale is completed, the system cross-checks the cart against the customer's known allergies and a built-in list of drug interactions (duplicate therapy, NSAID + anticoagulant, SSRI + tramadol, and similar well-documented pairs), and flags out-of-stock substitutes with the same active ingredient. Bills can be held and resumed later, and a completed sale can be partially or fully returned, with stock restored to the batches it was taken from.

**Customers**
Walk-in and registered customers are tracked by phone number. Each customer has an allergy list used in the POS safety check, a purchase history, and a loyalty points balance that is earned and redeemed automatically during billing. The system also flags customers who are likely due for a refill based on how often they've bought a recurring medicine.

**Purchasing**
Suppliers, purchase orders and payments, with a running balance per supplier (what's owed minus what's been paid). Receiving a purchase order creates new batches in inventory automatically.

**Controlled drugs**
Medicines flagged as controlled require a prescriber name and prescription number at the point of sale, and every sale of one is recorded in a dedicated register for regulatory reporting.

**Reports**
Sales, margin (based on recorded batch cost), and stock reports, each exportable to CSV.

**Multi-language**
The interface is available in English, Urdu, Arabic, Spanish and French, with right-to-left layout for Urdu and Arabic. Each user can set their own language, which is remembered on their account.

**Audit log**
Price changes, manual stock adjustments, sales, returns and deletions are recorded with who did them, for accountability.

## Roles

- **Owner** has full access to purchasing, reports, the controlled-drug register, the audit log, store settings, and user security.
- **Cashier** has access to point of sale, inventory lookup, and customer lookup, but not purchasing, reports, or settings.

## Tech Stack

**Backend**
- PHP 8.3
- Laravel 13
- Laravel Sanctum (installed for future API token support; the app itself uses session-based auth)
- Eloquent ORM, database-backed sessions, cache and queue

**Frontend**
- Blade templates
- Tailwind CSS 4
- Alpine.js for interactive components (POS cart, command palette, modals)
- Vite for asset bundling

**Database**
- SQLite by default; MySQL/PostgreSQL also work since the app only uses standard Eloquent migrations

**Tooling**
- Laravel Pint for code style
- PHPUnit for the test runner
- Laravel Pail for real-time log viewing during development

## Running it locally

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm install
npm run build
php artisan serve
```

For local development with hot reload:

```bash
composer run dev
```

This starts the PHP server, the queue listener, log tailing and the Vite dev server together.

To load sample medicines and a couple of test logins (owner and cashier), run:

```bash
php artisan db:seed
```

`TestUsersSeeder` only runs in a local environment. It refuses to run anywhere else.

## Project structure

Nothing unusual for a Laravel app. Controllers live in `app/Http/Controllers`, models in `app/Models`, views in `resources/views`. The one addition worth knowing about is `app/Support/DrugKnowledge.php`, which holds the ingredient classes, interaction pairs and allergy classes used by the POS safety check. It is a plain PHP class, not a database table, so updating the interaction list means changing code, not visiting a settings screen.

## Status

Actively used as a working system, not a demo. Automated test coverage is minimal at this point, most of this has been validated by hand against real billing and inventory scenarios rather than a PHPUnit suite.
