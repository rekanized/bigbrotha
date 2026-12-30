# Contributing

## Development

Install Git and Docker with BuildKit and Compose. Prepare a separate development deployment:

```sh
cp .env.example .env
chmod 600 .env
# Set APP_URL, a strong DB_PASSWORD, and unique stack/port values in .env.
docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d --build --wait
docker compose -f docker-compose.yml -f docker-compose.dev.yml exec app php artisan setup:token
```

Keep development separate from production volumes, ports, and camera recording
policies. The development image includes Composer and SQLite; the host PHP
version is not the supported test runtime.

Blade, Livewire, plain CSS, and browser JavaScript render the interface directly.
Do not add npm, Node tooling, Vite, Webpack, or a frontend compilation step.
Dependencies are managed with Composer and the committed lock file. The app
installs them at startup into the shared development volume. Compose masks
the checkout's `.env` in the container and supplies runtime values directly.
See the [architecture overview](docs/video-platform-architecture.md).

## Checks

```sh
docker compose -f docker-compose.yml -f docker-compose.dev.yml exec app php artisan test
docker compose -f docker-compose.yml -f docker-compose.dev.yml exec app vendor/bin/pint --test
docker compose -f docker-compose.yml -f docker-compose.dev.yml exec app composer audit --locked
sh tests/Docker/compose.test.sh
git diff --check
```

PHPUnit forces an in-memory SQLite database and refuses a cached or unsafe
configuration. Never point tests at a deployment database. The JavaScript
fixtures under `tests/Browser/` run manually in Chromium; they are not part of
PHPUnit. Review affected operator screens at desktop and phone sizes and verify
live camera, SMB, and OAuth behavior when those integrations change.

Open `tests/Browser/live-wall-player.html` in Chromium to run the isolated live
player regression checks, including lifecycle, stale sessions, autoplay, audio,
focus, and recovery behavior. The page needs no camera or authenticated session;
reload it to repeat the checks. Relay timing and sparse-audio integration tests
run through PHPUnit using the image's FFmpeg and ffprobe binaries.

Open `tests/Browser/camera-links.html` to check camera-link copying, clipboard
fallbacks, and listener behavior when fleet rows are replaced.

Serve the repository over HTTP and open `tests/Browser/camera-shortcut.html` to
check the camera installation prompt and browser-menu fallback. Test phone Home
Screen installation on HTTPS, including two different cameras and a fresh login.

Serve the repository over HTTP and open `tests/Browser/camera-motion-editor.html`
to check the recording-mask editor, including preview startup and cleanup after
Livewire navigation. The fixture uses simulated streams and analysis responses.

## Pull requests and releases

Explain the concrete behavior change and relevant verification. Include a new
migration for persisted schema changes and update the focused documentation.
Use fictional fixtures; never commit private configuration, keys, media, camera
inventory exports, or database backups. Follow [SECURITY.md](SECURITY.md) for
vulnerability reports.

Use documentation addresses such as `192.0.2.10`, reserved hostnames such
as `camera.example.test` and obvious test credentials.

Review the [historical credential exposure](docs/security-assessment-2026-10-06.md).
Before making a repository public, scan both the tracked source and all Git
history for secrets and private deployment details. Deleting a file or adding
it to `.gitignore` does not remove older committed copies. If history contains
private data, publish a clean source snapshot or sanitize the history first;
rotate any exposed credentials before publication.

Maintainers can run `PUSH_IMAGES=false ./publish.sh` to validate a release locally.
The release build pulls base images and refreshes Debian packages once for
both test and production targets. The script runs the test suite, checks PHP
formatting, shell syntax and Compose configuration, then validates the final
image. Running it without `PUSH_IMAGES=false` publishes to Docker Hub.
Review the full repository history for private data before publishing to GitHub.
