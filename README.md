# School Virtual

Virtual classrooms for a school: scheduled video rooms, attendance, chat, and role-based management.

**Stack:** Laravel 13, Inertia + Vue 3 (starter kit, Fortify auth), MySQL in production / SQLite locally, LiveKit (`agence104/livekit-server-sdk`, `livekit-client`) for video, Laravel Reverb (`laravel-echo`, `@laravel/echo-vue`) for realtime, `maatwebsite/excel` for attendance export.

**Roles:** `principal`, `head_teacher`, `teacher`, `student`. Students log in with their **school ID** and password; staff log in with **email** and password. Students who sign up themselves are `pending` until a staff member approves them. Rooms hold at most 11 people (teachers plus rostered students; the principal observer does not count).

## Local setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan school:make-principal you@school.test Jane Doe   # prompts for a password (min 8 chars)
npm run build            # or `npm run dev` while developing
```

SQLite is the default locally (`DB_CONNECTION=sqlite`). Run the app with `php artisan serve`, and in a second terminal `php artisan reverb:start`.

### Demo data

```bash
php artisan migrate:fresh --seed --seeder=DemoSeeder
```

Creates `principal@demo.test`, `head@demo.test`, `teacher1@demo.test`, `teacher2@demo.test` (both teachers are under the head teacher), 12 active students `S-0001`..`S-0012`, `S-0006` is linked to both teachers, one pending self-signup student `S-0013`, and two rooms that are open right now ("Math 7-A", "Science 7-B", every day, open from one hour before the current hour until up to 3 hours later, clamped to the end of the day). All passwords are `password`. The seeder is never run by `DatabaseSeeder` and refuses to run in production.

## Configuration (`.env`)

| Variable | Notes |
| --- | --- |
| `APP_TIMEZONE` | Default `Asia/Manila`. All schedules and attendance use this timezone. |
| `LIVEKIT_URL` | Your LiveKit server, e.g. `wss://your-project.livekit.cloud`. |
| `LIVEKIT_API_KEY` | LiveKit API key. |
| `LIVEKIT_API_SECRET` | Must be at least 32 characters and match the LiveKit server's keys. |
| `BROADCAST_CONNECTION` | `reverb`. |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | Reverb server and client settings (`VITE_REVERB_*` mirror them for the browser build). |
| `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | MySQL in production. |

## LiveKit Cloud

1. Create a project at LiveKit Cloud.
2. Copy the WebSocket URL, API key and API secret into `LIVEKIT_URL`, `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET`.
3. In the project settings, add a webhook pointing to `https://<domain>/livekit/webhook`. Requests are signed with the same key and secret.

## Deployment

HTTPS is required in production: browsers only allow camera and microphone in a secure context, session cookies should be `Secure`, and LiveKit and Reverb must be reached over `wss://` (`REVERB_SCHEME=https`, typically proxied). `localhost` works over plain HTTP for development.

Processes to run:

1. **Web server:** nginx + php-fpm serving `public/`.
2. **Reverb:** `php artisan reverb:start` (keep alive with Supervisor or systemd).
3. **Scheduler:** cron entry `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`. It runs `rooms:enforce-windows` every minute (removes students when a window ends) and `sessions:close-stale` every 5 minutes.
4. **Queue worker (`php artisan queue:work`):** only needed if you use a queue driver other than `sync`. Broadcasts are `ShouldBroadcastNow`, so realtime events do not depend on a worker.

Typical release steps:

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

Create the first principal on the server with `php artisan school:make-principal {email} {first} {last}`. Do not run the demo seeder in production.

## Testing

```bash
php artisan test
npm run types:check
vendor/bin/pint --dirty
```

## Known limitations

- The live room UI has not yet been tested in a real browser with real camera/mic and LiveKit.
- Removing a student from a room roster also removes their past attendance rows for that room.
- Attendance exports and views are capped at 20,000 rows (`config/attendance.php`); narrow the filters for larger selections.
