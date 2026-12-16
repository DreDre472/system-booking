# PPCC Booking — Next.js migration

This is the new Next.js implementation, kept separate from `../src` so the
existing Laravel application and its production data remain untouched during
the migration. The first migrated slice includes account sign-in, dashboard
summary, and creating/viewing bookings.

## Local setup

1. Keep the existing MySQL service running from `../docker-compose.yml`.
2. Copy `.env.example` to `.env` and keep `DATABASE_URL` pointed at the same
   `booking` database. For local development, the example targets the MySQL
   port published by the existing Compose setup.
3. Install and start the app:

   ```sh
   npm install
   npx prisma generate
   npx prisma db push
   npm run dev
   ```

`prisma db push` adds the Next.js session table and columns introduced by
Laravel migrations after the checked-in SQL dump (including multi-task IDs,
document quantities, and the expense catalog). Back up the database before
syncing a production database. It does not remove Laravel files or tables.

Set `SESSION_COOKIE_SECURE=true` when serving the app over HTTPS. Existing
Laravel bcrypt password hashes are accepted, so users can sign in with their
current accounts.

## Migration status

This is the first functional phase, not full feature parity yet. Booking edit,
submission/approval workflow, client/task/form/user management, expenses,
reports, exports/PDFs, notifications, audit-log screens, and password recovery
still need to be migrated before replacing Laravel in production. Keep Laravel
available until those workflows and the migrated data have been validated.
