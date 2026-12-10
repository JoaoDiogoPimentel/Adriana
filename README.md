# Adriana Iria

A PHP 8.1+ booking site in Portuguese (Portugal) for 60-minute massage and leadership-coaching sessions. It uses SQLite for accounts and appointments, Stripe Checkout in EUR, and Google Calendar API for calendar invitations after payment.

## Requirements

- Node.js and npm (for `npm start`)
- PHP 8.1 or later with `pdo_sqlite`, `curl`, `openssl`, and `json`
- A Stripe account and webhook endpoint
- A Google Cloud service account with the Google Calendar API enabled

## Run locally

Set the environment variables below, then start the PHP development server:

```powershell
$env:APP_URL = "http://localhost:8000"
$env:APP_TIMEZONE = "Europe/Lisbon"
$env:STRIPE_SECRET_KEY = "sk_test_your_key"
$env:STRIPE_WEBHOOK_SECRET = "whsec_your_secret"
$env:GOOGLE_SERVICE_ACCOUNT_FILE = "C:\secure\google-service-account.json"
$env:GOOGLE_CALENDAR_ID = "your-calendar-id@group.calendar.google.com"
npm start
```

`npm start` runs PHP's built-in server; it does not install or replace PHP.

## Upload to InfinityFree

Upload the PHP files and the complete `assets` folder into the website's `htdocs` directory. Keep the folder and filenames lowercase (`assets/styles.css` and `assets/app.js`); the asset URLs are relative so they also work when the site is deployed under a subdirectory.

On hosts without environment-variable support, copy `data/site-config.example.php` to `data/site-config.php` and enter the site's HTTPS URL, Stripe keys from the Stripe Dashboard, and a valid sender address for password-recovery email. `BOOKING_NOTIFICATION_EMAIL` defaults to `adrianairia@gmail.com`. Keep the `data/.htaccess` file uploaded so the private configuration and database cannot be downloaded. Use a test secret key while testing, then switch to a live key when ready to accept payments.

In another terminal, forward Stripe events to `http://localhost:8000/webhook.php` with the Stripe CLI:

```powershell
stripe listen --forward-to localhost:8000/webhook.php
```

Configure the webhook to receive `checkout.session.completed` and `checkout.session.expired`. Do not expose the secret keys or service-account JSON in the web root or commit them to source control.

## Google Calendar setup

1. Create a Google Cloud project, enable the Google Calendar API, and create a service-account key JSON file.
2. Share the target Google Calendar with the service account's `client_email`, granting permission to make changes to events.
3. Set `GOOGLE_SERVICE_ACCOUNT_FILE` to that JSON file's location and `GOOGLE_CALENDAR_ID` to the target calendar ID.

On successful payment, the webhook creates a 60-minute event and sends calendar invitations to the customer and `BOOKING_NOTIFICATION_EMAIL`. The event is created once per appointment, including when Stripe retries its webhook.

## Notes

- The database is stored under `%LOCALAPPDATA%\Adriana Iria` on Windows or in the app's `data` directory elsewhere. Keep `data/.htaccess` deployed to block web access to the database; set `DATABASE_PATH` to choose another private location.
- Password recovery uses PHP's `mail()` function. The hosting provider must permit outgoing email and `RESET_EMAIL_FROM` must be a valid sender address configured on that host.
- Os planos são definidos em `plans()` em `app.php`: sessão individual a €60, pack de 6 sessões a €320 e pack de 12 sessões a €600.
- A reserva exige selecionar uma categoria em `booking_services()`: Coaching de Vida, Coaching de Liderança, Grupo de Apoio a Mulheres ou Recuperação Física.
- A compra reserva a primeira sessão escolhida; as restantes sessões dos packs são combinadas após o pagamento. O valor integral do plano selecionado é cobrado no Stripe Checkout.
- Set `APP_TIMEZONE` to the appointment location's IANA timezone. Available appointments are hourly, 9 a.m.–5 p.m. local time, at least two hours ahead.
- Pending appointments expire after 30 minutes. Use HTTPS and a production-grade PHP server before accepting live payments.
