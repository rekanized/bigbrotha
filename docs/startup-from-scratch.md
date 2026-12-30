# Deployment configuration

Follow the [installation steps](../README.md#setup) for a new stack or
[build from source](../README.md#build-from-source). Run subsequent Compose
commands from the same directory with the same override files.

## Existing installations

Back up the [database, storage and key](backup-and-restore.md) before upgrading.
Keep the project name, volumes, database password and `.docker-state/app.key`.
Never run `down -v` during an upgrade.

- **PostgreSQL 18** uses a volume at `/var/lib/postgresql`. If your existing
  volume is at `/var/lib/postgresql/data`, run
  [the migration script](../docker/migrate-postgres-18-volume.sh) before
  recreating the database container.
- **Six-service stacks** need `--remove-orphans` on upgrade to release the old
  web, scheduler and worker containers.
- **Google OAuth** settings now live in the database. Configure them in the
  setup wizard or administrator screen and retire legacy Google entries in
  the environment file.

If the deployment uses `.env.docker`, preserve its contents. Back up any existing
`.env` privately and move it aside before creating the link.

```sh
ln -s .env.docker .env
chmod 600 .env.docker
```

Compose reads `.env` for interpolation and the application services read it at
runtime. For a custom file without a link, select it in both places on every
command.

```sh
BIGBROTHA_DOCKER_ENV_FILE=.env.docker docker compose --env-file .env.docker up -d --wait
```

Database maintenance scripts accept `BIGBROTHA_DOCKER_ENV_FILE`, otherwise
they use `.env` and fall back to `.env.docker`. They need write access to
`.docker-state` for private backups. Use elevated privileges if necessary
and keep the directory private.

## Optional settings

| Setting | Purpose |
| --- | --- |
| `COMPOSE_PROJECT_NAME` | Defaults to the directory name. Use distinct names for independent stacks. |
| `BIGBROTHA_APP_IMAGE` | Pin a published image tag. |
| `BIGBROTHA_BUILD_IMAGE`, `BIGBROTHA_DEV_IMAGE` | Override the local production and development tags, respectively. All three application roles share the selected image. |
| `WEB_BIND_IP`, `WEB_PORT` | Bind the HTTP listener. Set `APP_URL` to the origin users actually visit. |
| `MEDIAMTX_ICE_BIND_IP`, `MEDIAMTX_ICE_PORT` | Bind the TCP and UDP listeners for browser media. |
| `TRUSTED_PROXIES` | Trust forwarding headers only from the listed reverse proxy addresses. Defaults to none. |
| `DB_DATABASE`, `DB_USERNAME` | Set the initial database and user names. Later edits cannot rename existing database objects. |
| `CAMERA_RECORDING_WORKER_PROCESSES` | Set the worker count inside `background`. Defaults to two. |

For multiple deployments, assign each its own web and ICE ports. Keep database,
RTSP and relay management ports internal. See [WebRTC and reverse proxies](known-issues-and-constraints.md#webrtc-and-reverse-proxies).

## Startup and sign-in

The app waits for PostgreSQL, persists its key, applies pending migrations and
writes the relay configuration. Compose starts the relay and background workers
once the app is healthy. Supervisor runs the scheduler and workers. A host cron
job would duplicate scheduled work.

Use the [setup token](../README.md#setup) to enable local sign-in, Google or
both. Create the first local administrator if local sign-in is enabled. For
Google, enter the client ID, secret and redirect URI, then validate them in the
wizard. With Google-only sign-in, the first administrator must sign in with
the same verified Google account used for validation.

The app needs routed access to camera HTTP, ONVIF and RTSP endpoints. Discovery
uses direct probes. See [camera setup](camera-fleet-workflow.md) and
[health checks](known-issues-and-constraints.md#diagnosing-application-health).

## Runtime commands

```sh
docker compose exec app php artisan relay:sync
docker compose exec app php artisan relay:status
docker compose exec app php artisan camera-recordings:tick
docker compose exec app php artisan camera-recordings:build-review-assets --missing
```

Allow up to six minutes for `background` to stop. Supervisor gives queue workers
300 seconds to drain and the scheduler up to 55 seconds to stop. Increase both
the worker timeout and Compose grace period if jobs can take longer.
